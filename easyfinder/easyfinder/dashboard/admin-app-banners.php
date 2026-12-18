<?php

require_once __DIR__ . '/../inc/user_session.inc.php';
require_once dirname(__DIR__) . '/lib/adildata/AppBanners.php';
header('Cache-Control: no-store');

use Adildata\AppBanners;

$PAGE_TITLE = 'App banners';
$URL_NAME = 'admin-app-banners';
$actor = (int) $Auth->id;
$escape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$manager = new AppBanners(\EduTech\DB\Conn::instance());
$page = rtrim(SITE_URL, '/') . '/easyfinder/dashboard/admin-app-banners.php';
$csrf = $_SESSION['banners_csrf'] ??= bin2hex(random_bytes(24));
$flash = $_SESSION['banners_flash'] ?? '';
unset($_SESSION['banners_flash']);
$notice = '';
$list = [];
$editing = null;
$message = static function (Throwable $error): string {
    $code = (int) $error->getCode();
    return $error instanceof RuntimeException && !($error instanceof PDOException) && $code >= 400 && $code <= 599
        ? $error->getMessage() : 'Banner storage is temporarily unavailable.';
};

try {
    $manager->assertAdmin($actor);
} catch (Throwable $error) {
    http_response_code((int) $error->getCode() === 403 ? 403 : 503);
    exit($escape($message($error)));
}
if (isset($_GET['preview'])) {
    try {
        $id = AppBanners::id($_GET['preview']);
        $version = $_GET['v'] ?? '';
        if (!is_string($version) || !preg_match('/^[a-f0-9]{64}$/D', $version)) {
            throw new RuntimeException('Banner image not found.', 404);
        }
        AppBanners::stream($manager->image($id, $version, $actor));
    } catch (Throwable $error) {
        http_response_code(in_array((int) $error->getCode(), [400, 403, 404], true) ? (int) $error->getCode() : 503);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        $submitted = $_POST['csrf_token'] ?? '';
        if (!is_string($submitted) || !hash_equals($csrf, $submitted)) {
            throw new RuntimeException('Refresh the page before trying again.', 403);
        }
        $action = $_POST['action'] ?? '';
        if ($action === 'remove') {
            $manager->remove($actor, AppBanners::id($_POST['id'] ?? null));
            $_SESSION['banners_flash'] = 'Banner removed.';
        } elseif ($action === 'save') {
            $manager->save($actor, array_merge($_POST, ['active' => isset($_POST['active'])]), $_FILES['image'] ?? null);
            $_SESSION['banners_flash'] = 'Banner saved.';
        } else {
            throw new RuntimeException('Invalid banner action.', 400);
        }
        header('Location: ' . $page, true, 303);
        exit;
    } catch (Throwable $error) {
        $notice = $message($error);
    }
}
try {
    $list = $manager->listing($actor);
    $editId = $_POST['id'] ?? $_GET['id'] ?? '';
    foreach ($list as $banner) {
        if ((string) $banner['id'] === $editId) {
            $editing = $banner;
            break;
        }
    }
} catch (Throwable $error) {
    $notice = $notice ?: $message($error);
}
$preview = static fn(array $banner) => $page . '?preview=' . $banner['id'] . '&v=' . $banner['image_version'];
?>
<!doctype html>
<html lang="en">
<head>
    <?php require __DIR__ . '/layout/header-propt.inc.php'; ?>
    <title>App banners | Adildata</title>
</head>
<body>
<div id="main-wrapper" class="show">
    <?php require __DIR__ . '/layout/header.inc.php'; require __DIR__ . '/layout/sidebar.inc.php'; ?>
    <main class="content-body">
        <div class="container-fluid">
            <h1 class="h3 mb-4">App banners</h1>
            <?php if ($flash !== ''): ?><div class="alert alert-success" role="status"><?= $escape($flash) ?></div><?php endif ?>
            <?php if ($notice !== ''): ?><div class="alert alert-danger" role="alert"><?= $escape($notice) ?></div><?php endif ?>
            <div class="row">
                <div class="col-lg-5">
                    <section class="card" id="banner-editor">
                        <div class="card-body">
                            <h2 class="h4"><?= $editing ? 'Edit banner' : 'Add banner' ?></h2>
                            <form method="post" enctype="multipart/form-data" action="<?= $escape($page) ?>">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                                <input type="hidden" name="action" value="save">
                                <input type="hidden" name="id" value="<?= $escape($editing['id'] ?? '') ?>">
                                <div class="form-group">
                                    <label for="banner-title">Title</label>
                                    <input class="form-control" id="banner-title" name="title" maxlength="120" required value="<?= $escape($editing['title'] ?? '') ?>">
                                </div>
                                <div class="form-group">
                                    <label for="banner-image"><?= $editing ? 'Replace image' : 'Banner image' ?></label>
                                    <input class="form-control-file" id="banner-image" type="file" name="image" accept="image/jpeg,image/png,image/webp" <?= $editing ? '' : 'required' ?>>
                                    <small class="form-text text-muted">JPG, PNG or WebP up to 3 MB.</small>
                                </div>
                                <div class="form-group">
                                    <label for="banner-link">Tap link (optional)</label>
                                    <input class="form-control" id="banner-link" name="target_url" type="url" maxlength="512" placeholder="https://" value="<?= $escape($editing['target_url'] ?? '') ?>">
                                </div>
                                <div class="form-group">
                                    <label for="banner-order">Display order</label>
                                    <input class="form-control" id="banner-order" name="sort_order" type="number" min="0" max="65535" value="<?= $escape($editing['sort_order'] ?? 0) ?>" required>
                                </div>
                                <div class="form-check mb-3">
                                    <input class="form-check-input" id="banner-active" name="active" type="checkbox" value="1" <?= ($editing['active'] ?? true) ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="banner-active">Show in the app</label>
                                </div>
                                <button type="submit" class="btn btn-primary">Save banner</button>
                                <?php if ($editing): ?><a href="<?= $escape($page) ?>" class="btn btn-light">Cancel</a><?php endif ?>
                            </form>
                        </div>
                    </section>
                </div>
                <div class="col-lg-7">
                    <section class="card">
                        <div class="card-body">
                            <h2 class="h4">Manage banners</h2>
                            <?php if (!$list): ?><p>No banners uploaded yet.</p><?php endif ?>
                            <?php foreach ($list as $banner): ?>
                                <article class="border-bottom py-3">
                                    <img class="img-fluid rounded mb-2" style="max-height:160px;object-fit:contain" loading="lazy" src="<?= $escape($preview($banner)) ?>" alt="<?= $escape($banner['title']) ?>">
                                    <h3 class="h6"><?= $escape($banner['title']) ?></h3>
                                    <p class="text-muted"><?= $banner['active'] ? 'Visible in app' : 'Hidden' ?> · Order <?= (int) $banner['sort_order'] ?></p>
                                    <a class="btn btn-outline-primary btn-sm" href="<?= $escape($page . '?id=' . $banner['id'] . '#banner-editor') ?>">Edit</a>
                                    <form method="post" action="<?= $escape($page) ?>" class="d-inline" onsubmit="return confirm('Remove this banner from the app?')">
                                        <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                                        <input type="hidden" name="action" value="remove">
                                        <input type="hidden" name="id" value="<?= (int) $banner['id'] ?>">
                                        <button class="btn btn-outline-danger btn-sm" type="submit">Remove</button>
                                    </form>
                                </article>
                            <?php endforeach ?>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </main>
    <?php require __DIR__ . '/layout/footer.inc.php'; require __DIR__ . '/layout/footer-propt.inc.php'; ?>
</div>
</body>
</html>
