<?php

declare(strict_types=1);

namespace Vilkas\Postnord\Client;

use Exception;

/**
 * PostNord rejected the request and explained why (HTTP 400 with a compositeFault), e.g. "Invalid postal code"
 *
 * The message is PostNord's explanation text, which is safe and useful to show to the user.
 */
class PostnordApiFaultException extends Exception
{
}
