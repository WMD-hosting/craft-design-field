<?php
declare(strict_types=1);

namespace wmd\designfield\tests\feature;

use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use Illuminate\Support\Facades\Artisan;
use wmd\designfield\helpers\SchemeGallery;
use wmd\designfield\services\Groups;
use wmd\designfield\services\Health;

/**
 * `design-field:check` fails a deploy on text that is too faint on its fill, in the site's
 * colours and in each colour scheme, and on a pair it cannot measure. Variflow Tokens only
 * warned by default, and text at 1.00:1 went live.
 */
final class ContrastCheckTest extends PluginTestCase
{
    private const COLORS = [
        'bg' => '#ffffff',
        'fg' => '#111827',
        'primary' => '#4f46e5',
        'primary-fg' => 'white',
        'accent' => '#0ea5e9',
    ];

    public function testAFaintChoiceFailsTheCheck(): void
    {
        $this->useConfig([
            'groups' => ['tone' => ['label' => 'Section tone', 'contrast' => true, 'options' => [
                'primary' => ['label' => 'Brand primary', 'bg' => 'bg-primary', 'text' => 'text-primary-fg'],
                'sky' => ['label' => 'Sky', 'bg' => 'bg-accent', 'text' => 'text-primary-fg'],
            ]]],
            'colors' => self::COLORS,
        ]);

        self::assertSame(1, Artisan::call('design-field:check'));
        $output = Artisan::output();
        self::assertStringContainsString('Contrast: Section tone, “Sky”: text-primary-fg on bg-accent is 2.77:1, below 4.5:1.', $output);
        self::assertStringNotContainsString('“Brand primary”', $output);
        self::assertStringContainsString('Contrast checked: 2 choices in 1 option, 1 scheme.', $output);
    }

    public function testEveryChoiceReadableIsNoProblem(): void
    {
        $this->useConfig([
            'groups' => ['tone' => ['label' => 'Section tone', 'contrast' => true, 'options' => [
                'primary' => ['bg' => 'bg-primary', 'text' => 'text-primary-fg'],
                'plain' => ['bg' => 'bg-transparent', 'text' => 'text-fg'],
            ]]],
            'colors' => self::COLORS,
            'pageColors' => ['fill' => 'bg', 'text' => 'fg'],
        ]);

        $contrast = $this->contrastFindings();
        self::assertSame([Health::INFO], array_column($contrast, 'level'));
        self::assertSame(0, Artisan::call('design-field:check'), Artisan::output());
    }

    public function testAPairItCannotMeasureFailsInsteadOfPassing(): void
    {
        $this->useConfig([
            'groups' => ['tone' => ['label' => 'Section tone', 'contrast' => true, 'options' => [
                'gradient' => ['label' => 'Brand gradient', 'bg' => 'bg-brand-gradient', 'text' => 'text-white'],
            ]]],
            'colors' => self::COLORS,
        ]);

        self::assertSame(1, Artisan::call('design-field:check'));
        self::assertStringContainsString('Contrast: Section tone, “Brand gradient”: bg-brand-gradient has no colour in “colors”.', Artisan::output());
    }

    public function testEachSchemeIsCheckedWithItsOwnColours(): void
    {
        $this->useConfig([
            'groups' => ['tone' => ['label' => 'Section tone', 'contrast' => true, 'options' => [
                'plain' => ['label' => 'Plain', 'bg' => 'bg-bg', 'text' => 'text-fg'],
            ]]],
            'colors' => self::COLORS,
            // A dark scheme that forgot to lighten the text.
            'colorSchemes' => ['dark' => ['bg' => '#0b1020']],
        ]);

        self::assertSame(1, Artisan::call('design-field:check'));
        $output = Artisan::output();
        self::assertStringContainsString('Contrast (dark): Section tone, “Plain”: text-fg on bg-bg is 1.0', $output);
        self::assertStringNotContainsString('Contrast: Section tone', $output, 'the light scheme passes');
        self::assertStringContainsString('2 schemes', $output);
    }

    public function testLargeTextAndSkippedChoicesAndBlockLayouts(): void
    {
        $this->useConfig([
            'groups' => ['tone' => ['label' => 'Hero tone', 'contrast' => ['large' => true, 'skip' => ['photo']], 'options' => [
                'grey' => ['label' => 'Grey', 'bg' => 'bg-white', 'text' => 'text-[#949494]'],
                'photo' => ['label' => 'Photo', 'bg' => 'bg-cover', 'text' => 'text-white'],
            ]]],
            'profiles' => ['*' => ['tone'], 'blockCta' => ['variant' => ['label' => 'Layout', 'contrast' => true, 'options' => [
                'band' => ['label' => 'Band', 'fill' => 'bg-accent', 'label-text' => 'text-white'],
            ]]]],
            'colors' => self::COLORS,
        ]);

        $messages = array_column($this->contrastFindings(), 'message');
        self::assertSame([
            'Contrast: Layout (blockCta), “Band”: text-white on bg-accent is 2.77:1, below 4.5:1.',
            'Contrast checked: 2 choices in 2 options, 1 scheme (1 skipped).',
        ], $messages, '3.03:1 passes for large text; the photo is not checked');
    }

    public function testAChoiceIsMeasuredInTheTextColourItNamesInEveryScheme(): void
    {
        // The site's CSS gives text-fg on the accent a colour of its own, which `colors` names accent-fg.
        $this->useConfig([
            'groups' => ['tone' => ['label' => 'Section tone', 'contrast' => ['text' => ['accent' => 'accent-fg']], 'options' => [
                'accent' => ['label' => 'Accent', 'bg' => 'bg-accent', 'text' => 'text-fg'],
            ]]],
            'colors' => ['accent-fg' => '#000000'] + self::COLORS,
            // A scheme whose accent-fg is white, on the same sky accent.
            'colorSchemes' => ['dark' => ['accent-fg' => '#ffffff']],
        ]);

        self::assertSame([
            'Contrast (dark): Section tone, “Accent”: accent-fg on bg-accent is 2.77:1, below 4.5:1.',
            'Contrast checked: 1 choice in 1 option, 2 schemes.',
        ], array_column($this->contrastFindings(), 'message'), 'black on sky passes, at 7.58:1');
    }

    public function testATextColourForAChoiceTheOptionLacksIsAnError(): void
    {
        $this->useConfig([
            'groups' => ['tone' => ['label' => 'Section tone', 'contrast' => ['text' => ['acent' => 'accent-fg']], 'options' => [
                'accent' => ['label' => 'Accent', 'bg' => 'bg-accent', 'text' => 'text-fg'],
            ]]],
            'colors' => ['accent-fg' => '#000000'] + self::COLORS,
        ]);

        self::assertSame(1, Artisan::call('design-field:check'));
        self::assertStringContainsString('Contrast: Section tone: “contrast.text” names “acent”, which the option does not offer.', Artisan::output());
    }

    public function testASettingOfTheWrongShapeIsAnErrorNotABrokenSite(): void
    {
        $this->useConfig([
            'groups' => ['tone' => ['label' => 'Section tone', 'contrast' => 'yes', 'options' => ['plain' => 'bg-white text-fg']]],
            'colors' => self::COLORS,
        ]);

        self::assertNull($this->app->make(Groups::class)->failure(), 'the configuration still builds');
        self::assertSame(1, Artisan::call('design-field:check'));
        self::assertStringContainsString('Contrast: Section tone: “contrast” is true or an array', Artisan::output());
    }

    public function testTheColoursTabFailsExactlyWhatTheCheckFails(): void
    {
        $this->useConfig([
            'groups' => [
                'tone' => ['label' => 'Section tone', 'contrast' => ['skip' => ['photo']], 'options' => [
                    'plain' => ['label' => 'Plain', 'bg' => 'bg-bg', 'text' => 'text-fg'],
                    'primary' => ['label' => 'Brand primary', 'bg' => 'bg-primary', 'text' => 'text-primary-fg'],
                    'sky' => ['label' => 'Sky', 'bg' => 'bg-accent', 'text' => 'text-primary-fg'],
                    'sunset' => ['label' => 'Sunset', 'bg' => 'bg-brand-sunset', 'text' => 'text-white'],
                    'photo' => ['label' => 'Photo', 'bg' => 'bg-cover', 'text' => 'text-white'],
                ]],
                'spacing' => ['label' => 'Spacing', 'options' => ['tight' => 'py-4']],
            ],
            'profiles' => ['*' => ['tone', 'spacing'], 'blockCta' => ['variant' => ['label' => 'Layout', 'contrast' => ['large' => true], 'options' => [
                'band' => ['label' => 'Band', 'fill' => 'bg-primary/10', 'label-text' => 'text-primary'],
            ]]]],
            'colors' => self::COLORS,
            'pageColors' => ['fill' => 'bg', 'text' => 'fg'],
            // Forgot to lighten the text, and turned the primary pale.
            'colorSchemes' => ['dark' => ['bg' => '#0b1020'], 'pale' => ['primary' => '#c7d2fe']],
        ]);

        $errors = array_values(array_filter($this->contrastFindings(), static fn(array $finding) => $finding['level'] === Health::ERROR));
        $fromCheck = array_map(static fn(array $finding) => preg_replace('/^(.+?, “[^”]+”): .*$/s', '$1', $finding['message']), $errors);

        $options = SchemeGallery::cards($this->app->make(Health::class)->contrast($this->app->make(Groups::class)->getRegistry()));
        $fromTab = [];
        foreach ($options as $option) {
            foreach ($option['cards'] as $card) {
                foreach ($card['samples'] as $sample) {
                    if (!$sample['pass']) {
                        $fromTab[] = sprintf('%s: %s, “%s”', $sample['scheme'] === '' ? 'Contrast' : "Contrast ({$sample['scheme']})", $option['name'], $card['label']);
                    }
                }
            }
        }

        sort($fromCheck);
        sort($fromTab);
        self::assertNotEmpty($fromCheck);
        self::assertContains('Contrast (dark): Section tone, “Plain”', $fromTab);
        self::assertContains('Contrast (pale): Section tone, “Brand primary”', $fromTab);
        self::assertContains('Contrast: Section tone, “Sunset”', $fromTab, 'a pair it cannot measure fails on both');
        self::assertSame($fromCheck, $fromTab);
        self::assertSame(count($errors), SchemeGallery::failing($options));
    }

    /**
     * @param array<string,mixed> $config
     */
    private function useConfig(array $config): void
    {
        $config += ['profiles' => ['*' => array_keys($config['groups'])]];

        $this->app->instance(Groups::class, new class($config) extends Groups {
            /**
             * @param array<string,mixed> $own
             */
            public function __construct(private readonly array $own)
            {
            }

            public function config(): array
            {
                return $this->own + parent::config();
            }
        });
    }

    /**
     * @return list<array{level:string,message:string}>
     */
    private function contrastFindings(): array
    {
        return array_values(array_filter(
            $this->app->make(Health::class)->check(),
            static fn(array $finding) => str_starts_with($finding['message'], 'Contrast'),
        ));
    }
}
