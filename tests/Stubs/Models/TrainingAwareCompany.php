<?php

namespace Unified\SsoClient\Tests\Stubs\Models;

use Unified\SsoClient\Concerns\KnowsTrainingAccount;

/** A consuming app's Company model with the package's training helper. */
class TrainingAwareCompany extends Company
{
    use KnowsTrainingAccount;
}
