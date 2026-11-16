<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Tenant code ran with no active workspace. Thrown so access fails closed
 * instead of running unscoped (plan §4.1, §5).
 */
class MissingWorkspaceContext extends RuntimeException
{
    public static function make(): self
    {
        return new self('No workspace context is set.');
    }
}
