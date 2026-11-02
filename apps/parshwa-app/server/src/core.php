<?php
declare(strict_types=1);

// ---------------------------------------------------------------- config

function cfg(string $key, $default = null)
{
    $value = $GLOBALS['PTC_CONFIG'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

// ---------------------------------------------------------------- database

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $c = cfg('db');
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    if (($c['driver'] ?? 'mysql') === 'sqlite') {
        $dir = dirname($c['path']);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $pdo = new PDO('sqlite:' . $c['path'], null, null, $opts);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
    } else {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'] ?? 3306, $c['name']);
        $pdo = new PDO($dsn, $c['user'], $c['pass'], $opts);
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }
    return $pdo;
}

function is_sqlite(): bool
{
    return (cfg('db.driver') ?? 'mysql') === 'sqlite';
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function scalar(string $sql, array $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function insert(string $table, array $data): int
{
    $cols = array_keys($data);
    $sql = sprintf(
        'INSERT INTO %s (%s) VALUES (%s)',
        $table,
        implode(', ', $cols),
        implode(', ', array_map(fn($c) => ':' . $c, $cols))
    );
    q($sql, $data);
    return (int) db()->lastInsertId();
}

function update(string $table, int $id, array $data): void
{
    if (!$data) {
        return;
    }
    $sets = implode(', ', array_map(fn($c) => "$c = :$c", array_keys($data)));
    $data['__id'] = $id;
    q("UPDATE $table SET $sets WHERE id = :__id", $data);
}

function tx(callable $fn)
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $fn();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// ---------------------------------------------------------------- money

function paise($rupees): int
{
    return (int) round(((float) $rupees) * 100);
}

function rupees(int $paise)
{
    return $paise % 100 === 0 ? intdiv($paise, 100) : round($paise / 100, 2);
}

// ---------------------------------------------------------------- http

final class ApiError extends Exception
{
    public int $status;
    public string $errCode;
    public array $details;

    public function __construct(int $status, string $errCode, string $message, array $details = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errCode = $errCode;
        $this->details = $details;
    }
}

/** @return never */
function fail(int $status, string $code, string $message, array $details = [])
{
    throw new ApiError($status, $code, $message, $details);
}

function body(): array
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }
    $raw = file_get_contents('php://input') ?: '';
    if ($raw === '') {
        return $body = [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fail(400, 'bad_json', 'Request body must be a JSON object.');
    }
    return $body = $data;
}

function input_str(array $src, string $key, int $max, bool $required = true, string $label = ''): ?string
{
    $label = $label ?: $key;
    if (!array_key_exists($key, $src) || $src[$key] === null || trim((string) $src[$key]) === '') {
        if ($required) {
            fail(422, 'invalid', ucfirst($label) . ' is required.', ['field' => $key]);
        }
        return null;
    }
    if (!is_scalar($src[$key])) {
        fail(422, 'invalid', ucfirst($label) . ' must be text.', ['field' => $key]);
    }
    $v = trim((string) $src[$key]);
    if (mb_strlen($v) > $max) {
        fail(422, 'invalid', ucfirst($label) . " must be at most $max characters.", ['field' => $key]);
    }
    return $v;
}

function input_num(array $src, string $key, float $min, float $max, bool $required = true, string $label = '')
{
    $label = $label ?: $key;
    if (!array_key_exists($key, $src) || $src[$key] === null || $src[$key] === '') {
        if ($required) {
            fail(422, 'invalid', ucfirst($label) . ' is required.', ['field' => $key]);
        }
        return null;
    }
    if (!is_numeric($src[$key])) {
        fail(422, 'invalid', ucfirst($label) . ' must be a number.', ['field' => $key]);
    }
    $v = $src[$key] + 0;
    if ($v < $min || $v > $max) {
        fail(422, 'invalid', ucfirst($label) . " must be between $min and $max.", ['field' => $key]);
    }
    return $v;
}

function input_int(array $src, string $key, int $min, int $max, bool $required = true, string $label = ''): ?int
{
    $v = input_num($src, $key, $min, $max, $required, $label);
    if ($v === null) {
        return null;
    }
    if ((float) $v !== floor((float) $v)) {
        fail(422, 'invalid', ucfirst($label ?: $key) . ' must be a whole number.', ['field' => $key]);
    }
    return (int) $v;
}

function input_bool(array $src, string $key): ?bool
{
    if (!array_key_exists($key, $src) || $src[$key] === null) {
        return null;
    }
    return filter_var($src[$key], FILTER_VALIDATE_BOOLEAN);
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}
