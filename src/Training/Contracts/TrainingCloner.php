<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training\Contracts;

use Unified\SsoClient\Training\Clone\ClonePlan;

/**
 * What an app copies from a main agency into its training account when SSO
 * sends `training.clone` (DEV-415). The app only declares the allow list;
 * the package reads the main agency's rows, writes the copies to the
 * training account and nowhere else, remaps ids, and remembers what it
 * copied so a second clone adds only what is new. An app that binds no
 * cloner answers `not_supported` and copies nothing.
 *
 * Bind it in AppServiceProvider::register() (or name the class in
 * `sso.training.cloner`).
 */
interface TrainingCloner
{
    public function plan(): ClonePlan;
}
