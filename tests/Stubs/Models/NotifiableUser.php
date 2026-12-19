<?php

namespace Unified\SsoClient\Tests\Stubs\Models;

use Illuminate\Notifications\Notifiable;

/** A consuming app's User model as Laravel ships it: notifications by mail and to the database. */
class NotifiableUser extends User
{
    use Notifiable;
}
