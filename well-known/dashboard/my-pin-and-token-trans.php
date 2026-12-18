<?php
require_once '../inc/user_session.inc.php';
require_once __DIR__ . '/../inc/restored-dashboard.inc.php';
adildata_restored_dashboard($Auth);

$PAGE_TITLE = 'Token And Pin History';
$URL_NAME = 'dashboard/my-pin-and-token-trans';
require_once '../inc/accessbility_controller.inc.php';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once 'layout/header-propt.inc.php'; ?>

    <title><?= $PAGE_TITLE . ' | ' . SITE_TITLE ?> </title>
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





                <div class="row">
                    <div class="col-12">
                        <div class="card">
                            <div class="card-header">
                                <h4 class="card-title"><?= $PAGE_TITLE ?></h4>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table id="example" class="display" style="min-width: 845px">
                                        <thead>
                                            <tr>
                                                <th>#</th>

                                                <th>Trans ID</th>
                                                <th>Pin/Token</th>
                                                <th>Trans Date</th>
                                            </tr>
                                        </thead>
                                        <tbody>

                                            <?php if (
                                                $MyTrans = \EduTech\DB\Conn::instance()->run_select('SELECT * FROM save_pin_and_token_buy WHERE email=? ORDER BY id DESC', [$Auth->email])
                                            ) {
                                                $sn = 0;
                                                foreach ($MyTrans as $MyTran) {
                                                    $sn++; ?>
                                            <tr>
                                                <td><?= $sn ?></td>
                                                <td><a href="print-token-receipt?trans=<?= $MyTran->trans_id ?>"
                                                        style="color: rgb(240, 8, 0)"><?= $MyTran->trans_id ?></a></td>
                                                <td><?= $MyTran->pin ?></td>
                                                <td><?= $MyTran->date_buy ?></td>

                                            </tr>


                                            <?php
                                                }
                                            } ?>

                                        </tbody>
                                        <tfoot>
                                            <tr>
                                                <th>#</th>

                                                <th>Trans ID</th>
                                                <th>Pin/Token</th>
                                                <th>Trans Date</th>
                                            </tr>
                                        </tfoot>
                                    </table>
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



    </div>

    <?php
    require_once 'layout/footer.inc.php';
    require_once 'layout/footer-propt.inc.php';
    ?>

</body>

</html>