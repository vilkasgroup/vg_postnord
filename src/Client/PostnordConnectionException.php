<?php

declare(strict_types=1);

namespace Vilkas\Postnord\Client;

use Exception;
use Throwable;

/**
 * A request to PostNord failed at the network level (timeout, DNS, connection error)
 *
 * Replaces Symfony HttpClient's transport exceptions, whose messages contain the request URL and so the API key.
 * The original exception is kept as the previous exception for logging.
 */
class PostnordConnectionException extends Exception
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('Could not connect to PostNord. Please try again later.', 0, $previous);
    }
}
