<?php

declare(strict_types=1);

namespace Unified\SsoClient\Contracts;

/**
 * A sign-in, verification or two-step code (or a password reset link): put
 * it on the Notification or Mailable class and it is always sent, from a
 * training account too (DEV-415). Nothing else may carry it.
 */
interface SecurityMessage {}
