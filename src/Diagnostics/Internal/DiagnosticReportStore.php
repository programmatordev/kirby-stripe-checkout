<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Diagnostics\Internal;

use Kirby\Cache\Cache;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticReport;
use Throwable;

/** @internal Caches the latest sanitized remote report with its configuration fingerprint. */
final readonly class DiagnosticReportStore
{
    private const KEY = 'latest';

    public function __construct(
        private Cache $cache,
        private ?string $scope,
    ) {}

    public function read(): ?DiagnosticReport
    {
        if ($this->scope === null) {
            return null;
        }

        try {
            $cached = $this->cache->get(self::KEY);

            if (is_array($cached) === false || ($cached['scope'] ?? null) !== $this->scope) {
                return null;
            }

            return DiagnosticReport::fromArray($cached['report'] ?? null);
        } catch (Throwable) {
            // Cached diagnostics are replaceable; an unreadable value is equivalent to no previous run.
            return null;
        }
    }

    public function write(DiagnosticReport $diagnosticReport): void
    {
        if ($this->scope === null) {
            return;
        }

        try {
            $this->cache->set(self::KEY, [
                'scope' => $this->scope,
                'report' => $diagnosticReport->toArray(),
            ]);
        } catch (Throwable) {
            // A replaceable cached copy must not turn a completed diagnostic run into a failure.
        }
    }
}
