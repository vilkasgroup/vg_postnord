<?php

declare(strict_types=1);

namespace Tests\Postnord;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Vilkas\Postnord\Client\PostnordClient;
use Vilkas\Postnord\Client\PostnordConnectionException;

/**
 * The API key is sent in a header, so it isn't in URLs and in the error messages that contain them,
 * and errors shown to shoppers don't pass on raw responses
 */
class PostnordClientErrorTest extends TestCase
{
    private const KEY = 'secret-api-key-123';

    /**
     * @param MockResponse|callable $response
     */
    private function clientWithResponse($response): PostnordClient
    {
        $client = new class('api.example.com', self::KEY) extends PostnordClient {
            public function setHttpClient(HttpClientInterface $httpClient): void
            {
                $this->httpClient = $httpClient;
            }
        };
        $client->setHttpClient(new MockHttpClient($response));

        return $client;
    }

    /**
     * An empty chunk makes MockResponse report an idle timeout
     */
    private function timeoutResponse(): MockResponse
    {
        return new MockResponse(['']);
    }

    public static function requestProvider(): array
    {
        $servicePoints = '{"servicePointInformationResponse":{"servicePoints":[{}]}}';

        return [
            'service points by address' => [
                function (PostnordClient $client) {
                    $client->getServicePointsByAddress(['postalCode' => '00100', 'countryCode' => 'FI']);
                },
                $servicePoints,
            ],
            'service point by id' => [
                function (PostnordClient $client) {
                    $client->getServicePointById(['ids' => '123', 'countryCode' => 'FI']);
                },
                $servicePoints,
            ],
            'service codes' => [
                function (PostnordClient $client) {
                    $client->getBasicServiceCodes();
                },
                '{"data":[]}',
            ],
            'label' => [
                function (PostnordClient $client) {
                    $client->getPDFLabelFromId('123', ['paperSize' => 'A5']);
                },
                '{}',
            ],
            'customer number' => [
                function (PostnordClient $client) {
                    $client->validateCustomerNumber('0111111118', 'FI');
                },
                'VALID',
            ],
        ];
    }

    /**
     * @dataProvider requestProvider
     */
    public function testApiKeyIsSentInAHeaderAndNotInTheUrl(callable $call, string $body)
    {
        $requests = [];
        $client = $this->clientWithResponse(function (string $method, string $url, array $options) use (&$requests, $body) {
            $requests[] = ['url' => $url, 'headers' => $options['normalized_headers']];

            return new MockResponse($body);
        });

        $call($client);

        $this->assertCount(1, $requests);
        $this->assertStringNotContainsString(self::KEY, $requests[0]['url']);
        $this->assertStringNotContainsStringIgnoringCase('apikey', $requests[0]['url']);
        $this->assertSame(['apikey: ' . self::KEY], $requests[0]['headers']['apikey']);
    }

    public function testTimeoutIsReportedWithoutTheKey()
    {
        $client = $this->clientWithResponse($this->timeoutResponse());

        try {
            $client->doRequest('GET', '/rest/test', ['query' => ['postalCode' => '00100'], 'timeout' => 1]);
            $this->fail('Expected a PostnordConnectionException');
        } catch (PostnordConnectionException $e) {
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            // the original exception, which is logged, contains the URL but no longer the key
            $this->assertStringContainsString('/rest/test', $e->getPrevious()->getMessage());
            $this->assertStringNotContainsString(self::KEY, $e->getPrevious()->getMessage());
        }
    }

    public function testServicePointSearchErrorDoesNotContainTheKey()
    {
        $client = $this->clientWithResponse($this->timeoutResponse());

        $result = $client->getServicePointsByAddress(['postalCode' => '00100', 'countryCode' => 'FI']);

        $this->assertArrayHasKey('error', $result);
        $this->assertStringNotContainsString(self::KEY, $result['error']);
    }

    public function testServicePointSearchApiErrorIsStillShown()
    {
        $body = json_encode([
            'servicePointInformationResponse' => [
                'compositeFault' => ['faults' => [['explanationText' => 'Invalid postal code']]],
            ],
        ]);
        $client = $this->clientWithResponse(new MockResponse($body, ['http_code' => 400]));

        $result = $client->getServicePointsByAddress(['postalCode' => 'x', 'countryCode' => 'FI']);

        $this->assertSame(['error' => 'Invalid postal code', 'errorType' => PostnordClient::ERROR_FAULT], $result);
    }

    public function testServicePointSearchTimeoutIsMarkedAsConnectionError()
    {
        $client = $this->clientWithResponse($this->timeoutResponse());

        $result = $client->getServicePointsByAddress(['postalCode' => '00100', 'countryCode' => 'FI']);

        $this->assertSame(PostnordClient::ERROR_CONNECTION, $result['errorType']);
    }

    public function testServicePointSearchDoesNotPassOnOtherErrorBodies()
    {
        $page = '<html><body>502 Bad Gateway from internal-gw-17</body></html>';
        $client = $this->clientWithResponse(new MockResponse($page, ['http_code' => 502]));

        $result = $client->getServicePointsByAddress(['postalCode' => '00100', 'countryCode' => 'FI']);

        $this->assertSame(PostnordClient::ERROR_OTHER, $result['errorType']);
        $this->assertStringNotContainsString('internal-gw-17', $result['error']);
        // the status is kept as a hint for admins; the storefront replaces the whole message
        $this->assertStringContainsString('HTTP 502', $result['error']);
    }

    public function testTimeoutWhileReadingAnErrorBodyIsReportedAsConnectionError()
    {
        // the 503 status arrives, then the body stalls
        $client = $this->clientWithResponse(new MockResponse([''], ['http_code' => 503]));

        try {
            $client->doRequest('GET', '/rest/test', ['timeout' => 1]);
            $this->fail('Expected a PostnordConnectionException');
        } catch (PostnordConnectionException $e) {
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $this->assertStringNotContainsString(self::KEY, $e->getPrevious()->getMessage());
        }
    }
}
