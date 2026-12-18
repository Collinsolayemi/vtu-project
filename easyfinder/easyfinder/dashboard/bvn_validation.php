<?php
require_once '../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/bvn-slips.inc.php';
header('Cache-Control: private, no-store');

$PAGE_TITLE   = 'BVN Validation';
$URL_NAME     = 'bvn_validation';
$bvnHistory = [];
$bvnAvailable = true;
try {
    foreach (adildata_web_bvn_history($Auth) as $row) {
        $bvnHistory[] = [
            'type' => $row['service'] === 'bvn_advanced' ? 'Advanced BVN Slip' : 'Basic BVN Slip',
            'amount' => $row['amount'], 'created_at' => $row['created_at'], 'query' => 'verification_id=' . (int) $row['id'],
        ];
    }
} catch (Throwable $error) {
    $bvnAvailable = false;
}
foreach ($VerificationController->Get_All_Verifications_By_Type(userEmail: $Auth->email) as $row) {
    if (in_array($row->type, ['Basic BVN Slip','Advanced BVN Slip'], true)) {
        $bvnHistory[] = [
            'type' => $row->type, 'amount' => $row->amount, 'created_at' => $row->created_at, 'query' => 'id=' . (int) $row->id,
        ];
    }
}
usort($bvnHistory, static fn($a,$b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
$escapeBvn = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
// require_once "../inc/accessbility_controller.inc.php";
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php
    require_once 'layout/header-propt.inc.php';
    ?>

    <title><?= $PAGE_TITLE . " | " . SITE_TITLE ?> </title>
    <style>
        /* @page {
            size: A4;
            margin: 0; 
        } */
        @media print {
            body * {
                visibility: hidden;
            }

            .no-print {
                display: none;
            }
            #main-wrapper {
                padding: 0;
                margin: 0;
                border: none;
            }

            #print-section,
            #print-section * {
                visibility: visible;
            }

            #print-section {
                position: absolute;
                left: 0;
                top: 0;
                display: block;
            }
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
            <?php include('layout/minor-top-navbar.inc.php'); ?>
            <div class="container-fluid">
                <div class="row page-titles mx-0">
                    <div class="col-sm-6 p-md-0">
                        <div class="welcome-text">
                            <h4 style="color: #003366; font-size: 20px"><?= $PAGE_TITLE ?></h4>

                        </div>
                    </div>
                    <div class="col-sm-6 p-md-0 justify-content-sm-end mt-2 mt-sm-0 d-flex">
                        <ol class="breadcrumb">
                            <li class="breadcrumb-item"><a href="javascript:void(0)"><?= SITE_TITLE ?></a></li>
                            <li class="breadcrumb-item"><a href="./verifications">Verifications</a></li>
                            <li class="breadcrumb-item active"><a href="javascript:void(0)"><?= $PAGE_TITLE ?></a></li>
                        </ol>
                    </div>
                </div>






                <div id="result"></div>
                <!-- row -->
                <div class="row">

                    <div class="col-xl-4 col-lg-6 col-xxl-4 col-sm-6">
                        <div class="card text-white verification-card shadow py-4">
                            <button data-toggle="modal" data-target="#BVNModal">
                                <div class="d-flex align-items-center">
                                    <img src="./images/verification/basic_bvn.png" class="validation-image mr-2" alt="">
                                    <div>
                                        <h5 class="text-white">Basic BVN Slip</h5>
                                        <p class="fs-14" style="color: #7e7e7e">
                                            You'll be charge <span class="badge badge-warning p-1">
                                                ₦ 0
                                            </span> if No record found.
                                        </p>
                                        <div>
                                            <span class="font-weight-bold">Price: </span>
                                            <span class="badge badge-danger p-1"> ₦ <?= BVN_VERIFICATION_PRICE ?></span>
                                        </div>
                                    </div>
                                </div>
                            </button>
                        </div>
                    </div>

                    <div class="col-xl-4 col-lg-6 col-xxl-4 col-sm-6">
                        <div class="card text-white verification-card shadow py-4">
                            <button data-toggle="modal" data-target="#ABVNModal">
                                <div class="d-flex align-items-center">
                                    <img src="./images/verification/bvn_slip.png" class="validation-image mr-2" alt="">
                                    <div>
                                        <h5 class="text-white">Advance BVN Slip</h5>
                                        <p class="fs-14" style="color: #7e7e7e">
                                            You'll be charge <span class="badge badge-warning p-1">
                                                ₦ 0
                                            </span> if No record found.
                                        </p>
                                        <div>
                                            <span class="font-weight-bold">Price: </span>
                                            <span class="badge badge-danger p-1"> ₦ <?= BVN_ADVANCE_VERIFICATION_PRICE ?></span>
                                        </div>
                                    </div>
                                </div>
                            </button>
                        </div>
                    </div>

                </div>


                <div class="row">
                    <div class="col-12">
                        <div class="card shadow">
                            <div class="card-header">
                                <h4 class="card-title fs-16">Recent BVN slips</h4>
                            </div>
                            <div class="card-body">
                                <?php if (!$bvnAvailable) { ?><p class="alert alert-warning">New BVN lookups are temporarily unavailable.</p><?php } ?>
                                <div class="table-responsive">
                                    <table id="example" class="display">
                                    <thead>
                                            <tr>
                                                <th>#</th>
                                                <th>Service Type</th>
                                                <th>Amount</th>
                                                <th>Date</th>
                                                <th>Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($bvnHistory as $index => $row) { ?>
                                                    <tr>
                                                        <td><?= $index + 1 ?></td>
                                                        <td><?= $escapeBvn($row['type']) ?></td>
                                                        <td>₦ <?= $escapeBvn($row['amount']) ?></td>
                                                        <td><?= $escapeBvn($row['created_at']) ?></td>
                                                        <td>
                                                            <a class="btn btn-info" href="slip/bvn.php?<?= $escapeBvn($row['query']) ?>">Preview</a>
                                                            <a class="btn btn-outline-info" href="slip/bvn_pdf.php?<?= $escapeBvn($row['query']) ?>">Download</a>
                                                        </td>
                                                    </tr>
                                            <?php } ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>


                <!-- Modals -->
                <div class="modal fade" id="BVNModal">
                    <div class="modal-dialog modal-dialog-centered" role="document">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title">BVN Slip > BVN Verification V2</h5>
                                <button type="button" class="close" data-dismiss="modal"><span>&times;</span>
                                </button>
                            </div>
                            <div class="modal-body">
                                <div class="basic-form">
                                    <form data-bvn-action="validate_bvn">
                                        <input type="hidden" name="csrf_token" value="<?= $escapeBvn($_SESSION['nin_csrf'] ?? '') ?>">
                                        <div class="form-row">
                                            <div class="form-group col-md-12">
                                                <label for="bvn">BVN</label>
                                                <input type="text" inputmode="numeric" class="form-control" pattern="[0-9]{11}" maxlength="11" id="bvn" name="bvn" required>
                                                <label for="bvn-pin" class="mt-3">Transaction PIN</label>
                                                <input type="password" inputmode="numeric" class="form-control" pattern="[0-9]{4}" maxlength="4" id="bvn-pin" name="pin" required>
                                            </div>
                                        </div>

                                        <p role="status" class="bvn-feedback"></p>
                                        <button type="submit" class="btn btn-success w-100" <?= $bvnAvailable ? '' : 'disabled' ?>>
                                            Verify <span class="badge badge-danger p-1">₦ <?= BVN_VERIFICATION_PRICE ?></span>
                                        </button>
                                        <a href="#" class="fs-12 mt-1">
                                            <i class="ti-help-alt mr-1"></i> Help?
                                        </a>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal fade" id="ABVNModal">
                    <div class="modal-dialog modal-dialog-centered" role="document">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title">Advanced BVN Slip</h5>
                                <button type="button" class="close" data-dismiss="modal"><span>&times;</span>
                                </button>
                            </div>
                            <div class="modal-body">
                                <div class="basic-form">
                                    <form data-bvn-action="advance_validate_bvn">
                                        <input type="hidden" name="csrf_token" value="<?= $escapeBvn($_SESSION['nin_csrf'] ?? '') ?>">
                                        <div class="form-row">
                                            <div class="form-group col-md-12">
                                                <label for="advance_bvn">BVN</label>
                                                <input type="text" inputmode="numeric" class="form-control" pattern="[0-9]{11}" maxlength="11" id="advance_bvn" name="bvn" required>
                                                <label for="advanced-bvn-pin" class="mt-3">Transaction PIN</label>
                                                <input type="password" inputmode="numeric" class="form-control" pattern="[0-9]{4}" maxlength="4" id="advanced-bvn-pin" name="pin" required>
                                            </div>
                                        </div>

                                        <p role="status" class="bvn-feedback"></p>
                                        <button type="submit" class="btn btn-success w-100" <?= $bvnAvailable ? '' : 'disabled' ?>>
                                            Verify <span class="badge badge-danger p-1">₦ <?= BVN_ADVANCE_VERIFICATION_PRICE ?></span>
                                        </button>
                                        <a href="#" class="fs-12 mt-1">
                                            <i class="ti-help-alt mr-1"></i> Help?
                                        </a>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <!--**********************************
            Content body end
        ***********************************-->
        <?php
        require_once 'layout/footer.inc.php';
        ?>
    </div>

    <div id="print-section"></div>

    <?php
    require_once 'layout/footer-propt.inc.php';
    ?>

    <script src="./js/dashboard/bvn-slips.js?v=1" defer></script>
</body>

</html>
