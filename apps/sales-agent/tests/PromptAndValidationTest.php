<?php

declare(strict_types=1);

use SalesAgent\Agent\LeadValidator;
use SalesAgent\Agent\Tools;
use SalesAgent\PromptBuilder;

section('Prompt builder');

test('the system prompt is deterministic, complete and fully filled in', function () {
    $h = Harness::make();
    $day = new DateTimeImmutable('2026-11-28');
    $a = $h->app->prompts->build($day, Tools::definitions());
    $b = $h->app->prompts->build($day->modify('+3 hours'), Tools::definitions());
    same($a['version'], $b['version'], 'same day, same version');
    same([], PromptBuilder::unfilledPlaceholders($a['text']));
    foreach (glob(dirname(__DIR__) . '/knowledge/*.md') as $file) {
        contains('<document name="' . basename($file) . '">', $a['text']);
    }
    contains('You are SADMS Sahayak', $a['text']);
    contains('Sales phone: +91 98000 00000', $a['text']);
    contains('https://wa.me/919800000000', $a['text']);
    not_contains('Today is', $a['text'], 'no clock time in the cached prompt');
});

test('the version changes with the model, and contact lines disappear when not configured', function () {
    $opus = Harness::make()->app->prompts->build(new DateTimeImmutable('2026-11-28'), Tools::definitions());
    $sonnet = Harness::make(['SALES_AGENT_MODEL' => 'claude-sonnet-5-5'])->app->prompts->build(new DateTimeImmutable('2026-11-28'), Tools::definitions());
    check($opus['version'] !== $sonnet['version']);
    $bare = Harness::make(['SALES_PHONE' => '', 'SALES_WHATSAPP' => ''])->app->prompts->build(new DateTimeImmutable('2026-11-28'), Tools::definitions());
    not_contains('Sales phone:', $bare['text']);
    contains('say the team will contact the visitor instead of inventing one', $bare['text']);
});

test('tool definitions are strict JSON schemas', function () {
    foreach (Tools::definitions() as $tool) {
        same(true, $tool['strict'], $tool['name']);
        same(false, $tool['input_schema']['additionalProperties'], $tool['name']);
        check(isset($tool['input_schema']['required']), $tool['name'] . ' has required');
    }
    same(['save_lead', 'calculate_quote', 'request_demo', 'handoff_to_human'], array_column(Tools::definitions(), 'name'));
});

section('Lead validation');

test('Indian mobile numbers are normalised; bad ones are rejected', function () {
    foreach (['98765 43210', '+91-98765-43210', '09876543210', '919876543210', '(98765) 43210'] as $raw) {
        same('+919876543210', LeadValidator::normalizePhone($raw), $raw);
    }
    same('+14155550100', LeadValidator::normalizePhone('+1 415 555 0100'));
    same(null, LeadValidator::normalizePhone('12345'));
    same(null, LeadValidator::normalizePhone('5876543210'), 'Indian mobiles start with 6-9');
    same(null, LeadValidator::normalizePhone('+91 12345 67890'));
});

test('lead fields are typed, trimmed, stripped and limited', function () {
    [$clean, $problems] = LeadValidator::clean([
        'name' => "  Ramesh\x00 Patil\u{202E}  ",
        'business_name' => str_repeat('A', 400),
        'phone' => 'call me',
        'email' => 'Owner@Example.IN',
        'business_type' => 'distributor',
        'interest_level' => 'scorching',
        'salesmen_count' => 12,
        'drivers_count' => '3',
        'retailers_count' => -5,
        'consent_to_contact' => 'yes',
    ]);
    same('Ramesh Patil', $clean['name']);
    same(150, mb_strlen($clean['business_name']));
    same('owner@example.in', $clean['email']);
    same('distributor', $clean['business_type']);
    same(12, $clean['salesmen_count']);
    same(3, $clean['drivers_count']);
    check(!isset($clean['phone']) && !isset($clean['interest_level']) && !isset($clean['retailers_count']) && !isset($clean['consent_to_contact']));
    same(4, count($problems), implode(' | ', $problems));
});
