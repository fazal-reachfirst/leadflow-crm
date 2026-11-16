<?php

namespace App\Exceptions;

use App\Models\Workspace;
use RuntimeException;

/**
 * A membership change would leave a workspace with no Owner (plan §7.2).
 */
class LastOwnerException extends RuntimeException
{
    public function __construct(public readonly Workspace $workspace)
    {
        parent::__construct(sprintf(
            'Workspace "%s" must keep at least one Owner.',
            $workspace->name,
        ));
    }
}
