<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * PDO singleton with a fluent query builder.
 * Every chain call clones the builder so state never bleeds between queries.
 * All WHERE bindings use positional (?) placeholders so update()/delete()/count() compose safely.
 */
class Database
{
    private static ?Database $instance = null;
    private PDO $pdo;
    private string $table = '';
    private array $wheres = [];
    private array $bindings = [];
    private array $orderBy = [];
    private ?int $limitVal = null;
    private ?int $offsetVal = null;

    private function __construct(array $config)
    {
        $dsn = sprintf(
            '%s:host=%s;port=%d;dbname=%s;charset=%s',
            $config['driver'] ?? 'mysql',
            $config['host'],
            (int) $config['port'],
            $config['database'],
            $config['charset'] ?? 'utf8mb4'
        );

        $this->pdo = new PDO($dsn, $config['username'], $config['password'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function getInstance(?array $config = null): self
    {
        if (self::$instance === null) {
            if ($config === null) {
                throw new \RuntimeException('Database config required on first call');
            }
            self::$instance = new self($config);
        }
        return self::$instance;
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function table(string $table): self
    {
        self::assertIdentifier($table);
        $clone = clone $this;
        $clone->table = $table;
        $clone->wheres = [];
        $clone->bindings = [];
        $clone->orderBy = [];
        $clone->limitVal = null;
        $clone->offsetVal = null;
        return $clone;
    }

    /**
     * where('col', $value) or where('col', '>=', $value). NULL values compile to IS NULL / IS NOT NULL.
     */
    public function where(string $column, mixed $operator, mixed $value = null): self
    {
        self::assertIdentifier($column);
        $clone = clone $this;
        $argc = func_num_args();

        if ($argc === 2) {
            $value = $operator;
            $operator = '=';
        }

        $op = strtoupper(trim((string) $operator));

        if ($value === null && in_array($op, ['=', 'IS', 'IS NOT', '!=', '<>'], true)) {
            $clone->wheres[] = $op === 'IS NOT' || $op === '!=' || $op === '<>'
                ? "{$column} IS NOT NULL"
                : "{$column} IS NULL";
            return $clone;
        }

        if (!in_array($op, ['=', '!=', '<>', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE'], true)) {
            throw new \InvalidArgumentException("Invalid SQL operator: {$operator}");
        }

        $clone->wheres[] = "{$column} {$op} ?";
        $clone->bindings[] = $value;
        return $clone;
    }

    public function whereNull(string $column): self
    {
        self::assertIdentifier($column);
        $clone = clone $this;
        $clone->wheres[] = "{$column} IS NULL";
        return $clone;
    }

    public function whereNotNull(string $column): self
    {
        self::assertIdentifier($column);
        $clone = clone $this;
        $clone->wheres[] = "{$column} IS NOT NULL";
        return $clone;
    }

    public function whereIn(string $column, array $values): self
    {
        self::assertIdentifier($column);
        $clone = clone $this;
        if ($values === []) {
            $clone->wheres[] = '1 = 0';
            return $clone;
        }
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $clone->wheres[] = "{$column} IN ({$placeholders})";
        foreach ($values as $value) {
            $clone->bindings[] = $value;
        }
        return $clone;
    }

    public function whereNotIn(string $column, array $values): self
    {
        self::assertIdentifier($column);
        $clone = clone $this;
        if ($values === []) {
            return $clone;
        }
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $clone->wheres[] = "{$column} NOT IN ({$placeholders})";
        foreach ($values as $value) {
            $clone->bindings[] = $value;
        }
        return $clone;
    }

    /** Raw WHERE fragment with positional bindings, AND-ed with the rest. */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        $clone = clone $this;
        $clone->wheres[] = '(' . $sql . ')';
        foreach ($bindings as $binding) {
            $clone->bindings[] = $binding;
        }
        return $clone;
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        self::assertIdentifier($column);
        $direction = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';
        $clone = clone $this;
        $clone->orderBy[] = "{$column} {$direction}";
        return $clone;
    }

    public function limit(int $limit): self
    {
        $clone = clone $this;
        $clone->limitVal = max(0, $limit);
        return $clone;
    }

    public function offset(int $offset): self
    {
        $clone = clone $this;
        $clone->offsetVal = max(0, $offset);
        return $clone;
    }

    public function get(): array
    {
        $stmt = $this->pdo->prepare($this->buildSelect());
        $stmt->execute($this->bindings);
        return $stmt->fetchAll();
    }

    public function first(): ?array
    {
        $rows = $this->limit(1)->get();
        return $rows[0] ?? null;
    }

    public function value(string $column): mixed
    {
        self::assertIdentifier($column);
        $row = $this->first();
        return $row[$column] ?? null;
    }

    public function count(): int
    {
        $sql = "SELECT COUNT(*) AS cnt FROM {$this->table}";
        if ($this->wheres) {
            $sql .= ' WHERE ' . implode(' AND ', $this->wheres);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->bindings);
        return (int) ($stmt->fetch()['cnt'] ?? 0);
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    public function insert(array $data): string
    {
        if ($data === []) {
            throw new \InvalidArgumentException('Cannot insert empty row');
        }
        foreach (array_keys($data) as $column) {
            self::assertIdentifier((string) $column);
        }
        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));

        $sql = "INSERT INTO {$this->table} ({$columns}) VALUES ({$placeholders})";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($data));

        $id = $this->pdo->lastInsertId();
        if (($id === '0' || $id === '' || $id === false) && array_key_exists('id', $data)) {
            return (string) $data['id'];
        }
        return (string) $id;
    }

    /**
     * INSERT ... ON DUPLICATE KEY UPDATE. Returns affected rows.
     */
    public function upsert(array $data, ?array $updateColumns = null): int
    {
        if ($data === []) {
            throw new \InvalidArgumentException('Cannot upsert empty row');
        }
        foreach (array_keys($data) as $column) {
            self::assertIdentifier((string) $column);
        }
        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        $updateColumns ??= array_values(array_diff(array_keys($data), ['id']));
        if ($updateColumns === []) {
            $updateColumns = array_keys($data);
        }
        $updates = [];
        foreach ($updateColumns as $col) {
            self::assertIdentifier((string) $col);
            $updates[] = "{$col} = VALUES({$col})";
        }
        $sql = "INSERT INTO {$this->table} ({$columns}) VALUES ({$placeholders}) ON DUPLICATE KEY UPDATE " . implode(', ', $updates);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($data));
        return $stmt->rowCount();
    }

    public function update(array $data): int
    {
        if ($data === []) {
            return 0;
        }
        $setClauses = [];
        $values = [];
        foreach ($data as $column => $value) {
            self::assertIdentifier((string) $column);
            $setClauses[] = "{$column} = ?";
            $values[] = $value;
        }

        $sql = "UPDATE {$this->table} SET " . implode(', ', $setClauses);
        if ($this->wheres) {
            $sql .= ' WHERE ' . implode(' AND ', $this->wheres);
            $values = array_merge($values, $this->bindings);
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($values);
        return $stmt->rowCount();
    }

    public function increment(string $column, int $by = 1): int
    {
        self::assertIdentifier($column);
        $sql = "UPDATE {$this->table} SET {$column} = {$column} + ?";
        $values = [$by];
        if ($this->wheres) {
            $sql .= ' WHERE ' . implode(' AND ', $this->wheres);
            $values = array_merge($values, $this->bindings);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($values);
        return $stmt->rowCount();
    }

    public function delete(): int
    {
        $sql = "DELETE FROM {$this->table}";
        if ($this->wheres) {
            $sql .= ' WHERE ' . implode(' AND ', $this->wheres);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->bindings);
        return $stmt->rowCount();
    }

    public function raw(string $sql, array $bindings = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bindings);
        return $stmt;
    }

    public function rawFetchAll(string $sql, array $bindings = []): array
    {
        return $this->raw($sql, $bindings)->fetchAll();
    }

    public function rawFetch(string $sql, array $bindings = []): ?array
    {
        $row = $this->raw($sql, $bindings)->fetch();
        return $row === false ? null : $row;
    }

    public function tableExists(string $table): bool
    {
        $result = $this->rawFetch(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
        return ((int) ($result['cnt'] ?? 0)) > 0;
    }

    public function beginTransaction(): bool
    {
        return $this->pdo->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->pdo->commit();
    }

    public function rollback(): bool
    {
        return $this->pdo->rollBack();
    }

    /**
     * Run a callback inside a transaction (nested calls reuse the outer transaction).
     */
    public function transaction(callable $callback): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $callback($this);
        }
        $this->pdo->beginTransaction();
        try {
            $result = $callback($this);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function buildSelect(): string
    {
        $sql = "SELECT * FROM {$this->table}";
        if ($this->wheres) {
            $sql .= ' WHERE ' . implode(' AND ', $this->wheres);
        }
        if ($this->orderBy) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orderBy);
        }
        if ($this->limitVal !== null) {
            $sql .= " LIMIT {$this->limitVal}";
        }
        if ($this->offsetVal !== null) {
            $sql .= " OFFSET {$this->offsetVal}";
        }
        return $sql;
    }

    private static function assertIdentifier(string $identifier): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $identifier)) {
            throw new \InvalidArgumentException("Invalid SQL identifier: {$identifier}");
        }
    }
}
