<?php

namespace App\Deductions;

/**
 * The line categories (spec 12.1) and dispute statuses (decision 2026-12-01:
 * a status and a note per line; disputes are still filed in Vendor Central).
 */
final class Categories
{
    public const PAYMENT = 'payment';

    public const LABELS = [
        'payment' => 'Payment',
        'shortage' => 'Shortage',
        'chargeback' => 'Chargeback',
        'co-op' => 'Co-op',
        'return' => 'Return',
        'advertising' => 'Advertising',
        'other' => 'Other',
    ];

    /** Every category but payment. */
    public const DEDUCTIONS = ['shortage', 'chargeback', 'co-op', 'return', 'advertising', 'other'];

    /**
     * Agreed in the vendor terms, so they start as accepted rather than
     * waiting to be disputed [A]. Anyone can change a line's status.
     */
    public const CONTRACTUAL = ['co-op', 'advertising'];

    /** Lines Amazon gives a limited time to dispute (the data reliability and anomaly rules watch these). */
    public const DISPUTABLE = ['shortage', 'chargeback'];

    public const DISPUTE_STATUSES = [
        'undisputed' => 'Not disputed',
        'disputed' => 'Disputed',
        'won' => 'Won',
        'lost' => 'Lost',
        'accepted' => 'Accepted',
    ];

    /** The Net Realized Price rate boxes a line can count toward, plus early pay from the terms discount. */
    public const NRP_RATE_KEYS = ['freight', 'damage', 'marketing', 'coop', 'early_pay'];

    public static function initialDisputeStatus(string $category): ?string
    {
        return match (true) {
            $category === self::PAYMENT => null,
            in_array($category, self::CONTRACTUAL, true) => 'accepted',
            default => 'undisputed',
        };
    }
}
