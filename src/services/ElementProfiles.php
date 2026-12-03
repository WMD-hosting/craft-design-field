<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\services;

use CraftCms\Cms\Element\Elements;
use ReflectionMethod;

/**
 * The profiles plugins' own element types name. Such a type (a menu item) has no entry
 * type to match a profile by: it names one with a public static `designProfile(): string`.
 *
 * @author WMD
 * @since 2.0.0
 */
class ElementProfiles
{
    public function __construct(
        private readonly Elements $elements,
    ) {
    }

    // Public Methods
    // =========================================================================

    /**
     * The profile an element type names with a public static `designProfile()`, null
     * when it has no such method or names none.
     *
     * Asked by reflection: `is_callable()` is true for any method of a Craft element
     * class, whose `__callStatic()` hands it to the element query.
     *
     * @param ?string $type An element type's class
     * @return ?string
     *
     * @author WMD
     * @since 2.0.0
     */
    public static function of(?string $type): ?string
    {
        if ($type === null || !method_exists($type, 'designProfile')) {
            return null;
        }

        $method = new ReflectionMethod($type, 'designProfile');

        if (!$method->isStatic() || !$method->isPublic() || $method->isAbstract() || $method->getNumberOfRequiredParameters() > 0) {
            return null;
        }

        $profile = $method->invoke(null);

        return is_string($profile) && $profile !== '' ? $profile : null;
    }

    /**
     * Every profile an element type of this install names, with that type's name: only
     * types that are registered, so not those of a plugin that is switched off.
     *
     * @return array<string,string> Profile name => the element type's display name
     *
     * @author WMD
     * @since 2.0.0
     */
    public function names(): array
    {
        $names = [];

        foreach ($this->elements->getAllElementTypes() as $type) {
            $profile = self::of($type);

            if ($profile !== null) {
                $names[$profile] ??= $type::displayName();
            }
        }

        return $names;
    }
}
