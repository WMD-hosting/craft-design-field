<?php
declare(strict_types=1);

namespace wmd\designfield\tests\feature;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Models\User;
use wmd\designfield\fields\conditions\OwnerVariantConditionRule;
use wmd\designfield\fields\Design;
use wmd\designfield\services\Groups;
use wmd\designfield\services\OwnerTypes;

/**
 * "Show this item's field when the block it sits in has variant X": an Icon box card's Meta
 * shows only for the box layouts that print it. The same item type sits in a Pricing block
 * and in a block without a Design field, which the rule leaves alone.
 */
final class OwnerVariantConditionTest extends PluginTestCase
{
    private const string ICON_BOX_UID = 'cd9e1262-3135-4438-90ad-b2e16c155ca4';

    private const string PRICING_UID = '39b9355a-5039-4221-86b1-e58f64c8b9e4';

    private const string ITEM_UID = '1cbf43a7-02bb-4c56-847b-98463e4e0aaf';

    private const string META_ELEMENT_UID = '39d0e120-eae2-4ce3-bb9f-95941f89d94d';

    private Matrix $items;

    private Section $section;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(Groups::class, new class() extends Groups {
            public function config(): array
            {
                return [
                    'profiles' => [
                        'blockIconBox' => ['variant' => ['label' => 'Layout', 'options' => [
                            '_default' => ['label' => 'Grid'],
                            'list' => ['label' => 'Inline list'],
                            'inline' => ['label' => 'Inline strip'],
                            // A site's own layout, which the master's conditions do not name.
                            'site_cards' => ['label' => 'Site cards'],
                        ]]],
                        // Another block with a layout of the same key.
                        'blockPricing' => ['variant' => ['label' => 'Layout', 'options' => [
                            '_default' => ['label' => 'Tiers'],
                            'inline' => ['label' => 'Inline prices'],
                        ]]],
                    ],
                ] + parent::config();
            }
        });

        // Requests go through the session and cookie middleware.
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);

        $this->actingAs(User::query()->where('admin', true)->firstOrFail(), Cms::config()->authGuard);

        $this->createSchema();
    }

    public function testTheStoredRuleLoadsWithItsOwnerType(): void
    {
        $rules = $this->meta()->getElementCondition()?->getConditionRules()->getRules();

        self::assertNotNull($rules, 'The condition was dropped.');
        self::assertCount(1, $rules);
        self::assertInstanceOf(OwnerVariantConditionRule::class, $rules[0]);
        self::assertSame(self::ICON_BOX_UID, $rules[0]->ownerType);
        self::assertSame('ni', $rules[0]->operator);
        self::assertSame(['_default', 'inline'], $rules[0]->getValues());
        self::assertSame('Owner: Icon box → Variant', $rules[0]->getLabel());
    }

    public function testAnItemShowsTheFieldOnlyForTheOwnersLayoutsThatReadIt(): void
    {
        self::assertSame(['heading', 'meta'], $this->shown($this->itemOf('blockIconBox', ['variant' => 'list'])));
        self::assertSame(['heading'], $this->shown($this->itemOf('blockIconBox', ['variant' => 'inline'])));

        // A box that never picked a layout is on the default one, which does not print Meta.
        self::assertSame(['heading'], $this->shown($this->itemOf('blockIconBox', [])));
        self::assertSame(['heading'], $this->shown($this->itemOf('blockIconBox', ['variant' => '_default'])));

        // A layout the condition does not name shows the field: a site's own, or one added later.
        self::assertSame(['heading', 'meta'], $this->shown($this->itemOf('blockIconBox', ['variant' => 'site_cards'])));
    }

    public function testOwnersOfAnotherTypeAreNotTested(): void
    {
        // The Pricing block has an "inline" layout too; the rule names the Icon box.
        self::assertSame(['heading', 'meta'], $this->shown($this->itemOf('blockPricing', ['variant' => 'inline'])));

        // A block without a Design field has no layout to test.
        self::assertSame(['heading', 'meta'], $this->shown($this->itemOf('blockSteps', null)));
    }

    public function testAnEntryWithoutAnOwnerIsNotTested(): void
    {
        $item = new Entry();
        $item->siteId = Sites::getPrimarySite()->id;
        $item->fieldId = $this->items->id;
        $item->typeId = EntryTypes::getEntryTypeByHandle('blockRichItem')->id;

        self::assertSame(['heading', 'meta'], $this->shown($item));
    }

    public function testTheItemsFormFollowsTheOwnersSavedLayout(): void
    {
        $item = $this->itemOf('blockIconBox', ['variant' => 'list']);

        self::assertStringContainsString('fields.meta', $this->refresh($item, $item->getOwnerId()));

        // The box's layout is changed and saved: the item's next refresh follows it.
        $owner = Entry::find()->id($item->getOwnerId())->status(null)->one();
        $owner->setFieldValue('design', ['variant' => 'inline']);
        self::assertTrue(Elements::saveElement($owner), implode(' ', $owner->errors()->all()));

        $inline = $this->refresh($item, $owner->id);
        self::assertStringContainsString('fields.heading', $inline);
        self::assertStringNotContainsString('fields.meta', $inline);
    }

    public function testAnItemOpenedFromItsBlocksDraftFollowsTheDraft(): void
    {
        $item = $this->itemOf('blockIconBox', ['variant' => 'inline']);
        $owner = Entry::find()->id($item->getOwnerId())->status(null)->one();

        // The box's editor saves its changes as a provisional draft before an item opens,
        // and names the draft as the item's owner.
        $draft = app(Drafts::class)->createDraft($owner, User::query()->where('admin', true)->firstOrFail()->id, null, null, [], true);
        $draft->setFieldValue('design', ['variant' => 'list']);
        self::assertTrue(Elements::saveElement($draft), implode(' ', $draft->errors()->all()));

        self::assertStringContainsString('fields.meta', $this->refresh($item, $draft->id));
        self::assertSame(['heading'], $this->shown(Entry::find()->id($item->id)->status(null)->one()));
    }

    public function testAHiddenFieldKeepsItsValue(): void
    {
        $item = $this->itemOf('blockIconBox', ['variant' => 'inline']);

        // The form posts the fields it shows; Meta is not among them.
        $this->postJson($this->cpUri(Cms::config()->actionTrigger . '/elements/save'), [
            'elementType' => Entry::class,
            'elementId' => $item->id,
            'ownerId' => $item->getOwnerId(),
            'fieldId' => $this->items->id,
            'siteId' => $item->siteId,
            'fields' => ['heading' => 'Changed', 'meta' => 'Posted anyway'],
        ])->assertSuccessful();

        $saved = Entry::find()->id($item->id)->status(null)->one();
        self::assertSame('Changed', $saved->getFieldValue('heading'));
        self::assertSame('from 39 €', $saved->getFieldValue('meta'));
    }

    public function testARuleWhoseOwnerNoLongerHoldsTheTypeBreaksNothing(): void
    {
        $heading = Fields::getFieldByHandle('heading');
        $meta = Fields::getFieldByHandle('meta');
        $metaUid = 'd4e5f6a7-0000-4000-8000-000000000001';

        // A second item type the Icon box holds, its Meta shown for some box layouts…
        $loose = new EntryType(['name' => 'Loose', 'handle' => 'loose', 'hasTitleField' => false]);
        $loose->setFieldLayout($this->itemLayout($heading, $meta, null, $metaUid));
        self::assertTrue(EntryTypes::saveEntryType($loose), implode(' ', $loose->errors()->all()));
        $this->holdInIconBoxes(['blockRichItem', 'loose']);

        $loose = EntryTypes::getEntryTypeByHandle('loose');
        $loose->setFieldLayout($this->itemLayout($heading, $meta, [
            'class' => OwnerVariantConditionRule::class,
            'ownerType' => self::ICON_BOX_UID,
            'operator' => 'ni',
            'uid' => 'c1c7d9e3-6a4f-4b9f-8d2e-3f8a5b7c9d01',
            'values' => ['inline'],
        ], $metaUid));
        self::assertTrue(EntryTypes::saveEntryType($loose), implode(' ', $loose->errors()->all()));

        // …that no block holds any more, the rule left behind.
        $this->holdInIconBoxes(['blockRichItem']);

        $element = EntryTypes::getEntryTypeByHandle('loose')->getFieldLayout()->getElementByUid($metaUid);
        self::assertInstanceOf(CustomField::class, $element);

        $rules = $element->getElementCondition()?->getConditionRules()->getRules();
        self::assertInstanceOf(OwnerVariantConditionRule::class, $rules[0] ?? null);
    }

    public function testAFailingOwnerMapKeepsStoredRulesLoading(): void
    {
        $this->app->instance(OwnerTypes::class, new class() extends OwnerTypes {
            public function ruleTypesFor(\CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface $condition): array
            {
                throw new \RuntimeException('The owner map failed.');
            }
        });

        $rules = $this->meta()->getElementCondition()?->getConditionRules()->getRules();
        self::assertInstanceOf(OwnerVariantConditionRule::class, $rules[0] ?? null);
        self::assertSame(['heading'], $this->shown($this->itemOf('blockIconBox', ['variant' => 'inline'])));
    }

    public function testTheConditionOffersOneRulePerOwnerWithADesignField(): void
    {
        $offered = $this->offeredRules($this->meta()->getElementCondition());

        self::assertSame([
            self::ICON_BOX_UID => 'Owner: Icon box → Variant',
            self::PRICING_UID => 'Owner: Pricing → Variant',
        ], array_map(static fn(OwnerVariantConditionRule $rule) => $rule->getLabel(), $offered));

        self::assertSame(['_default', 'list', 'inline', 'site_cards'], array_column($this->offeredOptions($offered[self::ICON_BOX_UID]), 'value'));
        self::assertSame(['_default', 'inline'], array_column($this->offeredOptions($offered[self::PRICING_UID]), 'value'));

        // The layout designer's condition builder works on a copy of the layout that names
        // no entry type: the type is found by the UIDs of its elements.
        $copy = Fields::createLayout(EntryTypes::getEntryTypeByHandle('blockRichItem')->getFieldLayout()->getConfig() + ['type' => Entry::class]);
        self::assertNotInstanceOf(EntryType::class, $copy->provider);
        $designer = new EntryCondition();
        $designer->setFieldLayouts([$copy]);
        self::assertSame([self::ICON_BOX_UID, self::PRICING_UID], array_keys($this->offeredRules($designer)));

        // A type no block holds is offered none.
        self::assertSame([], $this->offeredRules($this->sectionLayoutCondition()));
    }

    public function testTheStoredConfigComesBackAsItWentIn(): void
    {
        $saved = $this->app->make(ProjectConfig::class)->get('entryTypes.' . self::ITEM_UID);
        $layout = $saved['fieldLayouts'][array_key_first($saved['fieldLayouts'])];
        $meta = array_column($layout['tabs'][0]['elements'], null, 'uid')[self::META_ELEMENT_UID];

        $rule = $meta['elementCondition']['conditionRules']['rules'][0];
        unset($rule['uid']);
        ksort($rule);

        self::assertSame([
            'class' => OwnerVariantConditionRule::class,
            'operator' => 'ni',
            'ownerType' => self::ICON_BOX_UID,
            'values' => ['_default', 'inline'],
        ], $rule);
    }

    /**
     * What an item's editor gets back when it refreshes its form after a change.
     * One request per test: Laravel keeps a route's controller, and the request it
     * was built with, for the rest of the test.
     */
    private function refresh(Entry $item, int $ownerId): string
    {
        return (string)$this->postJson($this->cpUri(Cms::config()->actionTrigger . '/elements/update-field-layout'), [
            'elementType' => Entry::class,
            'elementId' => $item->id,
            'ownerId' => $ownerId,
            'fieldId' => $this->items->id,
            'siteId' => $item->siteId,
            'fields' => ['heading' => 'Changed'],
        ])->assertOk()->getContent();
    }

    /**
     * @param list<string> $handles
     */
    private function holdInIconBoxes(array $handles): void
    {
        $this->items = Fields::getFieldByHandle('iconBoxes');
        $this->items->setEntryTypes(array_map(static fn(string $handle) => EntryTypes::getEntryTypeByHandle($handle), $handles));
        self::assertTrue(Fields::saveField($this->items), implode(' ', $this->items->errors()->all()));
        $this->app->forgetInstance(OwnerTypes::class);
    }

    /**
     * Handles of the custom fields the edit form shows for an item.
     *
     * @return list<string>
     */
    private function shown(Entry $entry): array
    {
        $handles = [];

        foreach ($entry->getFieldLayout()->getTabs() as $tab) {
            foreach ($tab->getElements() as $layoutElement) {
                if ($layoutElement instanceof CustomField && $layoutElement->showInForm($entry)) {
                    $handles[] = $layoutElement->getField()->handle;
                }
            }
        }

        return $handles;
    }

    /**
     * A saved block of this type with one saved item, the item loaded as its editor loads it.
     *
     * @param array<string,string>|null $design null for a block without a Design field
     */
    private function itemOf(string $ownerType, ?array $design): Entry
    {
        $owner = new Entry();
        $owner->sectionId = $this->section->id;
        $owner->siteId = Sites::getPrimarySite()->id;
        $owner->typeId = EntryTypes::getEntryTypeByHandle($ownerType)->id;
        $owner->title = $ownerType;

        if ($design !== null) {
            $owner->setFieldValue('design', $design);
        }

        $owner->setFieldValue('iconBoxes', [
            'new1' => ['type' => 'blockRichItem', 'fields' => ['heading' => 'Hosting', 'meta' => 'from 39 €']],
        ]);
        self::assertTrue(Elements::saveElement($owner), implode(' ', $owner->errors()->all()));

        $item = Entry::find()->ownerId($owner->id)->fieldId($this->items->id)->status(null)->one();
        self::assertInstanceOf(Entry::class, $item);

        return $item;
    }

    private function meta(): CustomField
    {
        $element = EntryTypes::getEntryTypeByHandle('blockRichItem')->getFieldLayout()->getElementByUid(self::META_ELEMENT_UID);
        self::assertInstanceOf(CustomField::class, $element);

        return $element;
    }

    /**
     * The condition of a field placed on a type that no block holds.
     */
    private function sectionLayoutCondition(): EntryCondition
    {
        $layout = EntryTypes::getEntryTypeByHandle('blockSteps')->getFieldLayout();
        $condition = new EntryCondition();
        $condition->setFieldLayouts([$layout]);

        return $condition;
    }

    /**
     * The Owner → Variant rules a condition offers, by owner type UID.
     *
     * @return array<string,OwnerVariantConditionRule>
     */
    private function offeredRules(EntryCondition $condition): array
    {
        $rules = [];

        foreach ($condition->getSelectableConditionRules() as $rule) {
            if ($rule instanceof OwnerVariantConditionRule) {
                $rules[$rule->ownerType] = $rule;
            }
        }

        return $rules;
    }

    /**
     * The options the condition builder lists for a rule.
     *
     * @return list<array{value:string,label:string}>
     */
    private function offeredOptions(OwnerVariantConditionRule $rule): array
    {
        foreach ($rule->getUi()->nodes() as $node) {
            $control = method_exists($node, 'getControl') ? $node->getControl() : null;

            if ($control?->path() === 'values') {
                return array_map(
                    static fn(array $option) => ['value' => $option['value'], 'label' => $option['label']],
                    $control->props()['options'],
                );
            }
        }

        self::fail('The rule has no values input.');
    }

    private function cpUri(string $path): string
    {
        return '/' . Cms::config()->cpTrigger . '/' . $path;
    }

    /**
     * The item type and three blocks that hold it: an Icon box and a Pricing block with a
     * Design field, and Steps without one. The item's Meta gets its condition once the
     * blocks exist, as a project config apply would find them.
     */
    private function createSchema(): void
    {
        $design = new Design(['name' => 'Design', 'handle' => 'design']);
        self::assertTrue(Fields::saveField($design));

        $heading = new PlainText(['name' => 'Heading', 'handle' => 'heading']);
        $meta = new PlainText(['name' => 'Meta', 'handle' => 'meta']);
        self::assertTrue(Fields::saveField($heading));
        self::assertTrue(Fields::saveField($meta));

        $item = new EntryType(['name' => 'Rich item', 'handle' => 'blockRichItem', 'hasTitleField' => false, 'uid' => self::ITEM_UID]);
        $item->setFieldLayout($this->itemLayout($heading, $meta, null));
        self::assertTrue(EntryTypes::saveEntryType($item), implode(' ', $item->errors()->all()));

        $this->items = new Matrix(['name' => 'Icon boxes', 'handle' => 'iconBoxes']);
        $this->items->setEntryTypes([EntryTypes::getEntryTypeByHandle('blockRichItem')]);
        self::assertTrue(Fields::saveField($this->items));

        $owners = [];

        foreach ([
            ['Icon box', 'blockIconBox', self::ICON_BOX_UID, true],
            ['Pricing', 'blockPricing', self::PRICING_UID, true],
            ['Steps', 'blockSteps', null, false],
        ] as [$name, $handle, $uid, $withDesign]) {
            $type = new EntryType(array_filter(['name' => $name, 'handle' => $handle, 'uid' => $uid]));
            $type->getFieldLayout()->tab('Content', function(FieldLayoutTab $tab) use ($design, $withDesign) {
                if ($withDesign) {
                    $tab->add(CustomField::make($design));
                }

                $tab->add(CustomField::make($this->items));
            });
            self::assertTrue(EntryTypes::saveEntryType($type), implode(' ', $type->errors()->all()));
            $owners[] = EntryTypes::getEntryTypeByHandle($handle);
        }

        $item = EntryTypes::getEntryTypeByHandle('blockRichItem');
        $item->setFieldLayout($this->itemLayout($heading, $meta, [
            'class' => OwnerVariantConditionRule::class,
            'ownerType' => self::ICON_BOX_UID,
            'operator' => 'ni',
            'uid' => 'b0b6c8d2-5f3e-4a8e-9c1d-2e7f4a6b8c90',
            'values' => ['_default', 'inline'],
        ]));
        self::assertTrue(EntryTypes::saveEntryType($item), implode(' ', $item->errors()->all()));

        $this->section = new Section([
            'name' => 'Blocks',
            'handle' => 'blocks',
            'type' => SectionType::Channel,
            'siteSettings' => [new SectionSiteSettings(['siteId' => Sites::getPrimarySite()->id])],
            'entryTypes' => $owners,
        ]);
        self::assertTrue(Sections::saveSection($this->section));

        // The owner map is built once per request; this one made the types.
        $this->app->forgetInstance(OwnerTypes::class);
    }

    /**
     * @param array<string,mixed>|null $rule
     */
    private function itemLayout(PlainText $heading, PlainText $meta, ?array $rule, string $metaUid = self::META_ELEMENT_UID): \CraftCms\Cms\FieldLayout\FieldLayout
    {
        return Fields::createLayout([
            'type' => Entry::class,
            'tabs' => [[
                'name' => 'Content',
                'elements' => [
                    ['type' => CustomField::class, 'fieldUid' => $heading->uid],
                    ['type' => CustomField::class, 'fieldUid' => $meta->uid, 'uid' => $metaUid, 'elementCondition' => $rule === null ? null : [
                        'class' => EntryCondition::class,
                        'elementType' => Entry::class,
                        'fieldContext' => 'global',
                        'forQuery' => false,
                        'conditionRules' => ['operator' => 'and', 'rules' => [$rule]],
                    ]],
                ],
            ]],
        ]);
    }
}
