<?php declare(strict_types=1);

namespace App\Domain;

use App\Support\Money;

/**
 * TallyPrime XML — the formats, and how to read TallyPrime's answer. No database access.
 *
 * Requests use the classic "Import Data" envelope that TallyPrime (and Tally.ERP 9) accept over its HTTP port and from
 * a file via Import > Transactions/Masters, so a request can also be tested by hand in a scratch company:
 *
 *   <ENVELOPE><HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER>
 *    <BODY><IMPORTDATA><REQUESTDESC><REPORTNAME>All Masters|Vouchers</REPORTNAME>
 *      <STATICVARIABLES><SVCURRENTCOMPANY>…</SVCURRENTCOMPANY>[<IMPORTDUPS>@@DUPIGNORE</IMPORTDUPS>]</STATICVARIABLES>
 *    </REQUESTDESC><REQUESTDATA><TALLYMESSAGE xmlns:UDF="TallyUDF">…</TALLYMESSAGE></REQUESTDATA></IMPORTDATA></BODY>
 *   </ENVELOPE>
 *
 * Sign convention (Tally's): a debit is a NEGATIVE amount with ISDEEMEDPOSITIVE=Yes, a credit a positive amount with
 * ISDEEMEDPOSITIVE=No; every voucher's amounts sum to exactly zero.
 *
 * Amounts are the stored decimal strings, formatted to 2 dp — never floats.
 */
final class TallyXml
{
    /** GST state code => state name as TallyPrime lists it. */
    public const STATES = [
        '01' => 'Jammu & Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
        '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura',
        '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha',
        '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat', '26' => 'Dadra & Nagar Haveli and Daman & Diu',
        '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa', '31' => 'Lakshadweep', '32' => 'Kerala',
        '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman & Nicobar Islands', '36' => 'Telangana',
        '37' => 'Andhra Pradesh', '38' => 'Ladakh', '97' => 'Other Territory',
    ];

    /** Import result counters TallyPrime reports. */
    private const COUNTERS = ['CREATED', 'ALTERED', 'DELETED', 'COMBINED', 'IGNORED', 'ERRORS', 'CANCELLED', 'EXCEPTIONS'];

    /** XML text: escaped, with characters XML 1.0 cannot carry removed (TallyPrime rejects the whole request otherwise). */
    public static function esc(?string $value): string
    {
        $value = (string) $value;
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** <TAG>text</TAG>, or nothing for an empty value. */
    public static function tag(string $name, ?string $value): string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? '' : "<$name>" . self::esc($value) . "</$name>";
    }

    /** "1403" -> "1403.00", "-0.5" -> "-0.50". */
    public static function amount(string $value): string
    {
        $value = Money::money($value);

        return $value === '-0.00' ? '0.00' : $value;
    }

    /** Negated amount, for the debit side. */
    public static function neg(string $value): string
    {
        return self::amount(Money::sub('0', $value));
    }

    /** "2026-11-05" -> "20261105" (element dates). */
    public static function date(string $ymd): string
    {
        return str_replace('-', '', substr($ymd, 0, 10));
    }

    /** "2026-11-05" -> "05-Nov-2026" (the DATE attribute used to find a voucher for Cancel). */
    public static function attrDate(string $ymd): string
    {
        return (new \DateTimeImmutable(substr($ymd, 0, 10)))->format('d-M-Y');
    }

    /** "5.000" + "BAG" -> "5 BAG"; "2.500" -> "2.5 BAG". */
    public static function qty(string $quantity, string $unit): string
    {
        return self::trimDecimal(Money::round($quantity, 3)) . ' ' . $unit;
    }

    /** Net rate per unit, to at most 4 decimals (at least 2): "180.00/BAG", "232.375/NOS". */
    public static function rate(string $taxable, string $quantity, string $unit): string
    {
        $rate = Money::compare($quantity, '0') === 0 ? '0' : Money::div($taxable, $quantity);
        $rate = Money::round($rate, 4);
        [$whole, $frac] = array_pad(explode('.', $rate), 2, '');
        $frac = rtrim($frac, '0');
        $frac = str_pad($frac, 2, '0');

        return $whole . '.' . $frac . '/' . $unit;
    }

    public static function stateName(?string $code): ?string
    {
        $code = $code === null ? '' : str_pad(trim($code), 2, '0', STR_PAD_LEFT);

        return self::STATES[$code] ?? null;
    }

    /** The full request: one Import Data envelope for the configured company. */
    public static function importEnvelope(string $reportName, string $company, string $objects, bool $ignoreDuplicates): string
    {
        $vars = '<SVCURRENTCOMPANY>' . self::esc($company) . '</SVCURRENTCOMPANY>';
        if ($ignoreDuplicates) {
            // An existing master of the same name is left exactly as the CA keeps it — never overwritten.
            $vars .= '<IMPORTDUPS>@@DUPIGNORE</IMPORTDUPS>';
        }

        return "<ENVELOPE>\n<HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER>\n<BODY><IMPORTDATA>\n"
            . '<REQUESTDESC><REPORTNAME>' . self::esc($reportName) . "</REPORTNAME><STATICVARIABLES>$vars</STATICVARIABLES></REQUESTDESC>\n"
            . "<REQUESTDATA><TALLYMESSAGE xmlns:UDF=\"TallyUDF\">\n$objects\n</TALLYMESSAGE></REQUESTDATA>\n"
            . "</IMPORTDATA></BODY>\n</ENVELOPE>\n";
    }

    /**
     * Read TallyPrime's import answer. Tolerant of both the classic <RESPONSE> form and the newer
     * <ENVELOPE>…<IMPORTRESULT> form: counters are found by tag name wherever they are.
     *
     * @return array{recognized:bool,counters:array<string,int>,lineErrors:list<string>,lastVoucherId:?string,text:string}
     */
    public static function parseImportResponse(string $xml): array
    {
        $counters = [];
        $recognized = false;
        foreach (self::COUNTERS as $tag) {
            if (preg_match('#<' . $tag . '>\s*(-?\d+)\s*</' . $tag . '>#i', $xml, $m) === 1) {
                $counters[$tag] = (int) $m[1];
                $recognized = true;
            } else {
                $counters[$tag] = 0;
            }
        }
        preg_match_all('#<LINEERROR>(.*?)</LINEERROR>#is', $xml, $m);
        $lineErrors = array_values(array_filter(array_map(
            static fn (string $e): string => trim(html_entity_decode(strip_tags($e), ENT_QUOTES | ENT_XML1, 'UTF-8')), $m[1] ?? [])));
        $lastVoucherId = preg_match('#<LASTVCHID>\s*(\d+)\s*</LASTVCHID>#i', $xml, $v) === 1 ? $v[1] : null;
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8')) ?? '');

        return ['recognized' => $recognized, 'counters' => $counters, 'lineErrors' => $lineErrors, 'lastVoucherId' => $lastVoucherId,
            'text' => mb_substr($text, 0, 1000)];
    }

    /**
     * What a TallyPrime answer means for a job.
     *
     * $category: MASTER (create-if-missing), VOUCHER (create) or CANCEL. RETRY = a passing condition (the company is not
     * open) — the job goes back to the queue instead of failing.
     *
     * @return array{status:'SYNCED'|'FAILED'|'RETRY',message:string,code:?string,parsed:array}
     */
    public static function classify(string $category, string $response): array
    {
        $p = self::parseImportResponse($response);
        $c = $p['counters'];
        $errorText = implode(' | ', $p['lineErrors']);

        if (!$p['recognized']) {
            if (self::companyNotOpen($p['text'])) {
                return self::outcome('RETRY', 'The Tally company is not open in TallyPrime: ' . $p['text'], 'COMPANY_NOT_OPEN', $p);
            }

            return self::outcome('FAILED', 'Unexpected answer from TallyPrime: ' . ($p['text'] === '' ? '(empty)' : $p['text']), 'UNEXPECTED_RESPONSE', $p);
        }

        if ($c['ERRORS'] > 0 || $c['EXCEPTIONS'] > 0 || $p['lineErrors'] !== []) {
            if ($p['lineErrors'] !== [] && self::companyNotOpen($errorText)) {
                return self::outcome('RETRY', 'The Tally company is not open in TallyPrime: ' . $errorText, 'COMPANY_NOT_OPEN', $p);
            }
            if ($category === 'MASTER' && $p['lineErrors'] !== []
                && count(array_filter($p['lineErrors'], static fn (string $e): bool => preg_match('/already exists|duplicate/i', $e) !== 1)) === 0) {
                return self::outcome('SYNCED', 'Already in Tally (left unchanged).', null, $p);
            }

            return self::outcome('FAILED', $errorText !== '' ? $errorText
                : sprintf('TallyPrime reported %d error(s) and %d exception(s) without a message.', $c['ERRORS'], $c['EXCEPTIONS']), 'TALLY_ERROR', $p);
        }

        if ($category === 'MASTER') {
            $done = $c['CREATED'] + $c['ALTERED'] + $c['COMBINED'];

            return self::outcome('SYNCED', $done > 0 ? 'Created in Tally.' : 'Already in Tally (left unchanged).', null, $p);
        }
        if ($category === 'CANCEL') {
            return $c['CANCELLED'] + $c['ALTERED'] > 0
                ? self::outcome('SYNCED', 'Cancelled in Tally.', null, $p)
                : self::outcome('FAILED', 'TallyPrime did not confirm the cancellation (nothing cancelled or altered). Check the voucher in Tally.', 'NOT_CANCELLED', $p);
        }
        if ($c['CREATED'] + $c['COMBINED'] > 0) {
            return self::outcome('SYNCED', 'Created in Tally' . ($p['lastVoucherId'] !== null ? ' (voucher id ' . $p['lastVoucherId'] . ').' : '.'), null, $p);
        }
        if ($c['ALTERED'] > 0) {
            // Same REMOTEID sent again (e.g. an answer lost on the way back): TallyPrime updated the voucher it already had.
            return self::outcome('SYNCED', 'Already in Tally — updated the existing voucher, no duplicate created.', null, $p);
        }
        if ($c['IGNORED'] > 0) {
            return self::outcome('SYNCED', 'Already in Tally (TallyPrime ignored the duplicate).', null, $p);
        }

        return self::outcome('FAILED', 'TallyPrime created nothing and reported no error. Check the voucher type and company in Tally.', 'NOTHING_CREATED', $p);
    }

    /** One-line summary of the counters, for the job list. */
    public static function summary(array $parsed): string
    {
        $parts = [];
        foreach ($parsed['counters'] ?? [] as $name => $count) {
            if ($count > 0) {
                $parts[] = strtolower($name) . ' ' . $count;
            }
        }
        if (($parsed['lastVoucherId'] ?? null) !== null) {
            $parts[] = 'voucher id ' . $parsed['lastVoucherId'];
        }

        return $parts === [] ? 'no changes' : implode(', ', $parts);
    }

    private static function companyNotOpen(string $text): bool
    {
        return preg_match('/compan(y|ies)/i', $text) === 1
            && preg_match('/not (found|loaded|open|opened|selected|exist)|could not|cannot|can\'t|unable|no company|does not exist/i', $text) === 1;
    }

    private static function outcome(string $status, string $message, ?string $code, array $parsed): array
    {
        return ['status' => $status, 'message' => mb_substr($message, 0, 1000), 'code' => $code, 'parsed' => $parsed];
    }

    private static function trimDecimal(string $value): string
    {
        if (!str_contains($value, '.')) {
            return $value;
        }
        $value = rtrim(rtrim($value, '0'), '.');

        return $value === '' || $value === '-' ? '0' : $value;
    }
}
