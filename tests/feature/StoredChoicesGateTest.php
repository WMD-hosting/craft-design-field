<?php
declare(strict_types=1);

namespace wmd\designfield\tests\feature;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use wmd\designfield\fields\Design;
use wmd\designfield\services\Groups;

/**
 * Removing a choice that blocks still store stops `design-field:check`, naming the option,
 * the blocks and the count, found by reading every stored value (every site, drafts too).
 * A rename reads the old key as the new one at once, and `design-field:rename --apply`
 * rewrites what is stored, so the rename can go later.
 */
final class StoredChoicesGateTest extends PluginTestCase
{
    private const TONE = ['label' => 'Tone', 'options' => ['plain' => 'bg-white', 'dark' => 'bg-black text-white', 'brand' => 'bg-indigo-600 text-white'], 'default' => 'plain'];

    private const SPACING = ['label' => 'Spacing', 'options' => ['tight' => 'py-4', 'normal' => 'py-8', 'huge' => 'py-32'], 'default' => 'normal'];

    private ?Section $section = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useConfig([]);
    }

    public function testAChoiceTheConfigNoLongerOffersFailsTheCheck(): void
    {
        $this->blocks(2, ['tone' => 'brand']);
        $this->blocks(1, ['tone' => 'dark']);

        self::assertSame(0, Artisan::call('design-field:check'), Artisan::output());

        $this->useConfig(['tone' => $this->without(self::TONE, 'brand')]);

        self::assertSame(1, Artisan::call('design-field:check'));
        self::assertStringContainsString('Tone: “brand” is stored in 2 blocks (Call to action 2) but is no longer a choice. Restore it, or rename it in “renames” and run design-field:rename --apply.', Artisan::output());
    }

    public function testAKeyOneSiteOrADraftStoresIsFound(): void
    {
        $second = $this->secondSite();
        [$onBoth] = $this->blocks(1, ['tone' => 'dark'], translatable: true);
        $this->onSite($onBoth, $second, ['tone' => 'brand']);
        [$drafted] = $this->blocks(1, ['tone' => 'dark']);
        $draft = Drafts::createDraft($drafted);
        $draft->setFieldValue('design', ['tone' => 'brand']);
        self::assertTrue(Elements::saveElement($draft), implode(' ', $draft->errors()->all()));

        $this->useConfig(['tone' => $this->without(self::TONE, 'brand')]);

        self::assertSame(1, Artisan::call('design-field:check'));
        self::assertStringContainsString('Tone: “brand” is stored in 2 blocks (Call to action 2; 1 of them a draft) but is no longer a choice.', Artisan::output());
    }

    public function testARenameReadsTheOldKeyAndTheCheckOnlyNotesIt(): void
    {
        [$block] = $this->blocks(2, ['tone' => 'brand']);

        $this->useConfig(['tone' => $this->without(self::TONE, 'brand')], ['tone' => ['brand' => 'dark']]);

        $exit = Artisan::call('design-field:check');
        $output = Artisan::output();
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Tone: 2 blocks still store “brand”, read as “dark”. design-field:rename --apply rewrites them.', $output);
        self::assertSame('dark', Entry::find()->id($block->id)->status(null)->one()->getFieldValue('design')->tone->key, 'the page shows the new choice');
    }

    public function testARenameThatDoesNothingFailsTheCheck(): void
    {
        $this->useConfig([], ['tone' => ['dark' => 'plain', 'gone' => 'nowhere'], 'shade' => ['a' => 'b']]);

        self::assertSame(1, Artisan::call('design-field:check'));
        $output = Artisan::output();
        self::assertStringContainsString('Renames: Tone “dark” → “plain” does nothing, since “dark” is still a choice.', $output);
        self::assertStringContainsString('Renames: Tone “gone” → “nowhere”: “nowhere” is not a choice of Tone.', $output);
        self::assertStringContainsString('Renames: “shade” is not an option, so its renames do nothing.', $output);
    }

    public function testTheDryRunListsAndWritesNothing(): void
    {
        [$block] = $this->blocks(2, ['tone' => 'brand']);
        $stored = $this->storedContent($block->id);

        $this->useConfig(['tone' => $this->without(self::TONE, 'brand')], ['tone' => ['brand' => 'dark']]);

        self::assertSame(0, Artisan::call('design-field:rename'));
        $output = Artisan::output();
        self::assertStringContainsString('Tone: “brand” → “dark”, 2 blocks (Call to action 2)', $output);
        self::assertStringContainsString('Dry run: nothing was written. Run with --apply to rewrite 2 blocks.', $output);
        self::assertSame($stored, $this->storedContent($block->id));
    }

    public function testApplyRewritesWhatEverySiteAndDraftStores(): void
    {
        $second = $this->secondSite();
        [$block] = $this->blocks(1, ['tone' => 'brand', 'spacing' => 'tight'], translatable: true);
        $this->onSite($block, $second, ['tone' => 'brand', 'spacing' => 'normal']);
        [$drafted] = $this->blocks(1, ['tone' => 'dark']);
        $draft = Drafts::createDraft($drafted);
        $draft->setFieldValue('design', ['tone' => 'brand']);
        self::assertTrue(Elements::saveElement($draft), implode(' ', $draft->errors()->all()));

        $this->useConfig(['tone' => $this->without(self::TONE, 'brand')], ['tone' => ['brand' => 'dark']]);

        $exit = Artisan::call('design-field:rename', ['--apply' => true]);
        $output = Artisan::output();
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Rewrote 2 blocks.', $output);

        // What is stored, read without the rename: every row has the new key, and nothing else changed.
        foreach ([$block->id, $draft->id] as $id) {
            foreach ($this->storedContent($id) as $siteId => $content) {
                self::assertStringNotContainsString('"brand"', $content, "element $id, site $siteId");
            }
        }
        self::assertStringContainsString('"tight"', $this->storedContent($block->id)[Sites::getPrimarySite()->id]);
        self::assertStringContainsString('"normal"', $this->storedContent($block->id)[$second->id]);

        $this->useConfig(['tone' => $this->without(self::TONE, 'brand')]);
        self::assertSame(0, Artisan::call('design-field:check'), Artisan::output());
    }

    public function testABlockThatAlsoStoresAGoneChoiceIsLeftAsItIs(): void
    {
        [$block] = $this->blocks(1, ['tone' => 'brand', 'spacing' => 'huge']);
        $stored = $this->storedContent($block->id);

        $this->useConfig(['tone' => $this->without(self::TONE, 'brand'), 'spacing' => $this->without(self::SPACING, 'huge')], ['tone' => ['brand' => 'dark']]);

        self::assertSame(1, Artisan::call('design-field:rename', ['--apply' => true]));
        self::assertStringContainsString("Call to action #{$block->id} (site " . Sites::getPrimarySite()->id . '): spacing “huge”', Artisan::output());
        self::assertSame($stored, $this->storedContent($block->id));
    }

    /**
     * @param array<string,array<string,mixed>> $groups Replaces the sample groups
     * @param array<string,mixed> $renames
     */
    private function useConfig(array $groups, array $renames = []): void
    {
        $config = [
            'groups' => $groups + ['tone' => self::TONE, 'spacing' => self::SPACING],
            'profiles' => ['blockCta' => ['tone', 'spacing']],
            'renames' => $renames,
        ];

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
     * @param array<string,mixed> $group
     * @return array<string,mixed>
     */
    private function without(array $group, string $key): array
    {
        unset($group['options'][$key]);

        return $group;
    }

    /**
     * @param array<string,string> $design
     * @return list<Entry>
     */
    private function blocks(int $count, array $design, bool $translatable = false): array
    {
        $this->section ??= $this->createSection($translatable);
        $blocks = [];

        for ($i = 0; $i < $count; $i++) {
            $block = new Entry();
            $block->sectionId = $this->section->id;
            $block->typeId = $this->section->getEntryTypes()[0]->id;
            $block->title = 'Call';
            $block->setFieldValue('design', $design);
            self::assertTrue(Elements::saveElement($block), implode(' ', $block->errors()->all()));
            $blocks[] = $block;
        }

        return $blocks;
    }

    private function createSection(bool $translatable): Section
    {
        $field = new Design(['name' => 'Design', 'handle' => 'design', 'translationMethod' => $translatable ? 'site' : 'none']);
        self::assertTrue(Fields::saveField($field));

        $type = new EntryType(['name' => 'Call to action', 'handle' => 'blockCta']);
        $type->getFieldLayout()->tab('Content', static fn(FieldLayoutTab $tab) => $tab->add(CustomField::make($field)));
        self::assertTrue(EntryTypes::saveEntryType($type));

        $section = new Section([
            'name' => 'Blocks',
            'handle' => 'blocks',
            'type' => SectionType::Channel,
            'siteSettings' => array_map(
                static fn(Site $site) => new SectionSiteSettings(['siteId' => $site->id]),
                Sites::getAllSites()->all(),
            ),
            'entryTypes' => [$type],
        ]);
        self::assertTrue(Sections::saveSection($section));

        return $section;
    }

    private function secondSite(): Site
    {
        $primary = Sites::getPrimarySite();
        $site = new Site([
            'name' => 'Second',
            'handle' => 'second',
            'language' => 'en-US',
            'groupId' => $primary->groupId,
            'baseUrl' => 'https://localhost/second/',
            'hasUrls' => true,
        ]);
        self::assertTrue(Sites::saveSite($site));

        return $site;
    }

    /**
     * @param array<string,string> $design
     */
    private function onSite(Entry $block, Site $site, array $design): void
    {
        $there = Entry::find()->id($block->id)->siteId($site->id)->status(null)->one();
        self::assertNotNull($there, 'the block is on the second site');
        $there->setFieldValue('design', $design);
        self::assertTrue(Elements::saveElement($there), implode(' ', $there->errors()->all()));
    }

    /**
     * @return array<int,string> Site ID => stored content
     */
    private function storedContent(int $id): array
    {
        return DB::table(Table::ELEMENTS_SITES)->where('elementId', $id)->orderBy('siteId')->pluck('content', 'siteId')->map(static fn($content) => (string)$content)->all();
    }
}
