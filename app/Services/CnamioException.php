<?php

namespace App\Services;

use RuntimeException;

/** A non-2xx answer from Cnamio (status 0 when Cnamio could not be reached). */
class CnamioException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message !== '' ? $message : "Cnamio answered {$status}");
    }
}
