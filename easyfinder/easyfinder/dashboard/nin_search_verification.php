<?php
require_once '../inc/user_session.inc.php';
adildata_web_nin()->recover((array)$Auth);
$ninPrices=adildata_web_nin()->prices();

$PAGE_TITLE = 'NIN Search Validation';
$URL_NAME   = 'NIN Search_validation';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script>window.adildataNinCsrf=<?= json_encode($_SESSION['nin_csrf'],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;window.adildataNinUser=<?= (int)$Auth->id ?>;</script>
    <?php require_once 'layout/header-propt.inc.php'; ?>

    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($PAGE_TITLE . ' | ' . SITE_TITLE, ENT_QUOTES, 'UTF-8') ?></title>

    <style>
        :root {
            --nin-navy: #17324d;
            --nin-green: #17845b;
            --nin-green-dark: #126a49;
            --nin-muted: #64748b;
            --nin-border: #e5eaf0;
            --nin-bg: #f4f7fa;
        }

        body {
            background: var(--nin-bg);
        }

        .nin-page {
            padding-bottom: 30px;
        }

        .nin-page-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 18px;
            margin-bottom: 22px;
        }

        .nin-page-heading h1 {
            margin: 0 0 5px;
            color: var(--nin-navy);
            font-size: 25px;
            font-weight: 700;
        }

        .nin-page-heading p {
            margin: 0;
            color: var(--nin-muted);
        }

        .nin-breadcrumb {
            margin: 0;
            padding: 0;
            background: transparent;
            justify-content: flex-end;
        }

        .nin-services {
            margin-bottom: 12px;
        }

        .nin-service-card {
            height: 100%;
            margin-bottom: 18px;
            overflow: hidden;
            background: #fff;
            border: 1px solid var(--nin-border);
            border-radius: 12px;
            box-shadow: 0 5px 18px rgba(23, 50, 77, .05);
            transition: transform .18s ease, box-shadow .18s ease;
        }

        .nin-service-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 24px rgba(23, 50, 77, .10);
        }

        .nin-service-button {
            display: flex;
            width: 100%;
            min-height: 145px;
            align-items: center;
            gap: 18px;
            padding: 20px;
            color: inherit;
            text-align: left;
            background: #fff;
            border: 0;
            cursor: pointer;
        }

        .nin-service-button:focus {
            outline: 3px solid rgba(23, 132, 91, .22);
            outline-offset: -3px;
        }

        .nin-service-image {
            flex: 0 0 105px;
            width: 105px;
            height: 105px;
            object-fit: contain;
            padding: 8px;
            background: #f7f9fb;
            border: 1px solid var(--nin-border);
            border-radius: 10px;
        }

        .nin-service-info {
            min-width: 0;
        }

        .nin-service-info h2 {
            margin: 0 0 8px;
            color: var(--nin-navy);
            font-size: 17px;
            font-weight: 700;
        }

        .nin-service-info p {
            margin: 0 0 10px;
            color: var(--nin-muted);
            font-size: 13px;
            line-height: 1.5;
        }

        .nin-price-line {
            color: #334155;
            font-size: 13px;
            font-weight: 600;
        }

        .nin-price {
            display: inline-block;
            padding: 4px 9px;
            color: #fff;
            background: var(--nin-green);
            border-radius: 20px;
            font-weight: 700;
        }

        .nin-not-found {
            display: inline-block;
            padding: 3px 8px;
            color: #805700;
            background: #fff4d6;
            border-radius: 20px;
            font-weight: 700;
        }

        .nin-section-card {
            overflow: hidden;
            background: #fff;
            border: 1px solid var(--nin-border);
            border-radius: 12px;
            box-shadow: 0 5px 18px rgba(23, 50, 77, .05);
        }

        .nin-section-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 18px 20px;
            border-bottom: 1px solid var(--nin-border);
        }

        .nin-section-header h2 {
            margin: 0;
            color: var(--nin-navy);
            font-size: 17px;
            font-weight: 700;
        }

        .nin-section-header p {
            margin: 4px 0 0;
            color: var(--nin-muted);
            font-size: 13px;
        }

        .nin-table-wrap {
            padding: 16px 20px 20px;
        }

        .nin-table {
            width: 100%;
            min-width: 680px;
            margin: 0;
        }

        .nin-table thead th {
            padding: 12px;
            color: #526174;
            background: #f7f9fb;
            border-top: 0;
            border-bottom: 1px solid var(--nin-border);
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: .04em;
            white-space: nowrap;
        }

        .nin-table tbody td {
            padding: 12px;
            vertical-align: middle;
            color: #334155;
        }

        .nin-photo {
            width: 70px;
            height: 70px;
            object-fit: cover;
            border: 1px solid var(--nin-border);
            border-radius: 7px;
        }

        .nin-print-button {
            padding: 7px 13px;
            color: white;
            background: var(--nin-green);
            border: 0;
            border-radius: 6px;
            font-weight: 600;
        }

        .nin-print-button:hover,
        .nin-print-button:focus {
            color: #fff;
            background: var(--nin-green-dark);
        }

        .nin-modal .modal-content {
            overflow: hidden;
            border: 0;
            border-radius: 12px;
            box-shadow: 0 15px 45px rgba(15, 23, 42, .20);
        }

        .nin-modal .modal-header {
            padding: 18px 20px;
            color: #fff;
            background: var(--nin-navy);
        }

        .nin-modal .modal-title {
            font-size: 17px;
            font-weight: 700;
        }

        .nin-modal .close {
            color: #fff;
            opacity: .9;
            text-shadow: none;
        }

        .nin-modal .modal-body {
            padding: 22px;
        }

        .nin-modal label {
            color: #334155;
            font-weight: 600;
        }

        .nin-modal .form-control {
            min-height: 46px;
            border-color: #d8e0e8;
            border-radius: 7px;
        }

        .nin-modal .form-control:focus {
            border-color: var(--nin-green);
            box-shadow: 0 0 0 .2rem rgba(23, 132, 91, .12);
        }

        .nin-verify-button {
            min-height: 46px;
            color: #fff;
            background: var(--nin-green);
            border: 0;
            border-radius: 7px;
            font-weight: 700;
        }

        .nin-verify-button:hover,
        .nin-verify-button:focus {
            color: #fff;
            background: var(--nin-green-dark);
        }

        @media (max-width: 767.98px) {
            .nin-page-heading {
                display: block;
            }

            .nin-page-heading h1 {
                font-size: 22px;
            }

            .nin-breadcrumb {
                margin-top: 12px;
                justify-content: flex-start;
                flex-wrap: wrap;
            }

            .nin-service-button {
                min-height: 125px;
                gap: 14px;
                padding: 15px;
            }

            .nin-service-image {
                flex-basis: 82px;
                width: 82px;
                height: 82px;
            }

            .nin-service-info h2 {
                font-size: 15px;
            }

            .nin-section-header {
                align-items: flex-start;
                padding: 16px;
            }

            .nin-table-wrap {
                padding: 12px;
            }
        }

        @media (max-width: 420px) {
            .nin-service-button {
                gap: 11px;
                padding: 12px;
            }

            .nin-service-image {
                flex-basis: 68px;
                width: 68px;
                height: 68px;
            }

            .nin-service-info p {
                font-size: 12px;
            }
        }

        @page {
            size: A4;
            margin: 0;
        }

        @media print {
            body * {
                visibility: hidden;
            }

            .no-print {
                display: none !important;
            }

            #main-wrapper {
                margin: 0;
                padding: 0;
                border: 0;
            }

            #print-section,
            #print-section * {
                visibility: visible;
            }

            #print-section {
                position: absolute;
                top: 0;
                left: 0;
                display: block;
            }
        }
    </style>
</head>

<body>
    

    <div id="main-wrapper">
        <?php
        require_once 'layout/header.inc.php';
        require_once 'layout/sidebar.inc.php';
        ?>

        <div class="content-body no-print">
            <?php include 'layout/minor-top-navbar.inc.php'; ?>

            <div class="container-fluid nin-page">
                <div class="row page-titles mx-0">
                    <div class="col-12">
                        <div class="nin-page-heading">
                            <div>
                                <h1><?= htmlspecialchars($PAGE_TITLE, ENT_QUOTES, 'UTF-8') ?></h1>
                                <p>Select a verification service to continue.</p>
                            </div>

                            <ol class="breadcrumb nin-breadcrumb">
                                <li class="breadcrumb-item">
                                    <a href="javascript:void(0)"><?= htmlspecialchars(SITE_TITLE, ENT_QUOTES, 'UTF-8') ?></a>
                                </li>
                                <li class="breadcrumb-item">
                                    <a href="./verifications">Verifications</a>
                                </li>
                                <li class="breadcrumb-item active" aria-current="page">
                                    <?= htmlspecialchars($PAGE_TITLE, ENT_QUOTES, 'UTF-8') ?>
                                </li>
                            </ol>
                        </div>
                    </div>
                </div>

                <div id="result" aria-live="polite"></div>

                <div class="row nin-services">
                    <?php
                    $services = [
                        [
                            'modal' => 'NRSModal',
                            'image' => './images/verification/regular_nin_slip.jpg',
                            'title' => 'NIN Regular Slip',
                            'price' => $ninPrices['regular'],
                        ],
                        [
                            'modal' => 'NISModal',
                            'image' => './images/verification/improved.png',
                            'title' => 'Improved NIN Slip',
                            'price' => $ninPrices['improved'],
                        ],
                        [
                            'modal' => 'NPSModal',
                            'image' => './images/verification/premium.png',
                            'title' => 'Premium NIN Slip',
                            'price' => $ninPrices['premium'],
                        ],
                        [
                            'modal' => 'VNSModal',
                            'image' => './images/verification/vnin_v_slip.png',
                            'title' => 'VNIN Verification Slip',
                            'price' => VIRTUAL_NIN_SEARCH_PRICE,
                        ],
                        [
                            'modal' => 'NINBasicModal',
                            'image' => './images/verification/basic-verification-slip.png',
                            'title' => 'Standard NIN Slip (Basic)',
                            'price' => $ninPrices['basic'],
                        ],
                    ];

                    foreach ($services as $service):
                    ?>
                        <div class="col-xl-4 col-lg-6 col-md-6 col-sm-12">
                            <div class="nin-service-card">
                                <button
                                    type="button"
                                    class="nin-service-button"
                                    data-toggle="modal"
                                    data-target="#<?= htmlspecialchars($service['modal'], ENT_QUOTES, 'UTF-8') ?>"
                                    aria-label="Open <?= htmlspecialchars($service['title'], ENT_QUOTES, 'UTF-8') ?>"
                                >
                                    <img
                                        src="<?= htmlspecialchars($service['image'], ENT_QUOTES, 'UTF-8') ?>"
                                        class="nin-service-image"
                                        alt=""
                                    >
                                    <span class="nin-service-info">
                                        <h2><?= htmlspecialchars($service['title'], ENT_QUOTES, 'UTF-8') ?></h2>
                                        <p>
                                            No charge if no record is found:
                                            <span class="nin-not-found">₦0</span>
                                        </p>
                                        <span class="nin-price-line">
                                            Price:
                                            <span class="nin-price">
                                                ₦ <?= htmlspecialchars((string)$service['price'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </span>
                                    </span>
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="row">
                    <div class="col-12">
                        <section class="nin-section-card">
                            <div class="nin-section-header">
                                <div>
                                    <h2>Recent NIN Services</h2>
                                    <p>Your recent verification and slip records</p>
                                </div>
                            </div>

                            <div class="nin-table-wrap">
                                <div class="table-responsive">
                                    <table id="example" class="table nin-table">
                                        <thead>
                                            <tr>
                                                <th>#</th>
                                                <th>Service type</th>
                                                <th>Photo</th>
                                                <th>Amount</th>
                                                <th>Date</th>
                                                <th>Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $ninDetails = $AdminTask->Get_All_NIN_Details($Auth->email);

                                            if ($ninDetails):
                                                $i = 0;
                                                foreach ($ninDetails as $ninDetail):
                                                    $i++;
                                                    $recordJson = htmlspecialchars(
                                                        json_encode($ninDetail, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP),
                                                        ENT_QUOTES,
                                                        'UTF-8'
                                                    );

                                                    $printFunction = 'printNINSlip';
                                                    if ($ninDetail->type === 'Regular NIN Slip') {
                                                        $printFunction = 'printRegularNINSlip';
                                                    } elseif ($ninDetail->type === 'Improved NIN Slip') {
                                                        $printFunction = 'printImprovedNINSlip';
                                                    } elseif ($ninDetail->type === 'Virtual NIN Slip') {
                                                        $printFunction = 'printVirtualNINSlip';
                                                    } elseif ($ninDetail->type === 'Premium NIN Slip') {
                                                        $printFunction = 'printPremiumNINSlip';
                                                    } elseif ($ninDetail->type === 'Phone Search Slip') {
                                                        $printFunction = 'printPhoneSearchSlip';
                                                    }
                                            ?>
                                                <tr>
                                                    <td><?= $i ?></td>
                                                    <td><?= htmlspecialchars((string)$ninDetail->type, ENT_QUOTES, 'UTF-8') ?></td>
                                                    <td>
                                                        <?php if (!empty($ninDetail->photo)): ?>
                                                            <img
                                                                src="data:image/jpeg;base64,<?= htmlspecialchars((string)$ninDetail->photo, ENT_QUOTES, 'UTF-8') ?>"
                                                                class="nin-photo"
                                                                alt="Verification record photo"
                                                                loading="lazy"
                                                            >
                                                        <?php else: ?>
                                                            <span class="text-muted">No photo</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>₦ <?= htmlspecialchars((string)$ninDetail->price, ENT_QUOTES, 'UTF-8') ?></td>
                                                    <td><?= htmlspecialchars((string)$ninDetail->created_at, ENT_QUOTES, 'UTF-8') ?></td>
                                                    <td>
                                                        <button
                                                            type="button"
                                                            class="btn nin-print-button"
                                                            onclick="<?= $printFunction ?>(<?= $recordJson ?>)"
                                                        >
                                                            Print
                                                        </button>
                                                    </td>
                                                </tr>
                                            <?php
                                                endforeach;
                                            else:
                                            ?>
                                                <tr>
                                                    <td colspan="6" class="text-center text-muted py-4">
                                                        No recent NIN services found.
                                                    </td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </section>
                    </div>
                </div>

                <?php
                $verificationModals = [
                    [
                        'id' => 'NRSModal',
                        'title' => 'Regular NIN Slip — NIN Search',
                        'form' => 'nrs-form',
                        'label' => 'NIN Number',
                        'inputId' => 'nin_regular',
                        'inputName' => 'nin',
                        'placeholder' => 'Enter 11-digit NIN',
                        'price' => $ninPrices['regular'],
                    ],
                    [
                        'id' => 'NISModal',
                        'title' => 'Improved NIN Slip — NIN Search',
                        'form' => 'nis-form',
                        'label' => 'NIN Number',
                        'inputId' => 'nin_improve',
                        'inputName' => 'nin',
                        'placeholder' => 'Enter 11-digit NIN',
                        'price' => $ninPrices['improved'],
                    ],
                    [
                        'id' => 'NPSModal',
                        'title' => 'Premium NIN Slip — NIN Search',
                        'form' => 'nps-form',
                        'label' => 'NIN Number',
                        'inputId' => 'nin',
                        'inputName' => 'nin',
                        'placeholder' => 'Enter 11-digit NIN',
                        'price' => $ninPrices['premium'],
                    ],
                    [
                        'id' => 'VNSModal',
                        'title' => 'VNIN Verification Slip',
                        'form' => 'vns-form',
                        'label' => 'VNIN Number',
                        'inputId' => 'vnin_1',
                        'inputName' => 'vnin',
                        'placeholder' => 'Enter VNIN',
                        'price' => VIRTUAL_NIN_SEARCH_PRICE,
                    ],
                    [
                        'id' => 'NINBasicModal',
                        'title' => 'Basic NIN Slip — NIN Search',
                        'form' => 'bns-form',
                        'label' => 'NIN Number',
                        'inputId' => 'nin_basic',
                        'inputName' => 'nin',
                        'placeholder' => 'Enter 11-digit NIN',
                        'price' => $ninPrices['basic'],
                    ],
                ];

                foreach ($verificationModals as $modal):
                ?>
                    <div class="modal fade nin-modal" id="<?= htmlspecialchars($modal['id'], ENT_QUOTES, 'UTF-8') ?>" tabindex="-1" role="dialog" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered" role="document">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title"><?= htmlspecialchars($modal['title'], ENT_QUOTES, 'UTF-8') ?></h5>
                                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                                        <span aria-hidden="true">&times;</span>
                                    </button>
                                </div>

                                <div class="modal-body">
                                    <form id="<?= htmlspecialchars($modal['form'], ENT_QUOTES, 'UTF-8') ?>">
                                        <div class="form-group">
                                            <label for="<?= htmlspecialchars($modal['inputId'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($modal['label'], ENT_QUOTES, 'UTF-8') ?>
                                            </label>
                                            <input
                                                type="text"
                                                class="form-control"
                                                placeholder="<?= htmlspecialchars($modal['placeholder'], ENT_QUOTES, 'UTF-8') ?>"
                                                id="<?= htmlspecialchars($modal['inputId'], ENT_QUOTES, 'UTF-8') ?>"
                                                name="<?= htmlspecialchars($modal['inputName'], ENT_QUOTES, 'UTF-8') ?>"
                                                inputmode="numeric"
                                                autocomplete="off"
                                                required
                                            >
                                        </div>

                                        <button type="submit" class="btn nin-verify-button btn-block">
                                            <span class="spinner-grow spinner-grow-sm text-light d-none" id="spinner" role="status" aria-hidden="true"></span>
                                            Verify — ₦ <?= htmlspecialchars((string)$modal['price'], ENT_QUOTES, 'UTF-8') ?>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <?php require_once 'layout/footer.inc.php'; ?>
    </div>

    <div id="print-section"></div>

    <?php require_once 'layout/footer-propt.inc.php'; ?>
    <script src="./js/dashboard/validation.js?<?= time() ?>"></script>
</body>
</html>
