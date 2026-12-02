<?php

namespace App\Incidents\Rules;

use App\Incidents\Context;
use App\Incidents\Signal;

/** One versioned exception rule (spec 11.1). Its thresholds are exception_params columns. */
interface Rule
{
    public function key(): string;

    public function label(): string;

    /** Bumped when the rule's logic changes; stored on every signal and incident. */
    public function version(): string;

    /** Whether the rule reads sales, so it's held back while recent sales aren't complete in the ledger (spec 11.2 rule 7). */
    public function needsCompleteSales(): bool;

    /** @return list<Signal> */
    public function evaluate(Context $context): array;
}
