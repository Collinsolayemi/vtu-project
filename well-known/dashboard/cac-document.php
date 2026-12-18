<?php

require_once __DIR__ . '/../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/restored-dashboard.inc.php';
require_once __DIR__ . '/../inc/restored-cac.inc.php';
adildata_restored_dashboard($Auth);
$file = $_GET['file'] ?? '';
if (is_string($file) && preg_match('/^[a-f0-9]{32}\.(jpg|png|pdf)$/D', $file, $match)) {
    $stored = 'cac-document.php?file=' . $file;
    $ledger = adildata_restored_ledger();
    $admin = adildata_restored_admin($Auth);
    $owner = $admin ? '' : 'email=? AND ';
    foreach (['cac_registration_tbl'=>['proprietor_passport','proprietor_signature','nin','cac_doc'],
        'company_cac_registration_tbl'=>['proprietor_1_passport','proprietor_1_signature','proprietor_2_passport','proprietor_2_signature','cac_doc']] as $table=>$fields) {
        $matches = implode('=? OR ', $fields) . '=?';
        $args = array_fill(0,count($fields),$stored);
        if (!$admin) array_unshift($args,$Auth->email);
        if ($ledger->query("SELECT id FROM $table WHERE $owner($matches) LIMIT 1",$args)->fetchColumn()) {
            $path = ADILDATA_CAC_DOCUMENT_ROOT . $file;
            if (!is_file($path)) break;
            header('Content-Type: ' . array_search($match[1], ADILDATA_CAC_DOCUMENT_MIME, true));
            header('Content-Disposition: attachment; filename="cac-document.' . $match[1] . '"');
            header('X-Content-Type-Options: nosniff');
            readfile($path);
            exit;
        }
    }
}
http_response_code(404);
echo 'Document not found.';
