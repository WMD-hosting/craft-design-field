<?php
declare(strict_types=1);

namespace wmd\designfield\tests\feature;

use CraftCms\Cms\Element\ElementTypes;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\Artisan;
use wmd\designfield\services\Groups;
use wmd\designfield\services\Health;
use wmd\designfield\tests\fixtures\InstanceProfiledElement;
use wmd\designfield\tests\fixtures\ProfiledElement;

/**
 * A plugin's own element type names its profile (`designProfile()`), and the plugin's
 * checks and settings page know that profile as they know an entry type's.
 */
final class ElementProfilesTest extends PluginTestCase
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
        mkdir("$this->templates/_blocks/fixtureItem", 0777, true);

        self::$config = [
            'groups' => [
                'glow' => ['label' => 'Glow', 'options' => ['none' => '', 'soft' => 'shadow'], 'default' => 'none'],
            ],
            'profiles' => ['fixtureItem' => ['glow']],
            'templateCheck' => ['templates' => $this->templates, 'code' => []],
        ];

        $this->app->instance(Groups::class, new class() extends Groups {
            public function config(): array
            {
                return ElementProfilesTest::$config + parent::config();
            }
        });
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob("$this->templates/_blocks/fixtureItem/*") ?: []);
        rmdir("$this->templates/_blocks/fixtureItem");
        rmdir("$this->templates/_blocks");
        rmdir($this->templates);

        parent::tearDown();
    }

    public function testTheCheckKnowsTheProfileAPluginsElementTypeNames(): void
    {
        $this->register(ProfiledElement::class);

        self::assertSame([], $this->app->make(Health::class)->check());

        // The template check has nothing to fix either: the element has no templates of its own.
        self::assertSame(0, Artisan::call('design-field:check', ['--json' => true]), Artisan::output());
    }

    public function testAProfileNoElementTypeNamesIsStillReported(): void
    {
        $this->register(ProfiledElement::class);
        self::$config['profiles']['goneItem'] = ['glow'];

        self::assertSame(
            [['level' => Health::ERROR, 'message' => 'Profiles that match no entry type, Matrix entry type or plugin element type: goneItem']],
            $this->app->make(Health::class)->check(),
        );
    }

    public function testOnlyARegisteredTypeWithAStaticMethodNamesAProfile(): void
    {
        // Nothing registered, as with the plugin switched off; then a type whose
        // `designProfile()` needs an element.
        foreach ([[], [InstanceProfiledElement::class]] as $types) {
            $this->register(...$types);

            $findings = $this->app->make(Health::class)->check();
            self::assertSame([Health::ERROR], array_column($findings, 'level'));
            self::assertStringEndsWith(': fixtureItem', $findings[0]['message']);
        }
    }

    public function testTheTemplateCheckCoversAPluginsElement(): void
    {
        $this->register(ProfiledElement::class);
        file_put_contents("$this->templates/_blocks/fixtureItem/_default.twig", '{{ design.columns }}');

        $findings = $this->app->make(Health::class)->templates();

        self::assertSame(['Fixture item', 'Fixture item'], array_column($findings, 'block'));
        self::assertStringContainsString('“Glow” is offered on Fixture item, but no template reads it', $findings[0]['message']);
        self::assertStringContainsString('reads “columns”, which Fixture item does not offer', $findings[1]['message']);
    }

    public function testTheSettingsPageCallsThePluginsElementByItsName(): void
    {
        $this->register(ProfiledElement::class);

        self::assertSame(['Fixture item'], $this->previewedBlocks());
    }

    public function testAnEntryTypeOfTheSameHandleKeepsItsName(): void
    {
        $this->register(ProfiledElement::class);
        self::assertTrue(EntryTypes::saveEntryType(new EntryType(['name' => 'Entry of that handle', 'handle' => 'fixtureItem'])));
        file_put_contents("$this->templates/_blocks/fixtureItem/_default.twig", '{{ design.glow }}{{ design.columns }}');

        self::assertSame(['Entry of that handle'], $this->previewedBlocks());
        self::assertSame(['Entry of that handle'], array_column($this->app->make(Health::class)->templates(), 'block'));
    }

    // Helpers
    // =========================================================================

    /** @param class-string ...$types Registered as a plugin's `$elementTypes` are */
    private function register(string ...$types): void
    {
        $this->app->make(ElementTypes::class)->register(...$types);
    }

    /** @return list<string> The names in the Preview tab's block picker */
    private function previewedBlocks(): array
    {
        $this->actingAs(User::query()->findOrFail(1));

        $html = (string)$this->get('/admin/settings/plugins/design-field?tab=preview')->assertOk()->getContent();
        preg_match('#<script data-page="app" type="application/json">(.*?)</script>#s', $html, $m);

        foreach (json_decode($m[1] ?? 'null', false, flags: JSON_THROW_ON_ERROR)->props->ui->nodes as $node) {
            if (($node->control->component ?? null) === 'design-field:block-picker') {
                return array_column($node->control->props->options, 'label');
            }
        }

        self::fail('The Preview tab has no block picker.');
    }
}
