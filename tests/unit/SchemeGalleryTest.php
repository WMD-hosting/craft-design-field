<?php
declare(strict_types=1);

namespace wmd\designfield\tests\unit;

use PHPUnit\Framework\TestCase;
use wmd\designfield\helpers\Contrast;
use wmd\designfield\helpers\Registry;
use wmd\designfield\helpers\SchemeGallery;
use wmd\designfield\models\Group;

final class SchemeGalleryTest extends TestCase
{
    private const COLORS = [
        'bg' => '#ffffff',
        'fg' => '#111827',
        'primary' => '#4f46e5',
        'primary-fg' => 'white',
        'accent' => '#0ea5e9',
        'brand-gradient' => ['#4f46e5', '#0ea5e9'],
    ];

    public function testACardPerChoiceWithASamplePerScheme(): void
    {
        $tone = Group::fromConfig('tone', ['label' => 'Section tone', 'auto' => 'Block default', 'contrast' => ['skip' => ['photo']]], [
            'plain' => ['label' => 'Plain', 'bg' => 'bg-bg', 'text' => 'text-fg'],
            'photo' => ['label' => 'Photo', 'bg' => 'bg-cover', 'text' => 'text-white'],
            'sky' => ['label' => 'Sky', 'bg' => 'bg-accent', 'text' => 'text-white'],
            'primary' => ['label' => 'Brand primary', 'bg' => 'bg-primary', 'text' => 'text-primary-fg'],
        ]);

        $options = SchemeGallery::cards(Contrast::schemes(['tone' => $tone], [
            'colors' => self::COLORS,
            'pageColors' => ['fill' => 'bg', 'text' => 'fg'],
            'colorSchemes' => ['dark' => ['bg' => '#0b1020']],
        ]));

        self::assertSame(['tone'], array_keys($options));
        self::assertSame('Section tone', $options['tone']['name']);
        $cards = array_column($options['tone']['cards'], null, 'key');
        self::assertSame(['plain', 'photo', 'sky', 'primary'], array_keys($cards), 'in the option’s order; Block default is the template’s and has none');

        self::assertTrue($cards['photo']['skipped']);
        self::assertSame([], $cards['photo']['samples']);
        self::assertSame(['', 'dark'], array_column($cards['plain']['samples'], 'scheme'));
        self::assertSame([true, false], array_column($cards['plain']['samples'], 'pass'), 'dark text on the dark scheme’s fill');
        self::assertSame('2.77', $cards['sky']['samples'][0]['ratio'], 'two decimals, rounded down, as the check prints it');
        self::assertSame(3, SchemeGallery::failing($options), 'Plain in dark, Sky in both');
    }

    public function testAnOptionTheCheckCannotReadIsOneFailure(): void
    {
        $broken = Group::fromConfig('tone', ['label' => 'Tone', 'contrast' => 'yes'], ['plain' => 'bg-white']);
        $options = SchemeGallery::cards(Contrast::schemes(['tone' => $broken], ['colors' => self::COLORS]));

        self::assertSame([], $options['tone']['cards']);
        self::assertSame(1, SchemeGallery::failing($options));
        self::assertStringContainsString('The check fails this option, so it has no samples: “contrast” is true or an array', SchemeGallery::html($options['tone'], null));
    }

    public function testUsageCountsEachBlockOnceByTheChoiceItHolds(): void
    {
        $registry = Registry::fromConfig([
            'groups' => [
                'tone' => ['contrast' => true, 'default' => 'plain', 'options' => ['plain' => 'bg-white text-fg', 'primary' => 'bg-primary text-white', 'sky' => 'bg-accent text-fg']],
            ],
            'profiles' => [
                '*' => ['tone'],
                'blockTeam' => ['tone'],
                'blockHero' => [
                    'variant' => ['options' => ['split' => 'a', 'media' => 'b']],
                    'heroTone' => ['contrast' => true, 'variants' => ['split'], 'options' => ['dark' => 'bg-fg text-white', 'light' => 'bg-white text-fg']],
                ],
            ],
            // The team block shows Tone as a dropdown: still the one option.
            'profileOverrides' => ['blockTeam' => ['tone' => ['input' => 'select']]],
        ], static fn() => []);
        self::assertNotSame($registry->groups['tone'], $registry->profiles['blockTeam']['tone']);

        $groups = ['tone' => $registry->groups['tone'], 'blockHero/heroTone' => $registry->profiles['blockHero']['heroTone']];
        $row = static fn(int $id, array $keys, string $profile = '*', bool $draft = false) => ['id' => $id, 'draft' => $draft, 'value' => $registry->value($keys, $profile)];

        $counts = SchemeGallery::count([
            $row(1, ['tone' => 'primary']),
            // The same block on a second site.
            $row(1, ['tone' => 'primary']),
            $row(2, ['tone' => 'primary'], draft: true),
            $row(3, ['tone' => 'sky'], 'blockTeam'),
            // A third site where block 3 picked another tone.
            $row(3, ['tone' => 'primary'], 'blockTeam'),
            // Nothing stored: the block shows the default.
            $row(4, []),
            $row(5, ['variant' => 'split', 'heroTone' => 'dark'], 'blockHero'),
            // The media layout hides Hero tone, but the block still holds it and the check reads it.
            $row(6, ['variant' => 'media', 'heroTone' => 'light'], 'blockHero'),
        ], $groups);

        self::assertSame([
            'tone' => [
                'primary' => ['blocks' => 3, 'drafts' => 1],
                'sky' => ['blocks' => 1, 'drafts' => 0],
                'plain' => ['blocks' => 1, 'drafts' => 0],
            ],
            'blockHero/heroTone' => [
                'dark' => ['blocks' => 1, 'drafts' => 0],
                'light' => ['blocks' => 1, 'drafts' => 0],
            ],
        ], $counts);
    }

    public function testUsageReadsAsTheCheckCountsDrafts(): void
    {
        self::assertSame('Used by no block', SchemeGallery::usedBy(['blocks' => 0, 'drafts' => 0]));
        self::assertSame('Used by 1 block', SchemeGallery::usedBy(['blocks' => 1, 'drafts' => 0]));
        self::assertSame('Used by 1 block (a draft)', SchemeGallery::usedBy(['blocks' => 1, 'drafts' => 1]));
        self::assertSame('Used by 4 blocks (1 of them a draft)', SchemeGallery::usedBy(['blocks' => 4, 'drafts' => 1]));
        self::assertSame('Used by 4 blocks (2 of them drafts)', SchemeGallery::usedBy(['blocks' => 4, 'drafts' => 2]));
    }

    public function testTheCardsArePaintedInTheMeasuredColours(): void
    {
        $tone = Group::fromConfig('tone', ['label' => 'Section tone', 'contrast' => ['skip' => ['photo']]], [
            'gradient' => ['label' => '<b>Brand</b> & gradient', 'bg' => 'bg-brand-gradient', 'text' => 'text-white'],
            'mystery' => ['label' => 'Mystery', 'bg' => 'bg-brand-sunset', 'text' => 'text-white'],
            'photo' => ['label' => 'Photo', 'bg' => 'bg-cover', 'text' => 'text-white'],
            'primary' => ['label' => 'Brand primary', 'bg' => 'bg-primary', 'text' => 'text-primary-fg'],
        ]);
        $option = SchemeGallery::cards(Contrast::schemes(['tone' => $tone], ['colors' => self::COLORS]))['tone'];

        $html = SchemeGallery::html($option, null);

        self::assertStringContainsString('background:linear-gradient(135deg,#4f46e5,#0ea5e9);color:#ffffff', $html);
        // A solid button swaps text and fill: the same pair, so the same ratio.
        self::assertStringContainsString('background:#ffffff;color:#4f46e5">Primary', $html);
        self::assertStringContainsString('Fail 2.77:1', $html);
        self::assertStringContainsString('Pass 6.28:1', $html, '6.287, rounded down');
        self::assertStringContainsString('needs 4.5:1', $html);
        self::assertStringContainsString('&lt;b&gt;Brand&lt;/b&gt; &amp; gradient', $html, 'labels are escaped');
        self::assertStringNotContainsString('<b>Brand</b>', $html);
        self::assertStringContainsString('Fail: not measured', $html);
        self::assertStringContainsString('bg-brand-sunset has no colour in “colors”', $html);
        self::assertStringContainsString('<code>contrast.skip</code> lists it', $html);
        self::assertStringNotContainsString('Used by', $html, 'not counted');
        self::assertSame(4, substr_count($html, '<article data-choice='));

        $counted = SchemeGallery::html($option, ['primary' => ['blocks' => 2, 'drafts' => 0]]);
        self::assertStringContainsString('Used by 2 blocks', $counted);
        self::assertSame(3, substr_count($counted, 'Used by no block'), 'a choice nobody picked says so');
    }
}
