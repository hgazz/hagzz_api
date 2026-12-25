<?php

namespace App\Exceptions;

use RuntimeException;

/** A booking request refused by a business rule. The code is an `api.venues.*` translation key. */
class VenueBookingException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $httpStatus = 400, array $replace = [])
    {
        parent::__construct(trans("api.venues.{$reason}", $replace));
    }
}
