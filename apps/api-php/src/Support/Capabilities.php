<?php declare(strict_types=1);

namespace App\Support;

/**
 * Server-side capability registry — the single, explicit answer to "does THIS
 * deployment actually expose that mutation route?".
 *
 * Why this exists (Phase 7G3/7G4 incident class): the frontend used to infer
 * backend support from whether a response happened to contain a key. Once the
 * backend code ships ahead of a route (staged releases), that inference turns
 * on buttons whose endpoints still return 404. A capability is therefore
 * enabled in exactly ONE place — routes.php, on the line that registers the
 * route — so a capability can never be advertised without its route existing.
 *
 * The delivery-reconciliation response reports these; the frontend requires
 * BOTH the capability and the data it needs. A response with no capability map
 * at all (an older backend) keeps the older key-presence behavior.
 */
final class Capabilities
{
    public const CLOSE_REMAINING = 'closeRemaining';
    public const RECEIVE_RETURN = 'receiveReturn';
    public const RELEASE_FOR_REPLAN = 'releaseForReplan';
    // 2026-09-25 refund register — deployed and enabled ahead of P4, per
    // the owner's dependency requirement (refund recording must exist
    // before P4 can create the excess-payment cases it answers).
    public const RECORD_REFUND = 'recordRefund';

    private const KNOWN = [self::CLOSE_REMAINING, self::RECEIVE_RETURN, self::RELEASE_FOR_REPLAN, self::RECORD_REFUND];

    /** @var array<string,bool> */
    private static array $enabled = [];

    public static function enable(string $name): void
    {
        if (!in_array($name, self::KNOWN, true)) {
            throw new \InvalidArgumentException("Unknown capability '$name'.");
        }
        self::$enabled[$name] = true;
    }

    public static function has(string $name): bool
    {
        return self::$enabled[$name] ?? false;
    }

    /** @return array{closeRemaining:bool,receiveReturn:bool,releaseForReplan:bool,recordRefund:bool} */
    public static function all(): array
    {
        return [
            self::CLOSE_REMAINING => self::has(self::CLOSE_REMAINING),
            self::RECEIVE_RETURN => self::has(self::RECEIVE_RETURN),
            self::RELEASE_FOR_REPLAN => self::has(self::RELEASE_FOR_REPLAN),
            self::RECORD_REFUND => self::has(self::RECORD_REFUND),
        ];
    }

    /** Test isolation only. */
    public static function reset(): void
    {
        self::$enabled = [];
    }
}
