<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * Hands the PSR logger some core handlers expect to the module logger, so their warnings
 * (e.g. "Order history email could not be sent") end up in the module and back-office logs.
 */
final class PsrLoggerBridge extends AbstractLogger
{
    public function __construct(private readonly ModuleLogger $logger)
    {
    }

    /**
     * $message is left untyped to match both psr/log 1 (PrestaShop 8, no types) and
     * psr/log 3 (PrestaShop 9, string|\Stringable).
     *
     * @param string|\Stringable $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $text = (string) $message;
        match ($level) {
            LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR => $this->logger->error($text),
            LogLevel::WARNING, LogLevel::NOTICE => $this->logger->warning($text),
            default => $this->logger->info($text),
        };
    }
}
