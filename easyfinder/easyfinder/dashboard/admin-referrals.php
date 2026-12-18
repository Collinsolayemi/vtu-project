<?php
require_once __DIR__.'/../inc/user_session.inc.php';
header('Cache-Control: no-store');
$manager=adildata_web_referrals();
try{$manager->assertAdmin((int)$Auth->id);}catch(Throwable $e){http_response_code(403);exit('Administrator access required.');}
$_SESSION['referral_admin_csrf']??=bin2hex(random_bytes(24));
$e=fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$search=is_string($_GET['search']??'')?substr($_GET['search']??'',0,120):'';
$selected=is_string($_GET['user_id']??'')&&ctype_digit($_GET['user_id']??'')?(int)$_GET['user_id']:0;
$page=max(1,min(10000,(int)($_GET['page']??1)));
$pageUrl=rtrim(SITE_URL,'/').'/easyfinder/dashboard/admin-referrals.php';
$url=fn(array $params,string $fragment='')=>$pageUrl.'?'.http_build_query($params).($fragment!==''?'#'.$fragment:'');
$pageState=['search'=>$search,'user_id'=>$selected,'page'=>$page];
$error='';$flash=$_SESSION['referral_admin_flash']??'';unset($_SESSION['referral_admin_flash']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        $csrf=$_POST['csrf_token']??'';
        if(!is_string($csrf)||!hash_equals($_SESSION['referral_admin_csrf'],$csrf))throw new RuntimeException('Please reload this page and try again.');
        switch($_POST['action']??''){
            case 'set_rate':
                $manager->setRate((int)($_POST['user_id']??0),is_string($_POST['rate_type']??'')?$_POST['rate_type']??'':'',$_POST['rate_value']??null,isset($_POST['enabled']),(int)$Auth->id);
                $_SESSION['referral_admin_flash']='Referral commission saved.';break;
            case 'reverse':
                $manager->reverse((int)($_POST['earning_id']??0),is_string($_POST['reason']??'')?$_POST['reason']??'':'',(int)$Auth->id);
                $_SESSION['referral_admin_flash']='Referral earning reversed and wallet updated.';break;
            case 'reconcile':
                $r=$manager->reconcile(500);$_SESSION['referral_admin_flash']=$r['credited'].' earnings credited; '.$r['pending_retry'].' remain eligible for retry.';break;
            default:throw new RuntimeException('Invalid referral action.');
        }
        header('Location: '.$url($pageState,($_POST['action']??'')==='set_rate'?'commission-settings':'referral-earnings'),true,303);exit;
    }catch(Throwable $ex){$error=$ex instanceof RuntimeException?$ex->getMessage():'Referral storage is temporarily unavailable.';}
}
$users=$manager->users($search,$page)['users'];$chosen=null;
if($selected){
    $s=\EduTech\DB\Conn::instance()->prepare('SELECT u.id,u.sname,u.oname,u.email,c.code AS referral_code,r.rate_type,r.rate_value,r.enabled FROM users_tbl u JOIN referral_codes c ON c.user_id=u.id LEFT JOIN referral_commission_rates r ON r.user_id=u.id WHERE u.id=? LIMIT 1');$s->execute([$selected]);$chosen=$s->fetch(PDO::FETCH_ASSOC);
}
$history=$manager->earnings($chosen?(int)$chosen['id']:null,$page);
$PAGE_TITLE='Referral commissions';$URL_NAME='admin-referrals';
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<?php require __DIR__.'/layout/header-propt.inc.php';?><title>Referral commissions | Adildata</title>
<style>
.ref-workspace{max-width:1440px}.ref-intro{margin-bottom:24px}.ref-intro h1{font-size:27px;color:#17382d;margin:0 0 8px}.ref-intro p{color:#60746b}
.ref-grid{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(300px,1fr);gap:24px}.ref-card{min-width:0;scroll-margin-top:110px;background:white;border:1px solid #e0e9e3;border-radius:14px;padding:24px;margin-bottom:24px}
.ref-card h2{font-size:18px;margin-bottom:18px;color:#234738}.ref-search{display:flex;gap:10px;margin-bottom:18px}.ref-search input{flex:1;min-width:0}
.ref-card input,.ref-card select{border:1px solid #cfded4;border-radius:7px;padding:10px;max-width:100%}.ref-card select{width:100%}.ref-card label{display:block;color:#526b5e;margin:16px 0 7px}
.ref-table{width:100%;font-size:13px;border-collapse:collapse}.ref-table th,.ref-table td{padding:12px 10px;border-bottom:1px solid #edf1ee;vertical-align:top}.ref-table th{font-size:11px;text-transform:uppercase;color:#637a6d}
.ref-table small{display:block;color:#708279;margin-top:4px}.ref-btn{display:inline-block;padding:10px 15px;border:0;border-radius:7px;background:#19704e;color:white;cursor:pointer}.ref-btn:hover{color:white;background:#125638}
.ref-btn.secondary{background:#edf4ef;color:#27533c}.ref-btn.danger{background:#f9eeee;color:#a34040}.ref-note{font-size:12px;color:#718479;line-height:1.7}.ref-alert{border-radius:8px;padding:14px;margin-bottom:18px;background:#e8f5ec;color:#185636}.ref-alert.error{background:#fff0ee;color:#a63d31}
.ref-status{font-size:11px;padding:4px 8px;border-radius:5px;background:#eaf5ef;color:#277247}.ref-status.reversed{background:#f8eceb;color:#a14a44}
.ref-reverse{display:flex;gap:7px}.ref-reverse input{width:150px;padding:7px}.ref-reverse button{padding:7px;font-size:11px}.ref-table-scroll{overflow:auto}
@media(max-width:1000px){.ref-grid{grid-template-columns:1fr}.ref-card{padding:18px}.ref-settings.has-user{order:-1}}
</style></head><body><div id="main-wrapper"><?php require __DIR__.'/layout/header.inc.php';require __DIR__.'/layout/sidebar.inc.php';?>
<div class="content-body"><main class="container-fluid ref-workspace"><div class="ref-intro"><h1>Referral commissions</h1><p>Choose a user, set their commission, and track earnings from completed data purchases and verification services.</p></div>
<?php if($flash):?><div class="ref-alert" role="status"><?= $e($flash) ?></div><?php endif;?><?php if($error):?><div class="ref-alert error" role="alert"><?= $e($error) ?></div><?php endif;?>
<div class="ref-grid"><section class="ref-card"><h2>Find a user</h2><form class="ref-search" method="get" action="<?= $e($pageUrl) ?>"><input name="search" value="<?= $e($search) ?>" placeholder="Name, email or referral code" aria-label="Search users"><button class="ref-btn">Search</button></form>
<div class="ref-table-scroll"><table class="ref-table"><thead><tr><th>User</th><th>Referral code</th><th>Commission</th><th>Earned</th><th></th></tr></thead><tbody>
<?php foreach($users as $u):?><tr><td><?= $e(trim($u['sname'].' '.$u['oname'])) ?><small><?= $e($u['email']) ?></small></td><td><?= $e($u['referral_code']) ?></td><td><?= $u['rate_type']?$e($u['rate_type']==='percentage'?$u['rate_value'].'%':'NGN '.$u['rate_value']):'Not configured' ?><small><?= (int)($u['enabled']??0)===1?'Active':'Disabled' ?></small></td><td>NGN <?= number_format((float)$u['total_earnings'],2) ?></td><td><a class="ref-btn secondary" href="<?= $e($url(['search'=>$search,'user_id'=>$u['id']],'commission-settings')) ?>">Manage</a></td></tr><?php endforeach;?>
<?php if(!$users):?><tr><td colspan="5">No users match this search.</td></tr><?php endif;?></tbody></table></div>
<div style="margin-top:16px"><?php if($page>1):?><a href="<?= $e($url(array_merge($pageState,['page'=>$page-1]))) ?>">Previous</a><?php endif;?> <?php if(count($users)===50):?><a href="<?= $e($url(array_merge($pageState,['page'=>$page+1]))) ?>">Next</a><?php endif;?></div></section>
<section id="commission-settings" class="ref-card ref-settings <?= $chosen?'has-user':'' ?>"><h2>Commission settings</h2><?php if($chosen):?><p><strong><?= $e(trim($chosen['sname'].' '.$chosen['oname'])) ?></strong><br><?= $e($chosen['email']) ?><br><code><?= $e($chosen['referral_code']) ?></code></p>
<form method="post" action="<?= $e($url($pageState,'commission-settings')) ?>"><input type="hidden" name="csrf_token" value="<?= $e($_SESSION['referral_admin_csrf']) ?>"><input type="hidden" name="action" value="set_rate"><input type="hidden" name="user_id" value="<?= (int)$chosen['id'] ?>">
<label for="rate_type">Commission type</label><select id="rate_type" name="rate_type"><option value="fixed" <?= ($chosen['rate_type']??'fixed')==='fixed'?'selected':'' ?>>Fixed amount (NGN)</option><option value="percentage" <?= ($chosen['rate_type']??'')==='percentage'?'selected':'' ?>>Percentage (%)</option></select>
<label for="rate_value">Amount or percentage</label><input id="rate_value" name="rate_value" type="number" min="0" step="0.01" required value="<?= $e($chosen['rate_value']??'0.00') ?>">
<label><input name="enabled" type="checkbox" value="1" <?= (int)($chosen['enabled']??0)===1?'checked':'' ?>> Enable commission for this user</label>
<p class="ref-note">Earns only on successful data purchases (including Bardetech, SME, CG and Coupon), verification services, NIN slips and BVN slips. Airtime, bills and other services do not earn a commission. Existing earnings keep their recorded rate.</p><button class="ref-btn">Save commission</button></form>
<?php else:?><p class="ref-note">Search for a user and select Manage to configure a fixed amount or percentage for their referral code.</p><?php endif;?></section></div>
<section id="referral-earnings" class="ref-card"><h2><?= $chosen?'This user’s':'All' ?> referral earnings</h2><form method="post" action="<?= $e($url($pageState,'referral-earnings')) ?>" style="margin-bottom:18px"><input type="hidden" name="csrf_token" value="<?= $e($_SESSION['referral_admin_csrf']) ?>"><input type="hidden" name="action" value="reconcile"><button class="ref-btn secondary">Retry pending earnings</button></form>
<div class="ref-table-scroll"><table class="ref-table"><thead><tr><th>Purchase</th><th>Referrer / buyer</th><th>Purchase amount</th><th>Rate</th><th>Earning</th><th>Status</th><th>Manage</th></tr></thead><tbody>
<?php foreach($history['earnings'] as $r):?><tr><td><?= $e($r['product_name']) ?><small><?= $e($r['purchase_reference']) ?><br><?= $e($r['created_at']) ?></small></td><td><?= $e($r['referrer_email']) ?><small><?= $e($r['buyer_email']) ?></small></td><td>NGN <?= number_format((float)$r['purchase_amount'],2) ?></td><td><?= $e($r['rate_type']==='percentage'?$r['rate_value'].'%':'NGN '.$r['rate_value']) ?></td><td>NGN <?= number_format((float)$r['earn_amount'],2) ?></td><td><span class="ref-status <?= $e($r['status']) ?>"><?= $e($r['status']) ?></span></td><td>
<?php if($r['status']==='credited'):?><form class="ref-reverse" method="post" action="<?= $e($url($pageState,'referral-earnings')) ?>" onsubmit="return confirm('Reverse this earning and deduct its amount from the referrer wallet?')"><input type="hidden" name="csrf_token" value="<?= $e($_SESSION['referral_admin_csrf']) ?>"><input type="hidden" name="action" value="reverse"><input type="hidden" name="earning_id" value="<?= (int)$r['id'] ?>"><input name="reason" maxlength="255" required placeholder="Reason" aria-label="Reversal reason"><button class="ref-btn danger">Reverse</button></form><?php else:?><?= $e($r['note']) ?><?php endif;?></td></tr><?php endforeach;?>
<?php if(!$history['earnings']):?><tr><td colspan="7">No referral earnings recorded yet.</td></tr><?php endif;?></tbody></table></div>
<?php if($history['legacy_earnings']):?><h2 style="margin-top:28px">Historical earnings</h2><div class="ref-table-scroll"><table class="ref-table"><thead><tr><th>Reference</th><th>Referrer</th><th>Buyer</th><th>Amount</th><th>Date</th></tr></thead><tbody><?php foreach($history['legacy_earnings'] as $r):?><tr><td><?= $e($r['trans_id']) ?></td><td><?= $e($r['referal_email']) ?></td><td><?= $e($r['buyer_email']) ?></td><td>NGN <?= number_format((float)$r['earn_amount'],2) ?></td><td><?= $e($r['date_trans']) ?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
</section></main></div></div><?php require __DIR__.'/layout/footer.inc.php';require __DIR__.'/layout/footer-propt.inc.php';?></body></html>
