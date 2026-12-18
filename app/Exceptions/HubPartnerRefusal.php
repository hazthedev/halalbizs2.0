<?php

namespace App\Exceptions;

use RuntimeException;

/** A partner-API request the account state refuses (409 suspended/deleted/conflict, 404 not linked). */
class HubPartnerRefusal extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
