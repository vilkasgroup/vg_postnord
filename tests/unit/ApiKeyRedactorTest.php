<?php

declare(strict_types=1);

namespace Tests\Postnord;

use Exception;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Vilkas\Postnord\Log\ApiKeyRedactor;

class ApiKeyRedactorTest extends TestCase
{
    private const KEY = 'abc123secret+/=';

    public function testRedactsKnownKeyAndItsEncodedForms()
    {
        $redactor = new ApiKeyRedactor([self::KEY]);

        $text = 'raw ' . self::KEY . ' rawurlencoded ' . rawurlencode(self::KEY) . ' urlencoded ' . urlencode(self::KEY);
        $redacted = $redactor->redact($text);

        $this->assertStringNotContainsString('abc123secret', $redacted);
        $this->assertSame('raw *** rawurlencoded *** urlencoded ***', $redacted);
    }

    public function testRedactsApikeyParameterInUrls()
    {
        $redactor = new ApiKeyRedactor();

        $message = 'Idle timeout reached for "https://api2.postnord.com/rest/x?apikey=unknownkey&postalCode=00100".';

        $this->assertSame(
            'Idle timeout reached for "https://api2.postnord.com/rest/x?apikey=***&postalCode=00100".',
            $redactor->redact($message)
        );
    }

    public function testRedactsApikeyInJson()
    {
        $redactor = new ApiKeyRedactor();

        $json = json_encode(['query' => ['apikey' => 'unknown"key', 'paperSize' => 'A5']]);

        $this->assertSame('{"query":{"apikey":"***","paperSize":"A5"}}', $redactor->redact($json));
    }

    public function testIgnoresEmptyKeys()
    {
        $redactor = new ApiKeyRedactor(['', null, false]);

        $this->assertSame('nothing to hide', $redactor->redact('nothing to hide'));
    }

    public function testProcessorRedactsMessageContextAndExceptions()
    {
        $redactor = new ApiKeyRedactor([self::KEY]);

        $previous = new RuntimeException('Network error for "https://host/path?apikey=' . self::KEY . '"');
        $record = [
            'message' => 'key ' . self::KEY,
            'context' => [
                'exception' => new Exception('Wrapped', 0, $previous),
                'nested'    => ['options' => '{"apikey":"' . self::KEY . '"}'],
                'id_order'  => 42,
            ],
            'extra' => [],
        ];

        $processed = $redactor($record);

        $this->assertSame('key ***', $processed['message']);
        $this->assertSame(42, $processed['context']['id_order']);
        $this->assertSame('{"apikey":"***"}', $processed['context']['nested']['options']);

        $exception = $processed['context']['exception'];
        $this->assertIsString($exception);
        $this->assertStringContainsString('Exception(code: 0): Wrapped', $exception);
        $this->assertStringContainsString('RuntimeException(code: 0): Network error', $exception);
        $this->assertStringNotContainsString('abc123secret', $exception);
    }
}
