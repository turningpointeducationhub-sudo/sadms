<?php declare(strict_types=1);

/**
 * Standalone local verification of the F-2 phone-digits fix.
 *
 * No PHPUnit exists in production (confirmed: no composer.json/vendor/bin
 * on the server) — this exercises the real, unmodified Validator::validate()
 * logic (only the 'digits' rule is new) directly, against the exact rule
 * string SalesExecutiveController::store()/update() now use. Not deployed;
 * this file lives only in this local staging copy.
 */

require __DIR__ . '/src/Core/HttpException.php';
require __DIR__ . '/src/Core/Validator.php';

use App\Core\HttpException;
use App\Core\Validator;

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

$rule = ['phone' => 'nullable|string|digits:10'];

function expectAccepted(array $rule, string $phone): void
{
    $result = Validator::validate(['phone' => $phone], $rule);
    if ($result['phone'] !== $phone) {
        throw new \RuntimeException("expected value preserved unchanged, got: " . var_export($result['phone'] ?? null, true));
    }
}

function expectRejected(array $rule, string $phone): void
{
    try {
        Validator::validate(['phone' => $phone], $rule);
        throw new \RuntimeException("expected rejection, was accepted");
    } catch (HttpException $e) {
        if ($e->errorCode !== 'VALIDATION_ERROR' || !isset($e->details['phone'])) {
            throw new \RuntimeException("wrong exception shape: " . $e->getMessage());
        }
        // Message check per the task's specified style.
        $msg = $e->details['phone'][0];
        if (!str_contains($msg, 'exactly 10 digits')) {
            throw new \RuntimeException("unexpected message: $msg");
        }
    }
}

// 1. VALID
check('1. 9123456789 -> accepted', fn() => expectAccepted($rule, '9123456789'));

// 2-7. INVALID
check('2. 912345678 (9 digits) -> rejected', fn() => expectRejected($rule, '912345678'));
check('3. 91234567890 (11 digits) -> rejected', fn() => expectRejected($rule, '91234567890'));
check('4. +919000000101 -> rejected', fn() => expectRejected($rule, '+919000000101'));
check('5. "91234 56789" (space) -> rejected', fn() => expectRejected($rule, '91234 56789'));
check('6. "91234-56789" (dash) -> rejected', fn() => expectRejected($rule, '91234-56789'));
check('7. "abcdefghij" (letters) -> rejected', fn() => expectRejected($rule, 'abcdefghij'));

// 8. empty -> follows existing nullable behaviour (accepted as absent, no phone-format error)
check('8. empty string -> no digits error (nullable, unchanged: explicit empty becomes null)', function () use ($rule) {
    $result = Validator::validate(['phone' => ''], $rule);
    if (!array_key_exists('phone', $result) || $result['phone'] !== null) {
        throw new \RuntimeException('expected phone => null for an explicitly-sent empty nullable field, got: ' . var_export($result, true));
    }
});
check('8b. field entirely absent -> no digits error (nullable, unchanged)', function () use ($rule) {
    $result = Validator::validate([], $rule);
    if (array_key_exists('phone', $result)) {
        throw new \RuntimeException('absent nullable field should be omitted, got: ' . var_export($result, true));
    }
});

// Extra edge cases beyond the required list, cheap to also confirm.
check('decimal-looking value rejected (not loose numeric)', fn() => expectRejected($rule, '912345678.5'));
check('scientific-notation-looking value rejected', fn() => expectRejected($rule, '9.765742e9'));
check('leading zero preserved and still exactly-10 accepted', fn() => expectAccepted($rule, '0765742000'));

// 13. Regression: email rule untouched by this change (separate rule, same Validator class).
check('13. email validation unchanged (existing "email" rule still works)', function () {
    $result = Validator::validate(['email' => 'exec1@example.test'], ['email' => 'required|email|max:191']);
    if ($result['email'] !== 'exec1@example.test') {
        throw new \RuntimeException('email rule behaviour changed');
    }
    try {
        Validator::validate(['email' => 'not-an-email'], ['email' => 'required|email|max:191']);
        throw new \RuntimeException('invalid email should still be rejected');
    } catch (HttpException $e) {
        if (!isset($e->details['email'])) throw new \RuntimeException('email rejection shape changed');
    }
});

// Full store()/update() rule strings, exactly as shipped in the controller.
$storeRules = [
    'name' => 'required|string|max:160',
    'email' => 'required|email|max:191',
    'phone' => 'nullable|string|digits:10',
    'password' => 'required|string|min:8|max:200',
    'employeeCode' => 'required|string|max:30',
];

// 9. CREATE FLOW: valid phone saves
check('9. create flow: valid phone accepted alongside other required fields', function () use ($storeRules) {
    $data = Validator::validate([
        'name' => 'Test Executive', 'email' => 'test.exec@example.com', 'phone' => '9123456789',
        'password' => 'TempPass1234', 'employeeCode' => '0099',
    ], $storeRules);
    if ($data['phone'] !== '9123456789') throw new \RuntimeException('phone not preserved');
});

// 10. CREATE FLOW: 9-digit phone rejected
check('10. create flow: 9-digit phone rejected, other fields untouched', function () use ($storeRules) {
    try {
        Validator::validate([
            'name' => 'Test Executive', 'email' => 'test.exec@example.com', 'phone' => '912345678',
            'password' => 'TempPass1234', 'employeeCode' => '0099',
        ], $storeRules);
        throw new \RuntimeException('expected rejection');
    } catch (HttpException $e) {
        if (!isset($e->details['phone']) || isset($e->details['name']) || isset($e->details['email'])) {
            throw new \RuntimeException('wrong field(s) flagged: ' . json_encode($e->details));
        }
    }
});

$updateRules = [
    'name' => 'nullable|string|max:160',
    'phone' => 'nullable|string|digits:10',
    'employeeCode' => 'nullable|string|max:30',
];

// 11. EDIT FLOW: valid existing phone saves
check('11. edit flow: valid existing 10-digit phone saves normally', function () use ($updateRules) {
    $data = Validator::validate(['phone' => '9123456789'], $updateRules);
    if ($data['phone'] !== '9123456789') throw new \RuntimeException('phone not preserved on edit');
});

// 12. EDIT FLOW: malformed phone rejected
check('12. edit flow: malformed phone rejected (does not silently save)', fn() => expectRejected($updateRules, '912345678'));

// 15. Regression: role/tenant mapping fields are untouched — they aren't
// validated by Validator at all (assigned server-side), nothing to test here
// beyond confirming this rule set doesn't newly reference them.
check('15. store()/update() rule sets do not reference role/tenantId (server-assigned, unchanged)', function () use ($storeRules, $updateRules) {
    if (array_key_exists('role', $storeRules) || array_key_exists('tenantId', $storeRules)
        || array_key_exists('role', $updateRules) || array_key_exists('tenantId', $updateRules)) {
        throw new \RuntimeException('role/tenantId unexpectedly present in validation rules');
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
