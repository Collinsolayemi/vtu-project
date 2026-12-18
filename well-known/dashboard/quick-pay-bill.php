<?php
require_once '../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/restored-dashboard.inc.php';
adildata_restored_dashboard($Auth);

$PAGE_TITLE   = 'Quick Bill Payment';
$URL_NAME     = 'dashboard/quick-pay-bill';
require_once("../inc/accessbility_controller.inc.php"); 
?>
<!DOCTYPE html>
<html lang="en">

<head>
   <?php
   require_once 'layout/header-propt.inc.php';
   ?>

<title><?= $PAGE_TITLE." | ".SITE_TITLE ?> </title>
</head>
<body>

   <?php  require_once 'layout/preloader.inc.php'; ?>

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
          <?php  include('layout/minor-top-navbar.inc.php'); ?>
            <div class="container-fluid">
                <div class="row page-titles mx-0">
                    <div class="col-sm-6 p-md-0">
                        <div class="welcome-text">
                            <h4 style="color: rgb(240, 8, 0); font-size: 20px"><?= $PAGE_TITLE ?></h4>
                            
                        </div>
                    </div>
                    <div class="col-sm-6 p-md-0 justify-content-sm-end mt-2 mt-sm-0 d-flex">
                        <ol class="breadcrumb">
                            <li class="breadcrumb-item"><a href="javascript:void(0)"><?= SITE_TITLE ?> </a></li>
                            <li class="breadcrumb-item active"><a href="javascript:void(0)"><?= $PAGE_TITLE ?></a></li>
                        </ol>
                    </div>
                </div>



  <div class="welcome-text">
                            <h4 style="color: rgb(240, 8, 0); font-size: 20px">Airtimes</h4>
                            
                        </div>
                        <hr>
      

         <div class="row">

                  <?php
                  if($Available_Network_Airtime= $TopupController->Get_Available_Bill_Payment_Services('airtime')){

                      $Available_Network_Airtimes = json_decode($Available_Network_Airtime,true);
                      foreach ($Available_Network_Airtimes['content'] as $Available_Network_Airtime) {
                       
                  ?>
                
                    <div class="col-md-6 col-lg-3">
                        <div class="card">
                          <a href="topup">
                            <div class="card-header">
                                <h4 class="card-title" style="font-size: 14px;"><?=$Available_Network_Airtime['name']?></h4>
                            </div>
                            <div class="card-body" style="padding: 5px;">
                             <img src="<?=$Available_Network_Airtime['image']?>" class="img-fluid" style="width: 100%; max-height: 150px;">


                            </div>
                          </a>
                        </div>
                    </div>
                  

<?php
}
}


?>


                 
                </div>




                    <div class="welcome-text">
                            <h4 style="color: rgb(240, 8, 0); font-size: 20px">Data Bundle</h4>
                            
                        </div>
                        <hr>
      
                <div class="row">



                  <?php
                  if($Available_Network_Data_bundle = $TopupController->Get_Available_Bill_Payment_Services('data')){

                      $Available_Network_Data_bundles = json_decode($Available_Network_Data_bundle,true);
                      foreach ($Available_Network_Data_bundles['content'] as $Available_Network_Data_bundle) {
                       
                  ?>
                
                    <div class="col-md-6 col-lg-3">
                        <div class="card">
                          <a href="data-topup">
                            <div class="card-header">
                                <h4 class="card-title" style="font-size: 14px;"><?=$Available_Network_Data_bundle['name']?></h4>
                            </div>
                            <div class="card-body" style="padding: 5px;">
                             <img src="<?=$Available_Network_Data_bundle['image']?>" class="img-fluid" style="width: 100%; max-height: 150px;">


                            </div>
                          </a>
                        </div>
                    </div>
                  

<?php
}
}


?>


                 
                </div>





    <div class="welcome-text">
                            <h4 style="color: rgb(240, 8, 0); font-size: 20px">TV Subscription</h4>
                            
                        </div>
                        <hr>
      

         <div class="row">

                  <?php
                  if($Available_Tv_sub= $TopupController->Get_Available_Bill_Payment_Services('tv-subscription')){

                      $Available_Tv_subs = json_decode($Available_Tv_sub,true);
                      foreach ($Available_Tv_subs['content'] as $Available_Tv_sub) {
                       
                  ?>
                
                    <div class="col-md-6 col-lg-3">
                        <div class="card">
                          <a href="subscription/<?=$Available_Tv_sub['serviceID'] ?>">
                            <div class="card-header">
                                <h4 class="card-title" style="font-size: 14px;"><?=$Available_Tv_sub['name']?></h4>
                            </div>
                            <div class="card-body" style="padding: 5px;">
                             <img src="<?=$Available_Tv_sub['image']?>" class="img-fluid" style="width: 100%; max-height: 150px;">


                            </div>
                          </a>
                        </div>
                    </div>
                  

<?php
}
}


?>


                 
                </div>





                 <div class="welcome-text">
                            <h4 style="color: rgb(240, 8, 0); font-size: 20px">Electricity Bill</h4>
                            
                        </div>
                        <hr>
      

         <div class="row">

                  <?php
                  if($Available_Electric= $TopupController->Get_Available_Bill_Payment_Services('electricity-bill')){

                      $Available_Electrics = json_decode($Available_Electric,true);
                      foreach ($Available_Electrics['content'] as $Available_Electric) {
                       
                  ?>
                
                    <div class="col-md-6 col-lg-3">
                        <div class="card">
                          <a href="electricity/<?=$Available_Electric['serviceID']?>">
                            <div class="card-header">
                                <h4 class="card-title" style="font-size: 14px;"><?=$Available_Electric['name']?></h4>
                            </div>
                            <div class="card-body" style="padding: 5px;">
                             <img src="<?=$Available_Electric['image']?>" class="img-fluid" style="width: 100%; max-height: 150px;">


                            </div>
                          </a>
                        </div>
                    </div>
                  

<?php
}
}


?>


                 
                </div>








            </div>
        </div>
        <!--**********************************
            Content body end
        ***********************************-->

    </div>
 
  <?php
  require_once 'layout/footer.inc.php';
   require_once 'layout/footer-propt.inc.php';
   ?>
  
</body>
</html>