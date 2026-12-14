<?php

declare(strict_types=1);

namespace Tests\Postnord;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Vilkas\Postnord\Client\PostnordClient;

/**
 * PostNord's faults in the service point search: an unknown postal code is told apart from the other faults
 */
class PostnordClientFaultTest extends TestCase
{
    private function searchWithFaults(array $faults): array
    {
        return $this->searchWithCompositeFault(['faults' => $faults]);
    }

    private function searchWithCompositeFault(array $compositeFault): array
    {
        $client = new class('api.example.com', 'key') extends PostnordClient {
            public function setHttpClient(HttpClientInterface $httpClient): void
            {
                $this->httpClient = $httpClient;
            }
        };
        $body = json_encode(['servicePointInformationResponse' => ['compositeFault' => $compositeFault]]);
        $client->setHttpClient(new MockHttpClient(new MockResponse($body, ['http_code' => 400])));

        return $client->getServicePointsByAddress(['postalCode' => '00000', 'countryCode' => 'FI']);
    }

    public function testUnknownPostalCodeHasItsOwnErrorType()
    {
        $result = $this->searchWithFaults([['faultCode' => 'API-400', 'explanationText' => 'Postalcode not found']]);

        $this->assertSame(
            ['error' => 'Postalcode not found', 'errorType' => PostnordClient::ERROR_POSTAL_CODE_NOT_FOUND],
            $result
        );
    }

    public function testUnknownPostalCodeIgnoresCaseAndSurroundingWhitespace()
    {
        $result = $this->searchWithFaults([['faultCode' => 'api-400', 'explanationText' => " Postalcode Not Found\n"]]);

        $this->assertSame(PostnordClient::ERROR_POSTAL_CODE_NOT_FOUND, $result['errorType']);
    }

    /**
     * @dataProvider malformedCompositeFaults
     */
    public function testMalformedFaultIsStillAnError(array $compositeFault)
    {
        $result = $this->searchWithCompositeFault($compositeFault);

        $this->assertSame(['error' => '', 'errorType' => PostnordClient::ERROR_FAULT], $result);
    }

    public static function malformedCompositeFaults(): array
    {
        return [
            'no faults' => [[]],
            'faults is null' => [['faults' => null]],
            'fault without text' => [['faults' => [['faultCode' => 'API-400']]]],
        ];
    }

    /**
     * @dataProvider otherFaults
     */
    public function testOtherFaultsAreShownAsTheyAre(array $faults, string $error)
    {
        $result = $this->searchWithFaults($faults);

        $this->assertSame(['error' => $error, 'errorType' => PostnordClient::ERROR_FAULT], $result);
    }

    public static function otherFaults(): array
    {
        return [
            'other text' => [
                [['faultCode' => 'API-400', 'explanationText' => 'Postalcode not found for country']],
                'Postalcode not found for country',
            ],
            'other code' => [
                [['faultCode' => 'invalidParameter', 'explanationText' => 'Postalcode not found']],
                'Postalcode not found',
            ],
            'no code' => [
                [['explanationText' => 'Postalcode not found']],
                'Postalcode not found',
            ],
            'more than one fault' => [
                [
                    ['faultCode' => 'API-400', 'explanationText' => 'Postalcode not found'],
                    ['faultCode' => 'invalidTypeId', 'explanationText' => 'Invalid typeId'],
                ],
                'Postalcode not foundInvalid typeId',
            ],
            'unknown country' => [
                [['faultCode' => 'invalidCountryCode', 'explanationText' => 'Not a valid country: XX']],
                'Not a valid country: XX',
            ],
        ];
    }
}
