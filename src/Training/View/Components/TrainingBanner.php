<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training\View\Components;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\View\Component;
use Unified\SsoClient\Training\TrainingBanner as BannerText;

/**
 * `<x-unified-training-banner />`: a strip that marks a training account, for
 * the company selected in this session (or the one passed as `:company`).
 * Renders nothing for every other company. Optional: DEV-423 decides where
 * every app shows it.
 */
class TrainingBanner extends Component
{
    public function __construct(public Model|int|string|null $company = null) {}

    public function render(): View|string
    {
        $text = BannerText::text($this->company);

        if ($text === null) {
            return '';
        }

        return view('sso::components.training-banner', ['text' => $text]);
    }
}
