<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\helpers;

/**
 * What a scan of every stored Design value found: choices that are no longer offered,
 * and old keys a rename still reads. Craft-free, so it is unit tested.
 *
 * A gone choice renders as its option's default and blocks every validated save of the
 * element, so `design-field:check` fails on it. An old key under a rename renders right;
 * it is only a note, so the rename can go once nothing stores the old key.
 *
 * @author WMD
 * @since 2.0.0
 */
class StoredChoices
{
    // Public Methods
    // =========================================================================

    /**
     * Counts by option, key and block. An element counts once however many sites store it.
     *
     * @param iterable<array{id:int,block:string,draft:bool,labels:array<string,string>,invalid:array<string,string>,renamed:array<string,array{0:string,1:string}>}> $rows One per stored value: element, site
     * @return array{gone:array<string,array{label:string,keys:array<string,array{blocks:array<string,array<int,true>>,drafts:array<int,true>}>}>,renamed:array<string,array{label:string,keys:array<string,array{new:string,blocks:array<string,array<int,true>>,drafts:array<int,true>}>}>}
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function collect(iterable $rows): array
    {
        $found = ['gone' => [], 'renamed' => []];

        foreach ($rows as $row) {
            $kinds = [
                'gone' => array_map(static fn(string $key) => [$key, null], $row['invalid']),
                'renamed' => $row['renamed'],
            ];

            foreach ($kinds as $kind => $keys) {
                foreach ($keys as $handle => [$key, $new]) {
                    $entry = &$found[$kind][$handle];
                    $entry['label'] ??= $row['labels'][$handle] ?? $handle;
                    $entry['keys'][$key]['blocks'][$row['block']][$row['id']] = true;
                    $entry['keys'][$key]['drafts'] ??= [];

                    if ($kind === 'renamed') {
                        $entry['keys'][$key]['new'] = $new;
                    }

                    if ($row['draft']) {
                        $entry['keys'][$key]['drafts'][$row['id']] = true;
                    }

                    unset($entry);
                }
            }
        }

        return $found;
    }

    /**
     * The findings' text, sorted by option and key.
     *
     * @param array{gone:array<string,mixed>,renamed:array<string,mixed>} $found {@see collect()}
     * @return array{gone:list<string>,renamed:list<string>}
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function messages(array $found): array
    {
        $messages = ['gone' => [], 'renamed' => []];

        foreach (['gone', 'renamed'] as $kind) {
            ksort($found[$kind]);

            foreach ($found[$kind] as $option) {
                $keys = $option['keys'];
                ksort($keys);

                foreach ($keys as $key => $use) {
                    $count = array_sum(array_map('count', $use['blocks']));

                    $messages[$kind][] = $kind === 'gone'
                        ? sprintf(
                            '%s: “%s” is stored in %d %s (%s%s) but is no longer a choice. Restore it, or rename it in “renames” and run design-field:rename --apply.',
                            $option['label'],
                            $key,
                            $count,
                            $count === 1 ? 'block' : 'blocks',
                            implode(', ', array_map(static fn(string $block, array $ids) => "$block " . count($ids), array_keys($use['blocks']), $use['blocks'])),
                            $use['drafts'] === [] ? '' : sprintf('; %d of them %s', count($use['drafts']), count($use['drafts']) === 1 ? 'a draft' : 'drafts'),
                        )
                        : sprintf(
                            '%s: %d %s “%s”, read as “%s”. design-field:rename --apply rewrites them.',
                            $option['label'],
                            $count,
                            $count === 1 ? 'block still stores' : 'blocks still store',
                            $key,
                            $use['new'],
                        );
                }
            }
        }

        return $messages;
    }
}
