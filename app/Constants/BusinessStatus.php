<?php

namespace App\Constants;

/**
 * Lifecycle of a business on the platform.
 *  - trial / active: normal use;
 *  - suspended: public and customer pages are blocked, staff can read but not change anything;
 *  - closed: the business is gone for the public (404), staff can't use it.
 * Platform admins are never blocked.
 */
final class BusinessStatus
{
    public const TRIAL = 'trial';
    public const ACTIVE = 'active';
    public const SUSPENDED = 'suspended';
    public const CLOSED = 'closed';

    public const ALL = [self::TRIAL, self::ACTIVE, self::SUSPENDED, self::CLOSED];
    public const OPERATING = [self::TRIAL, self::ACTIVE];
}
