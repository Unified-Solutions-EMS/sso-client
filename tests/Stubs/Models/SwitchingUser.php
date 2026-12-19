<?php

namespace Unified\SsoClient\Tests\Stubs\Models;

/** An app's user with its own loadRolesForCompany(), recording each call (DEV-423 switch tests). */
class SwitchingUser extends User
{
    /** @var list<int> */
    public static array $loads = [];

    public static bool $fail = false;

    public function loadRolesForCompany(int $companyId): void
    {
        if (static::$fail) {
            throw new \RuntimeException('roles unavailable');
        }

        static::$loads[] = $companyId;
    }
}
