<?php

 

require_once '../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/restored-dashboard.inc.php';
adildata_restored_dashboard($Auth);

if (isset($_POST['submitcac'])) {
    adildata_restored_check_post();
    require_once __DIR__ . '/../inc/restored-cac.inc.php';
    $fields = ['proposed_name_1','proposed_name_2','classification','nature_of_company','company_address','proprietor_1_name','proprietor_1_address','proprietor_1_phone','proprietor_1_email','proprietor_1_nin','proprietor_2_name','proprietor_2_address','proprietor_2_phone','proprietor_2_email','proprietor_2_nin'];
    try {
        $application = [];
        foreach ($fields as $field) {
            $value = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
            if (($value === '' && $field !== 'proposed_name_2') || strlen($value) > 2000
                || (str_ends_with($field,'_email') && !filter_var($value,FILTER_VALIDATE_EMAIL))
                || (str_ends_with($field,'_phone') && !preg_match('/^\d{7,20}$/D',$value))
                || (str_ends_with($field,'_nin') && !preg_match('/^\d{11}$/D',$value))) {
                throw new RuntimeException('Check the application field ' . str_replace('_',' ',$field) . '.',400);
            }
            $application[$field] = $value;
        }
        if (!in_array($application['classification'],['private','public','partnership','joint_venture','limited_liability'],true)) throw new RuntimeException('Select a valid company classification.',400);
        $formToken = $_POST['application_key'] ?? '';
        $savedApplications = &$_SESSION['cac_saved_' . 'company'];
        $savedApplications ??= [];
        if (!is_string($formToken) || !preg_match('/^[a-f0-9]{32}$/D',$formToken)) throw new RuntimeException('Reload the application form and try again.',400);
        if (!isset($savedApplications[$formToken])) {
            adildata_cac_submit($Auth,$AdminTask,$application,true,COMPANY_CAC_PRICE);
            $savedApplications[$formToken] = true;
            $savedApplications = array_slice($savedApplications,-50,null,true);
        }
        $success[] = 'CAC application submitted successfully.';
    } catch (Throwable $error) {
        $errors[] = adildata_restored_error($error,'The CAC application could not be submitted.');
    }
}

$PAGE_TITLE = 'Submit Company CAC Request';
$URL_NAME = 'dashboard/submit-cac-company';
require_once("../inc/accessbility_controller.inc.php");
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once 'layout/header-propt.inc.php'; ?>
    <title><?= $PAGE_TITLE . " | " . SITE_TITLE ?> </title>
</head>

<body>
    <?php require_once 'layout/preloader.inc.php'; ?>

    <div id="main-wrapper">
        <?php require_once 'layout/header.inc.php'; ?>
        <?php require_once 'layout/sidebar.inc.php'; ?>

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
                            <li class="breadcrumb-item active"><a href="javascript:void(0)"><?= $PAGE_TITLE ?></a></li>
                        </ol>
                    </div>
                </div>

                <div class="row">
                    <div class="col-lg-12">
                        <div class="card">
                            <div class="card-body">
                                <?php
                                if (!empty($errors)) {
                                    echo '<div class="alert alert-danger">';
                                    foreach ($errors as $error) {
                                        echo "<p>$error</p>";
                                    }
                                    echo '</div>';
                                }

                                if (!empty($success)) {
                                    echo '<div class="alert alert-success">';
                                    foreach ($success as $message) {
                                        echo "<p>$message</p>";
                                    }
                                    echo '</div>';
                                }
                                ?>
                                <div class="alert alert-warning">
                                    <p>This Company Registration will cost you ₦<?= COMPANY_CAC_PRICE ?>.</p>
                                </div>
                                <div class="basic-form">
                                    <form method="POST" class="form-valide-with-icon" enctype="multipart/form-data">
        <?php adildata_restored_form_token(); ?>
        <input type="hidden" name="application_key" value="<?= bin2hex(random_bytes(16)) ?>">
                                        <h5>Company Details</h5>
                                        <div class="form-group">
                                            <label><strong>Proposed Name Option 1*</strong></label>
                                            <input type="text" name="proposed_name_1" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proposed Name Option 2*</strong></label>
                                            <input type="text" name="proposed_name_2" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Classification*</strong></label>
                                            <select class="form-control" name="classification" required>
                                                <option value="">Select Classification</option>
                                                <option value="private">Private</option>
                                                <option value="public">Public</option>
                                                <option value="partnership">Partnership</option>
                                                <option value="joint_venture">Joint Venture</option>
                                                <option value="limited_liability">Limited Liability</option>
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Nature of the Company*</strong></label>
                                            <input type="text" name="nature_of_company" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Company Address*</strong></label>
                                            <textarea name="company_address" class="form-control" rows="4" required=""></textarea>
                                        </div>

                                        <h5>Proprietor 1 Details</h5>
                                        <div class="form-group">
                                            <label><strong>Proprietor Name*</strong></label>
                                            <input type="text" name="proprietor_1_name" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Address*</strong></label>
                                            <textarea name="proprietor_1_address" class="form-control" rows="4" required=""></textarea>
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Phone Number*</strong></label>
                                            <input type="text" name="proprietor_1_phone" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Email*</strong></label>
                                            <input type="email" name="proprietor_1_email" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Passport*</strong></label>
                                            <input type="file" name="proprietor_1_passport" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Signature*</strong></label>
                                            <input type="file" name="proprietor_1_signature" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor NIN*</strong></label>
                                            <input type="text" name="proprietor_1_nin" class="form-control" required="">
                                        </div>

                                        <h5>Proprietor 2 Details</h5>
                                        <div class="form-group">
                                            <label><strong>Proprietor Name*</strong></label>
                                            <input type="text" name="proprietor_2_name" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Address*</strong></label>
                                            <textarea name="proprietor_2_address" class="form-control" rows="4" required=""></textarea>
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Phone Number*</strong></label>
                                            <input type="text" name="proprietor_2_phone" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Email*</strong></label>
                                            <input type="email" name="proprietor_2_email" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Passport*</strong></label>
                                            <input type="file" name="proprietor_2_passport" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor Signature*</strong></label>
                                            <input type="file" name="proprietor_2_signature" class="form-control" required="">
                                        </div>
                                        <div class="form-group">
                                            <label><strong>Proprietor NIN*</strong></label>
                                            <input type="text" name="proprietor_2_nin" class="form-control" required="">
                                        </div>

                                        <button type="submit" name="submitcac" class="btn btn-primary">Submit CAC Request</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

	<?php
    require_once 'layout/footer.inc.php';
    require_once 'layout/footer-propt.inc.php';
   ?>
</body>

</html>
