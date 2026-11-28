<?php

declare(strict_types=1);

namespace SalesAgent;

/**
 * The price list (pricing.json) and every calculation on it. The AI never does price arithmetic:
 * it calls the calculate_quote tool, which lands here.
 */
final class Pricing
{
    /** @var list<array<string, mixed>> */
    private array $plans;

    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
        if (empty($data['plans']) || !is_array($data['plans'])) {
            throw new \InvalidArgumentException('pricing.json has no plans');
        }
        $plans = [];
        foreach ($data['plans'] as $plan) {
            foreach (['name', 'max_field_users', 'office_logins', 'monthly_price_annual_billing', 'monthly_price_monthly_billing', 'onboarding_fee'] as $key) {
                if (!isset($plan[$key])) {
                    throw new \InvalidArgumentException("pricing.json plan is missing '{$key}'");
                }
            }
            $plans[] = $plan;
        }
        usort($plans, static fn (array $a, array $b): int => $a['max_field_users'] <=> $b['max_field_users']);
        $this->plans = $plans;
    }

    public static function fromFile(string $path): self
    {
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new \RuntimeException("Cannot read price list at {$path}");
        }

        return new self(json_decode($json, true, 64, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->data;
    }

    /** @return list<array<string, mixed>> plans sorted by team size */
    public function plans(): array
    {
        return $this->plans;
    }

    public function gstPercent(): int
    {
        return (int) ($this->data['gst_percent'] ?? 18);
    }

    public function extraUserPrice(string $billing): int
    {
        $extra = $this->data['extra_field_user_monthly'] ?? 0;
        if (is_array($extra)) {
            return (int) ($billing === 'monthly' ? ($extra['monthly_billing'] ?? 0) : ($extra['annual_billing'] ?? 0));
        }

        return (int) $extra;
    }

    public function customQuoteAbove(): int
    {
        return (int) ($this->data['custom_quote_above_field_users'] ?? 60);
    }

    /** @return array<string, mixed>|null the first active offer that has not expired */
    public function activeOffer(\DateTimeImmutable $today): ?array
    {
        foreach ($this->data['offers'] ?? [] as $offer) {
            if (empty($offer['active'])) {
                continue;
            }
            if (!empty($offer['valid_until']) && $today->format('Y-m-d') > (string) $offer['valid_until']) {
                continue;
            }

            return $offer;
        }

        return null;
    }

    /**
     * @return array<string, mixed> a quote for the agent to read out (all amounts in whole rupees)
     */
    public function quote(int $fieldUsers, string $billing, bool $includeOffer, \DateTimeImmutable $today): array
    {
        if ($fieldUsers < 1) {
            throw new \InvalidArgumentException('field_users must be at least 1');
        }
        if (!in_array($billing, ['annual', 'monthly'], true)) {
            throw new \InvalidArgumentException("billing must be 'annual' or 'monthly'");
        }
        if ($fieldUsers > $this->customQuoteAbove()) {
            return [
                'field_users' => $fieldUsers,
                'custom_quote' => true,
                'message' => sprintf(
                    'For more than %d field users the team prepares a custom quotation. Offer a call with the team (handoff_to_human).',
                    $this->customQuoteAbove(),
                ),
            ];
        }

        $extraPrice = $this->extraUserPrice($billing);
        $best = null;
        foreach ($this->plans as $plan) {
            $extraUsers = max(0, $fieldUsers - (int) $plan['max_field_users']);
            $base = (int) ($billing === 'annual' ? $plan['monthly_price_annual_billing'] : $plan['monthly_price_monthly_billing']);
            $monthly = $base + $extraUsers * $extraPrice;
            if ($best === null || $monthly < $best['monthly']) {
                $best = ['plan' => $plan, 'extra' => $extraUsers, 'monthly' => $monthly, 'base' => $base];
            }
        }

        // Onboarding follows team size: the smallest plan whose limit covers the team, else the largest plan.
        $onboarding = (int) end($this->plans)['onboarding_fee'];
        foreach ($this->plans as $plan) {
            if ($fieldUsers <= (int) $plan['max_field_users']) {
                $onboarding = (int) $plan['onboarding_fee'];
                break;
            }
        }

        $gst = $this->gstPercent();
        $firstYearSubscription = $best['monthly'] * 12;
        $quote = [
            'field_users' => $fieldUsers,
            'billing' => $billing,
            'plan' => $best['plan']['name'],
            'plan_monthly_price' => $best['base'],
            'field_users_included_in_plan' => (int) $best['plan']['max_field_users'],
            'extra_field_users' => $best['extra'],
            'extra_field_user_price_per_month' => $extraPrice,
            'office_logins_included' => (int) $best['plan']['office_logins'],
            'monthly_subscription' => $best['monthly'],
            'first_year_subscription' => $firstYearSubscription,
            'onboarding_fee' => $onboarding,
            'gst_percent' => $gst,
            'first_year_total_excluding_gst' => $firstYearSubscription + $onboarding,
            'first_year_gst' => self::percentOf($firstYearSubscription + $onboarding, $gst),
            'first_year_total_including_gst' => $firstYearSubscription + $onboarding + self::percentOf($firstYearSubscription + $onboarding, $gst),
            'offer' => null,
            'notes' => [
                'All amounts are in rupees and exclude GST unless the field name says otherwise.',
                $billing === 'annual'
                    ? 'Annual billing: the first year subscription is paid in advance.'
                    : 'Monthly billing: the monthly subscription is paid every month.',
                'This is an estimate; the team sends the final quotation.',
            ],
        ];

        $offer = $includeOffer ? $this->activeOffer($today) : null;
        if ($offer !== null) {
            $subscriptionAfter = self::applyDiscount($firstYearSubscription, (int) ($offer['first_year_subscription_discount_percent'] ?? 0));
            $onboardingAfter = self::applyDiscount($onboarding, (int) ($offer['onboarding_discount_percent'] ?? 0));
            $totalAfter = $subscriptionAfter + $onboardingAfter;
            $quote['offer'] = [
                'name' => (string) ($offer['name'] ?? 'Launch offer'),
                'description' => (string) ($offer['description'] ?? ''),
                'valid_until' => (string) ($offer['valid_until'] ?? ''),
                'first_year_subscription_after_offer' => $subscriptionAfter,
                'onboarding_fee_after_offer' => $onboardingAfter,
                'first_year_total_excluding_gst' => $totalAfter,
                'first_year_total_including_gst' => $totalAfter + self::percentOf($totalAfter, $gst),
            ];
        }

        return $quote;
    }

    /**
     * The price list as the agent reads it. Deterministic for a given day (keeps the prompt cache warm).
     */
    public function renderForPrompt(\DateTimeImmutable $today): string
    {
        $rupees = static fn (int $n): string => '₹' . self::indianNumber($n);
        $lines = [];
        $lines[] = 'All prices in rupees, excluding ' . $this->gstPercent() . '% GST.';
        $lines[] = '';
        $lines[] = '| Plan | Field users included | Office logins | Per month, billed yearly | Per month, billed monthly |';
        $lines[] = '| --- | --- | --- | --- | --- |';
        foreach ($this->plans as $plan) {
            $lines[] = sprintf(
                '| %s | up to %d | %d | %s | %s |',
                $plan['name'],
                $plan['max_field_users'],
                $plan['office_logins'],
                $rupees((int) $plan['monthly_price_annual_billing']),
                $rupees((int) $plan['monthly_price_monthly_billing']),
            );
        }
        $lines[] = '';
        $lines[] = sprintf(
            '- Extra field users can be added to any plan: %s per user per month on yearly billing, %s on monthly billing. calculate_quote picks the cheapest plan-plus-extras combination.',
            $rupees($this->extraUserPrice('annual')),
            $rupees($this->extraUserPrice('monthly')),
        );
        $bands = [];
        $previous = 0;
        $lastIndex = count($this->plans) - 1;
        foreach ($this->plans as $index => $plan) {
            $bands[] = $index === $lastIndex
                ? sprintf('%d or more field users %s', $previous + 1, $rupees((int) $plan['onboarding_fee']))
                : sprintf('%d-%d field users %s', $previous + 1, $plan['max_field_users'], $rupees((int) $plan['onboarding_fee']));
            $previous = (int) $plan['max_field_users'];
        }
        $lines[] = '- One-time onboarding fee by team size: ' . implode('; ', $bands) . '.';
        $lines[] = sprintf('- More than %d field users: custom quotation from the team.', $this->customQuoteAbove());
        if (!empty($this->data['field_user_definition'])) {
            $lines[] = '- ' . $this->data['field_user_definition'];
        }
        if (!empty($this->data['included'])) {
            $lines[] = '- Included in every plan: ' . implode('; ', $this->data['included']) . '.';
        }
        if (!empty($this->data['onboarding_includes'])) {
            $lines[] = '- Onboarding includes: ' . implode('; ', $this->data['onboarding_includes']) . '.';
        }
        $offer = $this->activeOffer($today);
        if ($offer !== null) {
            $lines[] = sprintf(
                '- Current offer: %s, valid until %s. %s',
                $offer['name'] ?? 'Launch offer',
                $offer['valid_until'] ?? 'further notice',
                $offer['description'] ?? '',
            );
        } else {
            $lines[] = '- No offer is running right now. Do not offer any discount.';
        }
        if (!empty($this->data['trial'])) {
            $lines[] = '- Trial: ' . $this->data['trial'];
        }
        foreach ($this->data['terms'] ?? [] as $term) {
            $lines[] = '- Terms: ' . $term;
        }
        if (!empty($this->data['custom_work'])) {
            $lines[] = '- Custom work: ' . $this->data['custom_work'];
        }

        return implode("\n", $lines);
    }

    public static function indianNumber(int $n): string
    {
        $negative = $n < 0;
        $digits = (string) abs($n);
        if (strlen($digits) > 3) {
            $last3 = substr($digits, -3);
            $rest = substr($digits, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) ?? $rest;
            $digits = $rest . ',' . $last3;
        }

        return ($negative ? '-' : '') . $digits;
    }

    private static function percentOf(int $amount, int $percent): int
    {
        return (int) round($amount * $percent / 100, 0, PHP_ROUND_HALF_UP);
    }

    private static function applyDiscount(int $amount, int $percent): int
    {
        $percent = max(0, min(100, $percent));

        return $amount - self::percentOf($amount, $percent);
    }
}
