<?php declare(strict_types=1);

namespace App\Domain;

use App\Support\Money;

/**
 * The ledger and inventory lines of one Tally voucher, with a running total so the voucher can be proved to balance
 * (sum of every amount = 0.00) before it is ever sent. Amounts are Tally-signed: negative = debit.
 */
final class TallyEntries
{
    /** @var list<string> */
    private array $parts = [];
    private string $sum = '0';

    /**
     * @param string $amount Tally-signed amount ("-1403.00" debit, "101.50" credit)
     * @param ?bool $debit nature of the line; null = from the sign (a zero line needs it said)
     */
    public function ledger(string $listTag, string $ledger, string $amount, bool $isParty = false, string $bills = '', ?bool $debit = null): void
    {
        $debit ??= str_starts_with($amount, '-');
        $this->parts[] = "<$listTag>" . TallyXml::tag('LEDGERNAME', $ledger)
            . '<ISDEEMEDPOSITIVE>' . ($debit ? 'Yes' : 'No') . '</ISDEEMEDPOSITIVE>'
            . ($isParty ? '<ISPARTYLEDGER>Yes</ISPARTYLEDGER>' : '')
            . '<AMOUNT>' . TallyXml::amount($amount) . '</AMOUNT>'
            . $bills . "</$listTag>";
        $this->sum = Money::add($this->sum, $amount);
    }

    /** One stock line: quantity, net rate, taxable amount, and its sales-ledger allocation. A return is a debit. */
    public function inventory(string $item, string $unit, string $quantity, string $taxable, string $salesLedger, bool $isReturn): void
    {
        $amount = $isReturn ? TallyXml::neg($taxable) : TallyXml::amount($taxable);
        $deemed = $isReturn ? 'Yes' : 'No';
        $qty = TallyXml::esc(TallyXml::qty($quantity, $unit));
        $this->parts[] = '<ALLINVENTORYENTRIES.LIST>' . TallyXml::tag('STOCKITEMNAME', $item)
            . "<ISDEEMEDPOSITIVE>$deemed</ISDEEMEDPOSITIVE>"
            . '<RATE>' . TallyXml::esc(TallyXml::rate($taxable, $quantity, $unit)) . '</RATE>'
            . "<AMOUNT>$amount</AMOUNT><ACTUALQTY>$qty</ACTUALQTY><BILLEDQTY>$qty</BILLEDQTY>"
            . '<ACCOUNTINGALLOCATIONS.LIST>' . TallyXml::tag('LEDGERNAME', $salesLedger)
            . "<ISDEEMEDPOSITIVE>$deemed</ISDEEMEDPOSITIVE><AMOUNT>$amount</AMOUNT></ACCOUNTINGALLOCATIONS.LIST>"
            . '</ALLINVENTORYENTRIES.LIST>';
        $this->sum = Money::add($this->sum, $amount);
    }

    public function balances(): bool
    {
        return Money::isZero(Money::money($this->sum));
    }

    public function difference(): string
    {
        return Money::money($this->sum);
    }

    public function xml(): string
    {
        return implode("\n", $this->parts) . "\n";
    }
}
