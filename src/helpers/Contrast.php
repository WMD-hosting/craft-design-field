<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\helpers;

use InvalidArgumentException;
use wmd\designfield\models\Group;

/**
 * Text contrast of an option's choices: the text colour on the fill, as WCAG 2 measures it.
 *
 * The plugin cannot read a class's colour out of the site's CSS (theme variables, brand
 * files, colours computed in the browser), so the site names its colours in the config
 * (`colors`) and this class reads the `bg-…` and `text-…` classes against them.
 * Craft-free, so it is unit tested.
 *
 * @author WMD
 * @since 2.0.0
 */
class Contrast
{
    // Const Properties
    // =========================================================================

    /**
     * WCAG 2 AA minimum for body text.
     */
    public const NORMAL = 4.5;

    /**
     * WCAG 2 AA minimum for large text (24 px, or 18.66 px bold).
     */
    public const LARGE = 3.0;

    /**
     * `text-…` classes that set no colour: sizes, alignment, wrapping, shadows.
     */
    private const TEXT_OTHER = '/^(xs|sm|base|lg|xl|\d+xl|left|center|right|justify|start|end|wrap|nowrap|balance|pretty|ellipsis|clip|shadow(-.+)?)$/';

    /**
     * `bg-…` classes that set no colour and draw no picture: position, size, repeat, clip.
     */
    private const BG_OTHER = '/^(fixed|local|scroll|cover|contain|auto|center|top|bottom|left|right|(left|right)-(top|bottom)|(top|bottom)-(left|right)|repeat(-x|-y|-round|-space)?|no-repeat|none|clip-.+|origin-.+|blend-.+|size-.+|position-.+)$/';

    // Public Methods
    // =========================================================================

    /**
     * Reads a group's `contrast` setting.
     *
     * `true` checks each choice's text colour on its fill, read from all its classes. An
     * array may set `pairs` (token parts, `[text part, fill part]`), `large` (3:1 instead
     * of 4.5:1), `skip` (choice keys not checked) and `text` (choice key => the colour its
     * text is measured in, a name in `colors` or a value, in place of its `text-…` class).
     *
     * @param mixed $setting
     * @return array{pairs:list<array{0:?string,1:?string}>,min:float,skip:list<string>,text:array<string,string>}
     * @throws InvalidArgumentException if the setting has another shape
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function setting(mixed $setting): array
    {
        if ($setting === true) {
            return ['pairs' => [[null, null]], 'min' => self::NORMAL, 'skip' => [], 'text' => []];
        }

        if (!is_array($setting)) {
            throw new InvalidArgumentException('“contrast” is true or an array of pairs, large, skip and text.');
        }

        $unknown = array_diff(array_keys($setting), ['pairs', 'large', 'skip', 'text']);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('“contrast” has no setting “%s”: it takes pairs, large, skip and text.', implode('”, “', $unknown)));
        }

        $pairs = $setting['pairs'] ?? [[null, null]];
        if (!is_array($pairs) || $pairs === [] || !array_is_list($pairs)) {
            throw new InvalidArgumentException('“contrast.pairs” is a list of [text part, fill part].');
        }
        foreach ($pairs as $pair) {
            $valid = is_array($pair) && array_is_list($pair) && count($pair) === 2
                && ($pair === [null, null] || (is_string($pair[0]) && is_string($pair[1]) && $pair[0] !== '' && $pair[1] !== ''));
            if (!$valid) {
                throw new InvalidArgumentException('Each of “contrast.pairs” is [text part, fill part], two token part names.');
            }
        }

        $large = $setting['large'] ?? false;
        if (!is_bool($large)) {
            throw new InvalidArgumentException('“contrast.large” is true or false.');
        }

        $skip = $setting['skip'] ?? [];
        if (!is_array($skip) || !array_is_list($skip)) {
            throw new InvalidArgumentException('“contrast.skip” is a list of choice keys.');
        }

        $text = $setting['text'] ?? [];
        if (!is_array($text)) {
            throw new InvalidArgumentException('“contrast.text” is choice key => the colour its text is measured in.');
        }
        foreach ($text as $key => $colour) {
            if (!is_string($colour) || trim($colour) === '') {
                throw new InvalidArgumentException("“contrast.text” for “{$key}” is a colour: a name in “colors” or a value.");
            }
        }

        return [
            'pairs' => $pairs,
            'min' => $large ? self::LARGE : self::NORMAL,
            'skip' => array_map('strval', $skip),
            'text' => array_combine(array_map('strval', array_keys($text)), array_map('trim', $text)),
        ];
    }

    /**
     * Every choice of every option with a `contrast` setting, in the site's colours
     * (`colors`) and then in each of `colorSchemes` laid over them: what
     * `design-field:check` reports and the settings page's Colours tab draws, so the two
     * read the same.
     *
     * Scheme `''` is the site's colours. A setting of the wrong shape is the option's
     * `error`, and the option has no results; a configuration key of the wrong type is
     * the `error` of the whole result, and nothing is checked.
     *
     * @param array<string,Group> $groups Where => group (a shared option by its handle, a block's own as `profile/handle`); those without a `contrast` setting are left out
     * @param array<string,mixed> $config The configuration: `colors`, `colorSchemes` and `pageColors`
     * @return array{error:?string,schemes:list<string>,groups:array<string,array{group:Group,error:?string,schemes:array<string,array{results:list<array<string,mixed>>,skipped:list<string>}>}>}
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function schemes(array $groups, array $config): array
    {
        $groups = array_filter($groups, static fn(Group $group) => $group->contrast !== null);

        // Without an option that asks for it, the colours are not read at all.
        if ($groups === []) {
            return ['error' => null, 'schemes' => [], 'groups' => []];
        }

        $colors = $config['colors'] ?? [];
        $schemes = $config['colorSchemes'] ?? [];
        $page = $config['pageColors'] ?? [];

        foreach (['colors' => $colors, 'colorSchemes' => $schemes, 'pageColors' => $page] as $key => $value) {
            if (!is_array($value)) {
                return ['error' => "“{$key}” in the configuration is not an array, so no contrast is checked.", 'schemes' => [], 'groups' => []];
            }
        }

        $page = ['fill' => (string)($page['fill'] ?? '#ffffff'), 'text' => (string)($page['text'] ?? '#000000')];
        $measured = [];

        foreach ($groups as $where => $group) {
            $entry = ['group' => $group, 'error' => null, 'schemes' => []];

            foreach (['' => []] + $schemes as $scheme => $overrides) {
                try {
                    $entry['schemes'][(string)$scheme] = self::check($group->options, $group->contrast, array_replace($colors, (array)$overrides), $page);
                } catch (InvalidArgumentException $e) {
                    // The setting is read the same in every scheme: it fails once.
                    $entry = ['group' => $group, 'error' => $e->getMessage(), 'schemes' => []];
                    break;
                }
            }

            $measured[(string)$where] = $entry;
        }

        return ['error' => null, 'schemes' => array_map('strval', ['', ...array_keys($schemes)]), 'groups' => $measured];
    }

    /**
     * What the check calls an option: its label, and for a block's own option the block's profile.
     *
     * @param string $where A shared option's handle, or `profile/handle`
     * @param Group $group
     * @return string
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function name(string $where, Group $group): string
    {
        return $group->label . (str_contains($where, '/') ? ' (' . strstr($where, '/', true) . ')' : '');
    }

    /**
     * A ratio as the check prints it: two decimals, rounded down, so 4.499 never reads as 4.50.
     *
     * @param float $ratio
     * @return string
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function shown(float $ratio): string
    {
        return number_format(floor($ratio * 100) / 100, 2);
    }

    /**
     * A parsed colour as CSS: `#rrggbb`, or `rgb(r g b / a)` when it is see-through.
     *
     * @param array{0:float,1:float,2:float,3?:float} $colour
     * @return string
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function css(array $colour): string
    {
        $rgb = array_map(static fn(float $c) => (int)round(max(0.0, min(1.0, $c)) * 255), array_slice($colour, 0, 3));
        $alpha = max(0.0, min(1.0, $colour[3] ?? 1.0));

        return $alpha >= 1.0
            ? vsprintf('#%02x%02x%02x', $rgb)
            : sprintf('rgb(%d %d %d / %s)', $rgb[0], $rgb[1], $rgb[2], rtrim(rtrim(number_format($alpha, 3, '.', ''), '0'), '.'));
    }

    /**
     * Checks every choice of an option.
     *
     * A fill with alpha lies over the page fill, alpha text over the result, and a
     * gradient counts by its worst stop. A choice without a fill sits on the page fill;
     * one without a text colour has the page text. A choice the setting's `text` names is
     * measured in that colour instead of its `text-…` class, in every pair. A class or a
     * colour that cannot be read fails the choice: it never passes unchecked. `auto` is the
     * template's to decide and is left out.
     *
     * Each result also holds the colours it was measured in, as CSS, for drawing it:
     * `fill` the fill's stops laid over the page fill (opaque), `text` the text's stops
     * as written (alpha kept, so a browser lays them over the fill as the check does).
     * Both are empty when the pair could not be read.
     *
     * @param array<string,array{label:string,parts:array<string,string>}> $options Group::$options
     * @param mixed $setting The group's `contrast` setting
     * @param array<string,mixed> $colors Colour name => value, or a list of values (a gradient)
     * @param array{fill:string,text:string} $page Page fill and text: names or values
     * @return array{results:list<array{key:string,label:string,pair:string,ratio:?float,min:float,pass:bool,error:?string,fill:list<string>,text:list<string>}>,skipped:list<string>}
     * @throws InvalidArgumentException if the setting has another shape, or its `text` names a choice the option does not offer
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function check(array $options, mixed $setting, array $colors, array $page): array
    {
        $setting = self::setting($setting);
        $results = [];
        $skipped = [];

        // A key that names no choice would leave the choice it meant measured in its class.
        $unknown = array_diff(array_keys($setting['text']), array_map('strval', array_keys($options)));
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('“contrast.text” names “%s”, which the option does not offer.', implode('”, “', $unknown)));
        }

        foreach ($options as $key => $option) {
            $key = (string)$key;

            if ($key === Group::AUTO) {
                continue;
            }

            if (in_array($key, $setting['skip'], true)) {
                $skipped[] = $key;
                continue;
            }

            foreach ($setting['pairs'] as [$textPart, $fillPart]) {
                $results[] = ['key' => $key, 'label' => (string)$option['label']]
                    + self::_pair($option['parts'], $textPart, $fillPart, $colors, $page, $setting['min'], $setting['text'][$key] ?? null);
            }
        }

        return ['results' => $results, 'skipped' => $skipped];
    }

    /**
     * Parses one CSS colour: hex, `rgb()`/`rgba()`, `oklch()`, `white`, `black` or `transparent`.
     *
     * @param string $value
     * @return ?array{0:float,1:float,2:float,3:float} Red, green, blue and alpha from 0 to 1, or null
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function parse(string $value): ?array
    {
        $value = strtolower(trim($value));

        $keyword = match ($value) {
            'white' => [1.0, 1.0, 1.0, 1.0],
            'black' => [0.0, 0.0, 0.0, 1.0],
            'transparent' => [0.0, 0.0, 0.0, 0.0],
            default => null,
        };
        if ($keyword !== null) {
            return $keyword;
        }

        if (preg_match('/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value, $m)) {
            $hex = strlen($m[1]) <= 4 ? implode('', array_map(static fn(string $c) => $c . $c, str_split($m[1]))) : $m[1];
            $channels = array_map(static fn(string $pair) => hexdec($pair) / 255, str_split($hex, 2));

            return [(float)$channels[0], (float)$channels[1], (float)$channels[2], (float)($channels[3] ?? 1.0)];
        }

        if (!preg_match('/^(rgba?|oklch)\((.+)\)$/', $value, $m)) {
            return null;
        }

        $args = preg_split('/[\s,\/]+/', trim($m[2])) ?: [];
        if (count($args) !== 3 && count($args) !== 4) {
            return null;
        }

        $alpha = isset($args[3]) ? self::_number($args[3], 1.0) : 1.0;

        if ($m[1] === 'oklch') {
            $l = self::_number($args[0], 1.0);
            $c = self::_number($args[1], 0.4);
            $h = $args[2] === 'none' ? 0.0 : self::_number(str_replace('deg', '', $args[2]), 1.0);

            return $l === null || $c === null || $h === null || $alpha === null ? null : [...self::_oklchToSrgb($l, $c, $h), $alpha];
        }

        $rgb = array_map(static fn(string $arg) => self::_number($arg, 1.0, 255.0), array_slice($args, 0, 3));

        if (in_array(null, $rgb, true) || $alpha === null) {
            return null;
        }

        return [...array_map(static fn(float $c) => max(0.0, min(1.0, $c)), $rgb), max(0.0, min(1.0, $alpha))];
    }

    /**
     * WCAG 2 contrast ratio of two opaque colours, unrounded.
     *
     * @param array{0:float,1:float,2:float,3?:float} $a
     * @param array{0:float,1:float,2:float,3?:float} $b
     * @return float From 1 to 21
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function ratio(array $a, array $b): float
    {
        $la = self::_luminance($a);
        $lb = self::_luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    // Private Methods
    // =========================================================================

    /**
     * One pair of one choice: the text part's colour on the fill part's.
     *
     * @param array<string,string> $parts
     * @param ?string $textPart Null for every part
     * @param ?string $fillPart Null for every part
     * @param array<string,mixed> $colors
     * @param array{fill:string,text:string} $page
     * @param float $min
     * @param ?string $textColour The colour the setting's `text` names for the choice, read in place of its text class
     * @return array{pair:string,ratio:?float,min:float,pass:bool,error:?string,fill:list<string>,text:list<string>}
     */
    private static function _pair(array $parts, ?string $textPart, ?string $fillPart, array $colors, array $page, float $min, ?string $textColour = null): array
    {
        $result = ['pair' => '', 'ratio' => null, 'min' => $min, 'pass' => false, 'error' => null, 'fill' => [], 'text' => []];

        try {
            foreach (array_filter([$textPart, $fillPart]) as $part) {
                if (!isset($parts[$part])) {
                    throw new InvalidArgumentException("it has no “{$part}” part");
                }
            }

            $all = implode(' ', $parts);
            $text = $textColour !== null
                ? ['class' => $textColour, 'stops' => self::_stops($textColour, $colors, '“contrast.text”')]
                : self::_classColor($textPart === null ? $all : $parts[$textPart], 'text', $colors);
            $fill = self::_classColor($fillPart === null ? $all : $parts[$fillPart], 'bg', $colors);
            $result['pair'] = sprintf('%s on %s', $text['class'] ?? 'page text', $fill['class'] ?? 'page fill');

            $pageFill = array_map(static fn(array $stop) => self::_over($stop, [1.0, 1.0, 1.0, 1.0]), self::_stops($page['fill'], $colors, 'page fill'));
            $fillStops = $fill['stops'] ?? $pageFill;
            $textStops = $text['stops'] ?? self::_stops($page['text'], $colors, 'page text');
        } catch (InvalidArgumentException $e) {
            return ['error' => $e->getMessage()] + $result;
        }

        // Worst case over every stop of the fill, the text and the page beneath them.
        $worst = INF;
        foreach ($pageFill as $below) {
            foreach ($fillStops as $fillStop) {
                $solidFill = self::_over($fillStop, $below);
                foreach ($textStops as $textStop) {
                    $worst = min($worst, self::ratio(self::_over($textStop, $solidFill), $solidFill));
                }
            }
        }

        return [
            'ratio' => $worst,
            'pass' => $worst >= $min,
            // Drawn on the first stop of the page fill: a page fill is one colour but for a rare gradient.
            'fill' => array_map(static fn(array $stop) => self::css(self::_over($stop, $pageFill[0])), $fillStops),
            'text' => array_map(self::css(...), $textStops),
        ] + $result;
    }

    /**
     * The colour of the first `{utility}-…` class that names one, with its `/NN` alpha.
     *
     * Classes with a variant (`hover:`, `dark:`, `md:`) are states and are not read. A
     * class that is the utility's but no colour it knows (`text-lg`, `bg-cover`) is passed
     * over; one that looks like a colour or a picture and cannot be read throws.
     *
     * @param string $classes
     * @param string $utility `bg` or `text`
     * @param array<string,mixed> $colors
     * @return ?array{class:string,stops:list<array{0:float,1:float,2:float,3:float}>} Null when no class sets a colour
     * @throws InvalidArgumentException naming a class whose colour cannot be read
     */
    private static function _classColor(string $classes, string $utility, array $colors): ?array
    {
        foreach (preg_split('/\s+/', trim($classes)) ?: [] as $class) {
            $bare = trim($class, '!');

            // A variant is a colon outside an arbitrary value's brackets.
            if (!str_starts_with($bare, "$utility-") || str_contains((string)preg_replace('/\[[^\]]*\]/', '', $bare), ':')) {
                continue;
            }

            $name = substr($bare, strlen($utility) + 1);
            $alpha = 1.0;

            // `/10` is 10 %; `/[0.15]` and `/[15%]` are written out.
            if (preg_match('/^(.+)\/(\d+(?:\.\d+)?|\[[^\]]+\])$/', $name, $m)) {
                $name = $m[1];
                $alpha = str_starts_with($m[2], '[')
                    ? self::_number(substr($m[2], 1, -1), 1.0) ?? throw new InvalidArgumentException("$class has an opacity that cannot be read")
                    : (float)$m[2] / 100;
            }

            if (str_starts_with($name, '[') && str_ends_with($name, ']')) {
                $value = (string)preg_replace('/^color:/', '', str_replace('_', ' ', substr($name, 1, -1)));
                $colour = self::parse($value);

                if ($colour !== null) {
                    return ['class' => $class, 'stops' => [self::_withAlpha($colour, $alpha)]];
                }

                // A length (`text-[14px]`) is no colour; a picture or a gradient on the fill cannot be read.
                if ($utility === 'text') {
                    continue;
                }

                throw new InvalidArgumentException("$class is no colour the check can read: skip the choice, or use a class named in “colors”");
            }

            if (isset($colors[$name])) {
                return ['class' => $class, 'stops' => array_map(static fn(array $stop) => self::_withAlpha($stop, $alpha), self::_stops($name, $colors, $class))];
            }

            $keyword = self::parse($name);
            if ($keyword !== null) {
                return ['class' => $class, 'stops' => [self::_withAlpha($keyword, $alpha)]];
            }

            if (preg_match($utility === 'text' ? self::TEXT_OTHER : self::BG_OTHER, $name)) {
                continue;
            }

            throw new InvalidArgumentException("$class has no colour in “colors”");
        }

        return null;
    }

    /**
     * The stops a colour name or value stands for: one for a colour, several for a gradient.
     *
     * @param mixed $value A value, a name in `$colors`, or a list of them
     * @param array<string,mixed> $colors
     * @param string $for What it is read for, named in the error
     * @param array<string,true> $seen Names already followed, to stop a loop
     * @return list<array{0:float,1:float,2:float,3:float}>
     * @throws InvalidArgumentException if a value is no colour
     */
    private static function _stops(mixed $value, array $colors, string $for, array $seen = []): array
    {
        if (is_array($value) && $value !== [] && array_is_list($value)) {
            return array_merge(...array_map(fn(mixed $stop) => self::_stops($stop, $colors, $for, $seen), $value));
        }

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("$for: a colour in “colors” is neither a value nor a list of them");
        }

        $value = trim($value);

        if (isset($colors[$value])) {
            if (isset($seen[$value])) {
                throw new InvalidArgumentException("$for: “{$value}” in “colors” names itself in a loop");
            }

            return self::_stops($colors[$value], $colors, $for, $seen + [$value => true]);
        }

        $colour = self::parse($value);

        return $colour !== null ? [$colour] : throw new InvalidArgumentException("$for: “{$value}” is no colour the check can read (hex, rgb(), oklch() or a name in “colors”)");
    }

    /**
     * @param array{0:float,1:float,2:float,3:float} $colour
     * @param float $alpha
     * @return array{0:float,1:float,2:float,3:float}
     */
    private static function _withAlpha(array $colour, float $alpha): array
    {
        return [$colour[0], $colour[1], $colour[2], $colour[3] * max(0.0, min(1.0, $alpha))];
    }

    /**
     * A colour laid over another, which comes out opaque when the one below is.
     *
     * @param array{0:float,1:float,2:float,3:float} $top
     * @param array{0:float,1:float,2:float,3:float} $below
     * @return array{0:float,1:float,2:float,3:float}
     */
    private static function _over(array $top, array $below): array
    {
        $a = $top[3];

        return [
            $top[0] * $a + $below[0] * (1 - $a),
            $top[1] * $a + $below[1] * (1 - $a),
            $top[2] * $a + $below[2] * (1 - $a),
            $a + $below[3] * (1 - $a),
        ];
    }

    /**
     * WCAG 2 relative luminance.
     *
     * @param array{0:float,1:float,2:float,3?:float} $colour
     * @return float
     */
    private static function _luminance(array $colour): float
    {
        $linear = array_map(static fn(float $c) => $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, array_slice($colour, 0, 3));

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    /**
     * OKLCH to gamma-encoded sRGB, clipped to the sRGB range.
     *
     * @param float $l Lightness, 0 to 1
     * @param float $c Chroma
     * @param float $h Hue in degrees
     * @return array{0:float,1:float,2:float}
     */
    private static function _oklchToSrgb(float $l, float $c, float $h): array
    {
        $a = $c * cos(deg2rad($h));
        $b = $c * sin(deg2rad($h));

        $lms = [
            ($l + 0.3963377774 * $a + 0.2158037573 * $b) ** 3,
            ($l - 0.1055613458 * $a - 0.0638541728 * $b) ** 3,
            ($l - 0.0894841775 * $a - 1.2914855480 * $b) ** 3,
        ];

        $linear = [
            4.0767416621 * $lms[0] - 3.3077115913 * $lms[1] + 0.2309699292 * $lms[2],
            -1.2684380046 * $lms[0] + 2.6097574011 * $lms[1] - 0.3413193965 * $lms[2],
            -0.0041960863 * $lms[0] - 0.7034186147 * $lms[1] + 1.7076147010 * $lms[2],
        ];

        return array_map(static function(float $x): float {
            $x = max(0.0, min(1.0, $x));

            return $x <= 0.0031308 ? 12.92 * $x : 1.055 * $x ** (1 / 2.4) - 0.055;
        }, $linear);
    }

    /**
     * A CSS number or percentage.
     *
     * @param string $value
     * @param float $percentOf What 100% is
     * @param float $scale What a plain number is divided by
     * @return ?float
     */
    private static function _number(string $value, float $percentOf, float $scale = 1.0): ?float
    {
        if (preg_match('/^(-?\d*\.?\d+)%$/', $value, $m)) {
            return (float)$m[1] / 100 * $percentOf;
        }

        if (is_numeric($value)) {
            return (float)$value / $scale;
        }

        return null;
    }
}
