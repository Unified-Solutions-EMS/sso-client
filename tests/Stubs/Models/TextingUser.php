<?php

namespace Unified\SsoClient\Tests\Stubs\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Unified\SsoClient\Concerns\ReceivesTexts;

class TextingUser extends Authenticatable
{
    use ReceivesTexts;

    protected $table = 'users';

    protected $guarded = [];
}
