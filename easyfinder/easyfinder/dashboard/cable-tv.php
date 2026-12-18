<?php
require_once __DIR__ . '/../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/restored-dashboard.inc.php';
require_once __DIR__ . '/../inc/restored-cable.inc.php';
adildata_restored_dashboard($Auth);
$PAGE_TITLE = 'Cable TV Subscription';
$URL_NAME = 'dashboard/cable-tv';
$CABLES = ['dstv'=>'DSTV','gotv'=>'GOTV','startimes'=>'Startimes','showmax'=>'ShowMax'];
$selected = $_GET['type'] ?? '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    adildata_restored_check_post();
    header('Content-Type: application/json; charset=utf-8');
    try {
        $input = json_decode(file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
        $service = $input['id'] ?? null;
        if (!is_string($service) || !isset($CABLES[$service])) throw new RuntimeException('Select a cable TV service.',400);
        if (($input['pay'] ?? false) === true) {
            $result = adildata_cable_purchase($Auth,$service,$input);
        } elseif (($input['verify'] ?? false) === true && $service !== 'showmax') {
            $number = $input['iuc_number'] ?? '';
            if (!is_string($number) || !preg_match('/^[0-9]{6,16}$/D',$number)) throw new RuntimeException('Enter a valid IUC number.',400);
            $reply = adildata_cable_provider('merchant-verify',['billersCode'=>$number,'serviceID'=>$service]);
            $name = $reply['content']['Customer_Name'] ?? '';
            if (\Adildata\VtpassClient::code($reply) !== '000' || !is_string($name) || trim($name) === '' || !empty($reply['content']['error'])) {
                throw new RuntimeException('The IUC number could not be verified.',422);
            }
            $result = ['status'=>'success','data'=>['name'=>$name]];
        } elseif (($input['variation'] ?? false) === true) {
            $result = ['status'=>'success','data'=>array_values(adildata_cable_plans($service))];
        } else {
            throw new RuntimeException('Select a valid cable TV action.',400);
        }
        echo json_encode($result,JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        $status = (int) $error->getCode();
        http_response_code($status>=400 && $status<=599 ? $status : 503);
        echo json_encode(['status'=>'failed','msg'=>adildata_restored_error($error,'Cable TV is temporarily unavailable.')]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once 'layout/header-propt.inc.php'; ?>

    <title><?= $PAGE_TITLE . ' | ' . SITE_TITLE ?> </title>
    <style type="text/css">
        table {
            width: 100%
        }

        #table th,
        #table td {
            border: none;
            padding: 7px;
        }
    </style>
</head>

<body>

    <?php require_once 'layout/preloader.inc.php'; ?>

    <!--**********************************
        Main wrapper start
    ***********************************-->
    <div id="main-wrapper">


        <?php
        require_once 'layout/header.inc.php';
        require_once 'layout/sidebar.inc.php';
        ?>


        <!--**********************************
            Content body start
        ***********************************-->
        <div class="content-body">
            <?php include 'layout/minor-top-navbar.inc.php'; ?>
            <div class="container-fluid">
                <div class="row page-titles mx-0">
                    <div class="col-sm-6 p-md-0">
                        <div class="welcome-text">
                            <h4 style="color: #003366; font-size: 20px"><?= $PAGE_TITLE ?></h4>

                        </div>
                    </div>
                    <div class="col-sm-6 p-md-0 justify-content-sm-end mt-2 mt-sm-0 d-flex">
                        <ol class="breadcrumb">
                            <li class="breadcrumb-item"><a href="javascript:void(0)"><?= SITE_TITLE ?> </a></li>
                            <li class="breadcrumb-item active"><a href="javascript:void(0)"><?= $PAGE_TITLE ?></a></li>
                        </ol>
                    </div>
                </div>

                <div class="row ">
                    <div class="col-12">
                        <div class="card  text-white bg-secondary">

                        <div class="card-header">
                            <h4 class="card-title text-white"><?= $PAGE_TITLE; ?></h4>
                        </div>
                        <div class="card-body">
                              <div class="form-group">
                                    <label class="text-label">Cable Type : </label>
                                    <div class="input-group">
                                    	<select onchange="getVariations()" name="cable_type" id="cable_type" required="">
                                    		<?php foreach ($CABLES as $key => $cable):?>
                                    		<option value="<?= $key; ?>" <?= $key===$selected?'selected':'' ?>><?= $cable; ?></option>
                                    	<?php endforeach; ?>
                                    	</select>
                                    </div>
                                </div>
                                <div class="form-group d-none">
                                    <label class="text-label">Choose Plan : </label>
                                    <div id="cable-plans" class="input-group">
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label id="iuc_number_label" class="text-label">IUC Number : </label>
                                    <div class="input-group">
                                        <input onchange="toggleBtns()" type="text" inputmode="numeric" name="iuc_number" id="iuc_number" required="" class=""
                                            autocomplete="off" placeholder="Eg: 0011223344">
                                    </div>
                                    <div class="mt-1"><small id="iuc_details" role="status"></small></div>
                                </div>

                                <button id="verify_iuc" onclick="verifyIUC(this)" class="btn action-btns btn-danger">Verify IUC</button>
                                <button id="pay_now" onclick="payNow(this)" class="btn action-btns btn-success d-none">Pay Now</button>

                        </div>

                        </div>
                    </div>

                </div>








            </div>
        </div>
        <!--**********************************
            Content body end
        ***********************************-->

    </div>
    <!-- Modal -->
    <div class="modal fade" id="exampleModalpopover">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Authentication PIN</h5>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label class="mb-1"><strong>Enter Your PIN : </strong></label>
                        <div class="input-group">
                            <input type="password" name="pin" id="pin" value="" required="" class="form-control" autocomplete="off">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-danger light" data-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary" onclick="processPay()" id="confirm-cable">Continue</button>
                </div>

            </div>
        </div>


    </div>
    <?php
    require_once 'layout/footer.inc.php';
    require_once 'layout/footer-propt.inc.php';
    ?>



    <script>
        const csrf = <?= json_encode(adildata_restored_csrf()) ?>;
        let reference = <?= json_encode(adildata_cable_reference()) ?>;
        let pendingCheckout;
        const providerField = document.getElementById('cable_type');
        const numberField = document.getElementById('iuc_number');
        const details = document.getElementById('iuc_details');
        const plans = document.getElementById('cable-plans');
        async function request(input) {
            const r = await fetch('cable-tv.php', {method:'POST',
                headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
                body:JSON.stringify(input)});
            return r.json();
        }
        function toggleBtns(verified = false) {
            const showmax = providerField.value === 'showmax';
            document.getElementById('verify_iuc').classList.toggle('d-none',showmax||verified);
            document.getElementById('pay_now').classList.toggle('d-none',!showmax&&!verified);
            document.getElementById('iuc_number_label').textContent = showmax?'Phone Number':'IUC Number';
        }
        async function getVariations() {
            const service = providerField.value;
            plans.replaceChildren();
            details.textContent = '';
            toggleBtns();
            try {
                const result = await request({variation:true,id:service});
                if (providerField.value!==service) return;
                if (result.status!=='success') {
                    details.textContent = result.msg || 'Plans are unavailable.';
                    return;
                }
                const select = document.createElement('select');
                select.id = 'cable_plans';
                select.className = 'form-control';
                for (const plan of result.data) select.add(new Option(plan.name + ' (NGN ' + plan.amount + ')',plan.id+'{BRK}'+plan.amount));
                plans.replaceChildren(select);
                plans.parentNode.classList.remove('d-none');
            } catch {
                details.textContent = 'Plans are temporarily unavailable.';
            }
        }
        async function verifyIUC() {
            try {
                const service = providerField.value;
                const number = numberField.value;
                const result = await request({verify:true,id:service,iuc_number:number});
                if (providerField.value!==service || numberField.value!==number) return;
                details.textContent = result.status==='success' ? result.data.name : result.msg;
                toggleBtns(result.status==='success');
            } catch {
                details.textContent = 'Account verification is temporarily unavailable.';
            }
        }
        function payNow() {
            if (!document.getElementById('cable_plans')?.value || !numberField.value) {
                details.textContent = 'Select a plan and enter the account number.';
                return;
            }
            $('#exampleModalpopover').modal('show');
        }
        async function processPay() {
            const pin = document.getElementById('pin');
            if (!/^\d{4}$/.test(pin.value)) return;
            const [plan,amount] = document.getElementById('cable_plans').value.split('{BRK}');
            pendingCheckout ||= {pay:true,id:providerField.value,plan,amount,number:numberField.value,reference};
            const button = document.getElementById('confirm-cable');
            button.disabled = true;
            try {
                const result = await request({...pendingCheckout,pin:pin.value});
                if (result.next_reference) reference = result.next_reference;
                if (result.status==='pending') {
                    providerField.disabled = numberField.disabled = document.getElementById('cable_plans').disabled = true;
                    document.getElementById('pay_now').textContent = 'Check payment';
                    toggleBtns(true);
                } else {
                    pendingCheckout = null;
                    providerField.disabled = numberField.disabled = document.getElementById('cable_plans').disabled = false;
                    document.getElementById('pay_now').textContent = 'Pay Now';
                }
                details.textContent = result.msg || 'Check the wallet history for the current status.';
            } catch {
                details.textContent = 'Connection interrupted. Use the same reference to check your payment.';
            } finally {
                pin.value = '';
                button.disabled = false;
                $('#exampleModalpopover').modal('hide');
            }
        }
        $(getVariations);
    </script>




</body>

</html>
