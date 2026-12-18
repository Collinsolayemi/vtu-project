<?php
require_once __DIR__ . '/../inc/user_session.inc.php';
if (empty($Auth->id)) exit;
require_once __DIR__ . '/../inc/restored-dashboard.inc.php';
require_once __DIR__ . '/../inc/vtpass.inc.php';
require_once __DIR__ . '/../lib/adildata/ElectricityPurchase.php';

use Adildata\ElectricityPurchase;
use Adildata\VtpassClient;

adildata_restored_dashboard($Auth);
$service = $_GET['type'] ?? '';
if (!is_string($service) || !in_array($service, VtpassClient::ELECTRICITY_SERVICES, true)) {
    http_response_code(404);
    exit('Select an electricity provider from Quick Pay Bills.');
}

$PAGE_TITLE = ucwords(str_replace('-', ' ', $service)) . ' Bill Payment';
$URL_NAME = 'dashboard/electricity/' . $service;
$escape = 'adildata_restored_escape';
$input = static fn(string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$meter = $input('meter');
$type = $input('meter_type');
$amount = $input('amount');
$phone = $input('phone') ?: (string) ($Auth->phone ?? '');
$requestKey = $_SESSION['electricity_request'][$service] ??= bin2hex(random_bytes(16));
$pendingReference = $_SESSION['electricity_pending'][$service] ?? '';
$fingerprint = hash('sha256', $service . '|' . $type . '|' . $meter);
$verified = hash_equals($_SESSION['electricity_verified'][$service] ?? '', $fingerprint);
$customer = '';
$receipt = null;
$errorMessage = '';
$catalogMessage = '';
$types = [];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    adildata_restored_check_post();
    try {
        $action = $input('action');
        if ($action === 'verify') {
            if (!preg_match('/^[0-9]{5,30}$/D', $meter) || !in_array($type, ['prepaid', 'postpaid'], true)) {
                throw new RuntimeException('Enter a valid meter number and meter type.', 400);
            }
            $verified = false;
            unset($_SESSION['electricity_verified'][$service]);
            $activeVtu = null;
            try {
                $vtuStmt = \EduTech\DB\Conn::instance()->query(
                    "SELECT api_name, api_url, api_key FROM api_settings WHERE is_active = 1 ORDER BY FIELD(LOWER(TRIM(api_name)), 'bardetech', 'datastation', 'husmodata', 'vtpass'), id ASC LIMIT 1"
                );
                $vtuRow = $vtuStmt->fetch(\PDO::FETCH_ASSOC);
                if ($vtuRow && strtolower(trim((string) ($vtuRow['api_name'] ?? ''))) !== 'vtpass') {
                    $activeVtu = $vtuRow;
                }
            } catch (Throwable $e) {
                $activeVtu = null;
            }
            $discoIds = [
                'ikeja-electric' => 1, 'eko-electric' => 2, 'abuja-electric' => 3, 'kano-electric' => 4,
                'enugu-electric' => 5, 'portharcourt-electric' => 6, 'ibadan-electric' => 7, 'kaduna-electric' => 8,
                'jos-electric' => 9, 'benin-electric' => 10, 'yola-electric' => 11, 'aba-electric' => 12,
            ];
            if ($activeVtu !== null && isset($discoIds[$service])) {
                $validateUrl = preg_replace('~/api/data/?$~i', '/api/validatemeter/', trim((string) ($activeVtu['api_url'] ?? '')));
                $validateUrl .= '?' . http_build_query([
                    'meternumber' => $meter,
                    'disconame' => $discoIds[$service],
                    'mtype' => ucfirst($type),
                ]);
                $ch = curl_init($validateUrl);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_TIMEOUT => 30,
                    CURLOPT_HTTPHEADER => [
                        'Authorization: Token ' . trim((string) ($activeVtu['api_key'] ?? '')),
                        'Accept: application/json',
                    ],
                ]);
                $rawReply = curl_exec($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr = curl_error($ch);
                curl_close($ch);
                $decoded = is_string($rawReply) ? json_decode($rawReply, true) : null;
                $customer = is_array($decoded)
                    ? trim((string) ($decoded['name'] ?? $decoded['Customer_Name'] ?? $decoded['customer_name'] ?? ''))
                    : '';
                $isInvalid = !is_array($decoded) || !empty($decoded['invalid']) || $httpCode < 200 || $httpCode >= 400 || $customer === '';
                if ($isInvalid) {
                    if (function_exists('adildata_server_log')) {
                        adildata_server_log('VTU_ELECTRICITY', 'Meter verification failed', [
                            'provider' => $activeVtu['api_name'] ?? '',
                            'service' => $service,
                            'http' => $httpCode,
                            'err' => $curlErr,
                            'response' => is_string($rawReply) ? substr($rawReply, 0, 500) : '',
                        ]);
                    }
                    throw new RuntimeException('Could not verify this meter number. Please check the meter number and type.', 422);
                }
            } else {
                $reply = adildata_web_vtpass()->verify(['billersCode' => $meter, 'serviceID' => $service, 'type' => $type]);
                $customer = $reply['content']['Customer_Name'] ?? '';
                if (VtpassClient::code($reply) !== '000' || !is_string($customer) || trim($customer) === ''
                    || !empty($reply['content']['error'])) {
                    throw new RuntimeException('VTPass could not verify this meter number.', 422);
                }
            }
            $_SESSION['electricity_verified'][$service] = $fingerprint;
            $verified = true;
        } elseif ($action === 'purchase' || $action === 'status') {
            $electricity = new ElectricityPurchase(\EduTech\DB\Conn::instance(), [
                'profile' => getenv('ADILDATA_WEB_DB_PROFILE') === 'local' ? 'local' : 'cpanel',
                'ca_file' => getenv('CURL_CA_BUNDLE') ?: (string) ini_get('curl.cainfo'),
            ]);
            if ($action === 'status') {
                $reference = $input('reference');
                if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $reference)) {
                    throw new RuntimeException('Enter a valid purchase reference.', 400);
                }
                $receipt = $electricity->status((int) $Auth->id, $reference);
                if (!$receipt['pending'] && hash_equals($pendingReference, $reference)) {
                    unset($_SESSION['electricity_pending'][$service], $_SESSION['electricity_request'][$service]);
                    $pendingReference = '';
                }
            } else {
                if (!$verified || !preg_match('/^[a-f0-9]{32}$/D', $input('request_key'))) {
                    throw new RuntimeException('Verify the selected meter before paying.', 409);
                }
                if ($pendingReference !== '') {
                    throw new RuntimeException('Check the pending purchase before making another payment.', 409);
                }
                $receipt = $electricity->purchase((array) $Auth, [
                    'serviceID' => $service, 'meter' => $meter, 'type' => $type, 'amount' => $amount,
                    'phone' => $phone, 'pin' => $input('pin'), 'request_id' => $input('request_key'),
                ]);
                if ($receipt['pending']) {
                    $pendingReference = $_SESSION['electricity_pending'][$service] = $receipt['request_id'];
                } elseif (hash_equals($requestKey, $input('request_key'))) {
                    unset($_SESSION['electricity_request'][$service]);
                }
            }
        } else {
            throw new RuntimeException('Select a valid electricity action.', 400);
        }
    } catch (Throwable $error) {
        $errorMessage = adildata_restored_error($error, 'Electricity is temporarily unavailable. If you submitted a purchase, retry the same request or check its reference.');
    }
}

try {
    $useNonVtpass = false;
    $vtuStmt = \EduTech\DB\Conn::instance()->query(
        "SELECT api_name FROM api_settings WHERE is_active = 1 ORDER BY FIELD(LOWER(TRIM(api_name)), 'bardetech', 'datastation', 'husmodata', 'vtpass'), id ASC LIMIT 1"
    );
    $vtuRow = $vtuStmt->fetch(\PDO::FETCH_ASSOC);
    if ($vtuRow && strtolower(trim((string) ($vtuRow['api_name'] ?? ''))) !== 'vtpass') {
        $useNonVtpass = true;
    }
    if ($useNonVtpass) {
        $types = ['prepaid' => 'Prepaid', 'postpaid' => 'Postpaid'];
    } else {
        $content = adildata_web_vtpass()->catalog($service)['content'];
        foreach ($content['variations'] as $variation) {
            $code = $variation['variation_code'] ?? '';
            if (in_array($code, ['prepaid', 'postpaid'], true)) {
                $types[$code] = ucfirst($code);
            }
        }
        if (!$types) $catalogMessage = 'VTPass has no available meter types for this provider.';
    }
} catch (Throwable $error) {
    $catalogMessage = 'The meter types could not be loaded from VTPass. Refresh to try again.';
}

?>
<!doctype html>
<html lang="en">
<head>
<?php require __DIR__ . '/layout/header-propt.inc.php'; ?>
<title><?= $escape($PAGE_TITLE) ?> | <?= $escape(SITE_TITLE) ?></title>
</head>
<body>
<div id="main-wrapper">
    <?php require __DIR__ . '/layout/header.inc.php'; ?>
    <?php require __DIR__ . '/layout/sidebar.inc.php'; ?>
    <main class="content-body">
        <div class="container-fluid">
            <h1 class="h3 mb-4"><?= $escape($PAGE_TITLE) ?></h1>
            <?php if ($errorMessage !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= $escape($errorMessage) ?></div>
            <?php endif; ?>
            <?php if ($receipt !== null): ?>
                <div class="alert alert-info" role="status">
                    <?= $escape($receipt['message']) ?>
                    <div>Reference <?= $escape($receipt['request_id'] ?? '') ?></div>
                    <?php if (!empty($receipt['token'])): ?>
                        <div>Electricity token <strong><?= $escape($receipt['token']) ?></strong></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <section class="card" aria-label="Electricity purchase">
                <div class="card-body">
                    <?php if ($pendingReference !== ''): ?>
                        <p>Check purchase <?= $escape($pendingReference) ?> below before paying again.</p>
                    <?php elseif ($receipt !== null): ?>
                        <a class="btn btn-outline-primary" href="electricity/<?= $escape($service) ?>">Start another purchase</a>
                    <?php elseif ($catalogMessage !== ''): ?>
                        <div class="alert alert-warning" role="status"><?= $escape($catalogMessage) ?></div>
                    <?php else: ?>
                        <form method="post">
                            <?php adildata_restored_form_token(); ?>
                            <input type="hidden" name="request_key" value="<?= $escape($requestKey) ?>">
                            <div class="form-group">
                                <label for="meter-type">Meter type</label>
                                <select id="meter-type" name="meter_type" class="form-control" required>
                                    <?php foreach ($types as $value => $label): ?>
                                        <option value="<?= $escape($value) ?>" <?= $type === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="meter">Meter number</label>
                                <input id="meter" name="meter" value="<?= $escape($meter) ?>" inputmode="numeric" pattern="[0-9]{5,30}" class="form-control" required>
                            </div>
                            <button type="submit" name="action" value="verify" class="btn btn-outline-primary">Verify meter</button>
                            <?php if ($verified): ?>
                                <p class="my-3">Meter verified<?= $customer !== '' ? ' for ' . $escape($customer) : '' ?>.</p>
                                <div class="form-group"><label for="amount">Amount (NGN)</label>
                                    <input id="amount" name="amount" value="<?= $escape($amount) ?>" type="number" min="1" step="0.01" class="form-control"></div>
                                <div class="form-group"><label for="phone">Phone</label>
                                    <input id="phone" name="phone" value="<?= $escape($phone) ?>" type="tel" class="form-control"></div>
                                <div class="form-group"><label for="pin">Transaction PIN</label>
                                    <input id="pin" name="pin" type="password" inputmode="numeric" maxlength="4" autocomplete="off" class="form-control"></div>
                                <button type="submit" name="action" value="purchase" class="btn btn-primary">Pay from wallet</button>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
            <section class="card" aria-label="Purchase status">
                <div class="card-body">
                    <form method="post">
                        <?php adildata_restored_form_token(); ?>
                        <div class="form-group">
                            <label for="reference">Purchase reference</label>
                            <input id="reference" name="reference" value="<?= $escape($pendingReference ?: ($receipt['request_id'] ?? $input('reference'))) ?>" maxlength="64" class="form-control" required>
                        </div>
                        <button class="btn btn-outline-primary" type="submit" name="action" value="status">Check purchase status</button>
                    </form>
                </div>
            </section>
        </div>
    </main>
    <?php require __DIR__ . '/layout/footer.inc.php'; ?>
</div>
<?php require __DIR__ . '/layout/footer-propt.inc.php'; ?>
</body>
</html>
