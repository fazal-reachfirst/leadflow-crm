<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A Livewire request came from a tab that was rendered for a different
 * workspace than the user's current one (milestone-3-plan §6.4). Thrown before
 * any property update or action runs; rendered as a 409 with a reload message.
 */
class StaleWorkspace extends HttpException
{
    public function __construct()
    {
        parent::__construct(409, 'You switched workspace in another tab. Reload this page to continue.');
    }
}
