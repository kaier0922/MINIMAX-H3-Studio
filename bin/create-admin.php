<?php
declare(strict_types=1);
require dirname(__DIR__) . '/config/app.php';
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only\n"); exit(1); }
$username = trim((string) ($argv[1] ?? ''));
if ($username === '') { fwrite(STDERR, "Usage: php bin/create-admin.php <username>\nPassword will be prompted without echo.\n"); exit(2); }
fwrite(STDOUT, 'New password: ');
$tty = @fopen('/dev/tty', 'r+');
if ($tty) {
    if (function_exists('shell_exec')) shell_exec('stty -echo < /dev/tty');
    $password = trim((string) fgets($tty));
    if (function_exists('shell_exec')) shell_exec('stty echo < /dev/tty');
    fclose($tty);
} else {
    $password = trim((string) fgets(STDIN));
}
fwrite(STDOUT, "\n");
if (strlen($password) < 12) { fwrite(STDERR, "Password must be at least 12 characters.\n"); exit(2); }
try {
    $q = db()->prepare('INSERT INTO admins(username,password_hash) VALUES(?,?)');
    $q->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
    fwrite(STDOUT, "Admin created.\n");
} catch (Throwable $e) { fwrite(STDERR, 'Failed: ' . $e->getMessage() . "\n"); exit(1); }
