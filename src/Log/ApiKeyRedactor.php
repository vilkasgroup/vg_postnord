<?php

declare(strict_types=1);

namespace Vilkas\Postnord\Log;

use Throwable;

/**
 * Removes PostNord API keys from text and from Monolog log records.
 *
 * The PostNord API takes the key as an `apikey` query parameter, so the key is part of
 * every request URL, and Symfony HttpClient includes the URL in its exception messages
 * (for example 'Idle timeout reached for "https://...?apikey=..."').
 *
 * Usable as a Monolog processor: $logger->pushProcessor(new ApiKeyRedactor([$apikey]));
 */
class ApiKeyRedactor
{
    public const MASK = '***';

    /**
     * Known keys and their URL-encoded forms, longest first
     *
     * @var string[]
     */
    private $secrets = [];

    /**
     * @param array<string|false|null> $secrets API keys to remove, empty values are ignored
     */
    public function __construct(array $secrets = [])
    {
        foreach ($secrets as $secret) {
            $secret = (string) $secret;
            if ($secret === '') {
                continue;
            }
            $this->secrets[] = $secret;
            $this->secrets[] = rawurlencode($secret);
            $this->secrets[] = urlencode($secret);
        }

        $this->secrets = array_values(array_unique($this->secrets));
        usort($this->secrets, function (string $a, string $b): int {
            return strlen($b) - strlen($a);
        });
    }

    /**
     * Remove the known keys, and the value of any apikey parameter, from a string
     */
    public function redact(string $text): string
    {
        if ($this->secrets) {
            $text = str_replace($this->secrets, self::MASK, $text);
        }

        // apikey=... in URLs and query strings, also when the key isn't one of the known ones
        $text = preg_replace('/(apikey=)[^&#"\'\s]+/i', '${1}' . self::MASK, $text);

        // "apikey":"..." in JSON
        return preg_replace('/("apikey"\s*:\s*")(?:[^"\\\\]|\\\\.)*"/i', '${1}' . self::MASK . '"', $text);
    }

    /**
     * Redact strings in a value, recursing into arrays
     *
     * Throwables are turned into a description of the whole exception chain (class, code, message, file, line
     * and the file:line of each stack frame, without function arguments), because their messages can't be changed.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public function redactValue($value)
    {
        if (is_string($value)) {
            return $this->redact($value);
        }
        if (is_array($value)) {
            return array_map([$this, 'redactValue'], $value);
        }
        if ($value instanceof Throwable) {
            return $this->redact($this->describeThrowable($value));
        }

        return $value;
    }

    /**
     * Monolog processor
     *
     * @param array|\Monolog\LogRecord $record Monolog 1/2 log record array, or a Monolog 3 LogRecord
     *
     * @return array|\Monolog\LogRecord
     */
    public function __invoke($record)
    {
        // Monolog 3, used if PrestaShop's own Monolog is upgraded (it is loaded before the module's)
        if (is_object($record) && method_exists($record, 'with')) {
            return $record->with(
                message: $this->redact($record->message),
                context: $this->redactValue($record->context),
                extra: $this->redactValue($record->extra)
            );
        }

        foreach (['message', 'context', 'extra'] as $key) {
            if (array_key_exists($key, $record)) {
                $record[$key] = $this->redactValue($record[$key]);
            }
        }

        return $record;
    }

    private function describeThrowable(Throwable $e): string
    {
        $descriptions = [];
        do {
            $description = sprintf(
                '%s(code: %s): %s at %s:%d',
                get_class($e),
                $e->getCode(),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            );
            foreach ($e->getTrace() as $i => $frame) {
                if (isset($frame['file'])) {
                    $description .= sprintf("\n#%d %s:%s", $i, $frame['file'], $frame['line'] ?? '?');
                }
            }
            $descriptions[] = $description;
        } while ($e = $e->getPrevious());

        return implode("\n[previous exception] ", $descriptions);
    }
}
