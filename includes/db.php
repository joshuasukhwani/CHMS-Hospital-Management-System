<?php
/**
 * Database connectivity (PDO). All queries use prepared statements -> SQL injection protection.
 */

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config('db');
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset']);
        try {
            $pdo = new PDO($dsn, $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            $pdo->exec("SET time_zone = '" . date('P') . "'");
        } catch (PDOException $e) {
            app_log('critical', 'Database connection failed: ' . $e->getMessage());
            throw new RuntimeException('Cannot connect to the database. Check that MySQL is running in XAMPP and config/config.php is correct.');
        }
    }
    return $pdo;
}

/** Tell DB triggers who is acting (used in audit_logs.user_id written by triggers) */
function db_set_actor(?int $userId): void
{
    $stmt = db()->prepare('SET @app_user_id = ?');
    $stmt->execute([$userId]);
}

function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function rows(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function row(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function val(string $sql, array $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

/** Run a stored procedure and consume all of its result sets */
function call_proc(string $sql, array $params = []): array
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $result = [];
    do {
        try {
            $set = $stmt->fetchAll();
            if ($set) {
                $result[] = $set;
            }
        } catch (PDOException $e) {
            // statement produced no result set
        }
    } while ($stmt->nextRowset());
    $stmt->closeCursor();
    return $result;
}

/** Extract the human message of a SIGNAL from a stored procedure / trigger */
function db_error_message(PDOException $e): string
{
    $info = $e->errorInfo;
    if (($info[0] ?? '') === '45000' && !empty($info[2])) {
        return $info[2];
    }
    if (($info[1] ?? 0) == 1062) {
        return 'Duplicate entry: a record with the same unique value already exists.';
    }
    if (($info[1] ?? 0) == 1451 || ($info[1] ?? 0) == 1452) {
        return 'This record is linked to other records (foreign key constraint).';
    }
    if (($info[1] ?? 0) == 4025 || ($info[1] ?? 0) == 3819) {
        return 'A value violates a database rule (check constraint).';
    }
    app_log('error', 'DB: ' . $e->getMessage());
    return config('debug') ? $e->getMessage() : 'Database error. The error has been logged.';
}
