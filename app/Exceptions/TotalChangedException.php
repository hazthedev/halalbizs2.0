<?php

namespace App\Exceptions;

/**
 * The grand total computed under the checkout locks differs from the total
 * the buyer last saw (HBA-U01-01): a flash allocation ran out, a deal ended,
 * a price moved. Nothing was written. Carries the new total so the buyer can
 * confirm it; the API maps it to its own 409 code `total_changed`.
 */
class TotalChangedException extends CheckoutException
{
    public function __construct(public readonly int $newTotalSen, string $message)
    {
        parent::__construct($message);
    }
}
