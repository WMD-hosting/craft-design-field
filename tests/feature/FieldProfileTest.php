<?php
declare(strict_types=1);

namespace wmd\designfield\tests\feature;

use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\Support\Facades\Fields;
use wmd\designfield\fields\Design;
use wmd\designfield\services\Groups;
use wmd\designfield\services\Health;

/**
 * A profile chosen in a Design field's settings is in use, even when no entry type,
 * Matrix entry type or plugin element type matches its name.
 */
final class FieldProfileTest extends PluginTestCase
{
    /** @var array<string,mixed> What the config file holds in a test */
    public static array $config = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::$config = [
            'groups' => [
                'glow' => ['label' => 'Glow', 'options' => ['none' => '', 'soft' => 'shadow'], 'default' => 'none'],
            ],
            'profiles' => ['newsGallery' => ['glow']],
            'templateCheck' => ['templates' => sys_get_temp_dir() . '/design-field-none', 'code' => []],
        ];

        $this->app->instance(Groups::class, new class() extends Groups {
            public function config(): array
            {
                return FieldProfileTest::$config + parent::config();
            }
        });
    }

    public function testAProfileOnlyAFieldSettingUsesIsKnown(): void
    {
        self::assertTrue(Fields::saveField(new Design(['name' => 'Gallery layout', 'handle' => 'galleryLayout', 'profile' => 'newsGallery'])));

        self::assertSame([], $this->app->make(Health::class)->check());
    }

    public function testAProfileNothingUsesIsStillReported(): void
    {
        self::assertTrue(Fields::saveField(new Design(['name' => 'Gallery layout', 'handle' => 'galleryLayout'])));

        self::assertSame(
            [['level' => Health::ERROR, 'message' => 'Profiles that match no entry type, Matrix entry type or plugin element type: newsGallery']],
            $this->app->make(Health::class)->check(),
        );
    }
}
