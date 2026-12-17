<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\services;

use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\EntryTypes;
use wmd\designfield\fields\conditions\OwnerVariantConditionRule;
use wmd\designfield\fields\Design;

/**
 * Which entry types with a Design field can own entries of which types: the owners an
 * "Owner → Variant" rule is offered for.
 *
 * Scoped: a long-running worker builds the map again for each request or job.
 *
 * @author WMD
 * @since 2.0.0
 */
class OwnerTypes
{
    // Private Properties
    // =========================================================================

    /**
     * @var array<string,list<string>>|null Entry type UID => UIDs of the types with a Design field that can own it
     */
    private ?array $owners = null;

    /**
     * @var list<string> UIDs of every type with a Design field and a field of nested entries
     */
    private array $all = [];

    /**
     * @var array<string,bool> Entry type UID => whether its stored config holds an owner rule
     */
    private array $stored = [];

    // Public Methods
    // =========================================================================

    /**
     * The rule types a condition offers: one "Owner → Variant" per owner type of the entry
     * types the condition's layouts belong to. A layout whose type cannot be told (the layout
     * designer's copy of a new one) is offered every owner type.
     *
     * Craft refuses a stored rule whose class its condition does not offer, and the form
     * that shows the field fails with it. A type that no block holds any more, with a rule
     * left in its layout, is offered the class with no owner: the rule then passes for
     * every entry until someone removes it.
     *
     * @param ElementConditionInterface $condition
     * @return list<array{class:string,ownerType:string}>
     *
     * @author WMD
     * @since 2.0.0
     */
    public function ruleTypesFor(ElementConditionInterface $condition): array
    {
        $owners = [];
        $storesRule = false;

        foreach ($condition->getFieldLayouts() as $layout) {
            $type = $this->typeOf($layout);

            if ($type === null) {
                array_push($owners, ...$this->allOwners());
                continue;
            }

            $found = $this->ownersOf($type->uid);
            array_push($owners, ...$found);
            $storesRule = $storesRule || ($found === [] && $this->storesRule($type->uid));
        }

        $types = array_map(
            static fn(string $uid) => ['class' => OwnerVariantConditionRule::class, 'ownerType' => $uid],
            array_values(array_unique($owners)),
        );

        return $types === [] && $storesRule ? [['class' => OwnerVariantConditionRule::class]] : $types;
    }

    /**
     * UIDs of the types with a Design field whose fields of nested entries take this type.
     *
     * @param string $typeUid
     * @return list<string>
     *
     * @author WMD
     * @since 2.0.0
     */
    public function ownersOf(string $typeUid): array
    {
        $this->build();

        return $this->owners[$typeUid] ?? [];
    }

    /**
     * UIDs of every type with a Design field and a field of nested entries.
     *
     * @return list<string>
     *
     * @author WMD
     * @since 2.0.0
     */
    public function allOwners(): array
    {
        $this->build();

        return $this->all;
    }

    // Private Methods
    // =========================================================================

    /**
     * Whether an entry type's stored config holds an "Owner → Variant" rule anywhere. Read
     * from the config, not the layout: loading the layout's conditions would check the rule
     * again.
     */
    private function storesRule(string $typeUid): bool
    {
        return $this->stored[$typeUid] ??= self::holdsRule(app(ProjectConfig::class)->get("entryTypes.$typeUid"));
    }

    private static function holdsRule(mixed $config): bool
    {
        if (!is_array($config)) {
            return false;
        }

        if (($config['class'] ?? null) === OwnerVariantConditionRule::class) {
            return true;
        }

        return array_any($config, static fn($value) => self::holdsRule($value));
    }

    private function build(): void
    {
        if ($this->owners !== null) {
            return;
        }

        $this->owners = [];

        foreach (EntryTypes::getAllEntryTypes() as $type) {
            $fields = $type->getFieldLayout()->getCustomFields();

            if (!array_any($fields, static fn($field) => $field instanceof Design)) {
                continue;
            }

            $holds = false;

            foreach ($fields as $field) {
                if (!method_exists($field, 'getEntryTypes')) {
                    continue;
                }

                $holds = true;

                foreach ($field->getEntryTypes() as $item) {
                    if (!in_array($type->uid, $this->owners[$item->uid] ?? [], true)) {
                        $this->owners[$item->uid][] = $type->uid;
                    }
                }
            }

            if ($holds) {
                $this->all[] = $type->uid;
            }
        }
    }

    /**
     * The entry type a layout belongs to. The layout designer and its condition builder work on
     * a copy that names no type, so the type is then found by a layout element's UID, which the
     * copy keeps.
     */
    private function typeOf(FieldLayout $layout): ?EntryType
    {
        if ($layout->provider instanceof EntryType) {
            return $layout->provider;
        }

        foreach ($layout->getTabs() as $tab) {
            foreach ($tab->getElements() as $element) {
                if (!isset($element->uid)) {
                    continue;
                }

                $type = EntryTypes::getAllEntryTypes()
                    ->first(static fn(EntryType $type) => $type->getFieldLayout()->getElementByUid($element->uid) !== null);

                if ($type !== null) {
                    return $type;
                }
            }
        }

        return null;
    }
}
