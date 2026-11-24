<?php declare(strict_types=1);

/**
 * P22 — SADMS Help Assistant static checks (no database, no AI): the versioned guide, the typed-text intent rules, the
 * role menus, the EN/HI/MR phrases, language detection and the per-role lookup list.
 * Run after every guide / intent / translation edit:   php test_assistant_knowledge.php
 */

require __DIR__ . '/src/autoload.php';

use App\Assistant\GuidedEngine;
use App\Assistant\Intents;
use App\Assistant\Knowledge;
use App\Assistant\Language;
use App\Assistant\Phrases;
use App\Assistant\Tools;

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo "FAIL: $label -- " . $e->getMessage() . "\n";
        $fail++;
    }
}

function must(bool $cond, string $why): void
{
    if (!$cond) {
        throw new RuntimeException($why);
    }
}

const ROLES = ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'DRIVER'];
// Same map as Tools::ROUTES (App.tsx route guards): a guide article may only link a screen its roles can open.
const ROUTE_ROLES = [
    '/' => ROLES, '/driver' => ['DRIVER'], '/orders' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'], '/orders/new' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'],
    '/retailers' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'], '/payment-summary' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'], '/attendance' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'],
    '/my-beat' => ['SALES_EXECUTIVE'], '/vehicle-plans' => ['SUPER_ADMIN'], '/settings/company' => ['SUPER_ADMIN'], '/ca-tally-export' => ['SUPER_ADMIN'],
];

$doc = Knowledge::doc();

check('guide has a version and verification note', function () use ($doc) {
    must(preg_match('/^\d{4}-\d{2}-\d{2}\.\d+$/', $doc['version']) === 1, 'version must look like 2026-10-07.1');
    must(strlen($doc['verifiedAgainst']) > 20, 'verifiedAgainst missing');
});

check('every article: unique id, valid roles, keywords, EN/HI/MR bodies, permitted screen', function () use ($doc) {
    $ids = [];
    foreach ($doc['articles'] as $a) {
        must(!isset($ids[$a['id']]), "duplicate id {$a['id']}");
        $ids[$a['id']] = true;
        must($a['roles'] !== [] && array_diff($a['roles'], ROLES) === [], "{$a['id']}: bad roles");
        must(count($a['keywords']) >= 3, "{$a['id']}: too few keywords");
        foreach (['en', 'hi', 'mr'] as $l) {
            must(mb_strlen(trim($a['body'][$l] ?? '')) >= 20, "{$a['id']}: missing $l body");
            must(mb_strlen(trim($a['title'][$l] ?? '')) >= 3, "{$a['id']}: missing $l title");
        }
        must(preg_match('/\p{Devanagari}/u', $a['body']['hi']) === 1 && preg_match('/\p{Devanagari}/u', $a['body']['mr']) === 1, "{$a['id']}: hi/mr must be Devanagari");
        must($a['body']['hi'] !== $a['body']['mr'], "{$a['id']}: hi and mr identical");
        $route = $a['screen']['route'] ?? null;
        must(isset(ROUTE_ROLES[$route]), "{$a['id']}: unknown screen $route");
        // At least one reader can open the screen. Others (e.g. Admin reading how drivers record a Full Delivery) get
        // the explanation without a button — Tools::addAction never offers a screen the caller's role cannot open.
        must(array_intersect($a['roles'], ROUTE_ROLES[$route]) !== [], "{$a['id']}: none of its roles can open $route");
    }
});

check('guide never tells staff to bypass rules', function () use ($doc) {
    foreach ($doc['articles'] as $a) {
        foreach ($a['body'] as $l => $t) {
            must(preg_match('/\b(sql|phpmyadmin|database|api call|curl)\b/i', $t) !== 1, "{$a['id']}/$l mentions a technical bypass");
        }
    }
});

check('search is role-filtered (driver never gets CA / Tally Export)', function () {
    foreach (['tally export', 'CA export blocked', 'टॅली export'] as $q) {
        foreach (Knowledge::search($q, 'DRIVER', 5) as $h) {
            must($h['id'] !== 'ca_export', "driver got ca_export for '$q'");
        }
    }
    must((Knowledge::search('tally export', 'SUPER_ADMIN', 1)[0]['id'] ?? '') === 'ca_export', 'admin should get ca_export');
});

check('common questions find the right article in all three languages', function () {
    $cases = [
        ['Customer accepted 7 out of 10 bags. What should I do?', 'DRIVER', 'partial_delivery'],
        ['ग्राहक ने 10 में से 7 बैग लिए', 'DRIVER', 'partial_delivery'],
        ['ग्राहकाने 10 पैकी 7 बॅग घेतल्या', 'DRIVER', 'partial_delivery'],
        ['Where do I record a returned product?', 'SALES_EXECUTIVE', 'returns_reconciliation'],
        ['UPI QR not showing', 'DRIVER', 'upi_qr'],
    ];
    foreach ($cases as [$q, $role, $want]) {
        $got = Knowledge::search($q, $role, 1)[0]['id'] ?? null;
        must($got === $want, "'$q' → $got, expected $want");
    }
});

check('language detection: native, Romanized, mixed', function () {
    $cases = [
        ['Which of my orders are pending?', 'en'], ['मेरे कौन से ऑर्डर लंबित हैं?', 'hi'], ['माझ्या कोणत्या ऑर्डर प्रलंबित आहेत?', 'mr'],
        ['Sharma ka kitna baki hai?', 'hi'], ['UPI QR ka disat nahi?', 'mr'], ['mala order cha status sanga, kay zala?', 'mr'],
        ['SO/2026-27/00001 ka payment kitna baki hai', 'hi'],
    ];
    foreach ($cases as [$t, $want]) {
        $got = Language::detect($t);
        must($got === $want, "'$t' → $got, expected $want");
    }
});

check('every phrase exists in en/hi/mr with the same placeholders', function () {
    $ref = new ReflectionClassConstant(Phrases::class, 'T');
    foreach ($ref->getValue() as $key => $row) {
        foreach (['en', 'hi', 'mr'] as $l) {
            must(isset($row[$l]) && $row[$l] !== '', "$key missing $l");
        }
        preg_match_all('/\{(\w+)\}/', $row['en'], $e);
        foreach (['hi', 'mr'] as $l) {
            preg_match_all('/\{(\w+)\}/', $row[$l], $x);
            $a = $e[1]; $b = $x[1]; sort($a); sort($b);
            must($a === $b, "$key/$l placeholders differ");
        }
    }
});

check('Indian amount format keeps exact paise', function () {
    must(Phrases::inr(1234567.5) === '12,34,567.50', Phrases::inr(1234567.5));
    must(Phrases::inr('200') === '200.00', Phrases::inr('200'));
    must(Phrases::inr(0.1) === '0.10', Phrases::inr(0.1));
});

check('lookups per role: drivers get no office data; only Admin gets CA export; retailers get nothing', function () {
    $names = fn (string $r): array => Tools::namesFor($r);
    must(!array_intersect(['find_orders', 'get_retailer_balance', 'check_order_placement', 'check_ca_export', 'retailer_picker', 'retailers_with_balance'], $names('DRIVER')), 'driver has office lookups');
    must(in_array('get_my_deliveries', $names('DRIVER'), true), 'driver lacks get_my_deliveries');
    must(!in_array('check_ca_export', $names('SALES_EXECUTIVE'), true), 'SE has CA export');
    must(in_array('check_ca_export', $names('SUPER_ADMIN'), true), 'admin lacks CA export');
    must($names('RETAILER') === [], 'retailer must have no lookups');
});

check('intent rules: valid roles, lower-case phrases, regexes compile, covered topics exist', function () {
    $ids = array_column(Knowledge::doc()['articles'], 'id');
    foreach (Intents::doc()['intents'] as $i) {
        must($i['roles'] !== [] && array_diff($i['roles'], ROLES) === [], "{$i['id']}: bad roles");
        foreach ($i['phrases'] ?? [] as $p) {
            must($p === mb_strtolower($p) && trim($p) === $p && $p !== '', "{$i['id']}: phrase '$p' must be trimmed lower-case");
        }
        foreach ($i['regex'] ?? [] as $re) {
            must(@preg_match('/' . $re . '/iu', '') !== false, "{$i['id']}: bad regex");
        }
        foreach ($i['covers'] ?? [] as $c) {
            must(in_array($c, $ids, true), "{$i['id']}: covers unknown topic $c");
        }
        if (str_starts_with($i['id'], 'help:')) {
            must(in_array(substr($i['id'], 5), $ids, true), "{$i['id']}: unknown topic");
        } else {
            foreach ($i['roles'] as $r) {
                must(in_array($i['id'], GuidedEngine::ROLE_INTENTS[$r], true), "{$i['id']} not allowed for $r");
            }
        }
    }
});

check('role menus offer only intents and topics that role may use', function () {
    foreach (GuidedEngine::MENUS as $role => $items) {
        foreach ($items as [$intent, $params, $key]) {
            must(in_array($intent, GuidedEngine::ROLE_INTENTS[$role], true), "$role menu: $intent not allowed");
            if ($intent === 'help') {
                must(Knowledge::article($params['topic'], $role) !== null, "$role menu: topic {$params['topic']} not readable");
            } else {
                must(Phrases::has($key), "$role menu: label $key missing");
            }
        }
    }
    must(!isset(GuidedEngine::ROLE_INTENTS['RETAILER']), 'retailer must have no intents');
});

check('typed phrases reach the right intent (EN/HI/MR/Romanized)', function () {
    $cases = [
        ['Which of my orders are pending?', 'SALES_EXECUTIVE', 'pending_orders'],
        ['मेरे कौन से ऑर्डर लंबित हैं?', 'SALES_EXECUTIVE', 'pending_orders'],
        ['माझ्या कोणत्या ऑर्डर प्रलंबित आहेत?', 'SUPER_ADMIN', 'pending_orders'],
        ['Sharma ka kitna baki hai?', 'SALES_EXECUTIVE', 'retailer_balance'],
        ['Sharma Kirana कडे किती थकबाकी आहे?', 'SALES_EXECUTIVE', 'retailer_balance'],
        ['Why is my order blocked?', 'SALES_EXECUTIVE', 'order_blocked'],
        ['Ganesh ki order kyu ruka hai', 'SALES_EXECUTIVE', 'order_blocked'],
        ['Why is the UPI QR not showing?', 'DRIVER', 'upi_help'],
        ['tally export blocked', 'SUPER_ADMIN', 'ca_export'],
        ['Customer accepted 7 out of 10 bags', 'DRIVER', 'help:partial_delivery'],
        ['ग्राहक ने 10 में से 7 बैग लिए', 'DRIVER', 'help:partial_delivery'],
        ['ग्राहकाने 10 पैकी 7 बॅग घेतल्या', 'DRIVER', 'help:partial_delivery'],
        ['customer refused the whole order', 'DRIVER', 'help:cancel_delivery'],
        ['परत आलेला माल कुठे नोंदवायचा?', 'SALES_EXECUTIVE', 'help:returns_reconciliation'],
        ['what is left on my trip', 'DRIVER', 'remaining_deliveries'],
        ['Why can I collect only ₹200?', 'DRIVER', 'collectible'],
        ['आज क्या हुआ', 'SUPER_ADMIN', 'today_summary'],
    ];
    foreach ($cases as [$t, $role, $want]) {
        $got = Intents::match($t, $role)[0]['intent'] ?? null;
        must($got === $want, "'$t' ($role) → $got, expected $want");
    }
    must((Intents::match('tally export', 'SALES_EXECUTIVE')[0]['intent'] ?? null) !== 'ca_export', 'SE must not match ca_export');
    must(Intents::match('what is the weather tomorrow', 'SALES_EXECUTIVE') === [], 'weather must match nothing');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
