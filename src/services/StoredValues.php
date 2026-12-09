<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\services;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Enums\ElementCapability;
use CraftCms\Cms\Field\Fields;
use Generator;
use Throwable;
use wmd\designfield\fields\Design;
use wmd\designfield\models\DesignValue;

/**
 * Reads every stored Design value, for the check of choices that are gone and for the
 * rename command.
 *
 * Every field layout with a Design field is read, so entries, nested entries and a
 * plugin's own elements alike, on each of their sites (a key one site stores and the
 * others do not is still found) and with their drafts, which an editor will publish.
 * Revisions are history and are left out. It reads every element, so it runs in the
 * console only: a page load asks {@see Usage::counts()}, which is kept for a day.
 *
 * @author WMD
 * @since 2.0.0
 */
class StoredValues
{
    public function __construct(
        private readonly Fields $fields,
    ) {
    }

    // Public Methods
    // =========================================================================

    /**
     * @return Generator<int,array{element:ElementInterface,handle:string,value:DesignValue,block:string}> One per element, site and Design field
     *
     * @author WMD
     * @since 2.0.0
     */
    public function each(): Generator
    {
        foreach ($this->fields->getAllLayouts() as $layout) {
            $handles = [];

            foreach ($layout->getCustomFields() as $field) {
                if ($field instanceof Design) {
                    $handles[] = $field->handle;
                }
            }

            $class = $layout->type;

            if ($handles === [] || !isset($layout->id) || !is_string($class) || !is_subclass_of($class, ElementInterface::class)) {
                continue;
            }

            $query = $class::find()->status(null)->site('*')->where('elements.fieldLayoutId', $layout->id);

            if (ElementCapability::Drafts->supportedBy($class)) {
                $query->drafts(null)->provisionalDrafts(null);
            }

            foreach ($query->cursor() as $element) {
                foreach ($handles as $handle) {
                    // An element that cannot load its value (an orphaned nested entry)
                    // says nothing about what is stored.
                    try {
                        $value = $element->getFieldValue($handle);
                    } catch (Throwable) {
                        continue;
                    }

                    if ($value instanceof DesignValue) {
                        yield ['element' => $element, 'handle' => $handle, 'value' => $value, 'block' => self::blockName($element)];
                    }
                }
            }
        }
    }

    /**
     * What a person calls the element: its entry type's name, else its element type's.
     *
     * @param ElementInterface $element
     * @return string
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function blockName(ElementInterface $element): string
    {
        try {
            $name = method_exists($element, 'getType') ? ($element->getType()->name ?? null) : null;
        } catch (Throwable) {
            $name = null;
        }

        return is_string($name) && $name !== '' ? $name : $element::displayName();
    }
}
