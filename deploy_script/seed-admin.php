<?php

declare(strict_types=1);

/**
 * Create the first admin for the native v2 backend.
 *
 * Usage:
 *   php deploy_script/seed-admin.php --email=you@example.org --password='<strong password>' --name=Admin
 *
 * Environment fallback:
 *   ADMIN_EMAIL, ADMIN_PASSWORD, ADMIN_NAME
 *
 * Safety:
 *   - No default credentials: email and a >=12-character password are required.
 *   - Refuses to run when users already exist unless --force is passed.
 *   - Refuses to overwrite an existing email.
 *   - Never prints the password or hash.
 */

define('BASE_PATH', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }
    $file = BASE_PATH.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use App\Core\Config;
use App\Core\Database;
use App\Core\Security;

$options = getopt('', ['email::', 'password::', 'name::', 'force']);

$email = strtolower(trim((string) ($options['email'] ?? getenv('ADMIN_EMAIL') ?: '')));
$password = (string) ($options['password'] ?? getenv('ADMIN_PASSWORD') ?: '');
$name = trim((string) ($options['name'] ?? getenv('ADMIN_NAME') ?: 'Admin'));
$force = array_key_exists('force', $options);

Config::load(BASE_PATH.'/.env');

if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "An explicit, valid admin email is required (--email or ADMIN_EMAIL).\n");
    exit(1);
}
if (strlen($password) < 12) {
    fwrite(STDERR, "An explicit admin password of at least 12 characters is required (--password or ADMIN_PASSWORD).\n");
    exit(1);
}

$existing = Database::fetchOne(
    'SELECT id, role FROM `users` WHERE email = :email LIMIT 1',
    ['email' => $email],
);

if ($existing !== null) {
    if ($existing['role'] === 'admin') {
        echo "Admin already exists (id={$existing['id']}); nothing changed.\n";
        exit(0);
    }
    fwrite(STDERR, "Email already belongs to role {$existing['role']}; nothing changed.\n");
    exit(1);
}

$users = (int) Database::fetchValue('SELECT COUNT(*) FROM `users`');
if ($users > 0 && ! $force) {
    fwrite(STDERR, "users table is not empty ({$users} rows); refusing to create a first admin. Use --force only if intentional.\n");
    exit(1);
}

$hash = Security::hashPassword($password);
$id = Database::insert('users', [
    'full_name' => $name,
    'email' => $email,
    'password_hash' => $hash,
    'role' => 'admin',
    'teacher_type' => null,
    'is_active' => 1,
]);

echo "Created admin id={$id}, email={$email}. Password was hashed with bcrypt cost 12.\n";
