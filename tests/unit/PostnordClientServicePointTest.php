<?php

declare(strict_types=1);

namespace Tests\Postnord;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Vilkas\Postnord\Client\PostnordClient;

/**
 * Service point results that the checkout and the booking form can use as they are
 */
class PostnordClientServicePointTest extends TestCase
{
    private function clientWithBody(array $body): PostnordClient
    {
        $client = new class('api.example.com', 'key') extends PostnordClient {
            public function setHttpClient(HttpClientInterface $httpClient): void
            {
                $this->httpClient = $httpClient;
            }
        };
        $client->setHttpClient(new MockHttpClient(new MockResponse(json_encode($body))));

        return $client;
    }

    private static function point(string $id, ?string $located): array
    {
        return [
            'servicePointId' => $id,
            'type' => ['boxType' => $located === null ? null : ['located' => $located]],
        ];
    }

    public function testOutdoorLockersAreFilteredOutAndTheResultStaysAList()
    {
        $client = $this->clientWithBody(['servicePointInformationResponse' => ['servicePoints' => [
            self::point('1', 'Outdoor'),
            self::point('2', null),
            self::point('3', 'Indoor'),
        ]]]);

        $result = $client->getServicePointsByAddress(['postalCode' => '00100', 'countryCode' => 'FI'], ['M7']);

        $this->assertSame(['2', '3'], array_column($result['servicePoints'], 'servicePointId'));
        // a JSON array, not an object with keys "1" and "2"
        $this->assertStringStartsWith('{"servicePoints":[', json_encode($result));
    }

    public function testOutdoorFilterCopesWithMissingFields()
    {
        $client = $this->clientWithBody(['servicePointInformationResponse' => ['servicePoints' => [
            ['servicePointId' => '1'],
            ['servicePointId' => '2', 'type' => []],
            self::point('3', 'Outdoor'),
        ]]]);

        $result = $client->getServicePointsByAddress(['postalCode' => '00100', 'countryCode' => 'FI'], ['M7']);

        $this->assertSame(['1', '2'], array_column($result['servicePoints'], 'servicePointId'));
    }

    public function testOutdoorFilterCopesWithNoServicePoints()
    {
        $client = $this->clientWithBody(['servicePointInformationResponse' => []]);

        $result = $client->getServicePointsByAddress(['postalCode' => '00100', 'countryCode' => 'FI'], ['M7']);

        $this->assertSame([], $result['servicePoints']);
    }

    public function testServicePointByIdIsReturned()
    {
        $client = $this->clientWithBody(['servicePointInformationResponse' => ['servicePoints' => [
            ['servicePointId' => '123', 'name' => 'Shop'],
        ]]]);

        $result = $client->getServicePointById(['ids' => '123', 'countryCode' => 'FI']);

        $this->assertSame('Shop', $result['name']);
    }

    public function testUnknownServicePointIdIsAnError()
    {
        $client = $this->clientWithBody(['servicePointInformationResponse' => ['servicePoints' => []]]);

        $result = $client->getServicePointById(['ids' => '123', 'countryCode' => 'FI']);

        $this->assertSame(PostnordClient::ERROR_FAULT, $result['errorType']);
        $this->assertStringContainsString('123', $result['error']);
    }

    public function testServicePointByIdWithoutTheExpectedResponseIsAnError()
    {
        $client = $this->clientWithBody(['something' => 'else']);

        $result = $client->getServicePointById(['ids' => '123', 'countryCode' => 'FI']);

        $this->assertSame(PostnordClient::ERROR_OTHER, $result['errorType']);
    }

    public function testNearestServicePointIsTheFirstThatSuitsTheCarrier()
    {
        $client = $this->clientWithBody(['servicePointInformationResponse' => ['servicePoints' => [
            self::point('1', 'Outdoor'),
            self::point('2', 'Indoor'),
            self::point('3', null),
        ]]]);

        $result = $client->getNearestServicePoint(['postalCode' => '00100', 'countryCode' => 'FI'], ['M7']);

        $this->assertSame('2', $result['servicePointId']);
    }

    public static function noUsableServicePoint(): array
    {
        return [
            'no service points' => [['servicePointInformationResponse' => ['servicePoints' => []]]],
            'no list' => [['servicePointInformationResponse' => []]],
            'only outdoor lockers' => [['servicePointInformationResponse' => ['servicePoints' => [self::point('1', 'Outdoor')]]]],
            'no id' => [['servicePointInformationResponse' => ['servicePoints' => [['name' => 'Shop']]]]],
        ];
    }

    /**
     * @dataProvider noUsableServicePoint
     */
    public function testNoNearestServicePointIsAnEmptyResult(array $body)
    {
        $client = $this->clientWithBody($body);

        $result = $client->getNearestServicePoint(['postalCode' => '00100', 'countryCode' => 'FI'], ['M7']);

        $this->assertSame([], $result);
    }

    public function testNearestServicePointErrorIsPassedOn()
    {
        $body = json_encode([
            'servicePointInformationResponse' => [
                'compositeFault' => ['faults' => [['explanationText' => 'Invalid postal code']]],
            ],
        ]);
        $client = new class('api.example.com', 'key') extends PostnordClient {
            public function setHttpClient(HttpClientInterface $httpClient): void
            {
                $this->httpClient = $httpClient;
            }
        };
        $client->setHttpClient(new MockHttpClient(new MockResponse($body, ['http_code' => 400])));

        $result = $client->getNearestServicePoint(['postalCode' => 'x', 'countryCode' => 'FI']);

        $this->assertSame(['error' => 'Invalid postal code', 'errorType' => PostnordClient::ERROR_FAULT], $result);
    }
}
