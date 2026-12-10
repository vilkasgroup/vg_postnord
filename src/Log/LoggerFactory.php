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
 * - Files in var/logs, one per month (e.g. postnord-2026-12.log), the last MAX_FILES months are kept
 * - Debug messages, which contain customer details, are only written in debug mode (module setting)
 */
class LoggerFactory
{
    /**
     * How many monthly log files to keep, per logger
     */
    public const MAX_FILES = 3;

    /**
     * @param string $channel  Monolog channel name
     * @param string $filename File name in var/logs, the date is added before the extension
     */
    public static function create(string $channel, string $filename): LoggerInterface
    {
        // outside PrestaShop, e.g. in tests
        if (!defined('_PS_VERSION_') || !defined('_PS_ROOT_DIR_')) {
            return new NullLogger();
        }

        $debug = false;
        if (class_exists('Configuration')) {
            $debug = (bool) Configuration::get('VG_POSTNORD_DEBUG_MODE');
        }

        $handler = new RotatingFileHandler(
            _PS_ROOT_DIR_ . '/var/logs/' . $filename,
            self::MAX_FILES,
            $debug ? Logger::DEBUG : Logger::INFO
        );
        $handler->setFilenameFormat('{filename}-{date}', RotatingFileHandler::FILE_PER_MONTH);
        $handler->setFormatter(new LineFormatter(null, null, true, true));

        $logger = new Logger($channel);
        $logger->pushHandler($handler);

        return $logger;
    }
}
