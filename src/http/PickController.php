<?php
/**
 * @link https://wmd.hr/
 * @copyright Copyright (c) WMD d.o.o.
 * @license MIT
 */

namespace wmd\designfield\http;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Ui\Enums\FieldWidth;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group as GroupNode;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Http\Request;
use wmd\designfield\fields\Design;
use wmd\designfield\helpers\Translations;
use wmd\designfield\models\DesignValue;
use wmd\designfield\models\Group;
use wmd\designfield\services\Groups;
use wmd\designfield\web\controls\PickFrame;
use wmd\designfield\web\OptionControls;

use function CraftCms\Cms\currentUserElement;

/**
 * "Pick with preview": the screen a Design panel opens in a slideout for an option whose
 * profile gives it a preview page (`'_preview' => [handle => address]`). Beside the option's
 * own choices it shows the element itself, through that page, in the choice clicked; each
 * click only loads the page again, nothing is saved. **Choose** answers with the choice,
 * which the panel sets as it sets a preset, so the form saves it as any other change; Cancel
 * and Esc leave the panel as it was.
 *
 * The screen reads the element as the form holds it (its draft, on its site) and offers the
 * options the panel offers, after DefinePanelGroups. It is for whoever may save the element:
 * editors, not only admins.
 *
 * @author WMD
 * @since 2.0.0
 */
class PickController
{
    // Const Properties
    // =========================================================================

    /** Where the screen is, in the control panel. */
    public const PATH = 'design-field/pick';

    /** The screen's control that holds no choice: the frame. */
    private const FRAME = '_frame';

    public function __construct(
        private readonly Groups $groups,
    ) {
    }

    // Public Methods
    // =========================================================================

    /**
     * The screen, with the choice the panel holds now (`value`) picked.
     *
     * @param Request $request
     * @return CpScreenResponse
     *
     * @author WMD
     * @since 2.0.0
     */
    public function screen(Request $request): CpScreenResponse
    {
        [$element, $group, $address, $params] = $this->context($request);
        $value = $request->query('value');
        $selected = is_string($value) && array_key_exists($value, $group->options) ? $value : $this->current($element, $params['field'], $group);
        $shown = array_values(Translations::groups([$group->handle => $group]))[0];

        // The option's own control, as the panel draws it; the title names it. It asks the server
        // for nothing on a click: only the frame follows it.
        $choices = Field::make($shown->label, OptionControls::control($shown, $selected)->reactive(false))
            ->labelSrOnly()
            ->instructions($shown->instructions !== '' ? $shown->instructions : null)
            ->width(FieldWidth::Third);

        $ui = Ui::make([
            GroupNode::make('design-pick', [
                Field::make(Translations::own('Preview'), PickFrame::make(self::FRAME)->frame($this->frameUrl($address, $element), $group->handle, Translations::own('Preview'))->resize(Translations::own('Drag to make the preview wider or narrower')))
                    ->labelSrOnly()
                    ->width(FieldWidth::TwoThirds),
                $choices,
            ]),
        ]);

        return new CpScreenResponse()
            ->title($shown->label)
            ->submitButtonLabel(Translations::own('Choose'))
            ->ui($ui, new UiContext(values: [$group->handle => $selected]), [
                'submit' => ['method' => 'post', 'url' => Url::cpUrl(self::PATH, $params)],
                // Choose only answers with the choice: "Save and continue editing" would have nothing to keep open.
                'defaultFormActions' => [],
            ]);
    }

    /**
     * Choose: the choice the screen holds, checked against the options the panel offers.
     * Nothing is saved; the panel sets it and the form saves it.
     *
     * @param Request $request
     * @return JsonResponse `{key}`, or 422 with the option's error
     *
     * @author WMD
     * @since 2.0.0
     */
    public function choose(Request $request): JsonResponse
    {
        [, $group] = $this->context($request);
        $key = $request->input($group->handle);

        if (!is_scalar($key) || !array_key_exists((string)$key, $group->options)) {
            return new JsonResponse(['errors' => [$group->handle => [Translations::own('Pick one of the choices.')]]], 422);
        }

        return new JsonResponse(['key' => (string)$key]);
    }

    // Private Methods
    // =========================================================================

    /**
     * The element as the form holds it, the option to pick, its preview address and the
     * screen's parameters; 404 for anything the panel would not offer, 403 for someone who
     * may not save the element.
     *
     * @param Request $request
     * @return array{0:ElementInterface,1:Group,2:string,3:array{element:int,draft?:int,site:int,field:string,option:string}}
     */
    private function context(Request $request): array
    {
        $id = self::id($request->query('element'));
        $draftId = self::id($request->query('draft'));
        $siteId = self::id($request->query('site'));
        $handle = $request->query('field');
        $option = $request->query('option');

        abort_if($id === null || $siteId === null || !is_string($handle) || !is_string($option), 404);

        $class = Elements::getElementTypeById($id);
        abort_if($class === null, 404);

        $query = $class::find()->siteId($siteId)->status(null);
        // The form's own draft, its provisional one (unsaved changes) included.
        $element = ($draftId !== null ? $query->draftId($draftId)->provisionalDrafts(null) : $query->id($id))->one();
        abort_unless($element instanceof ElementInterface && $element->getCanonicalId() === $id, 404);

        $user = currentUserElement();
        abort_unless($user !== null && $element->canSave($user), 403);

        $field = $element->getFieldLayout()?->getFieldByHandle($handle);
        abort_unless($field instanceof Design, 404);

        $value = $element->getFieldValue($handle);
        abort_unless($value instanceof DesignValue, 404);

        [$groups, $hidden] = $field->panelGroups($element, $value);
        $address = $this->groups->safeRegistry()->previewsFor($field->profilesFor($element))[$option] ?? null;
        $group = $groups[$option] ?? null;
        abort_unless($address !== null && $group instanceof Group && !in_array($option, $hidden, true), 404);

        return [$element, $group, $address, array_filter([
            'element' => $id,
            'draft' => $draftId,
            'site' => $siteId,
            'field' => $handle,
            'option' => $option,
        ], static fn($param) => $param !== null)];
    }

    /**
     * The choice the element holds for the option, else the option's default.
     */
    private function current(ElementInterface $element, string $field, Group $group): string
    {
        $value = $element->getFieldValue($field);
        $key = $value instanceof DesignValue ? ($value->keys()[$group->handle] ?? null) : null;

        return $key !== null && array_key_exists($key, $group->options) ? (string)$key : (string)$group->default;
    }

    /**
     * The preview page for the element: the address with `{element}`, `{draft}` and `{site}`
     * filled in and `{key}` left for the frame. A path is loaded on the control panel's own
     * host, with the element's site named in Craft's site token: a site on another host gets
     * no control panel session, and the page is for signed-in editors only.
     */
    private function frameUrl(string $address, ElementInterface $element): string
    {
        $url = strtr($address, [
            '{element}' => rawurlencode((string)$element->getCanonicalId()),
            '{draft}' => rawurlencode((string)($element->draftId ?? '')),
            '{site}' => rawurlencode((string)$element->siteId),
        ]);

        if (Url::isAbsoluteUrl($url) || Url::isProtocolRelativeUrl($url)) {
            return $url;
        }

        $token = Crypt::encrypt($element->siteId . ':' . time());

        return '/' . ltrim($url, '/') . (str_contains($url, '?') ? '&' : '?') . http_build_query([Cms::config()->routing->siteToken => $token]);
    }

    /**
     * A positive id from a query parameter, else null.
     */
    private static function id(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1 ? (int)$value : null;
    }
}
