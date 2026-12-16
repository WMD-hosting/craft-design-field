<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\web\controls;

use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\Controls\Control;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use Override;

/**
 * The element itself in a frame, beside the choices of the pick screen ({@see \wmd\designfield\http\PickController}):
 * the Vue component `design-field:pick-frame` (resources/js/PickFrameControl.vue) loads the
 * preview page with the choice the screen's option control holds, again after each click,
 * as wide as a desktop, tablet or phone and scaled down to fit. It holds no value of its own.
 *
 * @author WMD
 * @since 2.0.0
 */
class PickFrame extends Control
{
    // Properties
    // =========================================================================

    private string $url = '';

    private string $option = '';

    private string $title = '';

    private string $resize = '';

    // Public Methods
    // =========================================================================

    /**
     * The preview page with `{key}` where the choice goes, the handle of the option whose
     * choice it shows (the path of the screen's option control), and the frame's name for
     * screen readers.
     *
     * @param string $url
     * @param string $option
     * @param string $title
     * @return static
     *
     * @author WMD
     * @since 2.0.0
     */
    public function frame(string $url, string $option, string $title): static
    {
        $this->url = $url;
        $this->option = $option;
        $this->title = $title;

        return $this;
    }

    /**
     * The name and tooltip of the handle that drags the line between the frame and the choices.
     *
     * @param string $label
     * @return static
     *
     * @author WMD
     * @since 2.0.0
     */
    public function resize(string $label): static
    {
        $this->resize = $label;

        return $this;
    }

    #[Override]
    public function component(): string
    {
        return 'design-field:pick-frame';
    }

    #[Override]
    public function props(mixed $value = null): array
    {
        return ['url' => $this->url, 'option' => $this->option, 'title' => $this->title, 'resize' => $this->resize];
    }

    #[Override]
    public function inputSchema(): array
    {
        return ['type' => 'null'];
    }

    /**
     * Nothing outside Vue: the frame needs the screen's script.
     */
    #[Override]
    public static function renderHtml(ControlPayload $control, mixed $value, array $attributes, UiHtmlRenderer $renderer): string
    {
        return '';
    }
}
