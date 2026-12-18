<?php

require_once __DIR__ . '/../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/exam-tokens.inc.php';
header('Cache-Control: no-store');

$PAGE_TITLE = 'Examination PINs';
$URL_NAME = 'dashboard/exam-pin';
$examTypes = \Adildata\ExamVtpass::SERVICES;
$examType = $_GET['exam_type'] ?? 'waec';
$examType = is_string($examType) && isset($examTypes[$examType]) ? $examType : 'waec';
$escape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$exams = adildata_web_exam_tokens();
$user = ['id' => $Auth->id, 'email' => $Auth->email, 'phone' => $Auth->phone];
$csrf = $_SESSION['exam_csrf'] ??= bin2hex(random_bytes(24));
$requestId = bin2hex(random_bytes(16));
$errorMessage = static function (Throwable $error): string {
    $code = (int) $error->getCode();
    return $error instanceof RuntimeException && !($error instanceof PDOException) && $code >= 400 && $code <= 599
        ? $error->getMessage() : 'Exam storage is unavailable. Check your purchases before trying again.';
};
$notice = '';
$result = null;
$purchases = [];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $isJson = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0;
    try {
        $input = $isJson ? json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR) : $_POST;
        if (!is_array($input) || !is_string($input['csrf'] ?? null) || !hash_equals($csrf, $input['csrf'])) {
            throw new RuntimeException('Refresh the page before continuing.', 403);
        }
        $action = $input['action'] ?? '';
        if (!in_array($action, $isJson ? ['catalog', 'verify'] : ['purchase', 'status'], true)) {
            throw new RuntimeException('Invalid exam action.', 400);
        }
        if ($action === 'purchase' && is_string($input['request_id'] ?? null)) {
            $requestId = $input['request_id'];
        }
        $result = $exams->dispatch($user, $input);
        if ($action === 'purchase') {
            $requestId = bin2hex(random_bytes(16));
        }
        if ($isJson) {
            header('Content-Type: application/json');
            echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
    } catch (Throwable $error) {
        $notice = $errorMessage($error);
        if ($isJson) {
            $code = $error instanceof JsonException ? 400 : (int) $error->getCode();
            http_response_code($code >= 400 && $code <= 599 ? $code : 503);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $notice]);
            exit;
        }
    }
}

try {
    $purchases = $exams->dispatch($user, ['action' => 'history'])['purchases'];
} catch (Throwable $error) {
    $notice = $notice ?: $errorMessage($error);
}
?>
<!doctype html>
<html lang="en">
<head>
    <?php require __DIR__ . '/layout/header-propt.inc.php'; ?>
    <title><?= $PAGE_TITLE ?> | <?= $escape(SITE_TITLE) ?></title>
</head>
<body>
<div id="main-wrapper">
    <?php require __DIR__ . '/layout/header.inc.php'; require __DIR__ . '/layout/sidebar.inc.php'; ?>
    <main class="content-body">
        <div class="container-fluid">
            <h1 class="h3 mb-4"><?= $PAGE_TITLE ?></h1>
            <?php if ($notice !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= $escape($notice) ?></div>
            <?php endif ?>
            <?php if ($result): ?>
                <div class="alert <?= $result['success'] ? 'alert-success' : ($result['pending'] ? 'alert-warning' : 'alert-danger') ?>" role="status">
                    <?= $escape($result['message']) ?> Reference <?= $escape($result['request_id']) ?>.
                </div>
            <?php endif ?>
            <section class="card">
                <div class="card-body">
                    <h2 class="h4">Buy exam tokens</h2>
                    <form method="post" id="exam-order" action="<?= $escape(SITE_URL . 'easyfinder/dashboard/exam-pin.php') ?>">
                        <input type="hidden" name="action" value="purchase">
                        <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                        <input type="hidden" name="request_id" value="<?= $escape($requestId) ?>">
                        <input type="hidden" name="quoted_amount" id="exam-quote">
                        <div class="form-group">
                            <label for="exam-service">Exam</label>
                            <select name="service" id="exam-service" class="form-control" required>
                                <?php foreach ($examTypes as $code => $label): ?>
                                    <option value="<?= $escape($code) ?>" <?= $code === $examType ? 'selected' : '' ?>><?= $escape($label) ?></option>
                                <?php endforeach ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="exam-package">Package</label>
                            <select name="package" id="exam-package" class="form-control" required></select>
                        </div>
                        <div class="form-group" id="exam-profile-row" hidden>
                            <label for="exam-profile">JAMB profile ID</label>
                            <div class="input-group">
                                <input name="profileId" id="exam-profile" inputmode="numeric" maxlength="10" pattern="[0-9]{10}" class="form-control" autocomplete="off">
                                <button type="button" class="btn btn-outline-primary" id="exam-verify">Verify</button>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="exam-quantity">Quantity</label>
                            <input name="quantity" type="number" min="1" max="10" value="1" id="exam-quantity" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label for="exam-pin">Transaction PIN</label>
                            <input type="password" name="pin" id="exam-pin" inputmode="numeric" maxlength="4" pattern="[0-9]{4}" class="form-control" autocomplete="off" required>
                        </div>
                        <p id="exam-feedback" role="status"></p>
                        <button type="submit" class="btn btn-primary" id="exam-submit" disabled>Buy tokens</button>
                    </form>
                </div>
            </section>
            <section class="card">
                <div class="card-body">
                    <h2 class="h4">My exam tokens</h2>
                    <?php if (!$purchases): ?>
                        <p>No exam purchases yet.</p>
                    <?php endif ?>
                    <?php foreach ($purchases as $purchase): ?>
                        <article class="border-bottom py-3">
                            <h3 class="h6"><?= $escape($purchase['title'] ?? ($examTypes[$purchase['service']] ?? 'Exam tokens')) ?></h3>
                            <p class="mb-1"><?= $escape($purchase['date']) ?> · NGN <?= $escape(number_format($purchase['amount'], 2)) ?></p>
                            <p class="mb-1"><?= $escape($purchase['message']) ?> <small><?= $escape($purchase['request_id']) ?></small></p>
                            <?php foreach ($purchase['pins'] as $token): ?>
                                <div>PIN <strong><?= $escape($token['Pin']) ?></strong>
                                    <?php if ($token['Serial'] !== ''): ?> · Serial <strong><?= $escape($token['Serial']) ?></strong><?php endif ?>
                                </div>
                            <?php endforeach ?>
                            <?php if ($purchase['pending']): ?>
                                <form method="post" action="<?= $escape(SITE_URL . 'easyfinder/dashboard/exam-pin.php') ?>">
                                    <input type="hidden" name="action" value="status">
                                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                                    <input type="hidden" name="request_id" value="<?= $escape($purchase['request_id']) ?>">
                                    <button class="btn btn-outline-primary btn-sm" type="submit">Check status</button>
                                </form>
                            <?php endif ?>
                        </article>
                    <?php endforeach ?>
                </div>
            </section>
        </div>
    </main>
    <?php require __DIR__ . '/layout/footer.inc.php'; require __DIR__ . '/layout/footer-propt.inc.php'; ?>
</div>
<script>
const examOrder = document.getElementById('exam-order');
const examService = document.getElementById('exam-service');
const examPackage = document.getElementById('exam-package');
const examQuantity = document.getElementById('exam-quantity');
const examProfile = document.getElementById('exam-profile');
const examVerify = document.getElementById('exam-verify');
const examFeedback = document.getElementById('exam-feedback');
const examQuote = document.getElementById('exam-quote');
const examSubmit = document.getElementById('exam-submit');
let catalogRequest = 0;

async function examRequest(action, fields) {
    const response = await fetch(examOrder.getAttribute('action'), {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action, csrf: examOrder.elements.csrf.value, ...fields})
    });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.message || 'Exam service unavailable.');
    return result;
}

function updateExamQuote() {
    const option = examPackage.selectedOptions[0];
    const valid = option && examQuantity.checkValidity() && examQuantity.value !== '';
    examQuote.value = valid ? (Number(option.dataset.price) * Number(examQuantity.value)).toFixed(2) : '';
    examSubmit.disabled = !valid;
    examSubmit.textContent = valid ? 'Buy tokens for NGN ' + examQuote.value : 'Buy tokens';
}

async function loadExamPackages() {
    const sequence = ++catalogRequest;
    const service = examService.value;
    examPackage.replaceChildren();
    const jamb = service === 'jamb';
    document.getElementById('exam-profile-row').hidden = !jamb;
    examProfile.required = jamb;
    examQuantity.max = jamb ? 1 : 10;
    if (jamb) examQuantity.value = 1;
    updateExamQuote();
    examFeedback.textContent = 'Checking packages…';
    try {
        const result = await examRequest('catalog', {service});
        if (sequence !== catalogRequest) return;
        for (const plan of result.packages) {
            const option = new Option(plan.name + ' · NGN ' + plan.price, plan.id);
            option.dataset.price = plan.price;
            examPackage.add(option);
        }
        examFeedback.textContent = examPackage.options.length ? '' : 'No packages are available for this exam.';
        updateExamQuote();
    } catch (error) {
        if (sequence === catalogRequest) examFeedback.textContent = error.message;
    }
}

examService.addEventListener('change', loadExamPackages);
examPackage.addEventListener('change', updateExamQuote);
examQuantity.addEventListener('input', updateExamQuote);
examVerify.addEventListener('click', async () => {
    if (!examProfile.reportValidity() || !examPackage.value) return;
    examVerify.disabled = true;
    try {
        const result = await examRequest('verify', {service: 'jamb', package: examPackage.value, profileId: examProfile.value});
        examFeedback.textContent = 'Profile verified for ' + result.name;
    } catch (error) {
        examFeedback.textContent = error.message;
    } finally {
        examVerify.disabled = false;
    }
});
examOrder.addEventListener('submit', () => { examSubmit.disabled = true; });
loadExamPackages();
</script>
</body>
</html>
