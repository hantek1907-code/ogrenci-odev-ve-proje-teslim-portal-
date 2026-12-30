<?php
declare(strict_types=1);

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Europe/Istanbul');

require_once dirname(__DIR__) . '/config/database.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $page = 'dashboard'): never
{
    header('Location: index.php?page=' . rawurlencode($page));
    exit;
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        redirect('login');
    }
    return $user;
}

function require_role(array $roles): array
{
    $user = require_login();
    if (!in_array($user['role'], $roles, true)) {
        http_response_code(403);
        render_error(403, 'Bu işlem için yetkiniz bulunmuyor.');
        exit;
    }
    return $user;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function verify_csrf(): void
{
    $submitted = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals(csrf_token(), $submitted)) {
        http_response_code(419);
        render_error(419, 'Form doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.');
        exit;
    }
}

function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function fail(string $message): never
{
    flash($message, 'error');
    redirect($_POST['return_page'] ?? 'dashboard');
}

function render_error(int $code, string $message): void
{
    echo '<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
        . $code . ' — Portal</title><link rel="stylesheet" href="assets/style.css"><main class="error-page"><div class="error-card"><span class="eyebrow">İŞLEM TAMAMLANAMADI</span><h1>'
        . $code . '</h1><p>' . e($message) . '</p><a class="button" href="index.php">Portala dön</a></div></main></html>';
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function can_access_submission(array $user, array $submission): bool
{
    return in_array($user['role'], ['admin', 'academic'], true)
        || (int) $submission['student_id'] === (int) $user['id'];
}

function format_datetime(string $value): string
{
    $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
    return $date->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d.m.Y H:i');
}

function local_datetime_input(string $value): string
{
    $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
    return $date->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d\TH:i');
}

function remove_uploaded_file(string $storedName): void
{
    $path = dirname(__DIR__) . '/storage/uploads/' . basename($storedName);
    if (is_file($path) && !unlink($path)) {
        throw new RuntimeException('Teslim dosyası silinemedi.');
    }
}
