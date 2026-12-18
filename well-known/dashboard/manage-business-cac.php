<?php
 

require_once '../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/restored-dashboard.inc.php';
adildata_restored_dashboard($Auth, true);

$PAGE_TITLE   = 'Manage Business CAC Requests';
$URL_NAME     = 'dashboard/manage-business-cac';
require_once("../inc/accessbility_controller.inc.php"); 
$updated = false;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    adildata_restored_check_post();
    require_once __DIR__ . '/../inc/restored-cac.inc.php';
    try {
        adildata_cac_update($AdminTask, false);
        $success[] = 'CAC status updated successfully!';
    } catch (Throwable $error) {
        $errors[] = adildata_restored_error($error,'The CAC request could not be updated.');
    }
}

?>


<!DOCTYPE html>
<html lang="en">
<head>
   <?php
   require_once 'layout/header-propt.inc.php';
   ?>
   <title><?= $PAGE_TITLE . " | " . SITE_TITLE ?> </title>
   <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>

</head>
<body>
   <?php require_once 'layout/preloader.inc.php'; ?>
   <div id="main-wrapper">
      <?php
      require_once 'layout/header.inc.php';
      require_once 'layout/sidebar.inc.php';
      ?>
      <div class="content-body">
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
               <div class="col-12">
                  <div class="card">
                     <div class="card-header">
                        <h4 class="card-title"><?= $PAGE_TITLE ?></h4>
                     </div>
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
                        <div class="table-responsive">
                           <table id="example5" class="display" style="min-width: 845px">
                              <thead>
                                 <tr>
                                    <th>Id</th>
                                    <th>Full Name</th>
                                    <th>Email</th>
                                    <th>Business Name</th>
                                    <th>Status</th>
                                    <th>Date Submitted</th>
                                    
                                    <th>Action</th>
                                 </tr>
                              </thead>
                              <tbody>
                                 <?php
                                 function getStatusLabel($status) {
                                    switch ($status) {
                                       case 0:
                                          return 'Declined';
                                       case 1:
                                          return 'Submitted';
                                       case 2:
                                          return 'Processing';
                                       case 3:
                                          return 'Completed';
                                       default:
                                          return 'Unknown';
                                    }
                                 }
                                 $sn = 0;
                                 $CACRequest = $AdminTask->Get_All_CAC_Requests();
                                 if (!empty($CACRequest)) {
                                    foreach ($CACRequest as $request) {
                                       $sn++;
                                 ?>
                                       <tr>
                                          <td><?= $sn ?></td>
                                          <td><?= $request->sname ?></td>
                                          <td><?= $request->email ?></td>
                                          <td><?= $request->proposed_name_1 ?></td>
                                          <td><?php echo getStatusLabel($request->status); ?></td>
                                          <td><?= $request->date_submitted ?></td>
                                          
                                          <td>
                                             <div class="dropdown ml-auto text-right">
                                                <div class="btn-link" data-toggle="dropdown">
                                                   <svg width="24px" height="24px" viewBox="0 0 24 24" version="1.1">
                                                      <g stroke="none" stroke-width="1" fill="none" fill-rule="evenodd">
                                                         <rect x="0" y="0" width="24" height="24"></rect>
                                                         <circle fill="#000000" cx="5" cy="12" r="2"></circle>
                                                         <circle fill="#000000" cx="12" cy="12" r="2"></circle>
                                                         <circle fill="#000000" cx="19" cy="12" r="2"></circle>
                                                      </g>
                                                   </svg>
                                                </div>
                                                <div class="dropdown-menu dropdown-menu-right">
                                                   <?php
                                                   if (in_array(1, explode(',', $Auth->admin_role))) {
                                                   ?>
                                                      <a class="dropdown-item" data-toggle="modal" data-target="#modal-default_<?= $request->id ?>">View CAC Info</a>
                                                   <?php
                                                   }
                                                   ?>
                                                </div>
                                             </div>
                                          </td>
                                       </tr>

                                       <!-- Modal for Viewing and Changing CAC Info -->
                                      <!-- Modal for Viewing and Changing CAC Info -->
<div class="modal fade" id="modal-default_<?= $request->id ?>">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title">Manage: <?= $request->sname ?> CAC Request</h4>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="request_id" value="<?= $request->id ?>">

                <div class="form-group">
                    <label>Email:</label>
                    <input class="form-control" type="text" value="<?= $request->email ?>" readonly>
                </div>

                <div class="form-group">
                    <label>Name:</label>
                    <input class="form-control" type="text" value="<?= $request->sname ?>" readonly>
                </div>

                <div class="form-group">
                    <label>Proposed Name 1:</label>
                    <input class="form-control" type="text" value="<?= $request->proposed_name_1 ?>" readonly>
                </div>

                <div class="form-group">
                    <label>Proposed Name 2:</label>
                    <input class="form-control" type="text" value="<?= $request->proposed_name_2 ?>" readonly>
                </div>

                <div class="form-group">
                    <label>Proprietor Phone:</label>
                    <input class="form-control" type="text" value="<?= $request->proprietor_phone ?>" readonly>
                </div>

                <div class="form-group">
                    <label>Proprietor Email:</label>
                    <input class="form-control" type="text" value="<?= $request->proprietor_email ?>" readonly>
                </div>

                <div class="form-group">
                    <label>Business Address:</label>
                    <input class="form-control" type="text" value="<?= $request->business_address ?>" readonly>
                </div>

                <div class="form-group">
                    <label>Nature of Business:</label>
                    <input class="form-control" type="text" value="<?= $request->nature_of_business ?>" readonly>
                </div>

                <div class="form-group">
                    <label>Proprietor Address:</label>
                    <input class="form-control" type="text" value="<?= $request->proprietor_address ?>" readonly>
                </div>

                <div class="form-group">
                    <label>Proprietor Passport:</label>
                    <a href="<?= adildata_restored_escape($request->proprietor_passport) ?>" target="_blank">View Passport</a>
                </div>

                <div class="form-group">
                    <label>Proprietor Signature:</label>
                    <a href="<?= adildata_restored_escape($request->proprietor_signature) ?>" target="_blank">View Signature</a>
                </div>

                <div class="form-group">
                    <label>NIN:</label>
                    <a href="<?= $request->nin ?>" target="_blank">View NIN</a>
                </div>

  <form method="POST" id="updateForm" enctype="multipart/form-data">
        <?php adildata_restored_form_token(); ?>
    <input type="hidden" id="request_id" name="request_id" value="<?= htmlspecialchars($request->id) ?>">
    <input type="hidden" id="hidden_cacstatus" name="cacstatus" value="">

    <div class="form-group">
        <label>Status:</label>
        <select id="cacstatus" class="form-control">
            <option value="0" <?= $request->status == 0 ? 'selected' : '' ?>>Declined</option>
            <option value="1" <?= $request->status == 1 ? 'selected' : '' ?>>Submitted</option>
            <option value="2" <?= $request->status == 2 ? 'selected' : '' ?>>Processing</option>
            <option value="3" <?= $request->status == 3 ? 'selected' : '' ?>>Completed</option>
        </select>
    </div>
    <div class="form-group">
        <label class="mb-1"><strong>Upload Document</strong></label>
        <input type="file" name="cac_doc" class="form-control">
    </div>
    <div class="modal-footer justify-content-between">
        <button type="submit" class="btn btn-primary">Update</button>
        <button type="button" class="btn btn-danger" data-dismiss="modal">Close</button>
    </div>
</form>

<script>
    document.getElementById('updateForm').addEventListener('submit', function(event) {
        // Set the hidden input to the value of the select element
        var statusSelect = document.getElementById('cacstatus');
        var hiddenStatus = document.getElementById('hidden_cacstatus');
        hiddenStatus.value = statusSelect.value;
    });
</script>


            </div>
        </div>
    </div>
</div>
<!-- End of Modal -->

                                       <!-- End of Modal -->
                                  <?php
                                    }
                                 } else {
                                 ?>
                                       <tr>
          <td colspan="10" class="text-center">No CAC requests found.</td>
       </tr>
                                 <?php
                                 }
                                 ?>
                              </tbody>
                           </table>
                        </div>
                     </div>
                  </div>
               </div>
            </div>
         </div>
      </div>
   </div>

   <?php require_once 'layout/footer-propt.inc.php'; ?>
</body>
</html>
