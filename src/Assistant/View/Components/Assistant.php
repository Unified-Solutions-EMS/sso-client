<?php

namespace Unified\SsoClient\Assistant\View\Components;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;
use Unified\SsoClient\Assistant\AssistantBundle;
use Unified\SsoClient\Assistant\AssistantVisitor;
use Unified\SsoClient\Training\View\Components\TrainingBanner;

/**
 * <x-unified-assistant /> mounts the assistant drawer. Renders nothing when
 * the feature is off or nobody is signed in, except on the public website
 * (sso.assistant.visitor), where a guest gets it with `visitor: true`; whether this user gets the
 * launcher at all (admin for the company, SSO decides) is settled by the
 * bootstrap call the script makes.
 *
 * It also draws the training banner (DEV-423) at the top of the page in a
 * training account, from the server, so the banner shows even when the
 * Assistant is off or its script does not load.
 */
class Assistant extends Component
{
    /**
     * @param  string|null  $setupApp  slug of the app whose setup page is open, so the turn carries setup_app
     */
    public function __construct(
        protected ConfigRepository $config,
        protected AuthFactory $auth,
        public ?string $setupApp = null,
    ) {}

    public function render(): View|string
    {
        $training = $this->auth->guard()->check() ? TrainingBanner::claim(null, top: true) : null;

        if (! $this->config->get('sso.assistant.enabled', true)) {
            return $this->bannerOnly($training);
        }

        $visitor = ! $this->auth->guard()->check();

        if ($visitor && ! AssistantVisitor::enabled()) {
            return $this->bannerOnly($training);
        }

        $base = rtrim((string) $this->config->get('sso.assistant.path', '/assistant'), '/');

        $settings = [
            'bootstrap' => $base.'/bootstrap',
            'messages' => $base.'/messages',
            'uploads' => $base.'/uploads',
            'undo' => $base.'/actions/{action}/undo',
            'review' => $base.'/review/{plan}/{verb}',
            'conversation' => $base.'/conversation',
            'intro_dismiss' => $base.'/intro/dismiss',
            'feedback' => $base.'/feedback',
            'feedback_follow_up' => $base.'/feedback/{feedback}/follow-up',
            'rating' => $base.'/rating',
            'callback' => $base.'/callback',
            'escalate' => $base.'/escalate',
            'updates' => $base.'/updates',
            'seen' => $base.'/seen',
            'escalate_message' => true,
            'csrf' => csrf_token(),
        ];

        if ($visitor) {
            $settings['visitor'] = true;
        }

        if ($this->setupApp !== null && $this->setupApp !== '') {
            $settings['setup_app'] = $this->setupApp;
        }

        return view('sso::components.assistant', [
            'src' => $base.'/widget.js?v='.AssistantBundle::version(),
            'settings' => $settings,
            'training' => $training,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $training
     */
    private function bannerOnly(?array $training): View|string
    {
        return $training === null ? '' : view('sso::components.training-banner', $training);
    }
}
