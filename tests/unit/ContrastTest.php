<?php
declare(strict_types=1);

namespace wmd\designfield\tests\unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use wmd\designfield\helpers\Contrast;
use wmd\designfield\models\Group;

final class ContrastTest extends TestCase
{
    private const COLORS = [
        'bg' => '#ffffff',
        'fg' => '#111827',
        'primary' => '#4f46e5',
        'primary-fg' => 'white',
        'accent' => '#0ea5e9',
        'brand-gradient' => ['#4f46e5', '#0ea5e9'],
    ];

    private const PAGE = ['fill' => 'bg', 'text' => 'fg'];

    public function testColourForms(): void
    {
        self::assertSame([1.0, 1.0, 1.0, 1.0], Contrast::parse('#fff'));
        self::assertSame([1.0, 1.0, 1.0, 1.0], Contrast::parse('white'));
        self::assertSame([0.0, 0.0, 0.0, 0.0], Contrast::parse('transparent'));
        self::assertEqualsWithDelta([17 / 255, 24 / 255, 39 / 255, 128 / 255], Contrast::parse('#11182780'), 1e-9);
        self::assertEqualsWithDelta([1.0, 0.0, 0.0, 0.5], Contrast::parse('rgb(255 0 0 / 50%)'), 1e-9);
        self::assertEqualsWithDelta([0.0, 0.0, 0.0, 0.5], Contrast::parse('rgba(0, 0, 0, 0.5)'), 1e-9);
        self::assertEqualsWithDelta([1.0, 1.0, 1.0, 1.0], Contrast::parse('oklch(1 0 0)'), 1e-3);
        self::assertEqualsWithDelta([0.0, 0.0, 0.0, 1.0], Contrast::parse('oklch(0% 0 0)'), 1e-3);
        // CSS Color 4 gives sRGB red as oklch(62.796% 0.25768 29.2339).
        self::assertEqualsWithDelta([1.0, 0.0, 0.0, 1.0], Contrast::parse('oklch(62.796% 0.25768 29.2339)'), 2 / 255);
        self::assertEqualsWithDelta([1.0, 0.0, 0.0, 0.5], Contrast::parse('oklch(0.62796 0.25768 29.2339deg / 0.5)'), 2 / 255);
        self::assertNull(Contrast::parse('var(--brand-primary)'));
        self::assertNull(Contrast::parse('#12345'));
    }

    public function testTheRatioIsComparedUnrounded(): void
    {
        $white = Contrast::parse('#ffffff');

        self::assertEqualsWithDelta(21.0, Contrast::ratio(Contrast::parse('#000'), $white), 1e-9);
        self::assertGreaterThanOrEqual(Contrast::NORMAL, Contrast::ratio(Contrast::parse('#767676'), $white));
        self::assertLessThan(Contrast::NORMAL, Contrast::ratio(Contrast::parse('#777777'), $white));
        self::assertSame(Contrast::ratio($white, Contrast::parse('#767676')), Contrast::ratio(Contrast::parse('#767676'), $white), 'the order does not matter');
    }

    public function testTextOnItsFillPassesOrFails(): void
    {
        $results = $this->check([
            'primary' => ['label' => 'Brand primary', 'bg' => 'bg-primary', 'text' => 'text-primary-fg'],
            'sky' => ['label' => 'Sky', 'bg' => 'bg-accent', 'text' => 'text-white'],
        ], true);

        self::assertTrue($results['primary']['pass']);
        self::assertSame('text-primary-fg on bg-primary', $results['primary']['pair']);
        self::assertFalse($results['sky']['pass']);
        self::assertEqualsWithDelta(2.77, $results['sky']['ratio'], 0.01);
        self::assertSame(4.5, $results['sky']['min']);
        self::assertNull($results['sky']['error']);
    }

    public function testASeeThroughFillLiesOnThePage(): void
    {
        $results = $this->check([
            'tint' => ['bg' => 'bg-primary/10', 'text' => 'text-primary'],
            'none' => ['bg' => 'bg-transparent', 'text' => 'text-fg'],
            'plain' => 'py-8',
        ], true, page: ['fill' => '#000000', 'text' => '#ffffff']);

        // Indigo text on a 10 % indigo wash over black: 3.17, where on white it is 5.41.
        self::assertFalse($results['tint']['pass']);
        self::assertEqualsWithDelta(3.17, $results['tint']['ratio'], 0.01);
        // Dark text on a transparent fill sits on the black page.
        self::assertFalse($results['none']['pass']);
        // No fill and no text colour: the page's own white on black.
        self::assertTrue($results['plain']['pass']);
        self::assertEqualsWithDelta(21.0, $results['plain']['ratio'], 1e-9);
        self::assertSame('page text on page fill', $results['plain']['pair']);
    }

    public function testAGradientCountsByItsWorstStop(): void
    {
        $results = $this->check(['gradient' => ['bg' => 'bg-brand-gradient', 'text' => 'text-white']], true);

        // White passes on the indigo stop (6.29) and fails on the sky stop (2.77).
        self::assertFalse($results['gradient']['pass']);
        self::assertEqualsWithDelta(2.77, $results['gradient']['ratio'], 0.01);
    }

    public function testAColourThatCannotBeFoundFailsInsteadOfPassing(): void
    {
        $results = $this->check([
            'mystery' => ['bg' => 'bg-brand-sunset', 'text' => 'text-white'],
            'linear' => 'bg-linear-to-r from-primary to-accent text-white',
            'ink' => 'bg-white text-ink',
        ], true);

        self::assertFalse($results['mystery']['pass']);
        self::assertNull($results['mystery']['ratio']);
        self::assertStringContainsString('bg-brand-sunset', (string)$results['mystery']['error']);
        self::assertStringContainsString('bg-linear-to-r', (string)$results['linear']['error']);
        self::assertStringContainsString('text-ink', (string)$results['ink']['error']);
    }

    public function testStatesAndOtherUtilitiesAreNotColours(): void
    {
        $results = $this->check([
            'states' => 'hover:bg-black dark:text-white bg-white md:bg-accent text-fg',
            'sized' => 'text-lg text-center text-[14px] bg-cover bg-center bg-white text-fg',
            'arbitrary' => 'bg-[#111827] text-[rgb(255,255,255)]',
            'important' => '!bg-white !text-fg',
        ], true);

        self::assertSame('text-fg on bg-white', $results['states']['pair']);
        self::assertTrue($results['states']['pass']);
        self::assertSame('text-fg on bg-white', $results['sized']['pair']);
        self::assertNull($results['sized']['error']);
        self::assertEqualsWithDelta(17.74, $results['arbitrary']['ratio'], 0.01);
        self::assertTrue($results['important']['pass']);
    }

    public function testPairsOfPartsLargeTextAndSkippedChoices(): void
    {
        $options = [
            'solid' => ['label' => 'Solid', 'fill' => 'bg-primary', 'label-text' => 'text-white', 'border' => 'border-primary'],
            'grey' => ['label' => 'Grey', 'fill' => 'bg-white', 'label-text' => 'text-[#949494]'],
            'photo' => ['label' => 'Photo', 'fill' => 'bg-cover', 'label-text' => 'text-white'],
        ];

        $normal = $this->check($options, ['pairs' => [['label-text', 'fill']], 'skip' => ['photo']]);
        self::assertTrue($normal['solid']['pass']);
        self::assertSame('text-white on bg-primary', $normal['solid']['pair']);
        // #949494 on white is 3.03:1: under 4.5, over 3.
        self::assertFalse($normal['grey']['pass']);
        self::assertArrayNotHasKey('photo', $normal);

        $large = $this->check($options, ['pairs' => [['label-text', 'fill']], 'large' => true, 'skip' => ['photo']]);
        self::assertTrue($large['grey']['pass']);
        self::assertSame(3.0, $large['grey']['min']);
    }

    public function testAutoIsTheTemplatesAndIsNotChecked(): void
    {
        $group = Group::fromConfig('tone', ['auto' => 'Block default'], ['dark' => 'bg-fg text-white']);
        $results = Contrast::check($group->options, true, self::COLORS, self::PAGE);

        self::assertSame(['dark'], array_column($results['results'], 'key'));
        self::assertSame([], $results['skipped']);
    }

    public function testASettingOfTheWrongShapeIsRefused(): void
    {
        foreach (['yes', ['pairs' => 'text'], ['pairs' => [['text']]], ['large' => 'big'], ['skip' => 'photo'], ['text' => 'accent-fg'], ['text' => ['accent' => '']], ['text' => ['accent' => ['white']]], ['min' => 3]] as $setting) {
            try {
                Contrast::setting($setting);
                self::fail('accepted: ' . json_encode($setting));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }

        self::assertSame(['pairs' => [[null, null]], 'min' => 4.5, 'skip' => [], 'text' => []], Contrast::setting(true));
        self::assertSame(
            ['pairs' => [['text', 'bg']], 'min' => 3.0, 'skip' => ['photo'], 'text' => ['accent' => 'accent-fg']],
            Contrast::setting(['pairs' => [['text', 'bg']], 'large' => true, 'skip' => ['photo'], 'text' => ['accent' => ' accent-fg ']]),
        );
    }

    public function testAChoiceCanNameTheColourItsTextIsMeasuredIn(): void
    {
        // The site's CSS paints the Accent tone's text-fg in a colour of its own on the accent (black or white).
        $options = ['accent' => ['label' => 'Accent', 'bg' => 'bg-accent', 'text' => 'text-fg'], 'inverted' => ['bg' => 'bg-fg', 'text' => 'text-bg']];
        $white = ['accent-fg' => 'white'] + self::COLORS;
        $black = ['accent-fg' => '#000'] + self::COLORS;

        // Read from its class, the page's dark text: 6.40:1 on sky-500, a pass for a colour the band never shows.
        $classes = $this->check($options, true, $white)['accent'];
        self::assertSame('text-fg on bg-accent', $classes['pair']);
        self::assertEqualsWithDelta(6.40, $classes['ratio'], 0.01);

        $named = $this->check($options, ['text' => ['accent' => 'accent-fg']], $white);
        self::assertSame('accent-fg on bg-accent', $named['accent']['pair']);
        self::assertFalse($named['accent']['pass']);
        self::assertEqualsWithDelta(2.77, $named['accent']['ratio'], 0.01);
        // Only the choice it names: the others are read from their classes.
        self::assertSame('text-bg on bg-fg', $named['inverted']['pair']);

        self::assertEqualsWithDelta(7.58, $this->check($options, ['text' => ['accent' => 'accent-fg']], $black)['accent']['ratio'], 0.01);
        // A value as well as a name.
        self::assertEqualsWithDelta(2.77, $this->check($options, ['text' => ['accent' => '#ffffff']])['accent']['ratio'], 0.01);

        // In every pair the choice is checked in.
        $parts = ['accent' => ['label' => 'Accent', 'fill' => 'bg-accent', 'label-text' => 'text-fg']];
        $pairs = $this->check($parts, ['pairs' => [['label-text', 'fill']], 'text' => ['accent' => 'accent-fg']], $white);
        self::assertSame('accent-fg on bg-accent', $pairs['accent']['pair']);
        self::assertFalse($pairs['accent']['pass']);
    }

    public function testAChoiceIsPaintedInTheTextColourItIsMeasuredIn(): void
    {
        // The Colours tab draws a sample in these: the named colour, not the text-fg class.
        $options = ['accent' => ['label' => 'Accent', 'bg' => 'bg-accent', 'text' => 'text-fg']];
        $named = $this->check($options, ['text' => ['accent' => 'accent-fg']], ['accent-fg' => '#000'] + self::COLORS)['accent'];

        self::assertSame(['#000000'], $named['text']);
        self::assertSame(['#0ea5e9'], $named['fill']);
        self::assertSame(['#111827'], $this->check($options, true)['accent']['text']);
    }

    public function testANamedTextColourThatCannotBeReadFailsInsteadOfPassing(): void
    {
        $options = ['accent' => ['bg' => 'bg-accent', 'text' => 'text-fg']];

        $missing = $this->check($options, ['text' => ['accent' => 'accent-fg']]);
        self::assertFalse($missing['accent']['pass']);
        self::assertNull($missing['accent']['ratio']);
        self::assertStringContainsString('“contrast.text”: “accent-fg” is no colour', (string)$missing['accent']['error']);

        $unread = $this->check($options, ['text' => ['accent' => 'accent-fg']], ['accent-fg' => 'var(--on-accent)'] + self::COLORS);
        self::assertStringContainsString('var(--on-accent)', (string)$unread['accent']['error']);

        // A key that names no choice would leave the one it meant measured in its class.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('“contrast.text” names “acent”, which the option does not offer.');
        $this->check($options, ['text' => ['acent' => 'accent-fg']]);
    }

    public function testAColourValueThatDoesNotParseIsNamed(): void
    {
        $results = $this->check(['brand' => 'bg-primary text-white'], true, ['primary' => 'var(--brand-primary)']);

        self::assertFalse($results['brand']['pass']);
        self::assertStringContainsString('var(--brand-primary)', (string)$results['brand']['error']);

        $loop = $this->check(['brand' => 'bg-primary text-white'], true, ['primary' => 'accent', 'accent' => 'primary']);
        self::assertStringContainsString('primary', (string)$loop['brand']['error']);
    }

    /**
     * @param array<string,mixed> $raw Options as a config writes them
     * @param array<string,mixed>|null $colors Replaces the sample colours
     * @param array{fill:string,text:string}|null $page
     * @return array<string,array<string,mixed>> Result per choice key
     */
    public function testEachResultHoldsTheColoursItWasMeasuredIn(): void
    {
        $results = $this->check([
            'primary' => ['bg' => 'bg-primary', 'text' => 'text-primary-fg'],
            'gradient' => ['bg' => 'bg-brand-gradient', 'text' => 'text-white/70'],
            'mystery' => ['bg' => 'bg-brand-sunset', 'text' => 'text-white'],
        ], true);

        self::assertSame(['#4f46e5'], $results['primary']['fill']);
        self::assertSame(['#ffffff'], $results['primary']['text']);
        // Every stop of a gradient; see-through text as written, for the browser to lay over the fill.
        self::assertSame(['#4f46e5', '#0ea5e9'], $results['gradient']['fill']);
        self::assertSame(['rgb(255 255 255 / 0.7)'], $results['gradient']['text']);
        // Nothing to draw where nothing was measured.
        self::assertSame([], $results['mystery']['fill']);
        self::assertSame([], $results['mystery']['text']);

        // A see-through fill is drawn as it lies on the page fill, which is what was measured.
        $onBlack = $this->check(['tint' => ['bg' => 'bg-primary/10', 'text' => 'text-primary'], 'plain' => 'py-8'], true, page: ['fill' => '#000000', 'text' => '#ffffff']);
        self::assertSame(['#080717'], $onBlack['tint']['fill']);
        self::assertSame(['#000000'], $onBlack['plain']['fill']);
        self::assertSame(['#ffffff'], $onBlack['plain']['text']);
    }

    public function testARatioReadsAsTheCheckPrintsIt(): void
    {
        self::assertSame('4.49', Contrast::shown(4.4999), 'rounded down: a near miss never reads as a pass');
        self::assertSame('4.50', Contrast::shown(4.5));
        self::assertSame('21.00', Contrast::shown(21.0));
        self::assertSame('#0b1020', Contrast::css(Contrast::parse('#0b1020')));
        self::assertSame('rgb(0 0 0 / 0.5)', Contrast::css([0.0, 0.0, 0.0, 0.5]));
    }

    public function testEveryOptionIsCheckedInTheSiteColoursAndEachScheme(): void
    {
        $tone = Group::fromConfig('tone', ['label' => 'Section tone', 'contrast' => true], ['plain' => 'bg-bg text-fg', 'primary' => 'bg-primary text-primary-fg']);
        $spacing = Group::fromConfig('spacing', [], ['tight' => 'py-4']);
        $broken = Group::fromConfig('variant', ['label' => 'Layout', 'contrast' => 'yes'], ['band' => 'bg-accent text-white']);

        $measured = Contrast::schemes(['tone' => $tone, 'spacing' => $spacing, 'blockCta/variant' => $broken], [
            'colors' => self::COLORS,
            'colorSchemes' => ['dark' => ['bg' => '#0b1020']],
        ]);

        self::assertNull($measured['error']);
        self::assertSame(['', 'dark'], $measured['schemes']);
        self::assertSame(['tone', 'blockCta/variant'], array_keys($measured['groups']), 'an option without the setting is not checked');
        self::assertSame(['', 'dark'], array_keys($measured['groups']['tone']['schemes']));
        self::assertTrue($measured['groups']['tone']['schemes']['']['results'][0]['pass']);
        // The dark scheme forgot to lighten the text: dark on dark.
        self::assertFalse($measured['groups']['tone']['schemes']['dark']['results'][0]['pass']);
        self::assertSame(['#0b1020'], $measured['groups']['tone']['schemes']['dark']['results'][0]['fill']);
        self::assertStringContainsString('“contrast” is true or an array', (string)$measured['groups']['blockCta/variant']['error']);
        self::assertSame([], $measured['groups']['blockCta/variant']['schemes']);
        self::assertSame('Layout (blockCta)', Contrast::name('blockCta/variant', $broken));
    }

    public function testColoursOfTheWrongTypeAreReadOnlyWhenAnOptionAsks(): void
    {
        $tone = Group::fromConfig('tone', ['contrast' => true], ['plain' => 'bg-bg text-fg']);
        $spacing = Group::fromConfig('spacing', [], ['tight' => 'py-4']);

        self::assertSame(['error' => null, 'schemes' => [], 'groups' => []], Contrast::schemes(['spacing' => $spacing], ['colors' => 'oops']));
        self::assertSame('“colors” in the configuration is not an array, so no contrast is checked.', Contrast::schemes(['tone' => $tone], ['colors' => 'oops'])['error']);
        self::assertSame('“colorSchemes” in the configuration is not an array, so no contrast is checked.', Contrast::schemes(['tone' => $tone], ['colors' => self::COLORS, 'colorSchemes' => 'dark'])['error']);
    }

    private function check(array $raw, mixed $setting, ?array $colors = null, ?array $page = null): array
    {
        $group = Group::fromConfig('tone', [], $raw);
        $results = Contrast::check($group->options, $setting, $colors ?? self::COLORS, $page ?? self::PAGE);

        return array_column($results['results'], null, 'key');
    }
}
