<?php

declare(strict_types=1);

use SalesAgent\Pricing;

section('Pricing');

$pricing = Pricing::fromFile(dirname(__DIR__) . '/pricing.json');
$today = new DateTimeImmutable('2026-11-28', new DateTimeZone('Asia/Kolkata'));

test('5 field users on yearly billing fit Starter', function () use ($pricing, $today) {
    $q = $pricing->quote(5, 'annual', false, $today);
    same('Starter', $q['plan']);
    same(0, $q['extra_field_users']);
    same(2999, $q['monthly_subscription']);
    same(15000, $q['onboarding_fee']);
});

test('12 users: Starter plus 7 extra users is cheaper than Growth; onboarding follows team size', function () use ($pricing, $today) {
    $q = $pricing->quote(12, 'annual', false, $today);
    same('Starter', $q['plan']);
    same(7, $q['extra_field_users']);
    same(2999 + 7 * 349, $q['monthly_subscription']);
    same(25000, $q['onboarding_fee']);
    same(2, $q['office_logins_included']);
});

test('14 users switch to Growth (yearly) and 15 users to Growth (monthly)', function () use ($pricing, $today) {
    same('Growth', $pricing->quote(14, 'annual', false, $today)['plan']);
    same(5999, $pricing->quote(14, 'annual', false, $today)['monthly_subscription']);
    same('Growth', $pricing->quote(15, 'monthly', false, $today)['plan']);
    same(6999, $pricing->quote(15, 'monthly', false, $today)['monthly_subscription']);
});

test('33 users pick Pro over Growth plus extras; 45 users get Pro plus 5 extras', function () use ($pricing, $today) {
    same('Pro', $pricing->quote(33, 'annual', false, $today)['plan']);
    $q = $pricing->quote(45, 'annual', false, $today);
    same('Pro', $q['plan']);
    same(5, $q['extra_field_users']);
    same(11999 + 5 * 349, $q['monthly_subscription']);
    same(40000, $q['onboarding_fee']);
});

test('more than 60 users asks for a custom quotation', function () use ($pricing, $today) {
    $q = $pricing->quote(61, 'annual', true, $today);
    same(true, $q['custom_quote']);
    contains('custom quotation', $q['message']);
});

test('GST and founding offer arithmetic is exact to the rupee', function () use ($pricing, $today) {
    $q = $pricing->quote(12, 'annual', true, $today);
    same(65304, $q['first_year_subscription']);
    same(90304, $q['first_year_total_excluding_gst']);
    same(16255, $q['first_year_gst']);
    same(106559, $q['first_year_total_including_gst']);
    same(52243, $q['offer']['first_year_subscription_after_offer']);
    same(0, $q['offer']['onboarding_fee_after_offer']);
    same(61647, $q['offer']['first_year_total_including_gst']);
});

test('an expired offer is neither quoted nor shown in the prompt', function () use ($pricing) {
    $after = new DateTimeImmutable('2027-04-01');
    same(null, $pricing->quote(10, 'annual', true, $after)['offer']);
    contains('No offer is running', $pricing->renderForPrompt($after));
    contains('Founding customer offer', $pricing->renderForPrompt(new DateTimeImmutable('2027-03-31')));
});

test('invalid input is rejected', function () use ($pricing, $today) {
    foreach ([[0, 'annual'], [5, 'weekly']] as [$users, $billing]) {
        try {
            $pricing->quote($users, $billing, false, $today);
            throw new TestFailure('expected an exception');
        } catch (InvalidArgumentException) {
        }
    }
});

test('rupees use Indian digit grouping', function () {
    same('12,34,567', Pricing::indianNumber(1234567));
    same('999', Pricing::indianNumber(999));
    same('1,00,000', Pricing::indianNumber(100000));
});

test('the prompt price list states GST, extras, onboarding bands and the custom-quote limit', function () use ($pricing, $today) {
    $text = $pricing->renderForPrompt($today);
    contains('excluding 18% GST', $text);
    contains('₹349 per user per month', $text);
    contains('16 or more field users ₹40,000', $text);
    contains('More than 60 field users', $text);
});
