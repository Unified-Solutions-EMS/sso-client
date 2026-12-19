<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training;

use Unified\SsoClient\Training\Contracts\TrainingCloner;

/** The app's {@see TrainingCloner}, bound in the container or named in `sso.training.cloner`, or null. */
class TrainingCloners
{
    public static function resolve(): ?TrainingCloner
    {
        if (app()->bound(TrainingCloner::class)) {
            $cloner = app(TrainingCloner::class);

            return $cloner instanceof TrainingCloner ? $cloner : null;
        }

        $class = config('sso.training.cloner');

        if (! is_string($class) || trim($class) === '' || ! is_a(trim($class), TrainingCloner::class, true)) {
            return null;
        }

        return app(trim($class));
    }
}
