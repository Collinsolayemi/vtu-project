<?php
require_once __DIR__.'/../inc/user_session.inc.php';
header('Cache-Control: no-store');
$manager=adildata_web_wallet_admin();
try{$manager->assertAdmin((int)$Auth->id);$manager->prepare();}
catch(Throwable $error){http_response_code($error instanceof RuntimeException&&$error->getCode()===403?403:503);exit($error instanceof RuntimeException&&!($error instanceof PDOException)?$error->getMessage():'Wallet storage is temporarily unavailable.');}
$_SESSION['wallet_admin_csrf']??=bin2hex(random_bytes(24));
$e=fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$text=fn($value)=>is_string($value)?$value:'';
$positiveId=fn($value)=>is_string($value)&&ctype_digit($value)&&strlen($value)<11?(int)$value:0;
$money=fn($value)=>'NGN '.number_format((float)$value,2);
$pageUrl=rtrim(SITE_URL,'/').'/easyfinder/dashboard/admin-wallets.php';
$url=fn(array $params=[],string $fragment='')=>$pageUrl.($params?'?'.http_build_query($params):'').($fragment!==''?'#'.$fragment:'');
$search=substr($text($_GET['search']??''),0,120);
$selected=$positiveId($_GET['user_id']??'');
$userPage=max(1,min(10000,(int)($_GET['user_page']??1)));
$historyPage=max(1,min(10000,(int)($_GET['history_page']??1)));
$historyId=$positiveId($_GET['transaction_id']??'');
$filters=['search'=>substr($text($_GET['transaction_search']??''),0,120),'type'=>$text($_GET['type']??''),'status'=>$text($_GET['status']??''),'from'=>$text($_GET['from']??''),'to'=>$text($_GET['to']??'')];
$state=['search'=>$search,'user_id'=>$selected,'user_page'=>$userPage,'history_page'=>$historyPage,'transaction_search'=>$filters['search'],'type'=>$filters['type'],'status'=>$filters['status'],'from'=>$filters['from'],'to'=>$filters['to']];
$error='';$flash=$_SESSION['wallet_admin_flash']??'';unset($_SESSION['wallet_admin_flash']);
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    try{
        $csrf=$_POST['csrf_token']??'';
        if(!is_string($csrf)||$csrf===''||!hash_equals($_SESSION['wallet_admin_csrf'],$csrf))throw new RuntimeException('Please reload the page and try again.',403);
        switch($_POST['action']??''){
            case 'adjust':
                $target=$positiveId($_POST['user_id']??'');
                $entry=$manager->adjust((int)$Auth->id,$target,$text($_POST['wallet_action']??''),$_POST['amount']??null,$_POST['reason']??null,$_POST['request_key']??null);
                $selected=$target;
                $_SESSION['wallet_admin_flash']=!empty($entry['replayed'])?'This adjustment was already processed. No additional balance change was made.':ucfirst($entry['action']).' of '.$money($entry['amount']).' saved. New balance: '.$money($entry['balance_after']).'. Reference: '.$entry['reference'];
                $redirect=$url(['search'=>$search,'user_id'=>$selected,'transaction_id'=>$entry['history_id']],'wallet-adjustment');
                break;
            case 'reverse':
                $entry=$manager->reverse((int)$Auth->id,$positiveId($_POST['adjustment_id']??''),$_POST['reason']??null);
                $_SESSION['wallet_admin_flash']=!empty($entry['replayed'])?'This adjustment was already reversed. No additional balance change was made.':'Adjustment reversed. New balance: '.$money($entry['reversal_balance_after']).'. Reference: '.$entry['reversal_reference'];
                $redirect=$url(['search'=>$search,'user_id'=>$entry['user_id'],'transaction_id'=>$entry['reversal_history_id']],'wallet-history');
                break;
            default:throw new RuntimeException('Invalid wallet action.',400);
        }
        header('Location: '.$redirect,true,303);exit;
    }catch(Throwable $exception){
        $code=(int)$exception->getCode();http_response_code($code>=400&&$code<=599?$code:503);
        $error=$exception instanceof RuntimeException&&!($exception instanceof PDOException)?$exception->getMessage():'Wallet storage is temporarily unavailable. Retry with the same form.';
    }
}
$users=$manager->users((int)$Auth->id,$search,$userPage);
$chosen=$selected?$manager->user((int)$Auth->id,$selected):null;
if($selected&&!$chosen){$error='User not found.';http_response_code(404);}
$history=['transactions'=>[],'total'=>0,'page'=>$historyPage,'pages'=>1];
try{$history=$manager->history((int)$Auth->id,$selected?:null,$filters,$historyPage);}
catch(Throwable $exception){$error=$exception instanceof RuntimeException&&!($exception instanceof PDOException)?$exception->getMessage():'Wallet history is temporarily unavailable.';}
$detail=$historyId?$manager->transaction((int)$Auth->id,$historyId):null;
if($detail&&$selected&&(int)$detail['user_id']!==$selected)$detail=null;
$requestKey=$text($_POST['request_key']??'');if(!preg_match('/^[A-Za-z0-9_-]{16,80}$/D',$requestKey))$requestKey=bin2hex(random_bytes(16));
$PAGE_TITLE='Wallet management';$URL_NAME='admin-wallets';
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<?php require __DIR__.'/layout/header-propt.inc.php';?><title>Wallet management | Adildata</title>
<style>
.wallet-workspace{max-width:1440px}.wallet-intro{margin-bottom:24px}.wallet-intro h1{font-size:27px;color:#17382d;margin:0 0 8px}.wallet-intro p{color:#60746b}
.wallet-grid{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(300px,1fr);gap:24px}.wallet-card{min-width:0;scroll-margin-top:110px;background:white;border:1px solid #e0e9e3;border-radius:14px;padding:24px;margin-bottom:24px}
.wallet-card h2{font-size:18px;color:#234738;margin-bottom:18px}.wallet-card h3{font-size:16px;color:#234738}.wallet-card p{overflow-wrap:anywhere}.wallet-note{font-size:13px;color:#708279;line-height:1.7}
.wallet-card label{display:block;color:#526b5e;margin:16px 0 7px}.wallet-card input,.wallet-card select,.wallet-card textarea{max-width:100%;min-width:0;border:1px solid #cfded4;border-radius:7px;padding:10px;background:white;box-sizing:border-box}.wallet-card select,.wallet-card textarea,.wallet-form input:not([type=hidden]){width:100%}.wallet-card input[readonly]{background:#f0f3f1;color:#5b6f62}
.wallet-card .bootstrap-select{width:100%!important;min-width:0!important}.wallet-filters>div{min-width:0}
.wallet-search{display:flex;gap:10px;margin-bottom:18px}.wallet-search input{flex:1;min-width:0}.wallet-btn{display:inline-block;padding:10px 15px;border:0;border-radius:7px;background:#19704e;color:white;cursor:pointer}.wallet-btn:hover{color:white;background:#125638}.wallet-btn:disabled{opacity:.5;cursor:default}.wallet-btn.secondary{background:#edf4ef;color:#27533c}.wallet-btn.danger{background:#a83e35;color:white}
.wallet-table-scroll{overflow-x:auto;max-width:100%}.wallet-table{width:100%;font-size:13px;border-collapse:collapse}.wallet-table th,.wallet-table td{padding:12px 10px;border-bottom:1px solid #edf1ee;vertical-align:top}.wallet-table th{font-size:11px;text-transform:uppercase;color:#637a6d}.wallet-table small{display:block;color:#708279;margin-top:4px}.wallet-table .wallet-btn{white-space:nowrap;margin-bottom:5px;padding:7px 10px;font-size:12px}
.wallet-alert{border-radius:8px;padding:14px;margin-bottom:18px;background:#e8f5ec;color:#185636;overflow-wrap:anywhere}.wallet-alert.error{background:#fff0ee;color:#a63d31}.wallet-balance{font-size:24px;font-weight:600;color:#19704e}.wallet-filters{display:grid;grid-template-columns:2fr repeat(4,minmax(100px,1fr));gap:12px;align-items:end;margin-bottom:18px}.wallet-filters label{font-size:12px;margin-top:0}.wallet-filters input,.wallet-filters select{width:100%}.wallet-filter-buttons{grid-column:1/-1;display:flex;gap:10px}
.wallet-pager{display:flex;flex-wrap:wrap;gap:16px;align-items:center;margin-top:18px;font-size:13px}.wallet-detail{border:1px solid #e0e9e3;padding:18px;border-radius:10px;margin-bottom:22px;scroll-margin-top:110px}.wallet-detail dl{display:grid;grid-template-columns:minmax(100px,1fr) 2fr;gap:8px 16px;margin:0}.wallet-detail dd{margin:0;overflow-wrap:anywhere}.wallet-detail dt{color:#617b6c;font-weight:400}.wallet-reverse{margin-top:20px;padding-top:16px;border-top:1px solid #edf1ee}.wallet-reverse input{width:100%;margin-bottom:12px}
@media(max-width:1000px){.wallet-grid{grid-template-columns:minmax(0,1fr)}.wallet-adjustment.has-user{order:-1}.wallet-card{padding:18px}.wallet-filters{grid-template-columns:repeat(2,minmax(0,1fr))}.wallet-filters>div:first-child{grid-column:1/-1}}
@media(max-width:480px){.wallet-detail dl{grid-template-columns:1fr;gap:3px}.wallet-detail dd{margin-bottom:10px}}
</style></head><body><div id="main-wrapper" class="show"><?php require __DIR__.'/layout/header.inc.php';require __DIR__.'/layout/sidebar.inc.php';?>
<div class="content-body"><main class="container-fluid wallet-workspace">
<div class="wallet-intro"><h1>Wallet management</h1><p>View balances, credit or debit a user, and review wallet transactions.</p></div>
<?php if($error):?><div class="wallet-alert error" role="alert"><?= $e($error) ?></div><?php endif;?>
<?php if($flash&&!$chosen):?><div class="wallet-alert" role="status"><?= $e($flash) ?></div><?php endif;?>
<div class="wallet-grid"><section class="wallet-card"><h2>Find a user</h2>
<form class="wallet-search" method="get" action="<?= $e($pageUrl) ?>"><input name="search" value="<?= $e($search) ?>" placeholder="Name, email or phone" aria-label="Search wallet users"><button class="wallet-btn" type="submit">Search</button></form>
<div class="wallet-table-scroll"><table class="wallet-table"><thead><tr><th>User</th><th>Wallet balance</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($users['users'] as $user):?><tr><td><?= $e(trim($user['sname'].' '.$user['oname'])) ?><small><?= $e($user['email']) ?></small></td><td><?= $e($money($user['balance'])) ?><?php if(!(int)$user['wallet_count']):?><small>Wallet not created yet</small><?php elseif((int)$user['wallet_count']>1):?><small>Duplicate wallet records</small><?php endif;?></td><td><?= (int)$user['status']===1?'Active':'Inactive' ?><?php if((int)$user['wallet_count']===1&&(int)$user['wallet_status']!==1):?><small>Wallet inactive</small><?php endif;?></td><td><a class="wallet-btn" href="<?= $e($url(['search'=>$search,'user_id'=>$user['id']],'wallet-adjustment')) ?>">Credit / Debit</a><br><a class="wallet-btn secondary" href="<?= $e($url(['search'=>$search,'user_id'=>$user['id']],'wallet-history')) ?>">View user</a></td></tr><?php endforeach;?>
<?php if(!$users['users']):?><tr><td colspan="4">No users match this search.</td></tr><?php endif;?></tbody></table></div>
<div class="wallet-pager"><span><?= (int)$users['total'] ?> users · Page <?= (int)$users['page'] ?> of <?= (int)$users['pages'] ?></span><?php if($userPage>1):?><a href="<?= $e($url(array_merge($state,['user_page'=>$userPage-1]))) ?>">Previous users</a><?php endif;?><?php if($userPage<$users['pages']):?><a href="<?= $e($url(array_merge($state,['user_page'=>$userPage+1]))) ?>">Next users</a><?php endif;?></div>
</section><section id="wallet-adjustment" class="wallet-card wallet-adjustment <?= $chosen?'has-user':'' ?>"><h2>Credit/Debit user wallet</h2>
<?php if($chosen):?>
<?php if($flash):?><div class="wallet-alert" role="status"><?= $e($flash) ?></div><?php endif;?>
<p><strong><?= $e(trim($chosen['sname'].' '.$chosen['oname'])) ?></strong><br><?= $e($chosen['phone']) ?></p><p>Current balance<br><span class="wallet-balance"><?= $e($money($chosen['balance'])) ?></span></p>
<?php $canAdjust=(int)$chosen['status']===1&&(int)$chosen['wallet_count']<=1&&(!(int)$chosen['wallet_count']||(int)$chosen['wallet_status']===1);?>
<?php if(!$canAdjust):?><p class="wallet-note">This account or wallet is inactive, or has duplicate wallet records. Adjustments are unavailable.</p><?php endif;?>
<form class="wallet-form" method="post" action="<?= $e($url(['search'=>$search,'user_id'=>$chosen['id']],'wallet-adjustment')) ?>">
<input type="hidden" name="csrf_token" value="<?= $e($_SESSION['wallet_admin_csrf']) ?>"><input type="hidden" name="action" value="adjust"><input type="hidden" name="user_id" value="<?= (int)$chosen['id'] ?>"><input type="hidden" name="request_key" value="<?= $e($requestKey) ?>">
<label for="wallet_email">User email</label><input id="wallet_email" value="<?= $e($chosen['email']) ?>" readonly>
<label for="wallet_action">Action</label><select id="wallet_action" name="wallet_action" required><option value="">Select action</option><option value="credit" <?= ($_POST['wallet_action']??'')==='credit'?'selected':'' ?>>Credit</option><option value="debit" <?= ($_POST['wallet_action']??'')==='debit'?'selected':'' ?>>Debit</option></select>
<label for="wallet_amount">Amount (NGN)</label><input id="wallet_amount" name="amount" type="number" min="0.01" max="999999999999.99" step="0.01" inputmode="decimal" required value="<?= $e($text($_POST['amount']??'')) ?>" placeholder="Amount">
<label for="wallet_reason">Reason for action</label><textarea id="wallet_reason" name="reason" maxlength="255" rows="2" required placeholder="Reason"><?= $e($text($_POST['reason']??'')) ?></textarea>
<p class="wallet-note">The amount and reason are recorded with your administrator account. A debit cannot exceed the current balance.</p>
<button class="wallet-btn" type="submit" <?= !$canAdjust?'disabled':'' ?>>Update wallet</button> <a class="wallet-btn secondary" href="<?= $e($url(['search'=>$search])) ?>">Back</a>
</form>
<?php else:?><p class="wallet-note">Find a user and select Credit / Debit to update their wallet. Select View user to review their transactions.</p><?php endif;?>
</section></div>
<section id="wallet-history" class="wallet-card"><h2><?= $chosen?'This user’s':'All' ?> wallet transactions</h2>
<?php if($detail):?><section id="wallet-transaction-details" class="wallet-detail"><h3>Transaction details</h3><dl>
<dt>Reference</dt><dd><?= $e($detail['trans_id']) ?></dd><dt>User</dt><dd><?= $e($detail['email']) ?></dd><dt>Type</dt><dd><?= $e(ucfirst($detail['direction'])) ?><?= $detail['reversal_of']?' · Adjustment reversal':'' ?></dd><dt>Amount</dt><dd><?= $e($money($detail['trans_amount'])) ?></dd><dt>Recorded balance</dt><dd><?= $e($money($detail['available_balance'])) ?></dd><dt>Date</dt><dd><?= $e($detail['trans_date']) ?></dd><dt>Status</dt><dd><?= [0=>'Pending',1=>'Successful',3=>'Refunded'][(int)$detail['status']]??'Failed' ?></dd>
<?php if($detail['actor_id']):?><dt>Administrator</dt><dd><?= $e($detail['actor_email']?:'User #'.$detail['actor_id']) ?></dd><dt>Reason</dt><dd><?= $e($detail['reason']) ?></dd><dt>Balance before</dt><dd><?= $e($money($detail['balance_before'])) ?></dd><dt>Balance after</dt><dd><?= $e($money($detail['balance_after'])) ?></dd><?php endif;?>
<?php if($detail['adjustment_status']==='reversed'):?><dt>Adjustment status</dt><dd>Reversed</dd><dt>Reversal reason</dt><dd><?= $e($detail['reversal_reason']) ?></dd><dt>Reversed by</dt><dd><?= $e($detail['reversed_by_email']) ?></dd><dt>Reversed at</dt><dd><?= $e($detail['reversed_at']) ?></dd><?php endif;?></dl>
<?php if($detail['adjustment_id']&&$detail['adjustment_status']==='posted'):?><form class="wallet-reverse" method="post" action="<?= $e($url(['search'=>$search,'user_id'=>$selected,'transaction_id'=>$detail['id']],'wallet-transaction-details')) ?>"><input type="hidden" name="csrf_token" value="<?= $e($_SESSION['wallet_admin_csrf']) ?>"><input type="hidden" name="action" value="reverse"><input type="hidden" name="adjustment_id" value="<?= (int)$detail['adjustment_id'] ?>"><label for="reversal_reason">Reason for reversal</label><input id="reversal_reason" name="reason" maxlength="255" required placeholder="Explain why this adjustment should be reversed"><button class="wallet-btn danger" type="submit">Reverse adjustment</button><p class="wallet-note">Creates an opposite wallet entry and preserves the original transaction.</p></form><?php endif;?>
</section><?php endif;?>
<form class="wallet-filters" method="get" action="<?= $e($pageUrl) ?>"><input type="hidden" name="user_id" value="<?= $selected ?>"><input type="hidden" name="search" value="<?= $e($search) ?>">
<div><label for="transaction_search">Reference, email or reason</label><input id="transaction_search" name="transaction_search" value="<?= $e($filters['search']) ?>"></div>
<div><label for="transaction_type">Type</label><select id="transaction_type" name="type"><option value="">All types</option><?php foreach(['credit'=>'Credit','debit'=>'Debit','refund'=>'Refund','other'=>'Other'] as $value=>$label):?><option value="<?= $value ?>" <?= $filters['type']===$value?'selected':'' ?>><?= $label ?></option><?php endforeach;?></select></div>
<div><label for="transaction_status">Status</label><select id="transaction_status" name="status"><option value="">All statuses</option><?php foreach(['1'=>'Successful','0'=>'Pending','3'=>'Refunded','failed'=>'Failed'] as $value=>$label):?><option value="<?= $value ?>" <?= $filters['status']===(string)$value?'selected':'' ?>><?= $label ?></option><?php endforeach;?></select></div>
<div><label for="transaction_from">From</label><input id="transaction_from" type="date" name="from" value="<?= $e($filters['from']) ?>"></div><div><label for="transaction_to">To</label><input id="transaction_to" type="date" name="to" value="<?= $e($filters['to']) ?>"></div>
<div class="wallet-filter-buttons"><button class="wallet-btn" type="submit">Filter transactions</button><a class="wallet-btn secondary" href="<?= $e($url(['search'=>$search,'user_id'=>$selected],'wallet-history')) ?>">Clear filters</a></div></form>
<div class="wallet-table-scroll"><table class="wallet-table"><thead><tr><th>Reference / date</th><th>User</th><th>Type</th><th>Amount</th><th>Recorded balance</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($history['transactions'] as $transaction):?><tr><td><?= $e($transaction['trans_id']) ?><small><?= $e($transaction['trans_date']) ?></small></td><td><?= $e($transaction['email']) ?></td><td><?= $e(ucfirst($transaction['direction'])) ?><small><?= $transaction['reversal_of']?'Adjustment reversal':($transaction['adjustment_id']?'Admin adjustment':'') ?></small></td><td><?= $e($money($transaction['trans_amount'])) ?></td><td><?= $e($money($transaction['available_balance'])) ?></td><td><?= [0=>'Pending',1=>'Successful',3=>'Refunded'][(int)$transaction['status']]??'Failed' ?><?php if($transaction['adjustment_status']==='reversed'):?><small>Adjustment reversed</small><?php endif;?></td><td><a class="wallet-btn secondary" href="<?= $e($url(array_merge($state,['transaction_id'=>$transaction['id']]),'wallet-transaction-details')) ?>">View transaction</a></td></tr><?php endforeach;?>
<?php if(!$history['transactions']):?><tr><td colspan="7">No wallet transactions match these filters.</td></tr><?php endif;?></tbody></table></div>
<div class="wallet-pager"><span><?= (int)$history['total'] ?> transactions · Page <?= (int)$history['page'] ?> of <?= (int)$history['pages'] ?></span><?php if($historyPage>1):?><a href="<?= $e($url(array_merge($state,['history_page'=>$historyPage-1]),'wallet-history')) ?>">Previous transactions</a><?php endif;?><?php if($historyPage<$history['pages']):?><a href="<?= $e($url(array_merge($state,['history_page'=>$historyPage+1]),'wallet-history')) ?>">Next transactions</a><?php endif;?></div>
</section></main></div></div><?php require __DIR__.'/layout/footer.inc.php';require __DIR__.'/layout/footer-propt.inc.php';?></body></html>
