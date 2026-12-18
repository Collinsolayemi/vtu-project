<?php
/**
 * Adildata APK REST API
 * Deploy to: api.adildata.com.ng/api.php
 * Usage:     https://api.adildata.com.ng/api.php?action=XXX
 * Payment:   Monnify (api.monnify.com) — reserved bank accounts
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token, Idempotency-Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ── DB connection ─────────────────────────────────────────────────────────────
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/data-purchase.php';
require_once __DIR__ . '/config/monnify.php';
require_once __DIR__ . '/config/identity.php';
require_once __DIR__ . '/config/leaderboard.php';
require_once __DIR__ . '/config/password-reset.php';
require_once __DIR__ . '/config/email-otp.php';
require_once __DIR__ . '/config/pin.php';
require_once __DIR__ . '/config/referrals.php';

function db_connect() {
    try {
        return adildata_db_connect();
    } catch (Throwable $error) {
        adildata_database_unavailable($error);
    }
}

// ── Response helpers ──────────────────────────────────────────────────────────
function api_response($data, $code = 200) {
    http_response_code($code);
    echo json_encode(['status' => 'success', 'data' => $data]);
    exit;
}

function api_error($message, $code = 400) {
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $message]);
    exit;
}

// ── Token verification ────────────────────────────────────────────────────────
function verify_token($conn, $incoming_token) {
    if (!is_string($incoming_token) || $incoming_token==='') return null;
    $ts = mysqli_real_escape_string($conn, $incoming_token);
    // Single JOIN — gets user + wallet balance in one round-trip (token col is now indexed)
    $q = mysqli_query($conn,
        "SELECT u.id, u.email, u.sname, u.oname, u.phone, u.bvn, u.nin, u.token,
                u.admin_role, u.super_admin, u.referal_token, u.state,
                u.acc_no, u.bank_name, u.acc_name,
                u.acc_no2, u.bank_name2, u.acc_name2, u.monnify_account_ref, u.monnify_account_details,
                u.pin, u.has_pin, u.finger, u.password, u.status,
                COALESCE(w.balance, 0) AS wallet_balance
           FROM users_tbl u
           LEFT JOIN wallet_tbl w ON w.user_id = u.email
          WHERE u.token = '$ts' AND u.status = 1 LIMIT 1");
    if ($q && mysqli_num_rows($q) > 0) return mysqli_fetch_assoc($q);
    // Legacy bcrypt fallback (old login.php stored bcrypt hash as token)
    $q2 = mysqli_query($conn,
        "SELECT u.id, u.email, u.sname, u.oname, u.phone, u.bvn, u.nin, u.token,
                u.admin_role, u.super_admin, u.referal_token, u.state,
                u.acc_no, u.bank_name, u.acc_name,
                u.acc_no2, u.bank_name2, u.acc_name2, u.monnify_account_ref, u.monnify_account_details,
                u.pin, u.has_pin, u.finger, u.password, u.status,
                COALESCE(w.balance, 0) AS wallet_balance
           FROM users_tbl u
           LEFT JOIN wallet_tbl w ON w.user_id = u.email
          WHERE u.token LIKE '\$2y\$%' AND u.status = 1
          ORDER BY u.id DESC LIMIT 200");
    if ($q2) {
        while ($row = mysqli_fetch_assoc($q2)) {
            if (password_verify($incoming_token, $row['token'])) {
                // Upgrade bcrypt token to raw for instant lookups going forward
                $upgradeToken = $incoming_token;
                $upgradeSafe  = mysqli_real_escape_string($conn, $upgradeToken);
                mysqli_query($conn, "UPDATE users_tbl SET token='$upgradeSafe' WHERE id=" . intval($row['id']));
                $row['token'] = $upgradeToken;
                return $row;
            }
        }
    }
    return null;
}

function get_token_from_request() {
    // Authorization: Bearer <token>
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/Bearer\s+(.+)/i', $auth, $m)) return trim($m[1]);
    // X-API-Token header
    if (!empty($_SERVER['HTTP_X_API_TOKEN'])) return $_SERVER['HTTP_X_API_TOKEN'];
    // Query param, POST field, or JSON body
    return $_GET['token']
        ?? $_POST['token']
        ?? (json_decode(@file_get_contents('php://input'), true)['token'] ?? '');
}

function require_auth($conn) {
    $token = get_token_from_request();
    if (empty($token)) api_error('Unauthorized: token required', 401);
    $user = verify_token($conn, $token);
    if (!$user) api_error('Unauthorized: invalid or expired token', 401);
    return $user;
}

// ── Monnify virtual account helpers ─────────────────────────────────────
function ensure_tables($conn) {
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS notifications_tbl (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        message TEXT NOT NULL,
        type ENUM('info','success','warning','danger') DEFAULT 'info',
        target ENUM('all','specific') DEFAULT 'all',
        target_email VARCHAR(255) NULL,
        created_by VARCHAR(255) NULL,
        is_read_by LONGTEXT NULL DEFAULT '[]',
        status TINYINT(1) DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS device_tokens (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        email VARCHAR(255) NOT NULL,
        fcm_token TEXT NOT NULL,
        platform ENUM('android','ios') DEFAULT 'android',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_email (email),
        INDEX idx_user_id (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS referal_tbl (
        id INT AUTO_INCREMENT PRIMARY KEY,
        referal VARCHAR(255) NOT NULL,
        referee VARCHAR(255) NOT NULL,
        date_refer TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_referal (referal)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS referal_earn_transaction_tbl (
        id INT AUTO_INCREMENT PRIMARY KEY,
        referal_email VARCHAR(255) NOT NULL,
        buyer_email VARCHAR(255) NOT NULL,
        earn_amount DECIMAL(10,2) DEFAULT 0,
        date_trans TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        status TINYINT(1) DEFAULT 0,
        INDEX idx_referal_email (referal_email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// ─────────────────────────────────────────────────────────────────────────────
$body   = json_decode(@file_get_contents('php://input'), true) ?? [];
$action = strtolower(trim(
    $_GET['action'] ?? $_POST['action'] ?? ($body['action'] ?? '')
));
$conn = db_connect();
if (filter_var(adildata_env('DB_AUTO_SETUP', 'false'), FILTER_VALIDATE_BOOLEAN)) {
    ensure_tables($conn);
}

switch ($action) {

// ── HEALTH ────────────────────────────────────────────────────────────────────
case 'health':
case 'ping':
    api_response(['message' => 'Adildata API is running', 'version' => '1.0', 'provider' => 'Monnify', 'time' => date('Y-m-d H:i:s')]);
    break;

case 'app_banners':
case 'app_banner_image':
case 'admin_app_banners':
case 'admin_save_app_banner':
case 'admin_remove_app_banner':
    require_once __DIR__ . '/config/mobile-app.php';
    header('Cache-Control: no-store');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $write = in_array($action, ['admin_save_app_banner', 'admin_remove_app_banner'], true);
    if (!in_array($method, $write ? ['POST'] : ($action === 'app_banner_image' ? ['GET', 'HEAD'] : ['GET']), true)) {
        api_error($write ? 'POST required' : 'GET required', 405);
    }
    $actor = str_starts_with($action, 'admin_') ? (int) require_auth($conn)['id'] : null;
    try {
        $banners = new \Adildata\AppBanners(adildata_mobile_storage());
        if ($action === 'app_banner_image') {
            $id = \Adildata\AppBanners::id($_GET['id'] ?? null);
            $version = $_GET['v'] ?? '';
            if (!is_string($version) || !preg_match('/^[a-f0-9]{64}$/D', $version)) {
                api_error('Banner image not found.', 404);
            }
            \Adildata\AppBanners::stream($banners->image($id, $version));
            exit;
        }
        $input = array_merge($_POST, is_array($body) ? $body : []);
        if ($action === 'admin_remove_app_banner') {
            $banners->remove($actor, \Adildata\AppBanners::id($input['id'] ?? null));
            api_response(['removed' => true]);
        }
        if ($action === 'admin_save_app_banner') {
            $banner = $banners->save($actor, $input, $_FILES['image'] ?? null);
            $banner['image_url'] = adildata_banner_url($banner['image_path']);
            api_response(['banner' => $banner], empty($input['id']) ? 201 : 200);
        }
        $list = $banners->listing($actor);
        foreach ($list as &$banner) {
            $banner['image_url'] = adildata_banner_url($banner['image_path']);
        }
        unset($banner);
        api_response(['banners' => $list]);
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        $public = $error instanceof RuntimeException && !($error instanceof PDOException) && $code >= 400 && $code <= 599;
        api_error($public ? $error->getMessage() : 'Banner storage is temporarily unavailable.', $public ? $code : 503);
    }
    break;

case 'acknowledge_push':
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') api_error('POST required', 405);
    $user = require_auth($conn);
    require_once __DIR__ . '/config/mobile-push.php';
    header('Cache-Control: no-store');
    try {
        api_response(adildata_mobile_push()->acknowledge((int) $user['id'], $_POST['push_delivery_id'] ?? $body['push_delivery_id'] ?? null));
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        $public = $error instanceof RuntimeException && !($error instanceof PDOException) && $code >= 400 && $code <= 599;
        api_error($public ? $error->getMessage() : 'Push delivery is temporarily unavailable.', $public ? $code : 503);
    }
    break;

// ── LOGIN ─────────────────────────────────────────────────────────────────────
case 'bank_transfer_banks':
case 'bank_transfer_providers':
case 'bank_transfer_quote':
case 'bank_transfer_send':
case 'bank_transfer_history':
case 'parcel_request':
case 'parcel_history':
case 'parcel_pay':
case 'parcel_cancel':
case 'admin_parcels':
case 'admin_update_parcel':
case 'store_catalog':
case 'store_quote':
case 'store_checkout':
case 'store_orders':
case 'store_cancel_order':
case 'admin_store_products':
case 'admin_save_store_product':
case 'admin_store_orders':
case 'admin_update_store_order':
case 'admin_store_pricing':
case 'admin_save_store_pricing':
case 'store_discover':
case 'store_menu':
case 'store_rate_order':
case 'store_cart':
case 'store_save_cart':
case 'store_addresses':
case 'store_save_address':
case 'store_remove_address':
case 'store_address_search':
case 'store_address_details':
case 'store_address_reverse':
case 'store_offers':
case 'store_loyalty':
case 'store_claim_loyalty':
case 'store_spin':
case 'store_payment_methods':
case 'store_start_payment':
case 'store_payment_status':
case 'store_cancel_payment':
case 'admin_store_locations':
case 'admin_save_store_location':
case 'admin_save_store_menu':
case 'admin_store_rewards':
case 'admin_save_store_rewards':
case 'admin_store_send_recipient_sms':
case 'admin_store_payment_exceptions':
    require_once __DIR__ . '/config/additional-services.php';
    header('Cache-Control: no-store');
    $read = in_array($action, ['bank_transfer_banks','bank_transfer_providers','bank_transfer_history','parcel_history','admin_parcels',
        'store_catalog','store_orders','admin_store_products','admin_store_orders','admin_store_pricing',
        'store_discover','store_menu','store_cart','store_addresses','store_address_search','store_address_details',
        'store_address_reverse','store_loyalty','store_payment_methods','store_payment_status','admin_store_locations',
        'admin_store_rewards','admin_store_payment_exceptions'], true);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== ($read ? 'GET' : 'POST')) api_error($read ? 'GET required' : 'POST required',405);
    $user = in_array($action,['store_catalog','store_discover','store_menu'],true) ? null : require_auth($conn);
    $actor = (int) ($user['id'] ?? 0);
    try {
        $input = $read ? $_GET : array_merge($_POST, is_array($body) ? $body : []);
        if (!$read && isset($_SERVER['HTTP_IDEMPOTENCY_KEY'])) $input['request_id'] = $_SERVER['HTTP_IDEMPOTENCY_KEY'];
        if (str_starts_with($action,'bank_transfer_')) {
            $transfer = adildata_bank_transfer();
            $result = match ($action) {
                'bank_transfer_banks' => $transfer->banks($input),
                'bank_transfer_providers' => $transfer->availableProviders(),
                'bank_transfer_quote' => $transfer->quote($input),
                'bank_transfer_send' => $transfer->send($user,$input),
                'bank_transfer_history' => $transfer->listing($actor,$input),
            };
        } else {
            $db=adildata_service_ledger();
            $provider=adildata_store_providers();
            $service = new \Adildata\ManagedFulfilment($db,$provider);
            $experience=new \Adildata\StoreExperience($db);
            $rewards=new \Adildata\StoreRewards($db);
            $result = match ($action) {
                'parcel_request' => $service->requestParcel($user,$input),
                'parcel_history' => $service->listing('parcel',$actor,null,$input),
                'parcel_pay' => $service->payParcel($user,$input),
                'parcel_cancel' => $service->change('parcel',$actor,$input,false),
                'admin_parcels' => $service->listing('parcel',null,$actor,$input),
                'admin_update_parcel' => $service->change('parcel',$actor,$input,true),
                'store_catalog' => $service->catalog(null,\Adildata\ServiceLedger::number($input['after_id'] ?? 0,0,4294967295,'page cursor')),
                'store_quote' => $service->storeQuote($input,$actor),
                'store_offers' => $service->storeQuote($input,$actor,true),
                'store_checkout' => $service->checkout($user,$input),
                'store_orders' => $service->listing('store',$actor,null,$input),
                'store_cancel_order' => $service->change('store',$actor,$input,false),
                'admin_store_products' => $service->catalog($actor,\Adildata\ServiceLedger::number($input['after_id'] ?? 0,0,4294967295,'page cursor')),
                'admin_save_store_product' => $service->saveProduct($actor,$input),
                'admin_store_orders' => $service->listing('store',null,$actor,$input),
                'admin_update_store_order' => $service->change('store',$actor,$input,true),
                'admin_store_pricing' => (new \Adildata\StorePricing(adildata_service_ledger()))->settings($actor),
                'admin_save_store_pricing' => (new \Adildata\StorePricing(adildata_service_ledger()))->save($actor,$input),
                'store_discover' => (function () use ($service,$experience,$input) { $service->prepare(); return $experience->discover($input); })(),
                'store_menu' => (function () use ($service,$experience,$input) { $service->prepare(); return $experience->menu($input); })(),
                'store_rate_order' => (function () use ($service,$experience,$input,$actor) {
                    $service->prepare(); return $experience->rate($actor,$input);
                })(),
                'store_cart' => $experience->cart($actor),
                'store_save_cart' => $experience->saveCart($actor,$input),
                'store_addresses' => $experience->addresses($actor),
                'store_save_address','store_remove_address' => $experience->saveAddress($actor,$input,$action==='store_remove_address',$provider),
                'store_address_search','store_address_details','store_address_reverse' => $provider->maps(substr($action,14),$input),
                'store_loyalty','store_claim_loyalty','store_spin' => (function () use ($service,$experience,$rewards,$input,$actor,$action) {
                    $service->prepare(); $experience->prepare();
                    return $action==='store_loyalty'?$rewards->loyalty($actor):$rewards->claim($actor,$action==='store_spin'?'spin':'loyalty',$input);
                })(),
                'store_payment_methods' => ['methods'=>['wallet'=>true,'bank_transfer'=>$provider->paymentEnabled('bank_transfer'),'card'=>$provider->paymentEnabled('card')]],
                'store_start_payment' => (new \Adildata\StoreCheckoutPayments($db,$provider,$service))->start($user,$input),
                'store_payment_status','store_cancel_payment' => (new \Adildata\StoreCheckoutPayments($db,$provider,$service))->status($actor,$input,$action==='store_cancel_payment'),
                'admin_store_locations' => (function () use ($service,$experience,$input,$actor) { $service->prepare(); return $experience->discover($input,$actor); })(),
                'admin_save_store_location' => $experience->saveLocation($actor,$input),
                'admin_save_store_menu' => (function () use ($service,$experience,$input,$actor) { $service->prepare(); return $experience->saveMenu($actor,$input); })(),
                'admin_store_rewards' => $rewards->settings($actor),
                'admin_save_store_rewards' => $rewards->save($actor,$input),
                'admin_store_send_recipient_sms' => adildata_store_sms($actor,$input,$db,$provider,$service),
                'admin_store_payment_exceptions' => (new \Adildata\StoreCheckoutPayments($db,$provider,$service))->exceptions($actor),
            };
        }
        api_response($result, $action === 'bank_transfer_send' && ($result['status'] ?? '') === 'pending' ? 202 : 200);
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        $public = $error instanceof RuntimeException && !($error instanceof PDOException) && $code >= 400 && $code <= 599;
        api_error($public ? $error->getMessage() : 'Service temporarily unavailable.', $public ? $code : 503);
    }
    break;

case 'login':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') api_error('POST required', 405);
    $body     = json_decode(@file_get_contents('php://input'), true) ?? [];
    $email    = trim($body['email']    ?? $_POST['email']    ?? '');
    $password = $body['password'] ?? $_POST['password'] ?? '';
    if (!is_string($password)) api_error('Invalid password', 400);
    if (empty($email) || empty($password)) api_error('Email and password required');

    $em = mysqli_real_escape_string($conn, $email);
    $r  = mysqli_query($conn, "SELECT * FROM users_tbl WHERE email = '$em' AND status = 1 LIMIT 1");
    if (!$r || mysqli_num_rows($r) === 0) api_error('Invalid credentials', 401);
    $user = mysqli_fetch_assoc($r);
    if (!adildata_password_matches($password, $user['password'])) api_error('Invalid credentials', 401);

    $api_token = bin2hex(random_bytes(32));
    $ts        = mysqli_real_escape_string($conn, $api_token);
    mysqli_query($conn, "UPDATE users_tbl SET token = '$ts' WHERE id = " . intval($user['id']));

    $wq  = mysqli_query($conn, "SELECT balance FROM wallet_tbl WHERE user_id = '$em' LIMIT 1");
    $bal = ($wq && mysqli_num_rows($wq) > 0) ? floatval(mysqli_fetch_assoc($wq)['balance']) : 0;

    $accounts = adildata_monnify_accounts($user);
    $primary  = $accounts[0] ?? null;

    api_response([
        'token'          => $api_token,
        'id'             => $user['id'],
        'email'          => $user['email'],
        'sname'          => $user['sname'],
        'oname'          => $user['oname'],
        'phone'          => $user['phone'],
        'admin_role'     => $user['admin_role'],
        'wallet_balance' => $bal,
        'haspin'         => adildata_pin_has_pin($user),
        'email_verified' => adildata_email_verified($conn,$user),
        'finger'         => (bool)(int)($user['finger'] ?? 0),
        'has_account'    => !empty($accounts),
        'acc_no'         => $primary['account_number'] ?? '',
        'bank_name'      => $primary['bank_name'] ?? '',
        'acc_name'       => $primary['account_name'] ?? '',
    ]);
    break;

// ── REGISTER ──────────────────────────────────────────────────────────────────
case 'register':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') api_error('POST required',405);
    try { $registrationInput=array_merge($_POST,is_array($body)?$body:[]);$registration=adildata_referrals()->registerUser($registrationInput);api_response(adildata_registration_email($conn,$registration,$registrationInput['email'])); }
    catch (Throwable $error) { $code=(int)$error->getCode(); api_error($error instanceof PDOException?'Registration storage is temporarily unavailable.':$error->getMessage(),$code>=400&&$code<=599?$code:503); }
    break;

// ── INIT (fast startup — 1 query total, returns everything the app needs) ─────
case 'init':
case 'profile':
    $user     = require_auth($conn);   // already does user+wallet JOIN in one query
    $refCode  = adildata_referrals()->code((int)$user['id']);
    $accounts = adildata_monnify_accounts($user);
    $primary  = $accounts[0] ?? null;
    $bal      = floatval($user['wallet_balance'] ?? 0);

    // Unread notification count — single indexed query
    $em  = mysqli_real_escape_string($conn, $user['email']);
    $nq  = mysqli_query($conn,
        "SELECT COUNT(*) AS cnt FROM notifications_tbl
          WHERE status = 1
            AND (target = 'all' OR target_email = '$em')
            AND (is_read_by NOT LIKE '%\"$em\"%')");
    $unread = ($nq) ? intval(mysqli_fetch_assoc($nq)['cnt']) : 0;

    header('Cache-Control: no-store');   // fresh every call — wallet balance changes
    api_response([
        'id'              => $user['id'],
        'email'           => $user['email'],
        'sname'           => $user['sname'],
        'oname'           => $user['oname'],
        'phone'           => $user['phone'],
        'state'           => $user['state'] ?? '',
        'admin_role'      => $user['admin_role'] ?? 0,
        'super_admin'     => $user['super_admin'] ?? 0,
        'referral_code'   => $refCode,
        'referral_link'   => \Adildata\ReferralManager::link($refCode),
        'wallet_balance'  => $bal,
        'has_account'     => !empty($accounts),
        'acc_no'          => $primary['account_number'] ?? '',
        'bank_name'       => $primary['bank_name'] ?? '',
        'acc_name'        => $primary['account_name'] ?? '',
        'accounts'        => $accounts,
        'unread_count'    => $unread,
        'bvn'             => !empty($user['bvn']) ? '****' . substr($user['bvn'], -4) : null,
        'has_bvn'         => !empty($user['bvn']),
        'has_nin'         => !empty($user['nin']),
        'kyc_complete'    => (!empty($user['bvn']) || !empty($user['nin'])),
        'finger'          => (bool)(int)($user['finger'] ?? 0),
        'haspin'          => adildata_pin_has_pin($user),
        'email_verified'  => adildata_email_verified($conn,$user),
    ]);
    break;

// ── WALLET BALANCE ────────────────────────────────────────────────────────────
case 'wallet':
    $user = require_auth($conn);
    $em   = mysqli_real_escape_string($conn, $user['email']);
    $wq   = mysqli_query($conn, "SELECT balance FROM wallet_tbl WHERE user_id = '$em' LIMIT 1");
    $bal  = ($wq && mysqli_num_rows($wq) > 0) ? floatval(mysqli_fetch_assoc($wq)['balance']) : 0;
    api_response(['balance' => $bal, 'email' => $user['email']]);
    break;

// ── WALLET HISTORY ────────────────────────────────────────────────────────────
case 'wallet_history':
    $user = require_auth($conn);
    $em   = mysqli_real_escape_string($conn, $user['email']);
    $q    = mysqli_query($conn, "SELECT * FROM wallet_history_tbl WHERE email = '$em' ORDER BY id DESC LIMIT 50");
    $rows = [];
    if ($q) while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
    api_response(['transactions' => $rows]);
    break;

// ── TRANSACTION HISTORY ───────────────────────────────────────────────────────
case 'transactions':
    $user = require_auth($conn);
    $em   = mysqli_real_escape_string($conn, $user['email']);
    $q    = mysqli_query($conn, "SELECT * FROM transactions_tbl WHERE email = '$em' ORDER BY id DESC LIMIT 50");
    $rows = [];
    if ($q) {
        while ($row = mysqli_fetch_assoc($q)) {
            $electricityReceipt=json_decode($row['response_description']??'',true);
            $electricityState=is_array($electricityReceipt)?($electricityReceipt['electricity_state']??null):null;
            $electricityPending=$electricityState==='pending';
            $examState=is_array($electricityReceipt)?($electricityReceipt['exam_state']??null):null;
            $examPending=$examState==='pending';
            $serviceState=is_array($electricityReceipt)?($electricityReceipt['service_status']??null):null;
            $servicePending=in_array($serviceState,['pending','paid','processing','dispatched'],true);
            $serviceRefunded=in_array($serviceState,['refunded','cancelled'],true);
            $rows[] = [
                'id'         => $row['id'],
                'title'      => $row['product_name'] ?? 'Transaction',
                'phone'      => $row['phone'] ?? '-',
                'date'       => $row['transaction_date'] ?? '-',
                'subtitle'   => is_string($serviceState)?ucfirst($serviceState):($electricityPending?'Awaiting electricity confirmation':($examPending?'Awaiting exam confirmation':(($row['status'] == 1) ? 'Successful' : 'Failed / Refunded'))),
                'amount'     => number_format($row['amount'], $electricityState!==null||$examState!==null||$serviceState!==null?2:0),
                'status'     => intval($row['status']),
                'negative'   => $row['status'] == 1||$electricityPending||$examPending||$servicePending,
                'pending'    => $electricityPending||$examPending||$servicePending,
                'refunded'   => $electricityState==='refunded'||$examState==='refunded'||$serviceRefunded,
                'request_id' => $row['request_id'] ?? '',
            ];
        }
    }
    api_response(['transactions' => $rows]);
    break;

// ── DASHBOARD STATS ───────────────────────────────────────────────────────────
case 'dashboard_stats':
    $user = require_auth($conn);
    $em   = mysqli_real_escape_string($conn, $user['email']);

    // Refresh user for account info
    $uq = mysqli_query($conn, "SELECT * FROM users_tbl WHERE email='$em' LIMIT 1");
    if ($uq) $user = mysqli_fetch_assoc($uq) ?: $user;

    $wq  = mysqli_query($conn, "SELECT balance FROM wallet_tbl WHERE user_id = '$em' LIMIT 1");
    $bal = ($wq && mysqli_num_rows($wq) > 0) ? floatval(mysqli_fetch_assoc($wq)['balance']) : 0;

    $tq = mysqli_query($conn,
        "SELECT COUNT(*) as total,
                SUM(CASE WHEN status=1 THEN 1 ELSE 0 END) as success,
                SUM(CASE WHEN status=0 THEN 1 ELSE 0 END) as failed
         FROM transactions_tbl WHERE email='$em'"
    );
    $ts = $tq ? mysqli_fetch_assoc($tq) : ['total' => 0, 'success' => 0, 'failed' => 0];

    $nq = mysqli_query($conn,
        "SELECT COUNT(*) as cnt FROM notifications_tbl WHERE status=1 AND (target='all' OR target_email='$em')"
    );
    $nc = $nq ? intval(mysqli_fetch_assoc($nq)['cnt']) : 0;

    $rq = mysqli_query($conn,
        "SELECT COUNT(*) as cnt FROM referal_tbl WHERE referal=(SELECT referal_token FROM users_tbl WHERE email='$em' LIMIT 1)"
    );
    $rc = $rq ? intval(mysqli_fetch_assoc($rq)['cnt']) : 0;

    $accounts = adildata_monnify_accounts($user);
    $primary  = $accounts[0] ?? null;

    api_response([
        'wallet_balance'       => $bal,
        'total_transactions'   => intval($ts['total']),
        'success_transactions' => intval($ts['success']),
        'failed_transactions'  => intval($ts['failed']),
        'notifications_count'  => $nc,
        'referral_count'       => $rc,
        'has_account'          => !empty($accounts),
        'acc_no'               => $primary['account_number'] ?? '',
        'bank_name'            => $primary['bank_name'] ?? '',
        'acc_name'             => $primary['account_name'] ?? '',
        'accounts'             => $accounts,
    ]);
    break;

// ── FUNDING ACCOUNTS ──────────────────────────────────────────────────────────
case 'funding_accounts':
    $user = require_auth($conn);
    $em   = mysqli_real_escape_string($conn, $user['email']);

    // Refresh user
    $uq = mysqli_query($conn, "SELECT * FROM users_tbl WHERE email='$em' LIMIT 1");
    if ($uq) $user = mysqli_fetch_assoc($uq) ?: $user;

    $accounts = adildata_monnify_accounts($user);
    $primary  = $accounts[0] ?? null;
    $hasKyc   = !empty($user['bvn']) || !empty($user['nin']);
    $needsKyc = empty($accounts) && !$hasKyc;

    api_response([
        'accounts'       => $accounts,
        'has_accounts'   => count($accounts) > 0,
        'has_account'    => count($accounts) > 0,
        'acc_no'         => $primary['account_number'] ?? '',
        'bank_name'      => $primary['bank_name'] ?? '',
        'acc_name'       => $primary['account_name'] ?? '',
        'account_number' => $primary['account_number'] ?? '',
        'account_name'   => $primary['account_name'] ?? '',
        'provider'       => 'Monnify',
        'needs_bvn'      => $needsKyc,
        'setup_message'  => $needsKyc
            ? 'Please submit your BVN via the KYC section to activate your virtual account.'
            : (empty($accounts) ? 'Your account is being set up. Please check back.' : ''),
    ]);
    break;

// ── GENERATE VIRTUAL ACCOUNT (Monnify) ───────────────────────────────────
// Action aliases: generate_account | generate_monnify (backward compat)
case 'generate_account':
case 'generate_monnify':
    $user = require_auth($conn);
    try {
        $result = adildata_monnify_create_account($conn, $user);
        api_response(adildata_monnify_account_response(adildata_monnify_user($conn, $user['email']), $result['message']));
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        api_error($error->getMessage(), $code >= 400 && $code <= 599 ? $code : 500);
    }
    break;

// ── VERIFY ACCOUNT STATUS ─────────────────────────────────────────────────────
case 'verify_account':
case 'verify_monnify':
    $user = require_auth($conn);
    $em   = mysqli_real_escape_string($conn, $user['email']);
    $uq   = mysqli_query($conn, "SELECT * FROM users_tbl WHERE email='$em' LIMIT 1");
    if ($uq) $user = mysqli_fetch_assoc($uq) ?: $user;

    $accounts = adildata_monnify_accounts($user);
    $primary  = $accounts[0] ?? null;
    api_response([
        'has_account'    => !empty($accounts),
        'accounts'       => $accounts,
        'acc_no'         => $primary['account_number'] ?? '',
        'bank_name'      => $primary['bank_name'] ?? '',
        'acc_name'       => $primary['account_name'] ?? '',
        'account_number' => $primary['account_number'] ?? '',
        'account_name'   => $primary['account_name'] ?? '',
    ]);
    break;

// ── SUBMIT KYC ────────────────────────────────────────────────────────────────
case 'submit_kyc':
    $user = require_auth($conn);
    $input = array_merge($_POST, $body);
    $bvn = preg_replace('/\D/', '', adildata_data_field($input, ['bvn']));
    $nin = preg_replace('/\D/', '', adildata_data_field($input, ['nin']));
    if ($bvn === '' && $nin === '') api_error('BVN or NIN is required');
    try {
        foreach (['bvn' => $bvn, 'nin' => $nin] as $field => $value) {
            if ($value === '') continue;
            if (strlen($value) !== 11) api_error(strtoupper($field) . ' must be exactly 11 digits');
            $statement = adildata_monnify_sql($conn, 'SELECT id FROM users_tbl WHERE ' . $field . '=? AND id<>? LIMIT 1', 'si', [$value, (int) $user['id']]);
            $duplicate = $statement->get_result()->fetch_assoc();
            $statement->close();
            if ($duplicate) api_error('This ' . strtoupper($field) . ' is already linked to another account', 409);
            $statement = adildata_monnify_sql($conn, 'UPDATE users_tbl SET ' . $field . '=? WHERE id=?', 'si', [$value, (int) $user['id']]);
            $statement->close();
        }
        $setupMessage = '';
        try { adildata_monnify_create_account($conn, $user); }
        catch (Throwable $error) { $setupMessage = $error->getMessage(); }
        $freshUser = adildata_monnify_user($conn, $user['email']);
        $accounts = adildata_monnify_accounts($freshUser);
        $primary = $accounts[0] ?? [];
        api_response(['message' => 'KYC submitted successfully', 'provider' => 'Monnify', 'needs_bvn' => empty($freshUser['bvn']) && empty($freshUser['nin']), 'account_ready' => !empty($accounts), 'setup_message' => empty($accounts) ? $setupMessage : '', 'accounts' => $accounts, 'acc_no' => $primary['account_number'] ?? '', 'bank_name' => $primary['bank_name'] ?? '', 'acc_name' => $primary['account_name'] ?? '']);
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        api_error($error->getMessage(), $code >= 400 && $code <= 599 ? $code : 500);
    }
    break;

// ── GET KYC STATUS ────────────────────────────────────────────────────────────
case 'get_kyc_status':
    $user = require_auth($conn);
    $em   = mysqli_real_escape_string($conn, $user['email']);
    $uq   = mysqli_query($conn, "SELECT * FROM users_tbl WHERE email='$em' LIMIT 1");
    if ($uq) $user = mysqli_fetch_assoc($uq) ?: $user;

    $hasBvn   = !empty($user['bvn']);
    $hasNin   = !empty($user['nin']);
    $accounts = adildata_monnify_accounts($user);
    $primary  = $accounts[0] ?? null;

    api_response([
        'kyc_complete'   => ($hasBvn || $hasNin),
        'has_bvn'        => $hasBvn,
        'has_nin'        => $hasNin,
        'has_account'    => !empty($accounts),
        'needs_bvn'      => !$hasBvn && !$hasNin,
        'account_ready'  => !empty($accounts),
        'account_number' => $primary['account_number'] ?? '',
        'bank_name'      => $primary['bank_name'] ?? '',
        'account_name'   => $primary['account_name'] ?? '',
        'acc_no'         => $primary['account_number'] ?? '',
        'acc_name'       => $primary['account_name'] ?? '',
        'accounts'       => $accounts,
        'setup_message'  => (!$hasBvn && !$hasNin)
            ? 'Submit your BVN or NIN to activate your virtual account.'
            : (empty($accounts) ? 'Generating your virtual account, please check back shortly.' : ''),
    ]);
    break;

// ── BUY AIRTIME ───────────────────────────────────────────────────────────────
case 'buy_airtime':
    $user = require_auth($conn);
    $body = json_decode(@file_get_contents('php://input'), true) ?? [];
    $amount  = intval($body['amount']  ?? $_POST['amount']  ?? 0);
    $number  = trim($body['number']   ?? $_POST['number']   ?? '');
    $network = trim($body['network']  ?? $_POST['network']  ?? '');
    $pin     = trim($body['pin']      ?? $_POST['pin']      ?? '');

    if (!$amount || !$number || !$network || !$pin) api_error('amount, number, network and pin are required');
    if ($pin !== 'fingerprint' && md5($pin) !== $user['pin']) api_error('Invalid PIN');

    adildata_referral_prepare();
    $em = mysqli_real_escape_string($conn, $user['email']);
    $wq = mysqli_query($conn, "SELECT balance FROM wallet_tbl WHERE user_id='$em' LIMIT 1");
    if (!$wq || mysqli_num_rows($wq) === 0) api_error('Wallet not found');
    $wallet = mysqli_fetch_assoc($wq);
    if ($wallet['balance'] < $amount) api_error('Insufficient balance');

    $newBalance = $wallet['balance'] - $amount;
    mysqli_query($conn, "UPDATE wallet_tbl SET balance='$newBalance' WHERE user_id='$em'");

    require_once __DIR__ . '/config/vtu-providers.php';
    // Airtime is always fulfilled by VTpass (SME/CG data is Bardetech only).
    try {
        $api = adildata_vtu_vtpass_provider($conn);
    } catch (Throwable $providerError) {
        $api = null;
    }
    if (!$api) {
        mysqli_query($conn, "UPDATE wallet_tbl SET balance='{$wallet['balance']}' WHERE user_id='$em'");
        api_error('Airtime service (VTpass) is not configured');
    }

    $requestId = adildata_data_request_id();
    if (adildata_vtu_is_vtpass($api)) {
        $networkMap = ['mtn' => 'mtn', 'airtel' => 'airtel', 'glo' => 'glo', '9mobile' => 'etisalat', 'etisalat' => 'etisalat'];
        $serviceID = $networkMap[strtolower(preg_replace('/-airtime$/', '', $network))] ?? strtolower($network);
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => rtrim($api['api_url'], '/') . '/api/pay',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['request_id' => $requestId, 'serviceID' => $serviceID, 'amount' => $amount, 'phone' => $number]),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'api-key: ' . $api['api_key'], 'secret-key: ' . $api['secret']],
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $apiResponse = curl_exec($ch);
        $curlError   = curl_error($ch);
        $httpCode    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $res    = json_decode($apiResponse, true);
        $status = !$curlError && $res && strtolower($res['code'] ?? '') === '000';
    } else {
        $networkId = adildata_vtu_network_id($network);
        $topupUrl = adildata_vtu_endpoint((string) $api['api_url'], 'topup');
        $result = adildata_vtu_http($topupUrl, (string) $api['api_key'], [
            'network' => $networkId,
            'amount' => $amount,
            'mobile_number' => $number,
            'Ported_number' => true,
            'airtime_type' => 'VTU',
        ]);
        $res = $result['response'];
        $curlError = $result['error'] ?? '';
        $httpCode = (int) ($result['http_code'] ?? 0);
        $status = empty($result['error']) && adildata_vtu_is_success($res, $httpCode);
    }

    $providerReason = '';
    if (!$status) {
        $providerReason = adildata_data_message(is_array($res) ? $res : null, '');
        if ($providerReason === '' && is_array($res) && !empty($res['content']['errors'])) {
            $providerReason = is_string($res['content']['errors']) ? $res['content']['errors'] : json_encode($res['content']['errors']);
        }
        if ($providerReason === '' && !empty($curlError)) {
            $providerReason = $curlError;
        }
        error_log(sprintf('[ADILDATA_AIRTIME] provider=%s request_id=%s http=%d err=%s reason=%s response=%s',
            $api['api_name'] ?? '', $requestId, $httpCode ?? 0, $curlError ?? '', $providerReason, is_string($apiResponse ?? null) ? substr($apiResponse, 0, 400) : json_encode($res)));
        mysqli_query($conn, "UPDATE wallet_tbl SET balance='{$wallet['balance']}' WHERE user_id='$em'");
    }

    $nm   = mysqli_real_escape_string($conn, $number);
    $rid  = mysqli_real_escape_string($conn, $requestId);
    $resJ = mysqli_real_escape_string($conn, json_encode($res ?? ['error' => $curlError ?? '', 'http_code' => $httpCode ?? 0]));
    mysqli_query($conn, "INSERT INTO transactions_tbl(unique_element,amount,real_amount,email,phone,request_id,product_name,response_description,status,transaction_date,is_bill,our_commission)
        VALUES('$nm','$amount','$amount','$em','$nm','$rid','Airtime Recharge','$resJ'," . ($status ? 1 : 0) . ",NOW(),1,0)");
    if ($conn->affected_rows===1 && $status) {
        adildata_referral_complete((int)$conn->insert_id);
        if (is_file(__DIR__ . '/config/mobile-push.php')) {
            require_once __DIR__ . '/config/mobile-push.php';
            if (function_exists('adildata_notify_user')) {
                adildata_notify_user($conn, $user['email'], 'Airtime Purchase Successful', 'NGN ' . $amount . ' airtime sent to ' . $number . '.', ['type' => 'airtime', 'request_id' => $requestId]);
            }
        }
    }

    $failMessage = $providerReason !== '' ? ('Airtime failed (wallet refunded): ' . $providerReason) : 'Transaction failed, wallet refunded';
    api_response([
        'success' => $status,
        'message' => $status ? 'Airtime purchased successfully' : $failMessage,
        'refunded' => !$status,
        'provider_reason' => $status ? '' : $providerReason,
        'request_id' => $requestId,
        'api_used' => $api['api_name'] ?? '',
        'balance' => $status ? $newBalance : $wallet['balance'],
        'api_response' => $res,
    ]);
    break;

// ── BUY DATA ──────────────────────────────────────────────────────────────────
case 'buy_data':
    $user = require_auth($conn);
    try {
        api_response(adildata_purchase_data($conn, $user, array_merge($_POST, $body)));
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        api_error($error->getMessage(), $code >= 400 && $code <= 599 ? $code : 500);
    }
    break;

// ── DATA PLANS ────────────────────────────────────────────────────────────────
case 'data_plans':
    try {
        require_once __DIR__ . '/config/vtu-providers.php';
        $rawNet = adildata_data_field(array_merge($_GET, $_POST, $body), ['serviceID', 'network']);
        $service = adildata_data_service($rawNet);
        $tagPlans = static function (array $list, string $source): array {
            return array_map(static function (array $p) use ($source): array {
                if ($source === 'vtpass') {
                    $p['category'] = 'normal';
                    $p['is_cg'] = false;
                } else {
                    $dt = strtolower((string) ($p['data_type'] ?? $p['type_title'] ?? ''));
                    $cat = str_contains($dt, 'sme') ? 'sme' : (str_contains($dt, 'awoof') ? 'awoof' : 'cg');
                    $p['category'] = $cat;
                    $p['is_cg'] = ($cat === 'cg');
                }
                return $p;
            }, $list);
        };
        // Data bundles => VTpass, SME / CG / Awoof => Bardetech only.
        // buy_data routes each plan to the right provider (numeric plan_id => Bardetech, variation_code => VTpass).
        $source = strtolower(adildata_data_field(array_merge($_GET, $_POST, $body), ['source', 'provider']));
        $wantVtpass = !in_array($source, ['bardetech', 'local', 'local_plans'], true);
        $wantLocal = $source !== 'vtpass';
        $plans = [];
        $planErrors = [];
        if ($wantVtpass) {
            try {
                $plans = array_merge($plans, array_map(static fn(array $p): array => $p + ['provider' => 'vtpass'], $tagPlans(adildata_vtpass_plans($conn, $service), 'vtpass')));
            } catch (Throwable $vtErr) {
                $planErrors[] = $vtErr;
            }
        }
        if ($wantLocal) {
            try {
                $plans = array_merge($plans, $tagPlans(adildata_vtu_local_data_plans($conn, $rawNet), 'local_plans'));
            } catch (Throwable $localErr) {
                $planErrors[] = $localErr;
            }
        }
        if (empty($plans)) {
            if (!empty($planErrors)) throw $planErrors[0];
            api_error('No data plans available for this network', 404);
        }
        api_response(['source' => !$wantLocal ? 'vtpass' : (!$wantVtpass ? 'local_plans' : 'vtpass+bardetech'), 'plans' => $plans]);
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        api_error($error->getMessage(), $code >= 400 && $code <= 599 ? $code : 500);
    }
    break;

// ── NOTIFICATIONS ─────────────────────────────────────────────────────────────
case 'notifications':
case 'get_notifications':
    $user = require_auth($conn);
    $em   = mysqli_real_escape_string($conn, $user['email']);

    $nots = [];
    $rn = mysqli_query($conn,
        "SELECT id, title, message, type, target, target_email, is_read_by, created_at
         FROM notifications_tbl
         WHERE status=1 AND (target='all' OR target_email='$em')
         ORDER BY id DESC LIMIT 50");
    if ($rn) {
        while ($nrow = mysqli_fetch_assoc($rn)) {
            $readers = json_decode($nrow['is_read_by'] ?: '[]', true);
            if (!is_array($readers)) $readers = [];
            $nrow['is_read'] = in_array($user['email'], $readers);
            $nrow['read']    = $nrow['is_read'];
            unset($nrow['is_read_by']);
            $nots[] = $nrow;
        }
    }
    $unread_cnt = count(array_filter($nots, fn($n) => !$n['is_read']));
    api_response(['notifications' => $nots, 'unread_count' => $unread_cnt]);
    break;

// ── GET UNREAD COUNT ──────────────────────────────────────────────────────────
case 'get_unread_count':
    $user = require_auth($conn);
    $es   = mysqli_real_escape_string($conn, $user['email']);
    $rn   = mysqli_query($conn,
        "SELECT id, is_read_by FROM notifications_tbl WHERE status=1 AND (target='all' OR target_email='$es')");
    $unread = 0;
    if ($rn) {
        while ($nr = mysqli_fetch_assoc($rn)) {
            $rd = json_decode($nr['is_read_by'] ?: '[]', true);
            if (!is_array($rd) || !in_array($user['email'], $rd)) $unread++;
        }
    }
    api_response(['unread_count' => $unread]);
    break;

// ── MARK NOTIFICATION READ ────────────────────────────────────────────────────
case 'mark_notification_read':
    $user = require_auth($conn);
    $body = json_decode(@file_get_contents('php://input'), true) ?? [];
    $id   = intval($body['notification_id'] ?? $body['id'] ?? $_POST['notification_id'] ?? $_POST['id'] ?? $_GET['id'] ?? 0);
    if (!$id) api_error('notification_id required');
    $q = mysqli_query($conn, "SELECT is_read_by FROM notifications_tbl WHERE id=$id AND status=1 LIMIT 1");
    if (!$q || mysqli_num_rows($q) === 0) api_error('Notification not found', 404);
    $row     = mysqli_fetch_assoc($q);
    $readers = json_decode($row['is_read_by'] ?: '[]', true);
    if (!is_array($readers)) $readers = [];
    if (!in_array($user['email'], $readers)) {
        $readers[] = $user['email'];
        $rj = mysqli_real_escape_string($conn, json_encode($readers));
        mysqli_query($conn, "UPDATE notifications_tbl SET is_read_by='$rj' WHERE id=$id");
    }
    api_response(['message' => 'Marked as read']);
    break;

// ── MARK ALL NOTIFICATIONS READ ───────────────────────────────────────────────
case 'mark_all_notifications_read':
    $user = require_auth($conn);
    $es   = mysqli_real_escape_string($conn, $user['email']);
    $all  = mysqli_query($conn,
        "SELECT id, is_read_by FROM notifications_tbl WHERE status=1 AND (target='all' OR target_email='$es')");
    if ($all) {
        while ($arow = mysqli_fetch_assoc($all)) {
            $readers = json_decode($arow['is_read_by'] ?: '[]', true);
            if (!is_array($readers)) $readers = [];
            if (!in_array($user['email'], $readers)) {
                $readers[] = $user['email'];
                $rj = mysqli_real_escape_string($conn, json_encode($readers));
                mysqli_query($conn, "UPDATE notifications_tbl SET is_read_by='$rj' WHERE id=" . intval($arow['id']));
            }
        }
    }
    api_response(['message' => 'All notifications marked as read']);
    break;

// ── REFERRAL ──────────────────────────────────────────────────────────────────
case 'referral':
case 'get_referral_stats':
    $user=require_auth($conn); header('Cache-Control: no-store');
    try { api_response(adildata_referrals()->stats((int)$user['id'])); }
    catch (Throwable $error) { $code=(int)$error->getCode(); api_error($error instanceof PDOException?'Referral storage is temporarily unavailable.':$error->getMessage(),$code>=400&&$code<=599?$code:503); }
    break;
case 'referral_earnings':
case 'admin_referral_users':
case 'admin_referral_set_commission':
case 'admin_referral_earnings':
case 'admin_referral_reverse_earning':
case 'admin_referral_reconcile':
    $user=require_auth($conn); header('Cache-Control: no-store');
    try {
        $manager=adildata_referrals(); $manager->prepare();
        if ($action!=='referral_earnings') $manager->assertAdmin((int)$user['id']);
        $write=in_array($action,['admin_referral_set_commission','admin_referral_reverse_earning','admin_referral_reconcile'],true);
        if ($_SERVER['REQUEST_METHOD']!==($write?'POST':'GET')) throw new RuntimeException($write?'POST required':'GET required',405);
        $input=array_merge($_GET,$_POST,is_array($body)?$body:[]); $page=max(1,(int)($input['page']??1));
        switch ($action) {
            case 'referral_earnings': api_response($manager->earnings((int)$user['id'],$page));
            case 'admin_referral_users': api_response($manager->users(is_string($input['search']??'')?$input['search']??'':'',$page));
            case 'admin_referral_earnings': api_response($manager->earnings(empty($input['user_id'])?null:(int)$input['user_id'],$page));
            case 'admin_referral_reconcile': api_response($manager->reconcile());
            case 'admin_referral_reverse_earning': api_response($manager->reverse((int)($input['earning_id']??0),is_string($input['reason']??'')?$input['reason']??'':'',(int)$user['id']));
            case 'admin_referral_set_commission':
                if (!is_string($input['rate_type']??null)) throw new RuntimeException('Select fixed or percentage commission.',400);
                $enabled=$input['enabled']??true;
                if (!is_bool($enabled) && !in_array($enabled,[0,1,'0','1'],true)) throw new RuntimeException('enabled must be a boolean.',400);
                api_response($manager->setRate((int)($input['user_id']??0),$input['rate_type'],$input['rate_value']??null,(bool)$enabled,(int)$user['id']));
        }
    } catch (Throwable $error) { $code=(int)$error->getCode(); api_error($error instanceof PDOException?'Referral storage is temporarily unavailable.':$error->getMessage(),$code>=400&&$code<=599?$code:503); }
    break;

// ── CHANGE PASSWORD ───────────────────────────────────────────────────────────
case 'change_password':
    $user = require_auth($conn);
    $body = json_decode(@file_get_contents('php://input'), true) ?? [];
    $old  = $body['old_password'] ?? $_POST['old_password'] ?? '';
    $new  = $body['new_password'] ?? $_POST['new_password'] ?? '';
    if (!is_string($old) || !is_string($new)) api_error('Invalid password', 400);
    if (empty($old) || empty($new)) api_error('old_password and new_password required');
    if (!adildata_password_matches($old, $user['password'])) api_error('Current password is incorrect');
    $hash = mysqli_real_escape_string($conn, password_hash($new, PASSWORD_DEFAULT));
    $em   = mysqli_real_escape_string($conn, $user['email']);
    mysqli_query($conn, "UPDATE users_tbl SET password='$hash' WHERE email='$em'");
    api_response(['message' => 'Password changed successfully']);
    break;

// ── CHECK FINGERPRINT ─────────────────────────────────────────────────────────
case 'check_fingerprint':
    $body  = json_decode(@file_get_contents('php://input'), true) ?? [];
    $email = trim($body['email'] ?? $_GET['email'] ?? $_POST['email'] ?? '');
    if (empty($email)) api_error('email is required');
    $em = mysqli_real_escape_string($conn, $email);
    $q  = mysqli_query($conn, "SELECT finger FROM users_tbl WHERE email='$em' AND status=1 LIMIT 1");
    if (!$q || mysqli_num_rows($q) === 0) api_error('User not found', 404);
    $row = mysqli_fetch_assoc($q);
    api_response(['finger' => (bool)(int)$row['finger'], 'email' => $email]);
    break;

// ── TOGGLE FINGERPRINT ────────────────────────────────────────────────────────
case 'toggle_fingerprint':
    $user   = require_auth($conn);
    $em     = mysqli_real_escape_string($conn, $user['email']);
    $cur    = mysqli_query($conn, "SELECT finger FROM users_tbl WHERE email='$em' LIMIT 1");
    if (!$cur || mysqli_num_rows($cur) === 0) api_error('User not found', 404);
    $row    = mysqli_fetch_assoc($cur);
    $newVal = intval($row['finger']) === 1 ? 0 : 1;
    mysqli_query($conn, "UPDATE users_tbl SET finger='$newVal' WHERE email='$em'");
    api_response(['finger' => (bool)$newVal, 'message' => $newVal ? 'Fingerprint enabled' : 'Fingerprint disabled']);
    break;

// ── VERIFY TOKEN ──────────────────────────────────────────────────────────────
case 'verify_token':
    $incomingToken = get_token_from_request();
    if (empty($incomingToken)) api_error('Token is required', 400);

    $ts = mysqli_real_escape_string($conn, $incomingToken);
    $q  = mysqli_query($conn,
        "SELECT id, sname, oname, email, phone, pin, finger,
                acc_no, bank_name, acc_name, acc_no2, bank_name2, acc_name2, monnify_account_ref, monnify_account_details
           FROM users_tbl
          WHERE token = '$ts' AND status = 1 LIMIT 1");

    if ($q && mysqli_num_rows($q) > 0) {
        $row      = mysqli_fetch_assoc($q);
        $em       = mysqli_real_escape_string($conn, $row['email']);
        $wq       = mysqli_query($conn, "SELECT balance FROM wallet_tbl WHERE user_id='$em' LIMIT 1");
        $bal      = ($wq && mysqli_num_rows($wq) > 0) ? floatval(mysqli_fetch_assoc($wq)['balance']) : 0;
        $accounts = adildata_monnify_accounts($row);
        $primary  = $accounts[0] ?? null;
        api_response([
            'valid'          => true,
            'user_id'        => $row['id'],
            'email'          => $row['email'],
            'name'           => trim($row['sname'] . ' ' . $row['oname']),
            'phone'          => $row['phone'],
            'haspin'         => !empty($row['pin']),
            'finger'         => (bool)(int)$row['finger'],
            'wallet_balance' => $bal,
            'has_account'    => !empty($accounts),
            'acc_no'         => $primary['account_number'] ?? '',
            'bank_name'      => $primary['bank_name'] ?? '',
            'acc_name'       => $primary['account_name'] ?? '',
            'accounts'       => $accounts,
        ]);
    }

    // Legacy bcrypt fallback
    $q2 = mysqli_query($conn,
        "SELECT id, sname, oname, email, phone, pin, finger,
                acc_no, bank_name, acc_name, acc_no2, bank_name2, acc_name2, monnify_account_ref, monnify_account_details
           FROM users_tbl
          WHERE token LIKE '\$2y\$%' AND status = 1
          ORDER BY id DESC LIMIT 200");
    if ($q2) {
        while ($row = mysqli_fetch_assoc($q2)) {
            if (password_verify($incomingToken, $row['token'])) {
                mysqli_query($conn, "UPDATE users_tbl SET token='$ts' WHERE id=" . intval($row['id']));
                $em       = mysqli_real_escape_string($conn, $row['email']);
                $wq       = mysqli_query($conn, "SELECT balance FROM wallet_tbl WHERE user_id='$em' LIMIT 1");
                $bal      = ($wq && mysqli_num_rows($wq) > 0) ? floatval(mysqli_fetch_assoc($wq)['balance']) : 0;
                $accounts = adildata_monnify_accounts($row);
                $primary  = $accounts[0] ?? null;
                api_response([
                    'valid'          => true,
                    'user_id'        => $row['id'],
                    'email'          => $row['email'],
                    'name'           => trim($row['sname'] . ' ' . $row['oname']),
                    'phone'          => $row['phone'],
                    'haspin'         => !empty($row['pin']),
                    'finger'         => (bool)(int)$row['finger'],
                    'wallet_balance' => $bal,
                    'has_account'    => !empty($accounts),
                    'acc_no'         => $primary['account_number'] ?? '',
                    'bank_name'      => $primary['bank_name'] ?? '',
                    'acc_name'       => $primary['account_name'] ?? '',
                    'accounts'       => $accounts,
                ]);
            }
        }
    }
    api_error('Invalid or expired token', 401);
    break;

// ── SET PIN ───────────────────────────────────────────────────────────────────
case 'create_pin':
case 'set_pin':
    $user = require_auth($conn);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') api_error('POST required', 405);
    header('Cache-Control: no-store');
    try { api_response(adildata_pin_save($conn, $user, array_merge($_POST, is_array($body) ? $body : []))); }
    catch (Throwable $error) { $code=(int)$error->getCode(); api_error($error instanceof mysqli_sql_exception ? 'PIN storage is temporarily unavailable.' : $error->getMessage(), $code>=400&&$code<=599?$code:503); }
    break;

// ── CHANGE PIN ────────────────────────────────────────────────────────────────
case 'change_pin':
    $user = require_auth($conn);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') api_error('POST required', 405);
    header('Cache-Control: no-store');
    try { api_response(adildata_pin_save($conn, $user, array_merge($_POST, is_array($body) ? $body : []), true)); }
    catch (Throwable $error) { $code=(int)$error->getCode(); api_error($error instanceof mysqli_sql_exception ? 'PIN storage is temporarily unavailable.' : $error->getMessage(), $code>=400&&$code<=599?$code:503); }
    break;

// ── DATA TYPES (plan_types table) ─────────────────────────────────────────────
case 'data_types':
    $serviceID = strtolower(trim($_GET['serviceID'] ?? $_POST['serviceID'] ?? ($body['serviceID'] ?? '')));
    if (empty($serviceID)) api_error('serviceID required (e.g. mtn-data)');

    $networkMap = ['mtn' => 1, 'glo' => 2, 'etisalat' => 3, '9mobile' => 3, 'airtel' => 4];
    $prefix     = explode('-', $serviceID)[0];
    if (!isset($networkMap[$prefix])) api_error('Unsupported network. Use mtn, glo, airtel or etisalat/9mobile');
    $network_id = $networkMap[$prefix];

    $q     = mysqli_query($conn, "SELECT id, data_type, title FROM plan_types WHERE network_id='$network_id' AND status=1 ORDER BY id");
    $types = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $types[] = ['id' => $r['id'], 'name' => $r['title'], 'code' => $r['data_type']];
    }
    if (empty($types)) api_error('No data types found for this network', 404);
    api_response(['types' => $types]);
    break;

// ── OTHER DATA PLANS (plans table by plan_type_id) ────────────────────────────
case 'other_data_plans':
    $plan_type_id = trim($_GET['plan_id'] ?? $_POST['plan_id'] ?? ($body['plan_id'] ?? ''));
    if (empty($plan_type_id)) api_error('plan_id (plan_types.id) required');
    $ptid = (int) $plan_type_id;

    $q     = mysqli_query($conn, "
        SELECT p.id, p.plan_id, p.plan, p.validity, p.price, p.api_id
          FROM plans p
    INNER JOIN api_settings a ON p.api_id = a.id
         WHERE p.plan_type_id = '$ptid' AND LOWER(TRIM(a.api_name)) = 'bardetech'
      ORDER BY p.price ASC
    ");
    $plans = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $plans[] = [
            'id'       => $r['id'],
            'plan_id'  => $r['plan_id'],
            'api_id'   => $r['api_id'],
            'name'     => $r['plan'] . ' (' . $r['validity'] . ')',
            'validity' => $r['validity'],
            'amount'   => (float) $r['price'],
        ];
    }
    if (empty($plans)) api_error('No plans found for this data type', 404);
    api_response(['plans' => $plans]);
    break;

// ── BUY OTHER DATA (SME / CG / Awoof — Bardetech only) ───────────────────────
case 'buy_other_data':
    $user = require_auth($conn);
    try {
        api_response(adildata_purchase_data($conn, $user, array_merge($_GET, $_POST, $body), true));
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        api_error($error->getMessage(), $code >= 400 && $code <= 599 ? $code : 500);
    }
    break;

// ── DEFAULT ───────────────────────────────────────────────────────────────────
case 'forgot_password':
case 'request_password_reset':
case 'validate_reset_token':
case 'reset_password':
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: POST'); api_error('POST required', 405); }
    try {
        if (!is_array($body) || ($body !== [] && array_keys($body) === range(0, count($body) - 1))) api_error('Send a valid JSON object.', 400);
        $input = array_merge($_POST, $body);
        if ($action === 'validate_reset_token') $result = adildata_reset_validate($conn, $input);
        elseif ($action === 'reset_password') $result = adildata_reset_complete($conn, $input);
        else $result = adildata_reset_request($conn, $input);
        api_response($result);
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        if ($code === 429) header('Retry-After: 900');
        api_error($error->getMessage(), $code >= 400 && $code <= 599 ? $code : 503);
    }
    break;

case 'request_email_verification':
case 'request_otp':
case 'verify_email':
case 'verify_otp':
    header('Cache-Control: no-store');
    if($_SERVER['REQUEST_METHOD']!=='POST'){header('Allow: POST');api_error('POST required',405);}
    try{
        $emailInput=array_merge($_POST,is_array($body)?$body:[]);
        if(in_array($action,['verify_email','verify_otp'],true))api_response(adildata_verify_email_otp($conn,$emailInput));
        api_response(adildata_request_email_verification($conn,$emailInput),202);
    }catch(Throwable $error){$code=(int)$error->getCode();if($code===429)header('Retry-After: 3600');api_error($error instanceof mysqli_sql_exception?'Email verification is temporarily unavailable.':$error->getMessage(),$code>=400&&$code<=599?$code:503);}
    break;

case 'leaderboard':
case 'get_leaderboard':
case 'my_leaderboard_rank':
    header('Cache-Control: no-store');
    $user = require_auth($conn);
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') { header('Allow: GET'); api_error('GET required', 405); }
    try {
        api_response(adildata_leaderboard($conn, $user, $_GET, $action === 'my_leaderboard_rank'));
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        api_error($error->getMessage(), $code >= 400 && $code <= 599 ? $code : 500);
    }
    break;

case 'leaderboard_prizes':
case 'admin_leaderboard_prizes':
case 'admin_set_leaderboard_prize':
case 'admin_remove_leaderboard_prize':
    header('Cache-Control: no-store');
    $user=require_auth($conn);
    $write=in_array($action,['admin_set_leaderboard_prize','admin_remove_leaderboard_prize'],true);
    $method=$write?'POST':'GET';
    if($_SERVER['REQUEST_METHOD']!==$method){header('Allow: '.$method);api_error($method.' required',405);}
    try{
        $prizes=new \Adildata\LeaderboardPrizes($conn);
        if($write)api_response($prizes->save((int)$user['id'],array_merge($_POST,is_array($body)?$body:[]),$action==='admin_remove_leaderboard_prize'));
        api_response($prizes->read($_GET,$action==='admin_leaderboard_prizes'?(int)$user['id']:null));
    }catch(Throwable $error){$code=(int)$error->getCode();api_error($error->getMessage(),$code>=400&&$code<=599?$code:503);}
    break;

case 'identity_services':
    $user = require_auth($conn);
    header('Cache-Control: no-store');
    try { api_response(adildata_identity_services($conn)); }
    catch (Throwable $error) { $code=(int)$error->getCode(); api_error($error->getMessage(),$code>=400&&$code<=599?$code:500); }
    break;

case 'verify_nin':
case 'verify_bvn':
    $user = require_auth($conn);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') api_error('POST required',405);
    header('Cache-Control: no-store');
    try {
        $json = json_decode(file_get_contents('php://input'),true);
        $input = array_merge($_POST,is_array($json)?$json:[]);
        api_response(adildata_identity_lookup($conn,$user,$input,$action==='verify_nin'?'nin':'bvn'));
    } catch (Throwable $error) { $code=(int)$error->getCode(); api_error($error->getMessage(),$code>=400&&$code<=599?$code:500); }
    break;

case 'verification_history':
    $user = require_auth($conn);
    header('Cache-Control: no-store');
    try { api_response(adildata_identity_history($conn,$user,(int)($_GET['limit']??20))); }
    catch (Throwable $error) { $code=(int)$error->getCode(); api_error($error->getMessage(),$code>=400&&$code<=599?$code:500); }
    break;

case 'verification_result':
    $user = require_auth($conn);
    header('Cache-Control: no-store');
    $id = (string)($_GET['id']??$_POST['id']??($body['id']??''));
    if (!ctype_digit($id)||(int)$id<1) api_error('A valid verification ID is required',400);
    try {
        adildata_identity_schema($conn);
        api_response(adildata_identity_output($conn,adildata_identity_row($conn,(int)$id,(int)$user['id']),$user));
    } catch (Throwable $error) { $code=(int)$error->getCode(); api_error($error->getMessage(),$code>=400&&$code<=599?$code:500); }
    break;

default:
    api_error("Unknown action: '$action'. Available actions: health, login, register, verify_token, check_fingerprint, toggle_fingerprint, set_pin, change_pin, change_password, profile, wallet, wallet_history, transactions, dashboard_stats, funding_accounts, generate_account, verify_account, submit_kyc, get_kyc_status, buy_airtime, buy_data, data_plans, data_types, other_data_plans, buy_other_data, notifications, get_notifications, get_unread_count, mark_notification_read, mark_all_notifications_read, referral, get_referral_stats", 404);
}

mysqli_close($conn);
