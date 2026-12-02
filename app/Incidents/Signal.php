<?php

namespace App\Incidents;

/**
 * What one rule found on one product (or one feed) on one run. The engine
 * groups signals into incidents (spec 11.2). The three money figures stay
 * apart and are never added together: realized loss (already lost),
 * weighted exposure (expected contribution loss) and gross at risk (sales
 * at risk). A null figure is unknown, not zero.
 *
 * Urgency, quality and irreversibility are 0 to 1 for the ranking (spec 11.3).
 */
final class Signal
{
    /** @param  array<string, mixed>  $evidence */
    public function __construct(
        public readonly string $type,
        public readonly string $key,
        public readonly ?string $asin,
        public readonly string $summary,
        public readonly array $evidence,
        public readonly ?float $weightedExposure = null,
        public readonly ?float $grossAtRisk = null,
        public readonly ?float $realizedLoss = null,
        public readonly float $urgency = 0.5,
        public readonly float $quality = 1.0,
        public readonly float $irreversibility = 0.3,
        public readonly ?string $sourceTable = null,
        public readonly ?int $sourceId = null,
        public readonly ?string $subject = null,
    ) {}

    /** The incident this groups under: the ASIN, or for a feed, its subject. */
    public function subjectKey(): string
    {
        return $this->asin !== null ? 'asin:'.$this->asin : 'subject:'.($this->subject ?? $this->type);
    }
}
