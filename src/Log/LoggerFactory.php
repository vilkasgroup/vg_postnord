<?php

declare(strict_types=1);

namespace Vilkas\Postnord\Log;

use Configuration;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Creates the module's loggers
 *
 * - Files in var/logs, one per day, the last MAX_FILES days are kept
 * - Debug messages, which contain customer details, are only written in debug mode (module setting)
 * - API keys are removed from everything that is logged
 */
class LoggerFactory
{
    /**
     * How many daily log files to keep
     */
    public const MAX_FILES = 30;

    /**
     * @param string   $channel  Monolog channel name
     * @param string   $filename File name in var/logs, the date is added before the extension
     * @param string[] $secrets  API keys to remove from log messages, in addition to the configured one
     */
    public static function create(string $channel, string $filename, array $secrets = []): LoggerInterface
    {
        // outside PrestaShop, e.g. in tests
        if (!defined('_PS_VERSION_') || !defined('_PS_ROOT_DIR_')) {
            return new NullLogger();
        }

        $debug = false;
        if (class_exists('Configuration')) {
            $debug = (bool) Configuration::get('VG_POSTNORD_DEBUG_MODE');
            $secrets[] = Configuration::get('VG_POSTNORD_APIKEY');
        }

        $handler = new RotatingFileHandler(
            _PS_ROOT_DIR_ . '/var/logs/' . $filename,
            self::MAX_FILES,
            $debug ? Logger::DEBUG : Logger::INFO
        );
        $handler->setFormatter(new LineFormatter(null, null, true, true));

        $logger = new Logger($channel);
        $logger->pushHandler($handler);
        $logger->pushProcessor(new ApiKeyRedactor($secrets));

        return $logger;
    }
}
