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
 * Network errors must not expose the API key, which is part of every request URL
 */
class PostnordClientErrorTest extends TestCase
{
    private const KEY = 'secret-api-key-123';

    private function clientWithResponse(MockResponse $response): PostnordClient
    {
        $client = new class('api.example.com', self::KEY) extends PostnordClient {
            public function setHttpClient(HttpClientInterface $httpClient): void
            {
                $this->httpClient = $httpClient;
            }
        };
        $client->setHttpClient(new MockHttpClient([$response]));

        return $client;
    }

    /**
     * An empty chunk makes MockResponse report an idle timeout
     */
    private function timeoutResponse(): MockResponse
    {
        return new MockResponse(['']);
    }

    public function testTimeoutIsReportedWithoutTheUrl()
    {
        $client = $this->clientWithResponse($this->timeoutResponse());

        try {
            $client->doRequest('GET', '/rest/test', ['query' => ['apikey' => self::KEY], 'timeout' => 1]);
            $this->fail('Expected a PostnordConnectionException');
        } catch (PostnordConnectionException $e) {
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            // the original exception, kept for logging, does contain the key: this is what we hide
            $this->assertStringContainsString(self::KEY, $e->getPrevious()->getMessage());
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
    }

    public function testTimeoutWhileReadingAnErrorBodyIsReportedWithoutTheUrl()
    {
        // the 503 status arrives, then the body stalls
        $client = $this->clientWithResponse(new MockResponse([''], ['http_code' => 503]));

        try {
            $client->doRequest('GET', '/rest/test', ['query' => ['apikey' => self::KEY], 'timeout' => 1]);
            $this->fail('Expected a PostnordConnectionException');
        } catch (PostnordConnectionException $e) {
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $this->assertStringContainsString(self::KEY, $e->getPrevious()->getMessage());
        }
    }
}
