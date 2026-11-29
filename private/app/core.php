<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Manila');
const STATES = ['Serviceable', 'For Repair', 'Condemned'];
const ROLES = [
    'ICT' => 'ICT Coordinator',
    'Property' => 'Property Custodian',
    'Faculty' => 'Faculty / Lab Custodian',
    'Head' => 'School Head',
];
class InputError extends RuntimeException {}
function fail(string $message, int $code = 422): never
{
    throw new InputError($message, $code);
}
function db(): PDO
{
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO(getenv('DB_DSN'), getenv('DB_USER'), getenv('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone='+08:00'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    return $pdo;
}
function sql(string $q, array $args = []): PDOStatement
{
    $s = db()->prepare($q);
    $s->execute($args);
    return $s;
}
function rows(string $q, array $a = []): array
{
    return sql($q, $a)->fetchAll();
}
function one(string $q, array $a = []): ?array
{
    return sql($q, $a)->fetch() ?: null;
}
function add(string $table, array $values): int
{
    $keys = implode(',', array_keys($values));
    $slots = implode(',', array_fill(0, count($values), '?'));
    sql("INSERT INTO $table ($keys) VALUES ($slots)", array_values($values));
    return (int) db()->lastInsertId();
}
function tx(callable $fn): mixed
{
    db()->beginTransaction();
    try {
        $v = $fn();
        db()->commit();
        return $v;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}
function user(): array
{
    return one(
        'SELECT u.id,u.login,u.role,u.person_id,u.admin,p.name FROM users u JOIN people p ON p.id=u.person_id WHERE u.enabled=1 AND u.id=?',
        [$_SESSION['uid'] ?? 0],
    ) ?? fail('Sign in to continue.', 401);
}
function allowed(string ...$roles): void
{
    if (!in_array(user()['role'], $roles, true)) {
        fail('Your account does not have access to this task.', 403);
    }
}
function adminOnly(): void
{
    if (!user()['admin'] || user()['role'] !== 'ICT') {
        fail('Account administration permission is required.', 403);
    }
}
function scope(array $u): array
{
    if ($u['role'] !== 'Faculty') {
        return ['1=1', []];
    }
    return [
        "(holder_id=? OR (target='Laboratory' AND destination IN (SELECT location_id FROM lab_access WHERE user_id=?)))",
        [$u['person_id'], $u['id']],
    ];
}
function asset(int $id): array
{
    [$where, $a] = scope(user());
    return one("SELECT * FROM register_units WHERE id=? AND $where", [$id, ...$a]) ??
        fail('Unit unavailable in your equipment register.', 404);
}
function lockedAsset(int $id): array
{
    if (!one('SELECT id FROM assets WHERE id=? FOR UPDATE', [$id])) {
        fail('Unknown asset.');
    }
    return asset($id);
}
function event(?int $asset, string $kind, string $detail): void
{
    add('events', ['asset_id' => $asset, 'actor' => user()['id'], 'kind' => $kind, 'detail' => $detail]);
}
function settings(): array
{
    return one('SELECT * FROM settings WHERE id=1');
}
function take(array $p, string $key, int $max = 150, bool $required = true): string
{
    $v = $p[$key] ?? '';
    if (!is_string($v)) {
        fail("Invalid $key.");
    }
    $v = trim($v);
    if (($required && $v === '') || strlen($v) > $max || str_contains($v, chr(0))) {
        fail("Check the $key field (maximum $max bytes).");
    }
    return $v;
}
function integer(array $p, string $key, int $min = 1, int $max = 2147483647): int
{
    $v = filter_var($p[$key] ?? null, FILTER_VALIDATE_INT);
    if ($v === false || $v < $min || $v > $max) {
        fail("Check the $key value.");
    }
    return $v;
}
function choice(array $p, string $key, array $choices): string
{
    $v = take($p, $key);
    if (!in_array($v, $choices, true)) {
        fail("Choose a valid $key.");
    }
    return $v;
}
function day(array $p, string $key, bool $optional = false): ?string
{
    $v = take($p, $key, 10, !$optional);
    if ($v === '') {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v || (int) substr($v, 0, 4) < 1000) {
        fail("Enter a valid $key date.");
    }
    return $v;
}
function pastDay(array $p, string $key): string
{
    $v = day($p, $key);
    if ($v > date('Y-m-d')) {
        fail("The $key date is in the future.");
    }
    return $v;
}
function nextNumber(string $key): int
{
    sql('UPDATE counters SET value=value+1 WHERE name=?', [$key]);
    return (int) one('SELECT value FROM counters WHERE name=?', [$key])['value'];
}
function warranty(array $a, string $on): string
{
    if (!$a['warranty_end']) {
        return 'Unknown';
    }
    if ($on > $a['warranty_end']) {
        return 'Expired';
    }
    return $on < ($a['warranty_start'] ?? $a['received']) ? 'Before coverage' : 'Under warranty';
}
// Absolute address of the app, used in QR labels. BASE_URL overrides detection;
// otherwise the host and folder of the current request are used, so labels printed
// while browsing at http://192.168.x.x/... open on phones on the same network.
function baseUrl(): string
{
    $configured = rtrim((string) getenv('BASE_URL'), '/');
    if ($configured !== '') {
        return $configured;
    }
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    if (!preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$|^\[[0-9A-Fa-f:.]+\](:\d{1,5})?$/D', $host)) {
        $host = 'localhost';
    }
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}
function assetUrl(int $id): string
{
    return baseUrl() . '/' . url('asset', ['id' => $id]);
}
function url(string $page, array $args = []): string
{
    return '?' . http_build_query(['p' => $page] + $args);
}
function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function jsonData(mixed $v): string
{
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
function location(int $id): array
{
    return one('SELECT * FROM locations WHERE id=?', [$id]) ?? fail('Select an existing location.');
}
function person(int $id): array
{
    return one('SELECT * FROM people WHERE id=?', [$id]) ?? fail('Select an existing person.');
}
function rememberAction(array $p, callable $fn): string
{
    $nonce = take($p, 'nonce', 32);
    if (!preg_match('/^[a-f0-9]{32}$/D', $nonce)) {
        fail('Reload the form and try again.');
    }
    unset($p['csrf']);
    ksort($p);
    $hash = hash('sha256', jsonData($p));
    $uid = user()['id'];
    sql('INSERT INTO requests(actor,nonce,digest) VALUES(?,?,?) ON DUPLICATE KEY UPDATE actor=actor', [
        $uid,
        $nonce,
        $hash,
    ]);
    $r = one('SELECT * FROM requests WHERE actor=? AND nonce=? FOR UPDATE', [$uid, $nonce]);
    if (!hash_equals($r['digest'], $hash)) {
        fail('Open a fresh form to submit different details.', 409);
    }
    if ($r['result'] !== '') {
        return $r['result'];
    }
    $url = $fn();
    sql('UPDATE requests SET result=? WHERE actor=? AND nonce=?', [$url, $uid, $nonce]);
    return $url;
}
