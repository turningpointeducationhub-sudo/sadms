<?php declare(strict_types=1);

namespace App\Support;

/**
 * Indian GST.
 *
 * One place, deliberately. The subtle case is inclusive pricing: when a price
 * already contains GST, the taxable value must be BACKED OUT
 * (amount x 100 / (100 + rate)), not have tax added on top. Getting that wrong
 * overcharges every customer by the tax rate and stays invisible until someone
 * reconciles a GSTR-1.
 */
final class Gst
{
    /**
     * Tax for one order line.
     *
     * Place of supply decides the split: same state means CGST + SGST at half
     * the rate each; different states mean IGST at the full rate. The total is
     * identical either way — it is the presentation on the invoice, and the
     * return, that differs.
     */
    public static function line(
        string $quantity,
        string $unitPrice,
        string $discountAmount,
        string $taxRate,
        string $cessRate,
        bool $isTaxInclusive,
        bool $isInterState,
    ): array {
        $gross = Money::mul($quantity, $unitPrice);
        $net = Money::sub($gross, $discountAmount);

        if ($isTaxInclusive) {
            // Back the tax out of a price that already contains it.
            $divisor = Money::add('100', $taxRate, $cessRate);
            $taxable = Money::div(Money::mul($net, '100'), $divisor);
        } else {
            $taxable = $net;
        }

        $taxable = Money::money($taxable);

        $taxAmount = Money::money(Money::div(Money::mul($taxable, $taxRate), '100'));
        $cessAmount = Money::money(Money::div(Money::mul($taxable, $cessRate), '100'));

        if ($isInterState) {
            $cgst = '0.00';
            $sgst = '0.00';
            $igst = $taxAmount;
        } else {
            // Halve the rate, not the computed tax, then round each — otherwise
            // an odd paisa can make the two halves fail to sum to the whole.
            $half = Money::div($taxAmount, '2');
            $cgst = Money::money($half);
            $sgst = Money::money(Money::sub($taxAmount, $cgst));
            $igst = '0.00';
        }

        return [
            'taxableAmount' => $taxable,
            'cgstAmount' => $cgst,
            'sgstAmount' => $sgst,
            'igstAmount' => $igst,
            'cessAmount' => $cessAmount,
            'lineTotal' => Money::money(
                Money::add($taxable, $cgst, $sgst, $igst, $cessAmount)
            ),
        ];
    }

    /** Same state code means an intra-state supply. */
    public static function isInterState(?string $sellerState, ?string $buyerState): bool
    {
        if ($sellerState === null || $buyerState === null) {
            return false;
        }

        return $sellerState !== $buyerState;
    }

    /**
     * GSTIN validity, including the check digit.
     *
     * `29AAGCB7383J1ZN` looks perfectly valid and fails the checksum. A
     * regex-only check accepts exactly the typos that break a GSTR-1 filing
     * months later, so the base-36 check digit is verified here.
     */
    public static function isValidGstin(string $gstin): bool
    {
        $gstin = strtoupper(trim($gstin));

        if (!preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $gstin)) {
            return false;
        }

        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $sum = 0;

        for ($i = 0; $i < 14; $i++) {
            $value = strpos($alphabet, $gstin[$i]);
            if ($value === false) {
                return false;
            }

            // Alternating weights of 1 and 2, with the product folded back
            // into base 36 — the same shape as a Luhn check.
            $product = $value * (($i % 2 === 0) ? 1 : 2);
            $sum += intdiv($product, 36) + ($product % 36);
        }

        $expected = $alphabet[(36 - ($sum % 36)) % 36];

        return $gstin[14] === $expected;
    }

    /**
     * Amount in words, Indian style.
     *
     * Lakh and crore grouping, not the western thousand/million — a tax
     * invoice reading "one million rupees" would look wrong to every person
     * who has to sign it.
     */
    public static function amountInWords(string $amount): string
    {
        $amount = Money::money($amount);
        [$rupees, $paise] = array_pad(explode('.', $amount), 2, '00');

        $words = self::numberToWords((int) $rupees);
        $text = ucfirst(trim($words)) . ' rupees';

        if ((int) $paise > 0) {
            $text .= ' and ' . trim(self::numberToWords((int) $paise)) . ' paise';
        }

        return $text . ' only';
    }

    private static function numberToWords(int $number): string
    {
        if ($number === 0) {
            return 'zero';
        }

        $ones = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight',
                 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen',
                 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
        $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy',
                 'eighty', 'ninety'];

        $chunk = static function (int $n) use ($ones, $tens): string {
            $out = '';
            if ($n >= 100) {
                $out .= $ones[intdiv($n, 100)] . ' hundred ';
                $n %= 100;
            }
            if ($n >= 20) {
                $out .= $tens[intdiv($n, 10)] . ' ';
                $n %= 10;
            }
            if ($n > 0) {
                $out .= $ones[$n] . ' ';
            }

            return $out;
        };

        $words = '';

        // Indian grouping: crore, lakh, thousand, then the last three digits.
        foreach ([10000000 => 'crore', 100000 => 'lakh', 1000 => 'thousand'] as $unit => $label) {
            if ($number >= $unit) {
                $words .= $chunk(intdiv($number, $unit)) . $label . ' ';
                $number %= $unit;
            }
        }

        return $words . $chunk($number);
    }
}
