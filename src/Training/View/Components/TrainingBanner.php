<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training\View\Components;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\Component;
use Unified\SsoClient\Training\TrainingAccounts;
use Unified\SsoClient\Training\TrainingSwitch;

/**
 * `<x-unified-training-banner />`: a strip that marks a training account, for
 * the company selected in this session (or the one passed as `:company`),
 * drawn where the app puts it. Renders nothing for every other company.
 *
 * Since DEV-423 `<x-unified-assistant />` draws the same banner at the top of
 * every page by itself, so apps need not mount this one. An app that does
 * gets one banner per page, never two: whichever of the two renders first
 * draws it and the other stays empty for that request.
 */
class TrainingBanner extends Component
{
    /** Request attribute set once a banner has been drawn on this page. */
    public const DRAWN = 'unified_training_banner_drawn';

    public function __construct(public Model|int|string|null $company = null) {}

    public function render(): View|string
    {
        $data = self::claim($this->company, top: false);

        return $data === null ? '' : view('sso::components.training-banner', $data);
    }

    /**
     * The view data for the banner, or null when there is nothing to draw:
     * not a training account, an app that never shows it, or a banner already
     * drawn on this page. Marks the page as drawn.
     *
     * @return array{text: string, liveUrl: ?string, liveLabel: string, top: bool, nonce: ?string}|null
     */
    public static function claim(Model|int|string|null $company, bool $top): ?array
    {
        try {
            $request = app()->bound('request') ? request() : null;

            if ($request?->attributes->get(self::DRAWN) === true) {
                return null;
            }

            $state = TrainingSwitch::for(Auth::user(), $company ?? TrainingAccounts::sessionCompanyId());
            $text = $state->bannerText();

            if ($text === null) {
                return null;
            }

            $request?->attributes->set(self::DRAWN, true);

            return [
                'text' => $text,
                'liveUrl' => $state->live['url'] ?? null,
                'liveLabel' => TrainingSwitch::LIVE_LABEL,
                'top' => $top,
                'nonce' => Vite::cspNonce(),
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
