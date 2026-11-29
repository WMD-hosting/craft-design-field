<?php
declare(strict_types=1);

namespace wmd\designfield\tests\fixtures;

use CraftCms\Cms\Element\Element;

/**
 * An element type whose `designProfile()` is no static method: the field cannot
 * ask it without an element, so it is not read as a profile.
 */
final class InstanceProfiledElement extends Element
{
    public function designProfile(): string
    {
        return 'fixtureItem';
    }
}
