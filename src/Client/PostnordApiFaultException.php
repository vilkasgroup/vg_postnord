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
    /** @var array[] PostNord's faults, each with faultCode and explanationText */
    private $faults;

    public function __construct(string $message, array $faults = [])
    {
        parent::__construct($message);
        $this->faults = $faults;
    }

    /**
     * @return array[] PostNord's faults, each with faultCode and explanationText
     */
    public function getFaults(): array
    {
        return $this->faults;
    }

    /**
     * Whether PostNord didn't find the postal code, i.e. it is mistyped or doesn't exist
     *
     * The fault code for this is the generic API-400, so the English explanation text is what identifies it.
     */
    public function isPostalCodeNotFound(): bool
    {
        if (count($this->faults) !== 1) {
            return false;
        }
        $fault = reset($this->faults);

        return is_array($fault)
            && strcasecmp(trim((string) ($fault['faultCode'] ?? '')), 'API-400') === 0
            && strcasecmp(trim((string) ($fault['explanationText'] ?? '')), 'Postalcode not found') === 0;
    }
}
