<?php

namespace Unified\SsoClient\Assistant;

use Closure;

/**
 * One subject an app can explain to the Assistant on request (Markdown). The
 * description says when to load it: it is all the model sees until it does.
 */
final readonly class AssistantGuide
{
    /**
     * @param  string  $slug  kebab-case, unique within the app
     * @param  string|Closure(): string  $text  a closure runs only when the guide is loaded
     */
    public function __construct(
        public string $slug,
        public string $title,
        public string $description,
        private string|Closure $text,
    ) {}

    public function uri(): string
    {
        return 'guide://'.config('sso.app_slug').'/'.$this->slug;
    }

    public function text(): string
    {
        return $this->text instanceof Closure ? ($this->text)() : $this->text;
    }
}
