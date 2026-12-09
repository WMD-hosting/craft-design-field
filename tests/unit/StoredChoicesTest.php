<?php
declare(strict_types=1);

namespace wmd\designfield\tests\unit;

use PHPUnit\Framework\TestCase;
use wmd\designfield\helpers\Registry;
use wmd\designfield\helpers\StoredChoices;

final class StoredChoicesTest extends TestCase
{
    public function testAGoneChoiceNamesTheOptionTheBlocksAndTheCount(): void
    {
        $messages = StoredChoices::messages(StoredChoices::collect([
            $this->row(1, 'Hero', invalid: ['tone' => 'brand']),
            // The same element on a second site counts once.
            $this->row(1, 'Hero', invalid: ['tone' => 'brand']),
            $this->row(2, 'Hero', invalid: ['tone' => 'brand']),
            $this->row(3, 'Call to action', invalid: ['tone' => 'brand', 'spacing' => 'huge']),
            $this->row(4, 'Call to action', draft: true, invalid: ['tone' => 'brand']),
            $this->row(5, 'Call to action'),
        ]));

        self::assertSame([
            'Section spacing: “huge” is stored in 1 block (Call to action 1) but is no longer a choice. Restore it, or rename it in “renames” and run design-field:rename --apply.',
            'Section tone: “brand” is stored in 4 blocks (Hero 2, Call to action 2; 1 of them a draft) but is no longer a choice. Restore it, or rename it in “renames” and run design-field:rename --apply.',
        ], $messages['gone']);
        self::assertSame([], $messages['renamed']);
    }

    public function testARenamedKeyStillStoredIsANote(): void
    {
        $messages = StoredChoices::messages(StoredChoices::collect([
            $this->row(1, 'Hero', renamed: ['tone' => ['brand', 'primary']]),
            $this->row(2, 'Hero', renamed: ['tone' => ['brand', 'primary']]),
        ]));

        self::assertSame([], $messages['gone']);
        self::assertSame(['Section tone: 2 blocks still store “brand”, read as “primary”. design-field:rename --apply rewrites them.'], $messages['renamed']);
    }

    public function testNothingStoredIsNothingToSay(): void
    {
        self::assertSame(['gone' => [], 'renamed' => []], StoredChoices::messages(StoredChoices::collect([])));
    }

    public function testRenamesOfAnotherShapeAreLeftOutOfTheRegistry(): void
    {
        self::assertSame(
            ['tone' => ['brand' => 'primary', '3' => 'three']],
            Registry::renames(['tone' => ['brand' => 'primary', 3 => 'three', '' => 'x', 'y' => '', 'z' => ['no']], 'spacing' => 'loose']),
        );
        self::assertSame([], Registry::renames('tone'));
    }

    public function testARenameReadsAsAnAliasAndTheValueSaysSo(): void
    {
        $registry = Registry::fromConfig([
            'groups' => [
                'tone' => ['options' => ['plain' => 'bg-white', 'primary' => 'bg-primary'], 'aliases' => ['dark' => 'plain']],
            ],
            'profiles' => [
                '*' => ['tone'],
                'blockHero' => ['variant' => ['options' => ['split' => ['label' => 'Split'], 'media' => ['label' => 'Media']]]],
            ],
            'renames' => ['tone' => ['brand' => 'primary', 'dark' => 'primary'], 'variant' => ['wide' => 'media']],
        ], static fn() => []);

        $value = $registry->value(['tone' => 'brand'], '*');
        self::assertSame('primary', $value->tone->key);
        self::assertSame([], $value->invalid());
        self::assertSame(['tone' => ['brand', 'primary']], $value->renamed());
        self::assertSame(['tone' => 'primary'], $value->toArray(), 'a save stores the new key');

        // The group's own alias wins where both name the same old key.
        self::assertSame('plain', $registry->value(['tone' => 'dark'], '*')->tone->key);

        // A profile's own group takes the renames of its handle too.
        self::assertSame(['variant' => ['wide', 'media']], $registry->value(['variant' => 'wide'], 'blockHero')->renamed());

        // A key that is a choice is no rename.
        self::assertSame([], $registry->value(['tone' => 'primary'], '*')->renamed());
    }

    /**
     * @param array<string,string> $invalid
     * @param array<string,array{0:string,1:string}> $renamed
     * @return array<string,mixed>
     */
    private function row(int $id, string $block, bool $draft = false, array $invalid = [], array $renamed = []): array
    {
        return [
            'id' => $id,
            'block' => $block,
            'draft' => $draft,
            'labels' => ['tone' => 'Section tone', 'spacing' => 'Section spacing'],
            'invalid' => $invalid,
            'renamed' => $renamed,
        ];
    }
}
