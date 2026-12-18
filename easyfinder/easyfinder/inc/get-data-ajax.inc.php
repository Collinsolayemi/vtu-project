<?php
require_once 'user_session.inc.php';
if(in_array(1,explode(',', $Auth->admin_role))){
if(isset($_POST['action']) && $_POST['action'] == 'disabled_data'){
	if($data = $AdminTask->Disabled_Data($_POST['table'],$_POST['id'])){
		echo $data;
	}
}
}

if(isset($_POST['action']) && $_POST['action'] == 'edit_School'){
	if($data = $AdminTask->update_edit_school($_POST['url'],$_POST['school_id'])){
		echo $data;
	}
}


if(isset($_POST['action']) && $_POST['action'] == 'edit_client'){
	if($data = $AdminTask->update_edit_partiner($_POST)){
		echo $data;
	}
}


if(isset($_POST['action']) && $_POST['action'] == 'fund_user_wallet'){
    try {
        $walletAdmin=adildata_web_wallet_admin();
        $walletAdmin->assertAdmin((int)$Auth->id);
        $csrf=$_POST['csrf_token']??'';
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!is_string($csrf)||$csrf===''||!hash_equals((string)($_SESSION['wallet_admin_csrf']??''),$csrf))throw new RuntimeException('Open Wallet management and reload the form before adjusting a wallet.',403);
        $email=$_POST['email']??'';
        if(!is_string($email))throw new RuntimeException('Select a valid user.',400);
        $lookup=\EduTech\DB\Conn::instance()->prepare('SELECT id FROM users_tbl WHERE email=? AND status=1 LIMIT 1');
        $lookup->execute([trim($email)]);$userId=(int)$lookup->fetchColumn();
        $walletAdmin->adjust((int)$Auth->id,$userId,'credit',$_POST['amount']??null,$_POST['reason']??null,$_POST['request_key']??$_POST['trans_id']??null);
        echo '1';
    } catch(Throwable $error) {
        $code=(int)$error->getCode();http_response_code($code>=400&&$code<=599?$code:503);
        echo $error instanceof RuntimeException&&!($error instanceof PDOException)?$error->getMessage():'Wallet storage is temporarily unavailable.';
    }
    exit;
}

if(isset($_POST['action']) && $_POST['action'] == 'edit_dsms_product'){
	if($data = $AdminTask->update_edit_dsms_product($_POST)){
		echo $data;
	}
}

if(isset($_POST['action']) && $_POST['action'] == 'edit_plan'){
	if($data = $AdminTask->update_plan($_POST)){
		echo $data;
	}
}

if(isset($_POST['action']) && $_POST['action'] == 'edit_plan_type'){
	if($data = $AdminTask->update_plan_type($_POST)){
		echo $data;
	}
}

if(isset($_POST['action']) && $_POST['action'] == 'change_provider'){
	if($data = $AdminTask->update_provider($_POST)){
		echo $data;
	}
}

if(isset($_POST['action']) && $_POST['action'] == 'add_provider'){
	echo $AdminTask->add_provider($_POST);
}


if(isset($_POST['action']) && $_POST['action'] == 'edit_sub'){
	if($data = $AdminTask->update_edit_subcription($_POST)){
		echo $data;
	}
}


if(isset($_POST['action']) && $_POST['action'] == 'edit_team'){
	if($data = $AdminTask->update_edit_team($_POST)){
		echo $data;
	}
}

if(isset($_POST['action']) && $_POST['action'] == 'edit_testimony'){
	if($data = $AdminTask->update_edit_testimony($_POST)){
		echo $data;
	}
}





if(isset($_POST['serviceID']) && !empty($_POST['verify_tv_card_num'])){

	if(isset($_POST['type'])){
		$type=$_POST['type'];
	}else{
		$type='';
	}

	if($data = $TopupController->VerifyTvSubscriptionSmartCard($_POST['verify_tv_card_num'],$_POST['serviceID'], $type)){
		$converted_array = ((array)$data->content);
		if (array_key_exists("error",$converted_array)){
		  echo '0';
		}else{
		echo json_encode($data);
			}
	}else{
	echo '0';
	}
}



