<?php
require_once __DIR__ . '/../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/mobile-push.inc.php';
$PAGE_TITLE = 'Dashboard Notifications';
$URL_NAME = 'notifications';

if (!array_intersect(['1','2'], array_map('trim', explode(',', (string) $Auth->admin_role)))) {
    header('Location: ./');
    exit;
}

$conn = \EduTech\DB\Conn::instance();
$conn->exec("CREATE TABLE IF NOT EXISTS notifications_tbl (
    id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL, message TEXT NOT NULL,
    type VARCHAR(20) DEFAULT 'info', target VARCHAR(20) DEFAULT 'all', target_email VARCHAR(255) NULL,
    created_by VARCHAR(255) NULL, is_read_by LONGTEXT NULL, status TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$csrf = $_SESSION['push_csrf'] ??= bin2hex(random_bytes(24));
if (isset($_POST['send_notification'])) {
    try {
        if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, $_POST['csrf_token'])) {
            throw new RuntimeException('Refresh the page before sending.');
        }
        $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $message = is_string($_POST['message'] ?? null) ? trim($_POST['message']) : '';
        $type = in_array($_POST['type'] ?? '', ['info','success','warning','danger'], true) ? $_POST['type'] : 'info';
        $target = $_POST['target'] ?? '';
        $email = $target === 'specific' && is_string($_POST['target_email'] ?? null) ? trim($_POST['target_email']) : null;
        if (!in_array($target, ['all','specific'], true) || ($target === 'specific' && !filter_var($email, FILTER_VALIDATE_EMAIL))
            || !$title || !$message || strlen($title) > 120 || strlen($message) > 520 || !preg_match('//u', $title . $message)) {
            throw new RuntimeException('Enter a valid recipient, a title up to 120 bytes and a message up to 520 bytes.');
        }
        $save = $conn->prepare("INSERT INTO notifications_tbl(title,message,type,target,target_email,created_by,status) VALUES(?,?,?,?,?,?,1)");
        $save->execute([$title,$message,$type,$target,$email,$Auth->email]);
        $SITE_SUCCESS[] = 'In-app notification saved.';
        $input = ['title'=>$title,'body'=>$message,'data'=>['screen'=>'Notifications']];
        if ($email !== null) $input['email'] = $email;
        try {
            $push = adildata_web_mobile_push()->create((int) $Auth->id, $input, $target === 'all');
            $SITE_SUCCESS[] = empty($push['push_id']) ? 'No registered devices matched.' :
                'Push reference ' . $push['push_id'] . '. Accepted or confirmed: ' . $push['sent'] . '. Queued: ' . $push['counts']['queued'] . '. Failed: ' . $push['failed'] . '.';
        } catch (Throwable $error) {
            $SITE_ERRORS[] = 'The in-app notification was saved, and push processing is temporarily unavailable.';
        }
    } catch (Throwable $error) {
        $SITE_ERRORS[] = $error instanceof RuntimeException && !($error instanceof PDOException) ?
            $error->getMessage() : 'The notification could not be saved.';
    }
}

if (isset($_GET['delete_notif']) && is_numeric($_GET['delete_notif'])) {
    $conn->prepare('UPDATE notifications_tbl SET status=0 WHERE id=?')->execute([(int) $_GET['delete_notif']]);
    header('Location: notifications');
    exit;
}
$notifs = $conn->query('SELECT * FROM notifications_tbl ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$user_count = (int) $conn->query('SELECT COUNT(*) FROM users_tbl')->fetchColumn();
?>
<!DOCTYPE html>
  <html lang="en">
  <head>
    <meta charset="utf-8">
    <?php require_once 'layout/header-propt.inc.php'; ?>
    <title><?= $PAGE_TITLE . ' | ' . SITE_TITLE ?></title>
  </head>
  <body>
  <?php require_once 'layout/preloader.inc.php'; ?>
  <div id="main-wrapper">
    <?php require_once 'layout/header.inc.php'; require_once 'layout/sidebar.inc.php'; ?>
    <div class="content-body">
      <?php include 'layout/minor-top-navbar.inc.php'; ?>
      <div class="container-fluid">
        <div class="form-head d-flex mb-3 align-items-start">
          <div class="mr-auto d-none d-lg-block">
            <h4 class="font-w600 mb-0" style="color:#10d596;">Dashboard Notifications</h4>
            <p class="mb-0">Send in-app notifications &mdash; <strong><?= number_format($user_count) ?></strong> registered users</p>
          </div>
        </div>
        <?php foreach ($SITE_ERRORS as $err): ?>
          <div class="alert alert-danger alert-dismissible fade show"><?= htmlspecialchars($err) ?><button type="button" class="close" data-dismiss="alert"><span>&times;</span></button></div>
        <?php endforeach; ?>
        <?php foreach ($SITE_SUCCESS as $ok): ?>
          <div class="alert alert-success alert-dismissible fade show"><?= htmlspecialchars($ok) ?><button type="button" class="close" data-dismiss="alert"><span>&times;</span></button></div>
        <?php endforeach; ?>
        <div class="row">
          <div class="col-xl-5 col-lg-5">
            <div class="card">
              <div class="card-header"><h4 class="card-title"><i class="fa fa-bell mr-2" style="color:#10d596;"></i>Send New Notification</h4></div>
              <div class="card-body">
                <form method="POST" action="">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                  <div class="form-group">
                    <label>Title</label>
                    <input type="text" name="title" class="form-control" placeholder="e.g. System Maintenance" required>
                  </div>
                  <div class="form-group">
                    <label>Message</label>
                    <textarea name="message" class="form-control" rows="4" placeholder="Enter your message..." required></textarea>
                  </div>
                  <div class="form-group">
                    <label>Type</label>
                    <select name="type" class="form-control">
                      <option value="info">Info (Blue)</option>
                      <option value="success">Success (Green)</option>
                      <option value="warning">Warning (Orange)</option>
                      <option value="danger">Alert (Red)</option>
                    </select>
                  </div>
                  <div class="form-group">
                    <label>Send To</label>
                    <select name="target" class="form-control" id="targetSelect"
                      onchange="document.getElementById('specificEmail').style.display=this.value==='specific'?'block':'none'">
                      <option value="all">All Users (<?= number_format($user_count) ?> users)</option>
                      <option value="specific">Specific User</option>
                    </select>
                  </div>
                  <div class="form-group" id="specificEmail" style="display:none;">
                    <label>User Email</label>
                    <input type="email" name="target_email" class="form-control" placeholder="user@example.com">
                  </div>
                  <button type="submit" name="send_notification" class="btn btn-primary btn-block"
                    style="background-color:#10d596!important;border-color:#10d596!important;">
                    <i class="fa fa-bell mr-2"></i> Send Notification
                  </button>
                </form>
              </div>
            </div>
          </div>
          <div class="col-xl-7 col-lg-7">
            <div class="card">
              <div class="card-header"><h4 class="card-title">All Notifications (<?= count($notifs) ?>)</h4></div>
              <div class="card-body">
                <?php if (empty($notifs)): ?>
                  <div class="text-center py-5">
                    <i class="fa fa-bell-slash fa-3x text-muted mb-3 d-block"></i>
                    <p class="text-muted">No notifications sent yet.</p>
                  </div>
                <?php else: ?>
                <div class="table-responsive">
                  <table class="table table-bordered table-striped table-sm">
                    <thead><tr><th>Title</th><th>Type</th><th>Target</th><th>Date</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($notifs as $n): ?>
                      <tr>
                        <td><strong><?= htmlspecialchars($n['title']) ?></strong><br>
                            <small class="text-muted"><?= htmlspecialchars(substr($n['message'],0,60)) ?>...</small></td>
                        <td><span class="badge badge-<?= $n['type'] ?>"><?= ucfirst($n['type']) ?></span></td>
                        <td><?= $n['target']==='all' ? '<span class="badge badge-info">All Users</span>'
                                : '<span class="badge badge-warning">'.htmlspecialchars($n['target_email']??'?').'</span>' ?></td>
                        <td><small><?= !empty($n['created_at']) ? date('d M Y H:i', strtotime($n['created_at'])) : '—' ?></small></td>
                        <td><?= $n['status'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-secondary">Hidden</span>' ?></td>
                        <td><a href="?delete_notif=<?= $n['id'] ?>" class="btn btn-xs btn-danger"
                             onclick="return confirm('Delete this notification?')"><i class="fa fa-trash"></i></a></td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
    <?php require_once 'layout/footer-propt.inc.php'; ?>
  </div>
  </body>
  </html>