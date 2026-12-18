<?php

const ADILDATA_CAC_DOCUMENT_ROOT = __DIR__ . '/../uploads/cac-documents/';
const ADILDATA_CAC_DOCUMENT_MIME = ['image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf'];

function adildata_cac_upload(string $field, bool $required = true): ?string
{
    $upload = $_FILES[$field] ?? [];
    if (!$required && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    $tmp = $upload['tmp_name'] ?? '';
    if (!is_string($tmp) || !is_uploaded_file($tmp) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
        || ($upload['size'] ?? 0) < 1 || ($upload['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new RuntimeException('Upload all required documents as JPG, PNG or PDF up to 5 MB each.', 400);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if (!isset(ADILDATA_CAC_DOCUMENT_MIME[$mime])) {
        throw new RuntimeException('Upload documents in JPG, PNG or PDF format.', 400);
    }
    $filename = bin2hex(random_bytes(16)) . '.' . ADILDATA_CAC_DOCUMENT_MIME[$mime];
    if (!move_uploaded_file($tmp, ADILDATA_CAC_DOCUMENT_ROOT . $filename)) {
        throw new RuntimeException('Document storage is unavailable.', 503);
    }
    return 'cac-document.php?file=' . $filename;
}

function adildata_cac_remove_upload(?string $path): void
{
    if (is_string($path) && preg_match('/^cac-document\.php\?file=([a-f0-9]{32}\.(?:jpg|png|pdf))$/D', $path, $matches)) {
        @unlink(ADILDATA_CAC_DOCUMENT_ROOT . $matches[1]);
    }
}

function adildata_cac_submit(object $user, object $admin, array $input, bool $company, $price): void
{
    $fields = $company ? ['proprietor_1_passport','proprietor_1_signature','proprietor_2_passport','proprietor_2_signature']
        : ['proprietor_passport','proprietor_signature','nin'];
    $paths = [];
    try {
        foreach ($fields as $field) $paths[$field] = adildata_cac_upload($field);
        $ledger = adildata_restored_ledger();
        $ledger->prepare();
        $amount = \Adildata\ServiceLedger::amount($price);
        $reference = 'CAC-' . bin2hex(random_bytes(12));
        $account = ['id'=>(int) $user->id,'email'=>$user->email];
        $ledger->atomic(function () use ($ledger,$account,$admin,$input,$company,$paths,$amount,$reference) {
            $payment = $ledger->debit($account,$amount,$reference,$company?'Company CAC registration':'Business CAC registration','pending');
            $saved = $company ? $admin->submit_cac2($input,$account['email'],$paths)
                : $admin->submit_cac(array_replace($input,$paths),$account['email']);
            if (!$saved) throw new RuntimeException('The CAC application could not be saved.', 503);
            $ledger->updateTransaction(['transaction_row_id'=>$payment['id'],'reference'=>$reference,
                'email'=>$account['email'],'amount'=>\Adildata\ServiceLedger::money($amount)],'successful');
        });
    } catch (Throwable $error) {
        foreach ($paths as $path) adildata_cac_remove_upload($path);
        throw $error;
    }
}

function adildata_cac_update(object $admin, bool $company): void
{
    $id = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $status = filter_var($_POST['cacstatus'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>3]]);
    if (!$id || $status === false) throw new RuntimeException('Select a valid CAC request and status.', 400);
    $path = adildata_cac_upload('cac_doc', false);
    try {
        $ledger = adildata_restored_ledger();
        $table = $company ? 'company_cac_registration_tbl' : 'cac_registration_tbl';
        $ledger->atomic(function () use ($ledger,$table,$admin,$company,$id,$status,$path) {
            if (!$ledger->query("SELECT id FROM $table WHERE id=? FOR UPDATE",[$id])->fetchColumn()) {
                throw new RuntimeException('CAC request not found.', 404);
            }
            $saved = $company ? $admin->updateCACRequestStatus2($id,$status,$path) : $admin->updateCACRequestStatus($id,$status,$path);
            if (!$saved) throw new RuntimeException('The CAC request could not be updated.', 503);
        });
    } catch (Throwable $error) {
        adildata_cac_remove_upload($path);
        throw $error;
    }
}
