<?php
// Initialize session and config
require_once 'user_session.inc.php';

header('Content-Type: application/json');

// DEBUG: Log raw input and POST

// Check if request is POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

// Parse JSON body if Content-Type is application/json
$contentType = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
if (strpos($contentType, 'application/json') !== false) {
    $jsonInput = json_decode(file_get_contents('php://input'), true);
    if ($jsonInput) {
        $_POST = array_merge($_POST, $jsonInput);
    } else {
    }
}

// Check if action parameter exists
if (!isset($_POST['action']) && !isset($_POST['action_type'])) {
    echo json_encode(['success' => false, 'message' => 'Action parameter missing.']);
    exit;
}

$action=isset($_POST['action'])?$_POST['action']:$_POST['action_type'];
if (in_array($action, ['validate_bvn', 'advance_validate_bvn'], true)) {
    header('Cache-Control: private, no-store');
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
    if (!is_string($csrf) || $csrf === '' || !hash_equals((string) ($_SESSION['nin_csrf'] ?? ''), $csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Reload the BVN page and try again.']);
        exit;
    }
    session_write_close();
    try {
        require_once __DIR__ . '/bvn-slips.inc.php';
        $result = adildata_web_bvn_lookup($Auth, $_POST, $action === 'validate_bvn' ? 'basic' : 'advanced');
        if ($result['pending']) http_response_code(202);
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        $status = (int) $error->getCode();
        $public = $error instanceof RuntimeException && !$error instanceof PDOException && $status >= 400 && $status <= 599;
        http_response_code($public ? $status : 503);
        echo json_encode(['success' => false, 'message' => $public ? $error->getMessage() : 'BVN lookup is temporarily unavailable. Retry the same request to check its result.']);
    }
    exit;
}
$ninActions = ['basic_nin_slip'=>'basic', 'standard_nin_slip'=>'basic', 'regular_nin_slip'=>'regular',
    'improved_nin_slip'=>'improved', 'premium_nin_slip'=>'premium'];
if (is_string($action) && isset($ninActions[$action])) {
    header('Cache-Control: private, no-store');
    if (empty($Auth->id) || (int)$Auth->status !== 1) {
        header_remove('Location');
        http_response_code(401);
        echo json_encode(['success'=>false,'message'=>'Please sign in again.']);
        exit;
    }
    $csrf=$_SERVER['HTTP_X_CSRF_TOKEN']??$_POST['csrf_token']??'';
    if (!is_string($csrf)||!hash_equals((string)($_SESSION['nin_csrf']??''),$csrf)||$csrf==='') {
        http_response_code(403); echo json_encode(['success'=>false,'message'=>'Please reload the NIN page and try again.']); exit;
    }
    session_write_close();
    try {
        $result = adildata_web_nin()->lookup((array)$Auth, $_POST, $ninActions[$action]);
        if ($result['pending']) http_response_code(202);
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        $status = (int)$error->getCode();
        $public = $error instanceof RuntimeException && !$error instanceof PDOException && $status >= 400 && $status <= 599;
        http_response_code($public ? $status : 503);
        echo json_encode(['success'=>false,'message'=>$public ? $error->getMessage() : 'NIN lookup is temporarily unavailable. Retry the same request to check its result.']);
    }
    exit;
}

try {
    switch ($action) {
        // NIN Slip Validations
        case 'virtual_nin_slip':
            $_POST['type'] = 'Virtual NIN Slip';
            $VerificationController->submitVirtualNINDetail($_POST);
            break;

        case 'phone_search_verification':
            $_POST['type'] = 'Phone Search Slip';
            $VerificationController->submitPhoneNumberSearch($_POST);
            break;

        // Custom validation actions that are sent by the frontend 
        // These might not be directly in VerificationController but often map to submitNINValidation
        case 'validate_nin':
            // Route to Nin Validation method
            if (method_exists($VerificationController, 'submitNINValidation')) {
                $VerificationController->submitNINValidation($_POST);
            } else {
                echo json_encode(['success' => false, 'message' => 'NIN validation not implemented yet.']);
            }
            break;

        case 'nin_personalization':
            if (method_exists($VerificationController, 'submitNINPersonalization')) {
                $VerificationController->submitNINPersonalization($_POST);
            } else {
                echo json_encode(['success' => false, 'message' => 'NIN Personalization not implemented yet.']);
            }
            break;

        case 'ipe_clearing':
            if (method_exists($VerificationController, 'submitIPEClearing')) {
                $VerificationController->submitIPEClearing($_POST);
            } else {
                echo json_encode(['success' => false, 'message' => 'IPE Clearing not implemented yet.']);
            }
            break;

        case 'nin_modification':
            if (method_exists($VerificationController, 'submitNINModification')) {
                $VerificationController->submitNINModification($_POST, $_FILES);
            } else {
                echo json_encode(['success' => false, 'message' => 'NIN Modification not implemented yet.']);
            }
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Unknown action requested: ' . $action]);
            break;
    }
} catch (Throwable $e) {
    $code=$e instanceof RuntimeException?(int)$e->getCode():503;
    http_response_code($code>=400&&$code<=599?$code:503);
    echo json_encode(['success'=>false,'pending'=>$e instanceof PDOException,'message'=>$e instanceof RuntimeException?$e->getMessage():'NIN generation is temporarily unavailable. Retry the same request to check its status.']);
}

