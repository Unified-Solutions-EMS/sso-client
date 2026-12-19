<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training\View\Components;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Component;
use Unified\SsoClient\Training\TrainingAccounts;
use Unified\SsoClient\Training\TrainingSwitch;

/**
 * `<x-unified-training-switch-links class="..." />` (DEV-423): the user menu's
 * Switch to Live (in a training account) or Switch to Training (in a main
 * agency) links, one `<a>` each, for the person signed in and the company
 * selected in this session. Extra attributes (the app's menu item classes)
 * go on every link. Renders nothing for people in only one of the accounts.
 */
class TrainingSwitchLinks extends Component
{
    public function render(): View|string
    {
        $links = TrainingSwitch::for(Auth::user(), TrainingAccounts::sessionCompanyId())->links();

        return $links === [] ? '' : view('sso::components.training-switch-links', ['links' => $links]);
    }
}
