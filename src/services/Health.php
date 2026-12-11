<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\services;

use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Matrix;
use Generator;
use InvalidArgumentException;
use Throwable;
use wmd\designfield\fields\Design;
use wmd\designfield\helpers\Contrast;
use wmd\designfield\helpers\Registry;
use wmd\designfield\helpers\StoredChoices;
use wmd\designfield\models\Group;

/**
 * Checks the configuration against this install: profiles named after a type
 * that is gone, fields set to a missing profile, preset choices no block has,
 * option pictures missing under the web root, and what the templates read.
 *
 * @author WMD
 * @since 1.0.0
 */
class Health
{
    // Const Properties
    // =========================================================================

    public const ERROR = 'error';

    public const WARNING = 'warning';

    public const INFO = 'info';

    private const EXAMPLES = 6;

    public function __construct(
        private readonly Groups $groups,
        private readonly TemplateChecker $templateChecker,
        private readonly EntryTypes $entryTypes,
        private readonly ElementProfiles $elementProfiles,
        private readonly Fields $fields,
        private readonly SettingsFile $settingsFile,
        private readonly StoredValues $storedValues,
    ) {
    }

    // Public Methods
    // =========================================================================

    /**
     * Runs every configuration check.
     *
     * @return list<array{level:string,message:string}>
     *
     * @author WMD
     * @since 1.0.0
     */
    public function check(): array
    {
        // Said first, and whether or not the rest can be checked: a file at the Craft 5
        // path is the likely reason a site ported from Craft 5 shows no options at all.
        $strayFile = $this->_craft5File();

        // A configuration that does not build (unknown group, empty token file…) is the
        // one finding that matters; the other checks need a registry.
        try {
            $registry = $this->groups->getRegistry();
        } catch (InvalidArgumentException $e) {
            return [...$strayFile, $this->_finding(self::ERROR, $e->getMessage())];
        }

        return array_merge(
            $strayFile,
            $this->settingsFile->isBroken() ? [$this->_finding(self::ERROR, sprintf('config/%s is not valid JSON, so the looks and presets saved on the settings page are not applied. Fix the file, or delete it and save them again.', SettingsFile::FILE))] : [],
            $this->_unknownProfiles($registry),
            $this->_fieldProfiles($registry),
            array_map(fn(string $message) => $this->_finding(self::ERROR, $message), $registry->invalidPresetChoices()),
            $this->_missingImages($registry),
            $this->_typesWithoutProfile($registry),
            $this->_contrast($registry),
            $this->_renames($registry),
        );
    }

    /**
     * Stored choices that their option no longer offers, read from every element: an
     * error each, since such a block renders the option's default and no save of it
     * passes validation. Old keys that a rename still reads are a note. It reads every
     * element, so only `design-field:check` asks, never a page load.
     *
     * @return list<array{level:string,message:string}>
     *
     * @author WMD
     * @since 2.0.0
     */
    public function content(): array
    {
        try {
            $this->groups->getRegistry();
        } catch (InvalidArgumentException) {
            // Without a configuration there is nothing to hold the stored choices against.
            return [];
        }

        try {
            $messages = StoredChoices::messages(StoredChoices::collect($this->_storedRows()));
        } catch (Throwable $e) {
            return [$this->_finding(self::ERROR, 'The stored choices could not be read, so the check cannot tell whether a block uses a choice that is gone: ' . $e->getMessage())];
        }

        return [
            ...array_map(fn(string $message) => $this->_finding(self::ERROR, $message), $messages['gone']),
            ...array_map(fn(string $message) => $this->_finding(self::INFO, $message), $messages['renamed']),
        ];
    }

    /**
     * The text contrast of every option with a `contrast` setting, in the site's colours
     * and in each colour scheme, as {@see Contrast::schemes()} measures it: what the
     * configuration check reports and the settings page's Colours tab draws.
     *
     * @param Registry $registry
     * @return array{error:?string,schemes:list<string>,groups:array<string,array{group:Group,error:?string,schemes:array<string,array{results:list<array<string,mixed>>,skipped:list<string>}>}>}
     *
     * @author WMD
     * @since 2.0.0
     */
    public function contrast(Registry $registry): array
    {
        return Contrast::schemes($this->_allGroups($registry), $this->groups->config());
    }

    /**
     * The template check as readable findings: options no template reads, template
     * reads of options a block lacks, and layout options without a template file.
     *
     * @return list<array{level:string,message:string,block:string}>
     *
     * @author WMD
     * @since 1.0.0
     */
    public function templates(): array
    {
        try {
            $registry = $this->groups->getRegistry();
            $raw = $this->templateChecker->check();
        } catch (InvalidArgumentException) {
            return [];
        }

        $elementNames = $this->elementProfiles->names();
        $findings = [];
        $quiet = [];
        $dead = [];

        foreach ($raw as $finding) {
            $block = $this->entryTypes->getEntryTypeByHandle($finding['profile'])?->name ?? $elementNames[$finding['profile']] ?? $finding['profile'];
            $groups = $registry->groupsFor($finding['profile']);
            $option = isset($finding['group']) ? ($groups[$finding['group']]->label ?? $registry->groups[$finding['group']]->label ?? $finding['group']) : '';

            // Unread options are grouped by option below: one line per option, listing its blocks.
            if ($finding['kind'] === 'dead') {
                $dead[$option][] = $block;
                continue;
            }

            $message = match ($finding['kind']) {
                'missing' => sprintf('%s reads “%s”, which %s does not offer: it always renders the default.', $finding['file'] ?? '', $finding['group'] ?? '', $block),
                'layout-without-file' => sprintf('%s: layout “%s” has no template file, so it renders the default layout.', $block, $finding['layout'] ?? ''),
                'file-without-layout' => sprintf('%s: template “%s” is not a layout option, so editors cannot pick it.', $block, $finding['layout'] ?? ''),
                default => null,
            };

            if ($message === null) {
                $quiet[] = $block;
                continue;
            }

            $findings[] = ['level' => $finding['kind'] === 'file-without-layout' ? self::INFO : self::WARNING, 'message' => $message, 'block' => $block];
        }

        $deadFindings = [];
        foreach ($dead as $option => $blocks) {
            $blocks = array_values(array_unique($blocks));
            $deadFindings[] = [
                'level' => self::WARNING,
                'message' => count($blocks) === 1
                    ? sprintf('“%s” is offered on %s, but no template reads it, so changing it does nothing. Remove it from the block, or use it in a template.', $option, $blocks[0])
                    : sprintf('“%s” is offered on %d blocks (%s), but none of their templates read it, so changing it does nothing. Remove it from those blocks, or use it in their templates.', $option, count($blocks), $this->_list($blocks)),
                'block' => implode(', ', $blocks),
            ];
        }
        $findings = array_merge($deadFindings, $findings);

        if ($quiet !== []) {
            $findings[] = ['level' => self::INFO, 'message' => sprintf('No templates of their own (rendered by another block, or outside the block folder): %s.', $this->_list(array_values(array_unique($quiet)))), 'block' => ''];
        }

        return $findings;
    }

    // Private Methods
    // =========================================================================

    /**
     * A config file at the Craft 5 path, `config/design-field.php`, which Craft 6 does
     * not read: an error when it is the only one (nothing is configured), a warning when
     * the file at the Craft 6 path is there too (a leftover).
     *
     * @return list<array{level:string,message:string}>
     */
    private function _craft5File(): array
    {
        if (!$this->groups->hasCraft5File()) {
            return [];
        }

        $old = 'config/' . Groups::CRAFT5_CONFIG_FILE;
        $new = 'config/' . Groups::CONFIG_FILE;

        return [$this->groups->hasConfigFile()
            ? $this->_finding(self::WARNING, "$old is not read: the configuration is $new. Delete the old file, or move what only it holds into the new one.")
            : $this->_finding(self::ERROR, "$old is not read on Craft 6, so no option is configured. Move the file to $new.")];
    }

    /**
     * Profiles named after nothing on this install (a renamed or deleted type).
     *
     * @param Registry $registry
     * @return list<array{level:string,message:string}>
     */
    private function _unknownProfiles(Registry $registry): array
    {
        $known = $this->_knownProfiles();
        $unknown = array_values(array_filter($registry->profileNames(), static fn(string $name) => !isset($known[$name])));

        return $unknown === [] ? [] : [$this->_finding(self::ERROR, 'Profiles that match no entry type, Matrix entry type or plugin element type: ' . $this->_list($unknown))];
    }

    /**
     * Design fields set to a profile that does not exist.
     *
     * @param Registry $registry
     * @return list<array{level:string,message:string}>
     */
    private function _fieldProfiles(Registry $registry): array
    {
        $findings = [];

        foreach ($this->fields->getFieldsByType(Design::class) as $field) {
            if ($field instanceof Design && $field->profile !== '' && !isset($registry->profiles[$field->profile])) {
                $findings[] = $this->_finding(self::ERROR, sprintf('The field “%s” uses profile “%s”, which does not exist.', $field->name, $field->profile));
            }
        }

        return $findings;
    }

    /**
     * Option pictures (tiles) that point at a file missing under the web root.
     *
     * @param Registry $registry
     * @return list<array{level:string,message:string}>
     */
    private function _missingImages(Registry $registry): array
    {
        $missing = [];

        foreach ($this->_allGroups($registry) as $where => $group) {
            foreach ($group->options as $key => $option) {
                $image = $option['image'] ?? null;

                if ($image !== null && str_starts_with($image, '/') && !str_starts_with($image, '//') && !is_file(public_path((string)parse_url($image, PHP_URL_PATH)))) {
                    $missing[] = "$where: $key";
                }
            }
        }

        return $missing === [] ? [] : [$this->_finding(self::WARNING, 'Option pictures missing under the web root: ' . $this->_list($missing))];
    }

    /**
     * Entry types with a Design field and no profile of their own: they show the `*` groups.
     *
     * @param Registry $registry
     * @return list<array{level:string,message:string}>
     */
    private function _typesWithoutProfile(Registry $registry): array
    {
        $profiled = [];

        foreach ($registry->profileNames() as $name) {
            $profiled[str_contains($name, ':') ? substr($name, strpos($name, ':') + 1) : $name] = true;
        }

        $bare = [];

        foreach ($this->entryTypes->getAllEntryTypes() as $type) {
            if (isset($profiled[$type->handle])) {
                continue;
            }

            foreach ($type->getFieldLayout()->getCustomFields() as $field) {
                if ($field instanceof Design && $field->profile === '') {
                    $bare[] = "$type->name ($type->handle)";
                    break;
                }
            }
        }

        return $bare === [] ? [] : [$this->_finding(self::INFO, 'Entry types with a Design field but no profile of their own show the `*` groups: ' . $this->_list($bare))];
    }

    /**
     * Text contrast of the choices of every option with a `contrast` setting, in the
     * site's colours (`colors`) and in each of its `colorSchemes`. A choice below its
     * minimum, or one whose colours cannot be read, is an error: the check never passes
     * a pair it could not measure. Options without the setting are not checked.
     *
     * @param Registry $registry
     * @return list<array{level:string,message:string}>
     */
    private function _contrast(Registry $registry): array
    {
        $measured = $this->contrast($registry);

        if ($measured['error'] !== null) {
            return [$this->_finding(self::ERROR, 'Contrast: ' . $measured['error'])];
        }

        if ($measured['groups'] === []) {
            return [];
        }

        $findings = [];
        $checked = [];
        $skipped = [];

        foreach ($measured['groups'] as $where => $entry) {
            $name = Contrast::name($where, $entry['group']);

            if ($entry['error'] !== null) {
                $findings[] = $this->_finding(self::ERROR, sprintf('Contrast: %s: %s', $name, $entry['error']));
                continue;
            }

            foreach ($entry['schemes'] as $scheme => $result) {
                $prefix = $scheme === '' ? 'Contrast' : "Contrast ($scheme)";

                foreach ($result['results'] as $pair) {
                    $checked["$where/{$pair['key']}"] = true;

                    if ($pair['pass']) {
                        continue;
                    }

                    $findings[] = $this->_finding(self::ERROR, $pair['error'] !== null
                        ? sprintf('%s: %s, “%s”: %s.', $prefix, $name, $pair['label'], $pair['error'])
                        : sprintf('%s: %s, “%s”: %s is %s:1, below %s:1.', $prefix, $name, $pair['label'], $pair['pair'], Contrast::shown((float)$pair['ratio']), $pair['min']));
                }

                foreach ($result['skipped'] as $key) {
                    $skipped["$where/$key"] = true;
                }
            }
        }

        $schemes = count($measured['schemes']);
        $findings[] = $this->_finding(self::INFO, sprintf(
            'Contrast checked: %d %s in %d %s, %d %s%s.',
            count($checked),
            count($checked) === 1 ? 'choice' : 'choices',
            count($measured['groups']),
            count($measured['groups']) === 1 ? 'option' : 'options',
            $schemes,
            $schemes === 1 ? 'scheme' : 'schemes',
            $skipped === [] ? '' : sprintf(' (%d skipped)', count($skipped)),
        ));

        return $findings;
    }

    /**
     * What each stored value holds, as {@see StoredChoices::collect()} reads it.
     *
     * @return Generator<int,array{id:int,block:string,draft:bool,labels:array<string,string>,invalid:array<string,string>,renamed:array<string,array{0:string,1:string}>}>
     */
    private function _storedRows(): Generator
    {
        foreach ($this->storedValues->each() as $stored) {
            $value = $stored['value'];

            yield [
                'id' => (int)$stored['element']->id,
                'block' => $stored['block'],
                'draft' => $stored['draft'],
                'labels' => array_map(static fn(Group $group) => $group->label, $value->groups()),
                'invalid' => $value->invalid(),
                'renamed' => $value->renamed(),
            ];
        }
    }

    /**
     * Renames that do nothing: an option that is not there, an old key that is still a
     * choice wherever the new key is (it reads as itself), a new key no definition of
     * the option offers, or an entry of another shape.
     *
     * @param Registry $registry
     * @return list<array{level:string,message:string}>
     */
    private function _renames(Registry $registry): array
    {
        $raw = $this->groups->config()['renames'] ?? [];

        if (!is_array($raw)) {
            return [$this->_finding(self::ERROR, 'Renames: “renames” is a map of option => [old choice => new choice].')];
        }

        $definitions = [];
        foreach ([$registry->groups, ...array_values($registry->profiles)] as $groups) {
            foreach ($groups as $handle => $group) {
                $definitions[$handle][] = $group;
            }
        }

        $clean = Registry::renames($raw);
        $findings = [];

        foreach ($raw as $handle => $pairs) {
            $handle = (string)$handle;

            if (!isset($definitions[$handle])) {
                $findings[] = $this->_finding(self::ERROR, "Renames: “{$handle}” is not an option, so its renames do nothing.");
                continue;
            }

            $label = $definitions[$handle][0]->label;

            if (!is_array($pairs) || count($pairs) !== count($clean[$handle] ?? [])) {
                $findings[] = $this->_finding(self::ERROR, "Renames: $label is a map of old choice => new choice, each a key; what is not is left out.");
            }

            foreach ($clean[$handle] ?? [] as $old => $new) {
                // A block-only option is defined once per block, each with its own
                // choices: the rename works for any definition that offers the new key
                // and no longer the old one, so one such definition is enough.
                $works = array_filter($definitions[$handle], static fn(Group $group) => !isset($group->options[$old]) && isset($group->options[$new]));

                if ($works !== []) {
                    continue;
                }

                $offersNew = array_filter($definitions[$handle], static fn(Group $group) => isset($group->options[$new])) !== [];

                $findings[] = $offersNew
                    ? $this->_finding(self::ERROR, "Renames: $label “{$old}” → “{$new}” does nothing, since “{$old}” is still a choice. Remove the choice, or the rename.")
                    : $this->_finding(self::ERROR, "Renames: $label “{$old}” → “{$new}”: “{$new}” is not a choice of $label.");
            }
        }

        return $findings;
    }

    /**
     * Every group, shared ones by handle and profile-only ones as `profile/handle`.
     *
     * @param Registry $registry
     * @return array<string,Group>
     */
    private function _allGroups(Registry $registry): array
    {
        $groups = $registry->groups;

        foreach ($registry->profiles as $profile => $profileGroups) {
            foreach ($profileGroups as $handle => $group) {
                if (($registry->groups[$handle] ?? null) !== $group && !isset($groups[$handle])) {
                    $groups["$profile/$handle"] = $group;
                }
            }
        }

        return $groups;
    }

    /**
     * Names a profile can have on this install: `*`, every entry type,
     * `{matrixField}:{type}` for the entry types of each Matrix field, and what
     * plugins' own element types name (`designProfile()`), and every profile a
     * Design field's settings choose.
     *
     * @return array<string,true>
     */
    private function _knownProfiles(): array
    {
        $known = [Registry::FALLBACK_PROFILE => true] + array_fill_keys(array_keys($this->elementProfiles->names()), true);

        foreach ($this->entryTypes->getAllEntryTypes() as $type) {
            $known[$type->handle] = true;
        }

        foreach ($this->fields->getFieldsByType(Matrix::class) as $field) {
            foreach ($field->getEntryTypes() as $type) {
                $known["$field->handle:$type->handle"] = true;
            }
        }

        // A profile chosen in a Design field's settings overrides the matching, so it is in use.
        foreach ($this->fields->getFieldsByType(Design::class) as $field) {
            if ($field instanceof Design && $field->profile !== '') {
                $known[$field->profile] = true;
            }
        }

        return $known;
    }

    /**
     * @param list<string> $items
     * @return string The first few, then "and N more"
     */
    private function _list(array $items): string
    {
        $shown = array_slice($items, 0, self::EXAMPLES);
        $more = count($items) - count($shown);

        return implode(', ', $shown) . ($more > 0 ? " and $more more" : '');
    }

    /**
     * @param string $level
     * @param string $message
     * @return array{level:string,message:string}
     */
    private function _finding(string $level, string $message): array
    {
        return ['level' => $level, 'message' => $message];
    }
}
