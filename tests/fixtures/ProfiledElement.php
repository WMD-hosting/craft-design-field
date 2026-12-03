<?php
declare(strict_types=1);

namespace wmd\designfield\tests\fixtures;

use CraftCms\Cms\Element\Element;

/**
 * A plugin's own element type that names its Design profile, as a menu item does:
 * its layout is fetched by type and no entry type provides it.
 */
final class ProfiledElement extends Element
{
    public static function displayName(): string
    {
        return 'Fixture item';
    }

    public static function designProfile(): string
    {
        return 'fixtureItem';
    }
}
