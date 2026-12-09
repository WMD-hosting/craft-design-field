<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\helpers;

use wmd\designfield\models\DesignValue;
use wmd\designfield\models\Group;

/**
 * The settings page's Colours tab: each choice the contrast check measures (a Section
 * tone's Brand primary, Surface…), drawn as a sample section with a heading, body text,
 * a link and two buttons, with the check's verdict and the blocks that use it.
 *
 * A sample is painted in the colours the check measured, not with the site's stylesheet:
 * every pair it draws is the pair the badge reports (a solid button swaps the text and
 * the fill: the same ratio on a solid fill, at least the badge's on a gradient, whose
 * first stop it takes), and a `colorSchemes` entry, which no stylesheet shows, is drawn
 * as the check reads it. Craft-free, so it is unit tested.
 *
 * @author WMD
 * @since 2.0.0
 */
class SchemeGallery
{
    // Const Properties
    // =========================================================================

    /**
     * What a scheme is called on the tab: `''` is the site's own colours.
     */
    public const SITE = 'Site colours';

    // Public Methods
    // =========================================================================

    /**
     * The cards of each option: one per choice the check measures or skips, with a
     * sample per scheme and per pair. The verdict is the check's own: a sample fails
     * exactly where `design-field:check` reports the pair.
     *
     * @param array{error:?string,schemes:list<string>,groups:array<string,array{group:Group,error:?string,schemes:array<string,array{results:list<array<string,mixed>>,skipped:list<string>}>}>} $measured {@see Contrast::schemes()}
     * @return array<string,array{name:string,error:?string,cards:list<array{key:string,label:string,skipped:bool,samples:list<array{scheme:string,pair:string,ratio:?string,min:float,pass:bool,error:?string,fill:list<string>,text:list<string>}>}>}> Where => option
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function cards(array $measured): array
    {
        $options = [];

        foreach ($measured['groups'] as $where => $entry) {
            $cards = [];

            foreach ($entry['schemes'] as $scheme => $result) {
                foreach ($result['results'] as $pair) {
                    $cards[$pair['key']] ??= ['key' => $pair['key'], 'label' => $pair['label'], 'skipped' => false, 'samples' => []];
                    $cards[$pair['key']]['samples'][] = [
                        'scheme' => (string)$scheme,
                        'pair' => $pair['pair'],
                        'ratio' => $pair['ratio'] === null ? null : Contrast::shown((float)$pair['ratio']),
                        'min' => $pair['min'],
                        'pass' => $pair['pass'],
                        'error' => $pair['error'],
                        'fill' => $pair['fill'],
                        'text' => $pair['text'],
                    ];
                }

                foreach ($result['skipped'] as $key) {
                    $cards[$key] ??= ['key' => $key, 'label' => (string)($entry['group']->options[$key]['label'] ?? $key), 'skipped' => true, 'samples' => []];
                }
            }

            // In the option's own order, as editors see the choices.
            $ordered = array_values(array_filter(array_map(static fn($key) => $cards[(string)$key] ?? null, array_keys($entry['group']->options))));

            $options[(string)$where] = ['name' => Contrast::name((string)$where, $entry['group']), 'error' => $entry['error'], 'cards' => $ordered];
        }

        return $options;
    }

    /**
     * How many samples fail: the check's contrast errors, one each.
     *
     * @param array<string,array{error:?string,cards:list<array{samples:list<array{pass:bool}>}>}> $options {@see cards()}
     * @return int
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function failing(array $options): int
    {
        $failing = 0;

        foreach ($options as $option) {
            $failing += $option['error'] !== null ? 1 : 0;

            foreach ($option['cards'] as $card) {
                $failing += count(array_filter($card['samples'], static fn(array $sample) => !$sample['pass']));
            }
        }

        return $failing;
    }

    /**
     * The blocks that show each choice, read from every stored value.
     *
     * A block counts once per choice it holds on any of its sites, the option's default
     * where it stores none; `drafts` says how many of them are drafts or sit in a page's
     * draft, as the check counts them. An option the block's layout hides (`showIf`) still
     * counts: the check reads it too, so removing a choice only such blocks hold would fail
     * it. An option is matched to its card as the check names it: a shared option by its
     * handle, a block's own by the profile that defines it.
     *
     * @param iterable<array{id:int,draft:bool,value:DesignValue}> $rows One per element, site and Design field ({@see \wmd\designfield\services\StoredValues::each()})
     * @param array<string,Group> $groups Where => group, as {@see Contrast::schemes()} keys them
     * @return array<string,array<string,array{blocks:int,drafts:int}>> Where => choice key => blocks, and how many of them are drafts
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function count(iterable $rows, array $groups): array
    {
        $byGroup = [];
        foreach ($groups as $where => $group) {
            $byGroup[spl_object_id($group)] = (string)$where;
        }

        $seen = [];

        foreach ($rows as $row) {
            $value = $row['value'];
            $keys = $value->keys();

            foreach ($value->groups() as $handle => $group) {
                // A block's change to a shared option (profileOverrides) is still that option.
                $where = $byGroup[spl_object_id($group)] ?? (isset($groups[$handle]) ? (string)$handle : null);

                if ($where === null || !isset($keys[$handle])) {
                    continue;
                }

                $seen[$where][$keys[$handle]]['blocks'][(int)$row['id']] = true;

                if ($row['draft']) {
                    $seen[$where][$keys[$handle]]['drafts'][(int)$row['id']] = true;
                }
            }
        }

        $counts = [];
        foreach ($seen as $where => $choices) {
            foreach ($choices as $key => $ids) {
                $counts[$where][(string)$key] = ['blocks' => count($ids['blocks']), 'drafts' => count($ids['drafts'] ?? [])];
            }
        }

        return $counts;
    }

    /**
     * The cards of one option as HTML, every colour inline.
     *
     * @param array{name:string,error:?string,cards:list<array<string,mixed>>} $option One of {@see cards()}
     * @param ?array<string,array{blocks:int,drafts:int}> $counts Choice key => counts from {@see count()}; null when not counted
     * @return string
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function html(array $option, ?array $counts): string
    {
        if ($option['error'] !== null) {
            return self::_tag('p', 'margin:0;color:#a61b1b', self::_e('The check fails this option, so it has no samples: ' . $option['error']));
        }

        $cards = array_map(static fn(array $card) => self::_card($card, $counts === null ? null : ($counts[$card['key']] ?? ['blocks' => 0, 'drafts' => 0])), $option['cards']);

        return self::_tag('div', 'display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,21rem),1fr));gap:16px;align-items:start', implode('', $cards));
    }

    /**
     * What a usage count reads as.
     *
     * @param array{blocks:int,drafts:int} $count
     * @return string
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function usedBy(array $count): string
    {
        if ($count['blocks'] === 0) {
            return 'Used by no block';
        }

        return sprintf('Used by %d %s', $count['blocks'], $count['blocks'] === 1 ? 'block' : 'blocks') . match (true) {
            $count['drafts'] === 0 => '',
            $count['blocks'] === 1 => ' (a draft)',
            default => sprintf(' (%d of them %s)', $count['drafts'], $count['drafts'] === 1 ? 'a draft' : 'drafts'),
        };
    }

    // Private Methods
    // =========================================================================

    /**
     * @param array{key:string,label:string,skipped:bool,samples:list<array<string,mixed>>} $card
     * @param ?array{blocks:int,drafts:int} $count
     * @return string
     */
    private static function _card(array $card, ?array $count): string
    {
        $body = $card['skipped']
            ? self::_tag('div', 'padding:20px 22px;background:repeating-linear-gradient(135deg,#f3f4f6 0 10px,#fff 10px 20px);color:#3f4c5a', self::_tag('h3', 'margin:0 0 6px;font-size:17px;line-height:1.3;font-weight:700', self::_e($card['label'])) . self::_tag('p', 'margin:0;font-size:13px', 'Not checked: the option’s <code>contrast.skip</code> lists it, so it has no sample.'))
            : implode('', array_map(static fn(array $sample) => self::_sample($card['label'], $sample), $card['samples']));

        $usage = $count === null ? '' : self::_tag('p', 'margin:0;padding:10px 14px;border-top:1px solid #e3e5e8;font-size:13px;color:#3f4c5a', self::_e(self::usedBy($count)));
        $key = self::_tag('p', 'margin:0;padding:' . ($card['skipped'] ? '10px' : '0') . ' 14px 10px;font-size:12px;color:#606d7b', 'Key <code>' . self::_e($card['key']) . '</code>');

        return sprintf('<article data-choice="%s" style="border:1px solid #d5dae0;border-radius:8px;overflow:hidden;background:#fff">%s%s%s</article>', self::_e($card['key']), $body, $key, $usage);
    }

    /**
     * One sample section and its verdict.
     *
     * @param string $label
     * @param array{scheme:string,pair:string,ratio:?string,min:float,pass:bool,error:?string,fill:list<string>,text:list<string>} $sample
     * @return string
     */
    private static function _sample(string $label, array $sample): string
    {
        $scheme = self::_e($sample['scheme'] === '' ? self::SITE : "Scheme: {$sample['scheme']}");
        $min = rtrim(rtrim(number_format($sample['min'], 1), '0'), '.');

        if ($sample['error'] !== null || $sample['fill'] === [] || $sample['text'] === []) {
            $section = self::_tag('div', 'padding:20px 22px;border-bottom:1px dashed #d5dae0;color:#3f4c5a', self::_tag('h3', 'margin:0 0 6px;font-size:17px;line-height:1.3;font-weight:700', self::_e($label)) . self::_tag('p', 'margin:0;font-size:13px', 'Its colours cannot be read, so there is nothing to draw: ' . self::_e((string)$sample['error']) . '.'));
            $badge = self::_badge(false, 'Fail: not measured');
        } else {
            $fill = count($sample['fill']) > 1 ? 'linear-gradient(135deg,' . implode(',', $sample['fill']) . ')' : $sample['fill'][0];
            $text = $sample['text'][0];
            $button = 'display:inline-block;padding:7px 14px;border-radius:6px;font-size:13px;font-weight:600;line-height:1.2';

            $section = self::_tag('div', "padding:20px 22px;background:$fill;color:$text", implode('', [
                self::_tag('h3', 'margin:0 0 6px;font-size:19px;line-height:1.3;font-weight:700;color:inherit', self::_e($label)),
                self::_tag('p', 'margin:0 0 14px;font-size:14px;line-height:1.55;color:inherit', 'Body text as a section shows it, with <span style="text-decoration:underline;text-underline-offset:2px">a link</span> in the same colour.'),
                self::_tag('div', 'display:flex;flex-wrap:wrap;gap:8px', self::_tag('span', "$button;background:$text;color:{$sample['fill'][0]}", 'Primary') . self::_tag('span', "$button;box-shadow:inset 0 0 0 1.5px $text;color:inherit", 'Secondary')),
            ]));
            $badge = self::_badge($sample['pass'], ($sample['pass'] ? 'Pass ' : 'Fail ') . "{$sample['ratio']}:1");
        }

        $meta = self::_tag('div', 'display:flex;flex-wrap:wrap;align-items:center;gap:6px 10px;padding:10px 14px;font-size:12px;color:#3f4c5a', implode('', [
            $badge,
            self::_tag('span', 'font-weight:600', $scheme),
            self::_tag('span', '', "needs $min:1"),
            $sample['pair'] === '' ? '' : self::_tag('code', 'font-size:11px', self::_e($sample['pair'])),
        ]));

        return $section . $meta;
    }

    /**
     * @param bool $pass
     * @param string $text
     * @return string
     */
    private static function _badge(bool $pass, string $text): string
    {
        return self::_tag('span', 'display:inline-block;padding:2px 9px;border-radius:999px;font-weight:700;' . ($pass ? 'background:#e3f5e9;color:#0b6631' : 'background:#fde7e7;color:#a11a1a'), self::_e($text));
    }

    /**
     * @param string $tag
     * @param string $style Built here from parsed colours and fixed values, never from the config
     * @param string $html
     * @return string
     */
    private static function _tag(string $tag, string $style, string $html): string
    {
        return $style === '' ? "<$tag>$html</$tag>" : "<$tag style=\"$style\">$html</$tag>";
    }

    /**
     * @param string $text
     * @return string
     */
    private static function _e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
