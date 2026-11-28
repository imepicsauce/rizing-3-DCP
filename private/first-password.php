<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (require __DIR__.'/config.php' as $key => $value) putenv("$key=$value");
require __DIR__.'/app/core.php';
try {
    $password = bin2hex(random_bytes(14));
    $changed = sql("UPDATE users SET password_hash=? WHERE login='superadmin' AND admin=1 AND password_hash='pending-local-password'", [password_hash($password,PASSWORD_DEFAULT)])->rowCount();
    echo $changed ? "Save your DTech sign-in details:\nUsername: superadmin\nPassword: $password\n" : "No first password is pending. Use your existing account.\n";
} catch (Throwable $e) {
    fwrite(STDERR,"Could not initialize the account. Import dtech_inventory.sql and check private/config.php.\n");
    exit(1);
}
