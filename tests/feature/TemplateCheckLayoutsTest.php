<?php
declare(strict_types=1);

namespace wmd\designfield\tests\feature;

use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\Support\Facades\EntryTypes;
use Illuminate\Support\Facades\Artisan;
use wmd\designfield\services\Groups;
use wmd\designfield\services\Health;

/**
 * `templateCheck.layouts`: a block that draws its layouts outside its own folder (a header
 * element whose layouts are `_atoms/header-element/nav--{layout}.twig`) says where, and the
 * check finds those files instead of reporting the layouts as having none.
 */
final class TemplateCheckLayoutsTest extends PluginTestCase
{
    /** @var array<string,mixed> What the config file holds in a test */
    public static array $config = [];

    private string $templates;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->templates = sys_get_temp_dir() . '/design-field-' . bin2hex(random_bytes(6));
        mkdir("$this->templates/_blocks/headerNav", 0777, true);
        mkdir("$this->templates/_atoms/header-element", 0777, true);
        file_put_contents("$this->templates/_blocks/headerNav/_default.twig", "{{ design.variant }}{% include '_atoms/header-element/' ~ type ignore missing %}");
        file_put_contents("$this->templates/_atoms/header-element/nav--mega.twig", 'mega');

        self::$config = [
            'profiles' => ['headerNav' => ['variant' => [
                'label' => 'Layout',
                'options' => ['_default' => '', 'mega' => '', 'panel' => ''],
                'default' => '_default',
            ]]],
            'templateCheck' => ['templates' => $this->templates, 'code' => []],
        ];

        $this->app->instance(Groups::class, new class() extends Groups {
            public function config(): array
            {
                return TemplateCheckLayoutsTest::$config + parent::config();
            }
        });

        self::assertTrue(EntryTypes::saveEntryType(new EntryType(['name' => 'Nav', 'handle' => 'headerNav'])));
    }

    protected function tearDown(): void
    {
        foreach (['_blocks/headerNav', '_atoms/header-element'] as $dir) {
            array_map(unlink(...), glob("$this->templates/$dir/*") ?: []);
            rmdir("$this->templates/$dir");
        }
        rmdir("$this->templates/_blocks");
        rmdir("$this->templates/_atoms");
        rmdir($this->templates);

        parent::tearDown();
    }

    public function testWithoutTheSettingOnlyTheBlockFolderCounts(): void
    {
        self::assertSame(
            ['Nav: layout “mega” has no template file, so it renders the default layout.', 'Nav: layout “panel” has no template file, so it renders the default layout.'],
            array_column($this->app->make(Health::class)->templates(), 'message'),
        );
    }

    public function testTheSettingNamesWhereTheLayoutsAreDrawn(): void
    {
        self::$config['templateCheck']['layouts'] = ['headerNav' => '_atoms/header-element/nav--{layout}'];

        self::assertSame(
            ['Nav: layout “panel” has no template file, so it renders the default layout.'],
            array_column($this->app->make(Health::class)->templates(), 'message'),
            'mega is drawn there; panel has no file there either',
        );
        self::assertSame(1, Artisan::call('design-field:check'), Artisan::output());

        file_put_contents("$this->templates/_atoms/header-element/nav--panel.twig", 'panel');

        self::assertSame([], $this->app->make(Health::class)->templates());
        self::assertSame(0, Artisan::call('design-field:check'), Artisan::output());
    }
}
