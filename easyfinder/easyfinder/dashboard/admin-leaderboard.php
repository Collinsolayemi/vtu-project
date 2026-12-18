<?php
require_once __DIR__.'/../inc/user_session.inc.php';
header('Cache-Control: no-store');
$manager=adildata_web_leaderboard_prizes();
try{$manager->assertAdmin((int)$Auth->id);[$metric,$period]=\Adildata\LeaderboardPrizes::scope($_GET);}
catch(Throwable $error){$code=(int)$error->getCode();http_response_code($code>=400&&$code<=599?$code:503);exit($error instanceof RuntimeException?$error->getMessage():'Leaderboard is temporarily unavailable.');}
$_SESSION['leaderboard_admin_csrf']??=bin2hex(random_bytes(24));
$e=fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$text=fn($value)=>is_string($value)?$value:'';
$date=$period==='all_time'?'':$text($_GET['date']??date('Y-m-d'));
$position=ctype_digit($text($_GET['position']??''))?max(1,min(100,(int)$_GET['position'])):1;
$pageUrl=rtrim(SITE_URL,'/').'/easyfinder/dashboard/admin-leaderboard.php';
$state=['metric'=>$metric,'period'=>$period,'date'=>$date];
$url=fn(array $params=[],string $fragment='')=>$pageUrl.'?'.http_build_query(array_merge($state,$params)).($fragment?'#'.$fragment:'');
$error='';$flash=$_SESSION['leaderboard_admin_flash']??'';unset($_SESSION['leaderboard_admin_flash']);
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    try{
        $csrf=$_POST['csrf_token']??'';
        if(!is_string($csrf)||$csrf===''||!hash_equals($_SESSION['leaderboard_admin_csrf'],$csrf))throw new RuntimeException('Please reload the page and try again.',403);
        $action=$_POST['action']??'';if(!in_array($action,['save','remove'],true))throw new RuntimeException('Invalid prize action.',400);
        $input=array_merge($_POST,['metric'=>$metric,'period'=>$period,'enabled'=>isset($_POST['enabled'])]);
        $manager->save((int)$Auth->id,$input,$action==='remove');
        $_SESSION['leaderboard_admin_flash']=$action==='remove'?'Prize removed.':'Prize saved. The API now returns the updated prize.';
        header('Location: '.$url(['position'=>$input['position']??1],'prize-editor'),true,303);exit;
    }catch(Throwable $exception){$code=(int)$exception->getCode();http_response_code($code>=400&&$code<=599?$code:503);$error=$exception instanceof RuntimeException?$exception->getMessage():'Leaderboard is temporarily unavailable.';}
}
$preview=null;$chosen=null;
try{
    $preview=\Adildata\Leaderboard::read(\EduTech\DB\Conn::instance(),['id'=>(int)$Auth->id,'sname'=>$Auth->sname??'','oname'=>$Auth->oname??''],array_filter($state,fn($value)=>$value!==''),false,true);
    foreach($preview['prizes'] as $prize)if($prize['position']===$position)$chosen=$prize;
}catch(Throwable $exception){$error=$exception instanceof RuntimeException?$exception->getMessage():'Leaderboard is temporarily unavailable.';}
$formType=$text($_POST['prize_type']??($chosen['type']??'cash'));
$formTitle=$text($_POST['title']??($chosen['title']??''));$formDescription=$text($_POST['description']??($chosen['description']??''));
$formAmount=$text($_POST['amount']??($chosen['amount_exact']??''));
$formPosition=is_string($_POST['position']??null)||is_int($_POST['position']??null)?$_POST['position']:$position;$formEnabled=$_SERVER['REQUEST_METHOD']==='POST'?isset($_POST['enabled']):($chosen['enabled']??true);
$metrics=['spending'=>'Successful purchase spending','purchases'=>'Successful purchase count','referrals'=>'Active referrals'];
$periods=['daily'=>'Daily','weekly'=>'Weekly','monthly'=>'Monthly','yearly'=>'Yearly','all_time'=>'All time'];
$auditLabel=function($json){if(!$json)return 'None';$prize=json_decode($json,true);if(!is_array($prize))return 'Unavailable';return ($prize['title']??'Prize').(!empty($prize['amount_formatted'])&&$prize['title']!==$prize['amount_formatted']?' · '.$prize['amount_formatted']:'').(empty($prize['enabled'])?' (disabled)':'');};
$PAGE_TITLE='Leaderboard prizes';$URL_NAME='admin-leaderboard';
?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<?php require __DIR__.'/layout/header-propt.inc.php';?><title>Leaderboard prizes | Adildata</title>
<style>
.prize-workspace{max-width:1440px}.prize-intro{margin-bottom:24px}.prize-intro h1{font-size:27px;color:#17382d;margin:0 0 8px}.prize-intro p{color:#60746b}.prize-card{min-width:0;scroll-margin-top:110px;background:white;border:1px solid #e0e9e3;border-radius:14px;padding:24px;margin-bottom:24px}.prize-card h2{font-size:18px;color:#234738;margin-bottom:18px}.prize-card p{overflow-wrap:anywhere}.prize-grid{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(300px,1fr);gap:24px}.prize-note{font-size:13px;color:#708279;line-height:1.7}
.prize-card label{display:block;color:#526b5e;margin:16px 0 7px}.prize-card input,.prize-card select,.prize-card textarea{width:100%;max-width:100%;min-width:0;box-sizing:border-box;border:1px solid #cfded4;border-radius:7px;padding:10px;background:white}.prize-card .bootstrap-select{width:100%!important;min-width:0!important}.prize-scope{display:grid;grid-template-columns:2fr 1fr 1fr auto;gap:12px;align-items:end}.prize-scope>div{min-width:0}.prize-scope label{margin-top:0}.prize-check{display:flex!important;gap:9px;align-items:center}.prize-check input{width:auto}
.prize-btn{display:inline-block;padding:10px 15px;border:0;border-radius:7px;background:#19704e;color:white;cursor:pointer}.prize-btn:hover{color:white;background:#125638}.prize-btn.secondary{background:#edf4ef;color:#27533c}.prize-btn.danger{background:#f9eeee;color:#a34040}.prize-table-scroll{overflow-x:auto;max-width:100%}.prize-table{width:100%;font-size:13px;border-collapse:collapse}.prize-table th,.prize-table td{padding:12px 10px;border-bottom:1px solid #edf1ee;vertical-align:top}.prize-table th{font-size:11px;text-transform:uppercase;color:#637a6d}.prize-table small{display:block;color:#708279;margin-top:4px}.prize-table .prize-btn{white-space:nowrap;font-size:12px;padding:7px 10px;margin-bottom:5px}.prize-table form{display:inline}.prize-alert{border-radius:8px;padding:14px;margin-bottom:18px;background:#e8f5ec;color:#185636}.prize-alert.error{background:#fff0ee;color:#a63d31}
@media(max-width:1000px){.prize-grid{grid-template-columns:minmax(0,1fr)}.prize-editor{order:-1}.prize-card{padding:18px}.prize-scope{grid-template-columns:repeat(2,minmax(0,1fr))}.prize-scope>div:first-child{grid-column:1/-1}}
</style></head><body><div id="main-wrapper" class="show"><?php require __DIR__.'/layout/header.inc.php';require __DIR__.'/layout/sidebar.inc.php';?>
<div class="content-body"><main class="container-fluid prize-workspace"><div class="prize-intro"><h1>Leaderboard prizes</h1><p>Set prizes by position and preview the users who qualify.</p></div>
<?php if($error):?><div class="prize-alert error" role="alert"><?= $e($error) ?></div><?php endif;?>
<section class="prize-card"><h2>Leaderboard settings</h2><form class="prize-scope" method="get" action="<?= $e($pageUrl) ?>">
<div><label for="leaderboard_metric">Metric</label><select id="leaderboard_metric" name="metric"><?php foreach($metrics as $value=>$label):?><option value="<?= $value ?>" <?= $metric===$value?'selected':'' ?>><?= $label ?></option><?php endforeach;?></select></div>
<div><label for="leaderboard_period">Period</label><select id="leaderboard_period" name="period"><?php foreach($periods as $value=>$label):?><option value="<?= $value ?>" <?= $period===$value?'selected':'' ?>><?= $label ?></option><?php endforeach;?></select></div>
<div><label for="preview_date">Preview date</label><input id="preview_date" name="date" type="date" value="<?= $e($date) ?>" <?= $period==='all_time'?'disabled':'' ?>></div><button class="prize-btn" type="submit">View leaderboard</button></form>
<p class="prize-note" style="margin:16px 0 0">Prizes are saved for the selected metric and period. The preview date selects which calendar period to view; it does not create a separate prize schedule.</p></section>
<div class="prize-grid"><section class="prize-card"><h2>Prizes by position</h2><p class="prize-note">Revision <?= (int)($preview['prize_revision']??0) ?> · Active prizes appear in the mobile API.</p>
<div class="prize-table-scroll"><table class="prize-table"><thead><tr><th>Position</th><th>Prize</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($preview['prizes']??[] as $prize):?><tr><td><?= $prize['position'] ?></td><td><?= $e($prize['title']) ?><?php if($prize['amount_formatted']):?><small><?= $e($prize['amount_formatted']) ?></small><?php endif;?><small><?= $e($prize['description']) ?></small></td><td><?= $prize['enabled']?'Active':'Disabled' ?></td><td><a class="prize-btn secondary" href="<?= $e($url(['position'=>$prize['position']],'prize-editor')) ?>">Edit prize</a><form method="post" action="<?= $e($url()) ?>"><input type="hidden" name="csrf_token" value="<?= $e($_SESSION['leaderboard_admin_csrf']) ?>"><input type="hidden" name="action" value="remove"><input type="hidden" name="position" value="<?= $prize['position'] ?>"><button class="prize-btn danger" type="submit">Remove</button></form></td></tr><?php endforeach;?>
<?php if(empty($preview['prizes'])):?><tr><td colspan="4">No prizes configured for this leaderboard yet.</td></tr><?php endif;?></tbody></table></div></section>
<section id="prize-editor" class="prize-card prize-editor"><h2>Add or update a prize</h2><?php if($flash):?><div class="prize-alert" role="status"><?= $e($flash) ?></div><?php endif;?>
<form method="post" action="<?= $e($url(['position'=>$position],'prize-editor')) ?>"><input type="hidden" name="csrf_token" value="<?= $e($_SESSION['leaderboard_admin_csrf']) ?>"><input type="hidden" name="action" value="save">
<label for="prize_position">Position</label><input id="prize_position" name="position" type="number" min="1" max="100" step="1" required value="<?= $e($text((string)$formPosition)) ?>">
<label for="prize_type">Prize type</label><select id="prize_type" name="prize_type"><option value="cash" <?= $formType==='cash'?'selected':'' ?>>Cash (NGN)</option><option value="item" <?= $formType==='item'?'selected':'' ?>>Item or other reward</option></select>
<div id="cash_prize_fields"><label for="prize_amount">Amount (NGN)</label><input id="prize_amount" name="amount" type="number" min="0.01" max="999999999999.99" step="0.01" inputmode="decimal" value="<?= $e($formAmount) ?>" <?= $formType==='cash'?'required':'' ?>></div>
<label for="prize_title">Prize title</label><input id="prize_title" name="title" maxlength="120" value="<?= $e($formTitle) ?>" placeholder="Optional for cash; required for an item">
<label for="prize_description">Description</label><textarea id="prize_description" name="description" maxlength="500" rows="2"><?= $e($formDescription) ?></textarea>
<label class="prize-check"><input type="checkbox" name="enabled" value="1" <?= $formEnabled?'checked':'' ?>> Enable this prize</label>
<p class="prize-note">Saving updates the backend prize immediately. Cash prizes can be credited through Wallet management.</p><button class="prize-btn" type="submit">Save prize</button>
</form></section></div>
<section class="prize-card"><h2>Winner preview</h2>
<?php if($preview):?><p class="prize-note"><?= $e($preview['metric_label']) ?> · <?= $e($periods[$period]) ?> · <?= (int)$preview['total_participants'] ?> qualified users<br><?= $e($preview['winners_status']==='closed_period'?'Closed period · ranked from recorded successful activity.':'Provisional winners · positions can change while the period is active.') ?><br>Positions sort by score, then user ID for equal scores. Preview as of <?= $e($preview['as_of']) ?>.</p><?php endif;?>
<div class="prize-table-scroll"><table id="leaderboard-winners" class="prize-table"><thead><tr><th>Position</th><th>User</th><th>Score</th><th>Prize</th><th>Action</th></tr></thead><tbody>
<?php foreach($preview['winners']??[] as $winner):?><tr data-user-id="<?= $winner['user_id'] ?>" data-position="<?= $winner['position'] ?>"><td><?= $winner['position'] ?></td><td><?= $e($winner['display_name']) ?><small>User #<?= $winner['user_id'] ?></small></td><td><?= $e($winner['score_formatted']) ?></td><td><?= $e($winner['prize']['title']) ?><?php if($winner['prize']['amount_formatted']):?><small><?= $e($winner['prize']['amount_formatted']) ?></small><?php endif;?></td><td><a class="prize-btn secondary" href="<?= $e(rtrim(SITE_URL,'/').'/easyfinder/dashboard/admin-wallets.php?user_id='.$winner['user_id']) ?>">View user wallet</a></td></tr><?php endforeach;?>
<?php if(empty($preview['winners'])):?><tr><td colspan="5">No qualified users currently match an active prize position.</td></tr><?php endif;?></tbody></table></div></section>
<section class="prize-card"><h2>Recent prize changes</h2><div class="prize-table-scroll"><table class="prize-table"><thead><tr><th>Date (UTC)</th><th>Position</th><th>Administrator</th><th>Previous prize</th><th>Updated prize</th></tr></thead><tbody>
<?php foreach($preview['audit']??[] as $change):?><tr><td><?= $e($change['created_at']) ?></td><td><?= (int)$change['position'] ?></td><td><?= $e($change['actor_email']?:'User #'.$change['actor_id']) ?></td><td><?= $e($auditLabel($change['previous_json'])) ?></td><td><?= $e($change['action']==='remove'?'Removed':$auditLabel($change['new_json'])) ?></td></tr><?php endforeach;?>
<?php if(empty($preview['audit'])):?><tr><td colspan="5">No prize changes recorded for this leaderboard.</td></tr><?php endif;?></tbody></table></div></section>
</main></div></div><?php require __DIR__.'/layout/footer.inc.php';require __DIR__.'/layout/footer-propt.inc.php';?>
<script>
(function(){
 var type=document.getElementById('prize_type'),amount=document.getElementById('prize_amount'),title=document.getElementById('prize_title');
 function updatePrizeType(){var cash=type.value==='cash';document.getElementById('cash_prize_fields').hidden=!cash;amount.required=cash;title.required=!cash;}
 type.addEventListener('change',updatePrizeType);updatePrizeType();
 var period=document.getElementById('leaderboard_period'),date=document.getElementById('preview_date');period.addEventListener('change',function(){date.disabled=period.value==='all_time';});
})();
</script></body></html>
