<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

use PDO;

/**
 * Thin PDO wrapper. Connects lazily, always uses real prepared statements,
 * and runs every session in UTC.
 */
final class Db
{
    private ?PDO $pdo = null;

    /** @param array{host: string, port: int, database: string, username: string, password: string, ssl: bool, ssl_ca: ?string} $config */
    public function __construct(private readonly array $config)
    {
    }

    public function isConfigured(): bool
    {
        return $this->config['database'] !== '' && $this->config['username'] !== '';
    }

    public function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $this->config['host'],
            $this->config['port'],
            $this->config['database']
        );
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
        ];
        if ($this->config['ssl']) {
            // PHP 8.4+ moved these constants to Pdo\Mysql; older versions use PDO::MYSQL_*.
            $modern = defined('Pdo\Mysql::ATTR_SSL_CA');
            $caOption = $modern ? constant('Pdo\Mysql::ATTR_SSL_CA') : constant('PDO::MYSQL_ATTR_SSL_CA');
            $verifyOption = $modern ? constant('Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') : constant('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT');
            if ($this->config['ssl_ca'] !== null) {
                $options[$caOption] = $this->config['ssl_ca'];
            }
            $options[$verifyOption] = $this->config['ssl_ca'] !== null;
        }

        $this->pdo = new PDO($dsn, $this->config['username'], $this->config['password'], $options);
        // Shared hosts often run without strict mode: bad values must fail, never be silently cut.
        $this->pdo->exec("SET time_zone = '+00:00', sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_ALL_TABLES')");

        return $this->pdo;
    }

    /** @return array<string, mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function all(string $sql, array $params = []): array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    public function scalar(string $sql, array $params = []): mixed
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);
        $value = $statement->fetchColumn();

        return $value === false ? null : $value;
    }

    public function run(string $sql, array $params = []): int
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return $statement->rowCount();
    }

    public function insert(string $sql, array $params = []): int
    {
        $this->run($sql, $params);

        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        // Nested call: join the transaction that is already open.
        if ($pdo->inTransaction()) {
            return $callback();
        }

        // InnoDB may abort one of two colliding transactions (deadlock / lock wait timeout).
        // The whole unit of work is then retried from the start — it re-reads and re-locks everything.
        for ($attempt = 1; ; $attempt++) {
            $pdo->beginTransaction();
            try {
                $result = $callback();
                $pdo->commit();

                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $code = $e instanceof \PDOException ? ($e->errorInfo[1] ?? null) : null;
                if (($code === 1213 || $code === 1205) && $attempt < 3) {
                    usleep(random_int(20_000, 120_000));
                    continue;
                }
                throw $e;
            }
        }
    }

    public static function isDuplicateKey(\PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062;
    }
}
