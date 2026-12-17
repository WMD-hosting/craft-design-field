<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\fields\conditions;

use CraftCms\Cms\Condition\BaseMultiSelectConditionRule;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\EntryTypes;
use Override;
use Throwable;
use wmd\designfield\fields\Design;

/**
 * "Owner: Icon box → Variant is not one of …": the layout of the block a nested entry sits in.
 *
 * An item of a block (a card of an Icon box) has no Design field of its own: the layout is
 * chosen on the block that owns it. A field layout element's "Show when" with this rule shows
 * an item's field only for the owner's layouts that print it, so the item's slideout lists
 * what the chosen layout reads and nothing else.
 *
 * Each rule names one owner entry type (`ownerType`, its UID) and tests only owners of that
 * type. It passes, so the field shows, for an owner of another type, an entry without an
 * owner, an owner that cannot be loaded and an owner without a variant. Write it as "is not
 * one of" the layouts that do not read the field: a layout the list does not know (a site's
 * own, or one added later) then shows the field.
 *
 * Craft tests it against the owner as stored, the owner's draft included: an item opened
 * from its block's editor gets the draft that editor has just saved, and the item's form
 * asks again each time it refreshes.
 *
 * @author WMD
 * @since 2.0.0
 */
class OwnerVariantConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    // Public Properties
    // =========================================================================

    /**
     * UID of the entry type of the owners this rule tests.
     */
    public string $ownerType = '';

    // Public Static Methods
    // =========================================================================

    #[Override]
    public static function isSelectableForCondition(ConditionInterface $condition): bool
    {
        return $condition instanceof EntryCondition;
    }

    /**
     * The variant an element's Design field holds: the first Design field of its layout with
     * one, null when it has none.
     *
     * @param ElementInterface $element
     * @return string|null
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function variantOf(ElementInterface $element): ?string
    {
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof Design && ($key = DesignVariantConditionRule::variantKey($element->getFieldValue($field->handle))) !== null) {
                return $key;
            }
        }

        return null;
    }

    // Public Methods
    // =========================================================================

    public function getLabel(): string
    {
        $name = $this->ownerEntryType()?->name;

        return ($name !== null ? "Owner: $name" : 'Owner') . ' → Variant';
    }

    #[Override]
    public function getConfig(): array
    {
        return array_merge(parent::getConfig(), [
            'ownerType' => $this->ownerType,
        ]);
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'ownerType' => ['string'],
        ]);
    }

    public function matchElement(ElementInterface $element): bool
    {
        if (!$element instanceof NestedElementInterface) {
            return true;
        }

        try {
            $owner = $element->getOwner();

            if (!$owner instanceof Entry || $owner->getType()->uid !== $this->ownerType) {
                return true;
            }

            $variant = self::variantOf($owner);
        } catch (Throwable $e) {
            report($e);

            return true;
        }

        return $variant === null || $this->matchValue($variant);
    }

    // Protected Methods
    // =========================================================================

    /**
     * The variants of the owner type's Design fields, in panel order.
     *
     * @return list<array{value:string,label:string}>
     */
    #[Override]
    protected function options(): array
    {
        $sets = [];

        foreach ($this->ownerEntryType()?->getFieldLayout()->getCustomFields() ?? [] as $field) {
            if ($field instanceof Design) {
                array_push($sets, ...$field->optionSets());
            }
        }

        return DesignVariantConditionRule::variantOptions($sets);
    }

    // Private Methods
    // =========================================================================

    private function ownerEntryType(): ?EntryType
    {
        return $this->ownerType !== '' ? EntryTypes::getEntryTypeByUid($this->ownerType) : null;
    }
}
