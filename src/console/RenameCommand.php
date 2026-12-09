<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\console;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Elements;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Override;
use Throwable;
use wmd\designfield\helpers\StoredChoices;
use wmd\designfield\models\Group;
use wmd\designfield\services\Groups;
use wmd\designfield\services\StoredValues;

/**
 * Rewrites stored choices from an old key to the new one, as `renames` and the groups'
 * `aliases` name them, so a rename can go from the configuration afterwards.
 *
 * Nothing is written without `--apply`. An element that also stores a choice that is
 * gone is left as it is and listed: saving it would be refused, or would write the
 * option's default over that choice.
 *
 * @author WMD
 * @since 2.0.0
 */
class RenameCommand extends Command
{
    // Protected Properties
    // =========================================================================

    #[Override]
    protected $signature = 'design-field:rename {--apply : Write the new keys; without it, only list what would change}';

    #[Override]
    protected $description = 'Rewrites stored Design choices from renamed keys to their new ones.';

    #[Override]
    protected $aliases = ['design-field/rename'];

    // Public Methods
    // =========================================================================

    /**
     * @param StoredValues $stored
     * @param Groups $groups
     * @param Elements $elements
     * @return int
     */
    public function handle(StoredValues $stored, Groups $groups, Elements $elements): int
    {
        try {
            $groups->getRegistry();
        } catch (InvalidArgumentException $e) {
            $this->error('The configuration does not build, so no stored choice can be read against it: ' . $e->getMessage());

            return self::FAILURE;
        }

        $todo = [];
        $rows = [];
        $skipped = [];

        foreach ($stored->each() as ['element' => $element, 'handle' => $handle, 'value' => $value, 'block' => $block, 'draft' => $draft]) {
            $renamed = $value->renamed();

            if ($renamed === []) {
                continue;
            }

            $gone = $value->invalid();

            if ($gone !== []) {
                $skipped[] = sprintf(
                    '%s #%d (site %d): %s',
                    $block,
                    $element->id,
                    $element->siteId,
                    implode(', ', array_map(static fn(string $group, string $key) => "$group “{$key}”", array_keys($gone), $gone)),
                );
                continue;
            }

            $todo[] = [$element, $handle];
            $rows[] = [
                'id' => (int)$element->id,
                'block' => $block,
                'draft' => $draft,
                'labels' => array_map(static fn(Group $group) => $group->label, $value->groups()),
                'invalid' => [],
                'renamed' => $renamed,
            ];
        }

        $found = StoredChoices::collect($rows)['renamed'];
        ksort($found);

        foreach ($found as $option) {
            foreach ($option['keys'] as $old => $use) {
                $count = array_sum(array_map('count', $use['blocks']));
                $this->line(sprintf(
                    '%s: “%s” → “%s”, %d %s (%s)',
                    $option['label'],
                    $old,
                    $use['new'],
                    $count,
                    $count === 1 ? 'block' : 'blocks',
                    implode(', ', array_map(static fn(string $block, array $ids) => "$block " . count($ids), array_keys($use['blocks']), $use['blocks'])),
                ));
            }
        }

        if ($skipped !== []) {
            $this->newLine();
            $this->warn('Left as they are, since they also store a choice that is gone (restore it, or rename it first):');
            foreach ($skipped as $line) {
                $this->line("  $line");
            }
        }

        $blocks = count(array_unique(array_column($rows, 'id')));

        if ($todo === []) {
            $this->info($skipped === [] ? 'No stored choice uses a renamed key.' : 'Nothing else to rewrite.');

            return $skipped === [] ? self::SUCCESS : self::FAILURE;
        }

        if (!$this->option('apply')) {
            $this->newLine();
            $this->info(sprintf('Dry run: nothing was written. Run with --apply to rewrite %d %s.', $blocks, $blocks === 1 ? 'block' : 'blocks'));

            return self::SUCCESS;
        }

        $failed = [];
        $failedIds = [];

        /** @var ElementInterface $element */
        foreach ($todo as [$element, $handle]) {
            // The value stores resolved keys, so the renamed key is written as its new one;
            // keys of options outside the block's profile stay as they were. Each site's
            // row is saved on its own, as the scan read it.
            $element->setFieldValue($handle, $element->getFieldValue($handle)->toArray());

            try {
                $problem = $elements->saveElement($element, propagate: false, updateSearchIndex: false)
                    ? null
                    : implode(' ', $element->errors()->all());
            } catch (Throwable $e) {
                $problem = $e->getMessage();
            }

            if ($problem !== null) {
                $failed[] = sprintf('%s #%d (site %d): %s', StoredValues::blockName($element), $element->id, $element->siteId, $problem);
                $failedIds[$element->id] = true;
            }
        }

        $rewritten = $blocks - count($failedIds);
        $this->newLine();
        $this->info(sprintf('Rewrote %d %s.', $rewritten, $rewritten === 1 ? 'block' : 'blocks'));

        foreach ($failed as $line) {
            $this->error("Not saved: $line");
        }

        return $failed === [] && $skipped === [] ? self::SUCCESS : self::FAILURE;
    }
}
