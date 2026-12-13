<?php

declare(strict_types=1);

/*
 * Price estimate from pricing.json (same code the AI uses). No API key or database needed.
 *   php bin/quote.php 12            12 field users, yearly billing, with the current offer
 *   php bin/quote.php 12 monthly    monthly billing
 *   php bin/quote.php 12 annual no-offer
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

require dirname(__DIR__) . '/vendor/autoload.php';

$users = (int) ($argv[1] ?? 0);
$billing = $argv[2] ?? 'annual';
$withOffer = ($argv[3] ?? '') !== 'no-offer';
if ($users < 1 || !in_array($billing, ['annual', 'monthly'], true)) {
    fwrite(STDERR, "Usage: php bin/quote.php <field-users> [annual|monthly] [no-offer]\n");
    exit(1);
}

$pricing = \SalesAgent\Pricing::fromFile(dirname(__DIR__) . '/pricing.json');
$quote = $pricing->quote($users, $billing, $withOffer, new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')));
echo json_encode($quote, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
