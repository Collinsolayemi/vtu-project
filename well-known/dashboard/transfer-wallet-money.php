<?php

use Adildata\ReferralManager;
use Adildata\ServiceLedger;

require_once __DIR__ . '/../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/restored-dashboard.inc.php';
adildata_restored_dashboard($Auth);
$PAGE_TITLE = 'Transfer to other Wallet';
$URL_NAME = 'dashboard/transfer-wallet-money';
$errorMessage = '';
$successMessage = '';
$destination = '';
$amount = '';
$reference = 'WTR-' . bin2hex(random_bytes(12));
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    adildata_restored_check_post();
    $destination = is_string($_POST['transferee'] ?? null) ? trim($_POST['transferee']) : '';
    $amount = is_string($_POST['amount'] ?? null) ? $_POST['amount'] : '';
    $submittedId = $_POST['trans_id'] ?? '';
    try {
        if (!filter_var($destination, FILTER_VALIDATE_EMAIL) || strlen($destination)>255
            || !is_string($submittedId) || !preg_match('/^WTR-[a-f0-9]{24}$/D', $submittedId)) {
            throw new RuntimeException('Enter a valid recipient email and reload an expired form.', 400);
        }
        $reference = $submittedId;
        $ledger = adildata_restored_ledger();
        $ledger->prepare();
        $principal = ServiceLedger::number($amount,1,100000000,'transfer amount in whole naira');
        $account = ['id'=>(int) $Auth->id,'email'=>$Auth->email];
        $ledger->atomic(function () use ($ledger,$account,$destination,$principal,$reference) {
            $receiver = $ledger->query('SELECT id,email FROM users_tbl WHERE email=? AND status=1 LIMIT 1',[$destination])->fetch(PDO::FETCH_ASSOC);
            if (!$receiver || (int) $receiver['id'] === $account['id']) {
                throw new RuntimeException('Enter the email of another active ADILDATA user.',400);
            }
            $users = $ledger->query('SELECT id,email,status FROM users_tbl WHERE id IN (?,?) ORDER BY id FOR UPDATE',
                [$account['id'],$receiver['id']])->fetchAll(PDO::FETCH_ASSOC);
            if (count($users)!==2 || (int) $users[0]['status']!==1 || (int) $users[1]['status']!==1) {
                throw new RuntimeException('Both accounts must be active.',409);
            }
            $ledger->purchaser($account,$_POST['pin'] ?? '',true);
            $prior = $ledger->query('SELECT transferee_id,amount FROM wallet_money_transfer_tbl WHERE trans_id=? AND transferer_id=?',
                [$reference,$account['email']])->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                if ($prior['transferee_id']!==$receiver['email'] || (int) $prior['amount']!==$principal) {
                    throw new RuntimeException('Reload the form before starting another transfer.',409);
                }
                return;
            }
            $wallets = $ledger->query('SELECT id,user_id,balance,status FROM wallet_tbl WHERE user_id IN (?,?) ORDER BY id FOR UPDATE',
                [$account['email'],$receiver['email']])->fetchAll(PDO::FETCH_ASSOC);
            $wallets = count($wallets)===2 ? array_column($wallets,null,'user_id') : [];
            $from = $wallets[$account['email']] ?? null;
            $to = $wallets[$receiver['email']] ?? null;
            if (!$from || !$to || (int) $from['status']!==1 || (int) $to['status']!==1) {
                throw new RuntimeException('Both wallets must be active.',409);
            }
            $cents = $principal*100;
            $available = ReferralManager::cents($from['balance']);
            if ($available < $cents) throw new RuntimeException('Insufficient wallet balance.',409);
            $debit = ServiceLedger::money($available-$cents);
            $credit = ServiceLedger::money(ReferralManager::cents($to['balance'])+$cents);
            $ledger->query('UPDATE wallet_tbl SET balance=? WHERE id=?',[$debit,$from['id']]);
            $ledger->query('UPDATE wallet_tbl SET balance=? WHERE id=?',[$credit,$to['id']]);
            $money = ServiceLedger::money($cents);
            foreach ([[$account['email'],$debit,'transfered'],[$receiver['email'],$credit,'recieved']] as [$email,$balance,$status]) {
                $ledger->query('INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status)
                    VALUES(?,?,?,?,?,1)',[$reference,$email,$money,$balance,$status]);
            }
            $ledger->query('INSERT INTO wallet_money_transfer_tbl(trans_id,transferer_id,transferee_id,amount,status) VALUES(?,?,?,?,1)',
                [$reference,$account['email'],$receiver['email'],$principal]);
        });
        $_SESSION['wallet_transfer_success'] = 'Wallet transfer completed. Reference ' . $reference;
        header('Location: transfer-wallet-money.php',true,303);
        exit;
    } catch (Throwable $error) {
        $errorMessage = adildata_restored_error($error,'The wallet transfer could not be completed. Check your wallet history before trying another transfer.');
    }
}
$successMessage = $_SESSION['wallet_transfer_success'] ?? '';
unset($_SESSION['wallet_transfer_success']);
?>
<!doctype html>
<html lang="en">
<head>
    <?php require __DIR__ . '/layout/header-propt.inc.php'; ?>
    <title><?= adildata_restored_escape($PAGE_TITLE . ' | ' . SITE_TITLE) ?></title>
</head>
<body>
<?php require __DIR__ . '/layout/preloader.inc.php'; ?>
<div id="main-wrapper">
    <?php require __DIR__ . '/layout/header.inc.php'; require __DIR__ . '/layout/sidebar.inc.php'; ?>
    <div class="content-body">
        <div class="container-fluid">
            <h1 class="h4 mb-4">Transfer to another ADILDATA wallet</h1>
            <?php if ($errorMessage!=='') { ?><div role="alert" class="alert alert-danger"><?= adildata_restored_escape($errorMessage) ?></div><?php } ?>
            <?php if ($successMessage!=='') { ?><div role="status" class="alert alert-success"><?= adildata_restored_escape($successMessage) ?></div><?php } ?>
            <div class="card"><div class="card-body">
                <form method="post" action="transfer-wallet-money.php">
                    <?php adildata_restored_form_token(); ?>
                    <input type="hidden" name="trans_id" value="<?= adildata_restored_escape($reference) ?>">
                    <div class="form-group"><label for="recipient">Recipient email</label>
                        <input id="recipient" name="transferee" class="form-control" type="email" maxlength="255" required value="<?= adildata_restored_escape($destination) ?>">
                    </div>
                    <div class="form-group"><label for="amount">Amount (NGN)</label>
                        <input id="amount" name="amount" class="form-control" type="number" min="1" max="100000000" step="1" required value="<?= adildata_restored_escape($amount) ?>">
                    </div>
                    <div class="form-group"><label for="pin">Transaction PIN</label>
                        <input id="pin" name="pin" class="form-control" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="off" required>
                    </div>
                    <button class="btn btn-primary" type="submit">Send transfer</button>
                    <a class="btn btn-link" href="wallet-transaction.php">Wallet history</a>
                </form>
            </div></div>
        </div>
    </div>
    <?php require __DIR__ . '/layout/footer.inc.php'; ?>
</div>
<?php require __DIR__ . '/layout/footer-propt.inc.php'; ?>
</body>
</html>
