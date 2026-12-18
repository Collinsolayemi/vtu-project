<?php
require_once __DIR__ . '/config/password-reset.php';
$nonce = base64_encode(random_bytes(18));
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-" . $nonce . "'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$valid = false; $success = false; $message = ''; $token = '';
try {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST', 'HEAD'], true)) { header('Allow: GET, POST, HEAD'); throw new RuntimeException('Open the reset link from your email.', 405); }
    $input = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? $_POST : $_GET;
    $token = adildata_reset_token($input);
    $connection = adildata_db_connect();
    adildata_reset_validate($connection, ['reset_token' => $token]);
    $valid = true;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        adildata_reset_complete($connection, $input);
        $success = true; $valid = false;
        $message = 'Your password has been updated. Return to the app and sign in with your new password.';
    }
} catch (Throwable $error) {
    $code = (int) $error->getCode(); $code = $code >= 400 && $code <= 599 ? $code : 503;
    http_response_code($code);
    $message = $code === 503 ? 'Password reset is temporarily unavailable. Please try again later.' : $error->getMessage();
}
$escape = fn(string $value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $success ? 'Password updated' : 'Reset your password' ?> · Adildata</title>
    <style nonce="<?= $escape($nonce) ?>">
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 32px 20px; background: #f1f5f9; color: #172338; font: 16px/1.55 system-ui, sans-serif; }
        main { width: 100%; max-width: 440px; padding: 36px; border: 1px solid #dfe6ef; border-radius: 18px; background: #fff; box-shadow: 0 12px 35px #142b4c0a; }
        .brand { margin: 0 0 22px; font-weight: 750; color: #1b5abe; letter-spacing: .01em; }
        h1 { font-size: 26px; line-height: 1.25; margin: 0 0 12px; }
        .intro { color: #617087; margin: 0 0 24px; }
        label { display: block; margin: 20px 0 8px; font-weight: 600; font-size: 14px; }
        input { width: 100%; min-height: 48px; padding: 11px 13px; font: inherit; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; }
        input:focus { outline: 3px solid #dbeafe; border-color: #2563eb; }
        button { width: 100%; min-height: 48px; margin-top: 26px; border: 0; border-radius: 8px; color: #fff; background: #1b5abe; font: inherit; font-weight: 650; cursor: pointer; }
        button:hover { background: #164a9d; }
        button:focus-visible { outline: 3px solid #93c5fd; outline-offset: 3px; }
        .message { padding: 14px 16px; border-radius: 9px; background: #fff1f2; color: #9f233d; }
        .success { background: #edf9f1; color: #17633a; }
        .hint { font-size: 13px; color: #617087; margin: 10px 0 0; }
        @media (max-width: 420px) { main { padding: 26px 22px; } }
    </style>
</head>
<body>
<main>
    <p class="brand">Adildata</p>
    <h1><?= $success ? 'Password updated' : 'Reset your password' ?></h1>
    <?php if ($message !== ''): ?>
        <p class="message<?= $success ? ' success' : '' ?>" role="<?= $success ? 'status' : 'alert' ?>"><?= $escape($message) ?></p>
    <?php endif; ?>
    <?php if ($valid): ?>
        <p class="intro">Choose a new password for your account.</p>
        <form method="post" action="reset-password.php">
            <input type="hidden" name="reset_token" value="<?= $escape($token) ?>">
            <label for="password">New password</label>
            <input id="password" name="new_password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required>
            <p class="hint">Use at least 8 characters.</p>
            <label for="confirmation">Confirm new password</label>
            <input id="confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" maxlength="72" required>
            <button type="submit">Reset password</button>
        </form>
    <?php elseif (!$success): ?>
        <p class="intro">Request a new password reset link from the app.</p>
    <?php endif; ?>
</main>
</body>
</html>
