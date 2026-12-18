<?php

function adildata_restored_dashboard(object $user, bool $admin = false): void
{
    header('Cache-Control: private, no-store');
    if ((int) ($user->status ?? 0) !== 1 || ($admin && !adildata_restored_admin($user))) {
        http_response_code(403);
        exit('This dashboard page is unavailable for your account.');
    }
}

function adildata_restored_admin(object $user): bool
{
    return in_array('1', array_map('trim', explode(',', (string) ($user->admin_role ?? ''))), true);
}

function adildata_restored_csrf(): string
{
    return $_SESSION['restored_dashboard_csrf'] ??= bin2hex(random_bytes(24));
}

function adildata_restored_check_post(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_csrf'] ?? '';
    if (!is_string($token) || !hash_equals(adildata_restored_csrf(), $token)) {
        http_response_code(403);
        exit('Reload the page before submitting.');
    }
}

function adildata_restored_form_token(): void
{
    echo '<input type="hidden" name="_csrf" value="' . adildata_restored_csrf() . '">';
}

function adildata_restored_escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function adildata_restored_ledger(): \Adildata\ServiceLedger
{
    require_once dirname(__DIR__) . '/lib/adildata/ServiceLedger.php';
    return new \Adildata\ServiceLedger(\EduTech\DB\Conn::instance());
}

function adildata_restored_error(Throwable $error, string $fallback): string
{
    $code = (int) $error->getCode();
    return $error instanceof RuntimeException && !$error instanceof PDOException && $code >= 400 && $code < 500
        ? $error->getMessage() : $fallback;
}
