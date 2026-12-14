<?php
declare(strict_types=1);

namespace wmd\designfield\tests\feature;

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use wmd\designfield\fields\Design;
use wmd\designfield\services\Groups;

/**
 * `'_loneLabel' => 'hidden'`: a panel that shows one option leaves out that option's label,
 * where the field around it already names it, and screen readers still read it.
 */
final class LoneLabelTest extends PluginTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(Groups::class, new class() extends Groups {
            public function config(): array
            {
                return [
                    'groups' => [
                        'tone' => ['label' => 'Tone', 'options' => ['light' => 'bg-white', 'dark' => 'bg-black'], 'default' => 'light'],
                        'shade' => ['label' => 'Shade', 'options' => ['soft' => 'opacity-50', 'full' => 'opacity-100'], 'showIf' => ['tone' => ['dark']]],
                        'variant' => ['label' => 'Layout', 'input' => 'tiles', 'options' => ['_default' => ['label' => 'Grid'], 'masonry' => ['label' => 'Masonry']]],
                    ],
                    'profiles' => [
                        'gallery' => ['_view' => 'panel', '_loneLabel' => 'hidden', 'variant'],
                        'quote' => ['_loneLabel' => 'hidden', 'tone', 'shade'],
                        'labelled' => ['_loneLabel' => 'shown', 'variant'],
                        'plain' => ['variant'],
                    ],
                ] + parent::config();
            }
        });
    }

    public function testTheOneOptionOfAPanelKeepsItsLabelForScreenReadersOnly(): void
    {
        $field = $this->fields('gallery')['variant'];

        self::assertSame('Layout', $field->props()['label'], 'the label stays: it names the tiles');
        self::assertTrue($field->props()['labelSrOnly']);
    }

    public function testTheControlPanelGetsTheHiddenLabel(): void
    {
        $design = new Design(['handle' => 'design', 'profile' => 'gallery']);
        $value = $design->normalizeValue([], null);
        $ui = $design->uiControl(new FieldContext('design', $value, new Entry(['id' => 7])))->nestedUis([])[0]['ui'];

        $payload = $this->app->make(UiResolver::class)->resolve($ui, new UiContext(namespace: 'design', values: $value->keys()));
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"label":"Layout"', $json);
        self::assertStringContainsString('"labelSrOnly":true', $json);
    }

    public function testTwoOptionsShownKeepTheirLabels(): void
    {
        $fields = $this->fields('quote', ['tone' => 'dark']);

        self::assertTrue($fields['shade']->isVisible());
        self::assertNull($fields['tone']->props()['labelSrOnly'] ?? null);
        self::assertNull($fields['shade']->props()['labelSrOnly'] ?? null);
    }

    public function testAnOptionThatWaitsForAnotherChoiceDoesNotCount(): void
    {
        // Shade shows for a dark tone only: with a light one the panel shows Tone alone.
        $fields = $this->fields('quote', ['tone' => 'light']);

        self::assertFalse($fields['shade']->isVisible());
        self::assertTrue($fields['tone']->props()['labelSrOnly']);
        self::assertNull($fields['shade']->props()['labelSrOnly'] ?? null);
    }

    public function testWithoutTheSettingTheLabelShows(): void
    {
        self::assertNull($this->fields('labelled')['variant']->props()['labelSrOnly'] ?? null);
        self::assertNull($this->fields('plain')['variant']->props()['labelSrOnly'] ?? null);
    }

    /**
     * The panel's option fields for a profile, by option handle.
     *
     * @param string $profile
     * @param array<string,string> $values
     * @return array<string,Field>
     */
    private function fields(string $profile, array $values = []): array
    {
        $design = new Design(['handle' => 'design', 'profile' => $profile, 'viewMode' => Design::VIEW_PANEL, 'optionLayout' => Design::LAYOUT_INLINE]);
        $nodes = $design->uiControl(new FieldContext('design', $design->normalizeValue($values, null), new Entry(['id' => 7])))->nestedUis([])[0]['ui']->nodes();
        $fields = [];

        foreach ($nodes as $node) {
            self::assertInstanceOf(Field::class, $node);
            $fields[$node->getControl()->path()] = $node;
        }

        return $fields;
    }
}
