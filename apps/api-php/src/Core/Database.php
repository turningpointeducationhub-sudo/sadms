<?php declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * The only class that talks to MySQL.
 *
 * Everything is a prepared statement with bound parameters — there is no method
 * here that concatenates a caller's value into SQL. Column and table names,
 * which cannot be bound, are resolved against allow-lists by the callers that
 * need them.
 */
final class Database
{
    private static ?PDO $pdo = null;
    private static int $transactionDepth = 0;

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $host = Config::get('DB_HOST', '127.0.0.1');
        $port = Config::get('DB_PORT', '3306');
        $name = Config::get('DB_NAME', 'sfa');

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name);

        /*
         * 2026-12-18 bug check: the live error log shows the connection itself failing now and then with
         * SQLSTATE[HY000] [2002] (the database server briefly not answering), which turned a whole request into an
         * error page. That error means no connection was ever made, so nothing was written and trying again is safe.
         * Try up to three times with a short pause; any other error (wrong password, unknown database) fails at
         * once as before.
         */
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                self::$pdo = new PDO($dsn, Config::get('DB_USER', 'root'), Config::get('DB_PASS', ''), [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    // Real prepared statements, not emulated ones. Emulation
                    // interpolates values client-side, which is where injection
                    // bugs come back in through the side door.
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => true,
                ]);
                break;
            } catch (PDOException $e) {
                $transient = str_contains($e->getMessage(), '[2002]');
                if (!$transient || $attempt >= 3) {
                    throw new \RuntimeException('Database connection failed: ' . $e->getMessage(), 0, $e);
                }
                usleep($attempt * 300000); // 0.3 s, then 0.6 s
            }
        }

        return self::$pdo;
    }

    /** @param array<string,mixed> $params */
    public static function run(string $sql, array $params = []): \PDOStatement
    {
        $statement = self::connection()->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /** @return array<int,array<string,mixed>> */
    public static function select(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public static function selectOne(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    public static function scalar(string $sql, array $params = []): mixed
    {
        $value = self::run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /** @param array<string,mixed> $data */
    public static function insert(string $table, array $data): void
    {
        $columns = array_keys($data);
        $placeholders = array_map(static fn (string $c): string => ':' . $c, $columns);

        self::run(
            sprintf(
                'INSERT INTO `%s` (%s) VALUES (%s)',
                $table,
                implode(', ', array_map(static fn ($c) => "`$c`", $columns)),
                implode(', ', $placeholders)
            ),
            $data
        );
    }

    /** @param array<string,mixed> $data */
    public static function update(string $table, array $data, string $where, array $whereParams): int
    {
        $sets = [];
        foreach (array_keys($data) as $column) {
            $sets[] = "`$column` = :set_$column";
        }

        $params = [];
        foreach ($data as $key => $value) {
            $params['set_' . $key] = $value;
        }

        return self::run(
            sprintf('UPDATE `%s` SET %s WHERE %s', $table, implode(', ', $sets), $where),
            $params + $whereParams
        )->rowCount();
    }

    /**
     * Run a closure inside a transaction.
     *
     * Nesting is counted rather than attempted: MySQL has no true nested
     * transactions, and a naive inner BEGIN silently commits the outer one.
     * Only the outermost call actually begins and commits.
     */
    public static function transaction(callable $work): mixed
    {
        if (self::$transactionDepth === 0) {
            self::connection()->beginTransaction();
        }

        self::$transactionDepth++;

        try {
            $result = $work();

            self::$transactionDepth--;
            if (self::$transactionDepth === 0) {
                self::connection()->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            self::$transactionDepth--;
            if (self::$transactionDepth === 0 && self::connection()->inTransaction()) {
                self::connection()->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Lock a row for the rest of the transaction.
     *
     * This is what stops two simultaneous requests both reading an order as
     * PACKED, both finding the move to DISPATCHED legal, and both proceeding —
     * two history rows, two stock movements, one shipment. A double-click is
     * enough to cause it.
     */
    public static function lockRow(string $table, string $id, string $tenantId): ?array
    {
        return self::selectOne(
            sprintf('SELECT * FROM `%s` WHERE id = :id AND tenant_id = :tenant FOR UPDATE', $table),
            ['id' => $id, 'tenant' => $tenantId]
        );
    }
}
