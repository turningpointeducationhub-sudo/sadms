<?php declare(strict_types=1);

namespace App\Domain;

/**
 * A SADMS-side reason a document cannot be sent to Tally as it stands (lines that no longer add up to the issued
 * invoice, a party that is missing, ...). The job is marked FAILED with this code and message; nothing is sent, and
 * nothing is ever recalculated or filled in to make it pass.
 */
final class TallyBlocked extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
