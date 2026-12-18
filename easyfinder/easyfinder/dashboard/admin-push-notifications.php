<?php
require_once __DIR__ . '/../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/mobile-push.inc.php';

header('Cache-Control: no-store');
$PAGE_TITLE = 'Push Notifications';
$URL_NAME = 'admin-push-notifications';
if (!in_array('1', array_map('trim', explode(',', (string) $Auth->admin_role)), true)) {
    http_response_code(403);
    exit('Administrator access required.');
}

$url = rtrim(SITE_URL, '/') . '/easyfinder/dashboard/admin-push-notifications.php';
$escape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$csrf = $_SESSION['admin_push_csrf'] ??= bin2hex(random_bytes(32));
$form = ['title' => '', 'body' => '', 'recipients' => '', 'platform' => 'all'];
$notice = $_SESSION['admin_push_notice'] ?? '';
unset($_SESSION['admin_push_notice']);
$error = '';
$statusError = '';
$jobs = [];
$delivery = null;
$service = adildata_web_mobile_push();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, $_POST['csrf_token'])) {
            throw new RuntimeException('Refresh the page before sending.', 400);
        }
        foreach ($form as $key => $value) {
            $form[$key] = is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : $value;
        }
        $recipients = preg_split('/[\r\n,]+/', $form['recipients'], -1, PREG_SPLIT_NO_EMPTY);
        $ids = $emails = [];
        foreach ($recipients as $recipient) {
            $recipient = trim($recipient);
            if ($recipient === '') continue;
            if (ctype_digit($recipient)) {
                $ids[] = $recipient;
            } else {
                $emails[] = $recipient;
            }
        }
        if (count($ids) + count($emails) > 1000) {
            throw new RuntimeException('Enter up to 1,000 recipients.', 400);
        }
        $result = $service->create((int) $Auth->id, [
            'title' => $form['title'], 'body' => $form['body'], 'platform' => $form['platform'],
            'user_ids' => $ids, 'emails' => $emails, 'data' => ['screen' => 'Notifications'],
        ]);
        if (empty($result['push_id'])) {
            throw new RuntimeException($result['message'], 400);
        }
        $_SESSION['admin_push_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['admin_push_notice'] = 'Push request recorded.';
        header('Location: ' . $url . '?push_id=' . rawurlencode($result['push_id']), true, 303);
        exit;
    } catch (Throwable $exception) {
        $error = $exception instanceof RuntimeException && !($exception instanceof PDOException)
            ? $exception->getMessage() : 'Push processing is temporarily unavailable. Check recent sends before retrying.';
    }
}

try {
    $jobs = $service->recent();
    if (isset($_GET['push_id'])) {
        $delivery = $service->status($_GET['push_id']);
    }
} catch (Throwable $exception) {
    $statusError = $exception instanceof RuntimeException && !($exception instanceof PDOException)
        ? $exception->getMessage() : 'Push history is temporarily unavailable.';
}
$labels = [
    'queued' => 'Queued', 'sending' => 'Sending', 'accepted' => 'Provider accepted',
    'provider_confirmed' => 'Provider confirmed', 'device_confirmed' => 'Device acknowledged',
    'failed' => 'Failed', 'unknown' => 'Unknown',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <?php require_once __DIR__ . '/layout/header-propt.inc.php'; ?>
    <title><?= $escape($PAGE_TITLE . ' | ' . SITE_TITLE) ?></title>
</head>
<body>
<?php require_once __DIR__ . '/layout/preloader.inc.php'; ?>
<div id="main-wrapper">
    <?php require_once __DIR__ . '/layout/header.inc.php'; require_once __DIR__ . '/layout/sidebar.inc.php'; ?>
    <div class="content-body">
        <div class="container-fluid">
            <h1 class="h3 mb-4">Push Notifications</h1>
            <?php if ($notice !== '') { ?><div class="alert alert-info" role="status"><?= $escape($notice) ?></div><?php } ?>
            <?php if ($error !== '') { ?><div class="alert alert-danger" role="alert"><?= $escape($error) ?></div><?php } ?>
            <div class="card">
                <div class="card-body">
                    <form method="post" action="<?= $escape($url) ?>">
                        <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                        <div class="form-group">
                            <label for="push-recipients">Recipients</label>
                            <textarea class="form-control" id="push-recipients" name="recipients" rows="3" aria-describedby="push-recipient-help" required><?= $escape($form['recipients']) ?></textarea>
                            <small id="push-recipient-help" class="form-text text-muted">Enter one user ID or email, or separate several with commas or line breaks.</small>
                        </div>
                        <div class="row">
                            <div class="col-sm-8 form-group">
                                <label for="push-title">Title</label>
                                <input class="form-control" id="push-title" name="title" value="<?= $escape($form['title']) ?>" maxlength="120" required>
                            </div>
                            <div class="col-sm-4 form-group">
                                <label for="push-platform">Platform</label>
                                <select class="form-control" id="push-platform" name="platform">
                                    <?php foreach (['all' => 'All devices', 'android' => 'Android', 'ios' => 'iOS'] as $value => $label) { ?>
                                        <option value="<?= $value ?>" <?= $form['platform'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="push-body">Message</label>
                            <textarea class="form-control" id="push-body" name="body" rows="3" maxlength="520" required><?= $escape($form['body']) ?></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary">Send push notification</button>
                    </form>
                </div>
            </div>
            <?php if ($statusError !== '') { ?><div class="alert alert-warning" role="alert"><?= $escape($statusError) ?></div><?php } ?>
            <?php if ($delivery !== null) { ?>
                <section class="card">
                    <div class="card-body">
                        <h2 class="h5">Delivery status</h2>
                        <p class="text-break">Reference <code><?= $escape($delivery['push_id']) ?></code></p>
                        <p><?= (int) $delivery['total_devices'] ?> registered devices matched.</p>
                        <dl class="row">
                            <?php foreach ($labels as $key => $label) { ?>
                                <dt class="col-sm-5"><?= $label ?></dt><dd class="col-sm-7"><?= (int) $delivery['counts'][$key] ?></dd>
                            <?php } ?>
                        </dl>
                        <?php if (!empty($delivery['receipts_unavailable'])) { ?><p>Provider receipts are temporarily unavailable.</p><?php } ?>
                        <?php if ($delivery['errors']) { ?><ul>
                            <?php foreach ($delivery['errors'] as $failure) { ?><li><?= $escape($failure['provider'] . ' ' . $failure['code']) ?> (<?= (int) $failure['count'] ?>)</li><?php } ?>
                        </ul><?php } ?>
                        <a href="<?= $escape($url . '?push_id=' . $delivery['push_id']) ?>" class="btn btn-outline-primary btn-sm">Refresh status</a>
                    </div>
                </section>
            <?php } ?>
            <section class="card">
                <div class="card-body">
                    <h2 class="h5">Recent sends</h2>
                    <?php if ($jobs) { ?>
                        <div class="table-responsive"><table class="table mb-0">
                            <thead><tr><th scope="col">Title</th><th scope="col">Created</th><th scope="col">Delivery</th></tr></thead>
                            <tbody><?php foreach ($jobs as $job) { ?>
                                <tr><td><?= $escape($job['title']) ?></td><td><?= $escape($job['created_at']) ?></td>
                                    <td><a href="<?= $escape($url . '?push_id=' . $job['id']) ?>">View status</a></td></tr>
                            <?php } ?></tbody>
                        </table></div>
                    <?php } elseif ($statusError === '') { ?><p class="mb-0">No push notifications have been sent.</p><?php } ?>
                </div>
            </section>
        </div>
    </div>
</div>
<?php require_once __DIR__ . '/layout/footer-propt.inc.php'; ?>
</body>
</html>
