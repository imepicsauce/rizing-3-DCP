<?php
declare(strict_types=1);
// Some local PHP servers forward missing paths to the directory index.
if (strcasecmp(basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)), 'install.php') === 0) {
    http_response_code(404);
    exit;
}
foreach (require __DIR__.'/private/config.php' as $key => $value) putenv("$key=$value");
require __DIR__ . '/private/app/core.php';
require __DIR__ . '/private/app/workflows.php';
require __DIR__ . '/private/app/ui.php';
require __DIR__ . '/private/app/overview.php';
require __DIR__ . '/private/app/units.php';
require __DIR__ . '/private/app/counts.php';
require __DIR__ . '/private/app/admin.php';
require __DIR__ . '/private/app/reports.php';
ini_set('display_errors', '0');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('DTECHSID');
session_set_cookie_params([
    'httponly' => true,
    'secure' => getenv('COOKIE_SECURE') === '1',
    'samesite' => 'Lax',
    'path' => '/',
]);
session_start();
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
header(
    "Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
);
if (
    isset($_SESSION['uid']) &&
    (time() - ($_SESSION['active'] ?? 0) > 1800 || time() - ($_SESSION['signed_in'] ?? 0) > 43200)
) {
    $_SESSION = [];
    session_regenerate_id(true);
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
// Background dashboard refreshes must not keep an idle session alive.
if (($_SERVER['HTTP_X_LIVE_REFRESH'] ?? '') !== '1') {
    $_SESSION['active'] = time();
}
function redirectResult(string $url): never
{
    if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
        header('Content-Type: application/json');
        echo jsonData(['redirect' => $url]);
    } else {
        header('Location: ' . $url, true, 303);
    }
    exit();
}
function authenticate(array $p): void
{
    $login = take($p, 'login', 100);
    $pw = take($p, 'password', 256);
    $key = hash('sha256', strtolower($login) . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'local'));
    $ok = tx(function () use ($key, $login, $pw) {
        sql(
            'INSERT INTO login_limits(bucket,failures,since) VALUES(?,0,NOW()) ON DUPLICATE KEY UPDATE bucket=bucket',
            [$key],
        );
        $r = one(
            'SELECT failures,TIMESTAMPDIFF(SECOND,since,NOW()) elapsed FROM login_limits WHERE bucket=? FOR UPDATE',
            [$key],
        );
        if ($r['elapsed'] >= 900) {
            sql('UPDATE login_limits SET failures=0,since=NOW() WHERE bucket=?', [$key]);
        } elseif ($r['failures'] >= 10) {
            fail('Too many sign-in attempts. Try again in 15 minutes.', 429);
        }
        $u = one('SELECT * FROM users WHERE login=? AND enabled=1', [$login]);
        if (
            !password_verify(
                $pw,
                $u['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
            ) ||
            !$u
        ) {
            sql('UPDATE login_limits SET failures=failures+1 WHERE bucket=?', [$key]);
            return false;
        }
        sql('DELETE FROM login_limits WHERE bucket=?', [$key]);
        return $u['id'];
    });
    if (!$ok) {
        fail('Check your username and password.', 401);
    }
    $next = $_SESSION['next'] ?? url('home');
    session_regenerate_id(true);
    $_SESSION = ['uid' => $ok, 'csrf' => bin2hex(random_bytes(32)), 'active' => time(), 'signed_in' => time()];
    redirectResult($next);
}
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'], take($_POST, 'csrf', 128, false))) {
            fail('This form has expired. Reload and try again.', 403);
        }
        $action = take($_POST, 'action', 40);
        if ($action === 'login') {
            authenticate($_POST);
        }
        user();
        if ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            redirectResult('?');
        }
        if (in_array($action, ['review_receive', 'review_issue'], true)) {
            redirectResult(stageReview(substr($action, 7), $_POST));
        }
        if ($action === 'confirm') {
            $_POST['nonce'] = take($_POST, 'token', 32);
        }
        $result = tx(function () use ($action) {
            return rememberAction($_POST, function () use ($action) {
                if ($action === 'confirm') {
                    $r =
                        $_SESSION['reviews'][take($_POST, 'token', 32)] ??
                        fail('Review expired. Start a fresh review.');
                    $plan = $r['action'] === 'issue' ? handoverPlan($r['p'], true) : receivingPlan($r['p']);
                    if (!hash_equals($r['digest'], hash('sha256', jsonData($plan)))) {
                        fail('The reviewed records changed. Review the transaction again.', 409);
                    }
                    return dispatchAction($r['action'], $r['p']);
                }
                if (in_array($action, ['receive', 'issue'], true)) {
                    fail('Review the transaction before confirming.');
                }
                return dispatchAction($action, $_POST);
            });
        });
        redirectResult($result);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        fail('Method unavailable.', 405);
    }
    $route = take($_GET, 'p', 30, false) ?: 'home';
    if (!isset($_SESSION['uid'])) {
        if ($route === 'asset' && isset($_GET['id'])) {
            $_SESSION['next'] = url('asset', ['id' => integer($_GET, 'id')]);
        }
        loginView();
        exit();
    }
    $u = user();
    switch ($route) {
        case 'home':
            dashboard();
            break;
        case 'register':
            registerPage($u['role'] === 'Faculty');
            break;
        case 'deliveries':
            allowed('ICT', 'Property', 'Head');
            page(
                'Deliveries',
                ($u['role'] === 'ICT'
                    ? '<div class="actions">' . linkTo('Receive delivery', 'receive', [], 'button') . '</div>'
                    : '') . section('Delivery register', searchableList('Find a delivery by reference, batch or model', deliveryTable())),
                $route,
            );
            break;
        case 'receive':
            receivePage();
            break;
        case 'handover':
            handoverPage();
            break;
        case 'review':
            reviewPage();
            break;
        case 'asset':
            assetPage();
            break;
        case 'label':
            labelPage();
            break;
        case 'documents':
            allowed('Property', 'ICT', 'Head');
            page('Accountability documents', section('Issued forms', searchableList('Find a document by reference or recipient', documentTable())), $route);
            break;
        case 'document':
            documentPage();
            break;
        case 'fault':
            allowed('Faculty');
            $a = asset(integer($_GET, 'id'));
            page(
                'Report a fault',
                section(
                    $a['code'] . ' · ' . $a['model'],
                    form(
                        'ticket_open',
                        field('Incident date', 'incident', date('Y-m-d'), 'date') .
                            area('What went wrong?', 'fault'),
                        'Submit fault report',
                        ['id' => $a['id']],
                    ),
                ),
                'tickets',
            );
            break;
        case 'ticket':
            ticketPage();
            break;
        case 'tickets':
            $active = ($_GET['view'] ?? '') === 'active';
            $views = '<div class="actions">' .
                linkTo('Active tickets', 'tickets', ['view'=>'active'], $active ? 'button' : 'button light') .
                linkTo('All tickets', 'tickets', [], $active ? 'button light' : 'button') . '</div>';
            page('Fault tickets', $views . section($active ? 'Open and in progress' : 'Ticket register', ticketTable($active)), $route);
            break;
        case 'counts':
            countsPage();
            break;
        case 'count':
        case 'report':
        case 'csv':
            countPage($route);
            break;
        case 'inventory':
        case 'inventory_csv':
            inventoryPage($route);
            break;
        case 'maintenance':
            maintenancePage();
            break;
        case 'settings':
            settingsPage();
            break;
        default:
            fail('Page not found.', 404);
    }
} catch (Throwable $ex) {
    $status = 500;
    $msg = 'Unable to complete this request. Check the server log and try again.';
    if ($ex instanceof InputError) {
        $msg = $ex->getMessage();
        $status = $ex->getCode();
    } elseif ($ex instanceof PDOException && $ex->getCode() === '23000') {
        $status = 409;
        $msg =
            'A duplicate identifier or a conflicting record prevented this change. Check the details and retry.';
    } else {
        error_log((string) $ex);
    }
    http_response_code($status);
    if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
        header('Content-Type: application/json');
        echo jsonData(['error' => $msg]);
    } elseif ($status === 401) {
        unset($_SESSION['uid']);
        loginView($msg);
    } else {
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="style.css"><title>Request details · DTech</title><main><h1>Request details</h1><p role="alert">' .
            e($msg) .
            '</p><a href="?">Return to workspace</a></main></html>';
    }
}
