<?php
declare(strict_types=1);

namespace wmd\designfield\tests\feature;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use wmd\designfield\fields\Design;
use wmd\designfield\helpers\Registry;
use wmd\designfield\services\Groups;

/**
 * "Pick with preview" (`'_preview' => [option => address]` on a profile): a button over the
 * option opens the pick screen in a slideout, the element itself beside the option's choices;
 * Choose answers with the choice and the panel sets it. Nothing is saved there.
 */
final class PickWithPreviewTest extends PluginTestCase
{
    public const ADDRESS = '/preview/gallery?entry={element}&draft={draft}&layout={key}';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Control-panel pages are opened over HTTP, which needs a key for the session cookie.
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(Groups::class, new class() extends Groups {
            public function config(): array
            {
                return [
                    'groups' => [
                        'variant' => ['label' => 'Layout', 'input' => 'tiles', 'options' => ['_default' => ['label' => 'Grid'], 'masonry' => ['label' => 'Masonry']], 'default' => '_default'],
                        'tone' => ['label' => 'Tone', 'options' => ['light' => 'bg-white', 'dark' => 'bg-black'], 'default' => 'light'],
                    ],
                    'profiles' => [
                        'gallery' => ['_view' => 'panel', '_preview' => ['variant' => PickWithPreviewTest::ADDRESS], 'variant'],
                        'plain' => ['variant', 'tone'],
                    ],
                ] + parent::config();
            }
        });
    }

    public function testAProfileNamesThePreviewOfItsOwnOptionsOnly(): void
    {
        $registry = Registry::fromConfig([
            'groups' => ['variant' => ['options' => ['a' => '']], 'tone' => ['options' => ['b' => '']]],
            'profiles' => [
                'gallery' => ['_preview' => ['variant' => '/a?k={key}', 'tone' => '/b?k={key}'], 'variant'],
                '*' => ['_preview' => ['tone' => '/c?k={key}'], 'tone'],
            ],
        ], static fn() => []);

        self::assertSame(['variant' => '/a?k={key}'], $registry->previewsFor('gallery'), 'tone is not an option of the profile');
        self::assertSame(['tone' => '/c?k={key}'], $registry->previewsFor('elsewhere'));
        self::assertSame([], Registry::fromConfig(['groups' => ['tone' => ['options' => ['b' => '']]], 'profiles' => ['p' => ['tone']]], static fn() => [])->previewsFor('p'));
    }

    public function testAnAddressWithoutTheChoiceInItIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Design profile "gallery" sets `_preview` for "variant"');

        Registry::fromConfig(['groups' => ['variant' => ['options' => ['a' => '']]], 'profiles' => ['gallery' => ['_preview' => ['variant' => '/a'], 'variant']]], static fn() => []);
    }

    public function testAMapIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('it takes option handle => address');

        Registry::fromConfig(['groups' => ['variant' => ['options' => ['a' => '']]], 'profiles' => ['gallery' => ['_preview' => '/a?k={key}', 'variant']]], static fn() => []);
    }

    public function testTheButtonShowsOnASavedElementOnly(): void
    {
        $entry = $this->createEntry('gallery');
        $field = $entry->getFieldLayout()->getFieldByHandle('design');

        $props = $field->uiControl(new FieldContext('design', $entry->getFieldValue('design'), $entry))->props([]);
        self::assertSame([[
            'handle' => 'variant',
            'label' => 'Pick with preview',
            'title' => 'Layout',
            'params' => ['element' => $entry->id, 'site' => $entry->siteId, 'field' => 'design', 'option' => 'variant'],
        ]], $props['picks']);

        // A new element has no page to show yet.
        $new = new Entry(['sectionId' => $entry->sectionId, 'typeId' => $entry->typeId]);
        $props = $field->uiControl(new FieldContext('design', $field->normalizeValue([], $new), $new))->props([]);
        self::assertArrayNotHasKey('picks', $props);
    }

    public function testAProfileWithoutPreviewsHasNoButton(): void
    {
        $entry = $this->createEntry('plain');
        $field = $entry->getFieldLayout()->getFieldByHandle('design');
        $control = $field->uiControl(new FieldContext('design', $entry->getFieldValue('design'), $entry));

        self::assertArrayNotHasKey('picks', $control->props([]));
        self::assertNotSame('design-field:presets', $control->component(), 'no presets and no picks: core\'s own block');
    }

    public function testTheScreenShowsTheElementBesideTheChoices(): void
    {
        $entry = $this->createEntry('gallery', ['variant' => 'masonry']);
        $this->signIn();

        $html = (string)$this->get($this->screenUrl($entry))->assertOk()->getContent();
        self::assertSame(1, preg_match('#<script data-page="app" type="application/json">(.+?)</script>#s', $html, $page));
        $json = json_encode(json_decode($page[1], true, flags: JSON_THROW_ON_ERROR), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"component":"design-field:pick-frame"', $json);
        // The address is on the control panel's host, with the element in it and the choice left to the frame.
        self::assertMatchesRegularExpression('#"url":"/preview/gallery\\?entry=' . $entry->id . '&draft=&layout=\\{key\\}&siteToken=[^"]+"#', $json);
        self::assertStringContainsString('"variant":"masonry"', $json, 'the choice the element holds is picked');
        self::assertStringContainsString('"submitButtonLabel":"Choose"', $json);
        // The handle between the frame and the choices is named for screen readers.
        self::assertStringContainsString('"resize":"Drag to make the preview wider or narrower"', $json);
    }

    public function testChooseAnswersWithAChoiceTheOptionOffers(): void
    {
        $entry = $this->createEntry('gallery');
        $this->signIn();

        $this->postJson($this->screenUrl($entry), ['variant' => 'masonry'])->assertOk()->assertExactJson(['key' => 'masonry']);
        $this->postJson($this->screenUrl($entry), ['variant' => 'nope'])->assertStatus(422)->assertJsonPath('errors.variant.0', 'Pick one of the choices.');

        // Nothing was saved.
        self::assertSame('_default', Entry::find()->id($entry->id)->one()->getFieldValue('design')->get('variant')->keyOr(''));
    }

    public function testTheScreenIsForWhoeverMaySaveTheElement(): void
    {
        $entry = $this->createEntry('gallery');
        $this->signIn();

        // Someone who may open the control panel but not save this element.
        Gate::before(static fn($user, string $ability) => $ability === 'save' ? false : null);

        $this->get($this->screenUrl($entry))->assertForbidden();
        $this->postJson($this->screenUrl($entry), ['variant' => 'masonry'])->assertForbidden();
    }

    public function testAnOptionWithoutAPreviewOrAnUnknownElementIsNotFound(): void
    {
        $entry = $this->createEntry('gallery');
        $this->signIn();

        $this->get($this->screenUrl($entry, ['option' => 'tone']))->assertNotFound();
        $this->get($this->screenUrl($entry, ['element' => 999999]))->assertNotFound();
        $this->get($this->screenUrl($entry, ['field' => 'title']))->assertNotFound();
        $this->get($this->screenUrl($entry, ['draft' => 999999]))->assertNotFound();
    }

    // Private Methods
    // =========================================================================

    /**
     * @param array<string,string|int> $params
     */
    private function screenUrl(Entry $entry, array $params = []): string
    {
        return '/admin/design-field/pick?' . http_build_query($params + ['element' => $entry->id, 'site' => $entry->siteId, 'field' => 'design', 'option' => 'variant']);
    }

    private function signIn(): void
    {
        $this->actingAs(User::query()->where('admin', true)->firstOrFail(), Cms::config()->authGuard);
        $this->app->make('request')->setUserResolver(static fn(?string $guard = null) => auth()->guard($guard)->user());
    }

    /**
     * A saved entry with a Design field on the profile $profile.
     *
     * @param array<string,string> $design
     */
    private function createEntry(string $profile, array $design = []): Entry
    {
        $field = new Design(['name' => 'Design', 'handle' => 'design', 'profile' => $profile]);
        self::assertTrue(Fields::saveField($field));

        $type = new EntryType(['name' => 'Article', 'handle' => 'article']);
        $type->getFieldLayout()->tab('Content', static fn(FieldLayoutTab $tab) => $tab->add(CustomField::make($field)));
        self::assertTrue(EntryTypes::saveEntryType($type));

        $section = new Section([
            'name' => 'News',
            'handle' => 'news',
            'type' => SectionType::Channel,
            'siteSettings' => [new SectionSiteSettings(['siteId' => Sites::getPrimarySite()->id])],
            'entryTypes' => [$type],
        ]);
        self::assertTrue(Sections::saveSection($section));

        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $type->id;
        $entry->title = 'Workshop';
        $entry->setFieldValue('design', $design);
        self::assertTrue(Elements::saveElement($entry), implode(' ', $entry->errors()->all()));

        return $entry;
    }
}
