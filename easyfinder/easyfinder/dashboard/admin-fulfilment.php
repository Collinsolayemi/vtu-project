<?php

require_once __DIR__ . '/../inc/user_session.inc.php';
require_once __DIR__ . '/../lib/adildata/ManagedFulfilment.php';

use Adildata\ManagedFulfilment;
use Adildata\ServiceLedger;
use Adildata\StorePricing;
use Adildata\StoreExperience;
use Adildata\StoreRewards;

header('Cache-Control: no-store');
$PAGE_TITLE = 'Store and parcel dispatch';
$URL_NAME = 'admin-fulfilment';
$db = new ServiceLedger(\EduTech\DB\Conn::instance());
$service = new ManagedFulfilment($db);
$pricing = new StorePricing($db);
$experience = new StoreExperience($db);
$rewards = new StoreRewards($db);
$actor = (int) $Auth->id;
$e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
try { $db->admin($actor); }
catch (Throwable $error) {
    http_response_code((int) $error->getCode() === 403 ? 403 : 503);
    exit('Store and parcel administration is unavailable.');
}

$url = rtrim(SITE_URL,'/') . '/easyfinder/dashboard/admin-fulfilment.php';
$kind = ($_GET['kind'] ?? '') === 'parcel' ? 'parcel' : 'store';
$page = $url . '?kind=' . $kind;
$csrf = $_SESSION['fulfilment_csrf'] ??= bin2hex(random_bytes(24));
$flash = $_SESSION['fulfilment_flash'] ?? '';
unset($_SESSION['fulfilment_flash']);
$errorMessage = '';
$publicError = static fn(Throwable $error) => $error instanceof RuntimeException && !($error instanceof PDOException) && $error->getCode() >= 400 && $error->getCode() <= 599
    ? $error->getMessage() : 'Store and parcel administration is temporarily unavailable.';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf,$_POST['csrf'])) throw new RuntimeException('Refresh the page before submitting.',403);
        $action = $_POST['action'] ?? '';
        if ($action === 'product' && $kind === 'store') {
            $service->saveProduct($actor,array_merge($_POST,['active'=>isset($_POST['active'])]));
            $_SESSION['fulfilment_flash'] = 'Product saved.';
        } elseif ($action === 'pricing' && $kind === 'store') {
            $pricing->save($actor,array_merge($_POST,['active'=>isset($_POST['active']),'auto_apply'=>isset($_POST['auto_apply'])]));
            $_SESSION['fulfilment_flash'] = 'Checkout pricing saved.';
        } elseif ($action === 'location' && $kind === 'store') {
            $input=array_filter($_POST,fn($v)=>$v!=='');
            $experience->saveLocation($actor,array_merge($input,['active'=>isset($_POST['active'])]));
            $_SESSION['fulfilment_flash']='Storefront saved.';
        } elseif ($action === 'menu' && $kind === 'store') {
            $experience->saveMenu($actor,$_POST);
            $_SESSION['fulfilment_flash']='Menu entry saved.';
        } elseif ($action === 'rewards' && $kind === 'store') {
            $rewards->save($actor,array_merge($_POST,['loyalty_enabled'=>isset($_POST['loyalty_enabled']),'spin_enabled'=>isset($_POST['spin_enabled'])]));
            $_SESSION['fulfilment_flash']='Rewards settings saved.';
        } elseif ($action === 'order') {
            $input = $_POST;
            if (empty($input['tracking'])) unset($input['tracking']);
            $service->change($kind,$actor,$input,true);
            $_SESSION['fulfilment_flash'] = 'Order updated.';
        } else throw new RuntimeException('Choose an available action.',400);
        header('Location: ' . $page,true,303);
        exit;
    } catch (Throwable $error) {
        $errorMessage = $publicError($error);
    }
}

$products = $orders = [];
$storePricing = ['fees'=>[],'promotions'=>[]];
$locations = [];
$selectedLocation = [];
$rewardsSettings = [];
$selected = $selectedOrder = $nextPage = null;
$transitions = [
    'requested'=>['quoted'=>'Quote delivery','cancelled'=>'Cancel'],
    'quoted'=>['quoted'=>'Update quote','cancelled'=>'Cancel'],
    'awaiting_payment'=>['cancelled'=>'Cancel unpaid order'],
    'paid'=>['processing'=>'Start processing','cancelled'=>'Cancel and refund'],
    'processing'=>['dispatched'=>'Mark dispatched','cancelled'=>'Cancel and refund'],
    'dispatched'=>['delivered'=>'Mark delivered'],
];
try {
    if ($kind === 'store') {
        $storePricing = $pricing->settings($actor);
        $after = ServiceLedger::number($_GET['after_id'] ?? 0,0,4294967295,'product page cursor');
        $products = $service->catalog($actor,$after)['products'];
        $locations = $experience->discover([],$actor)['stores'];
        $rewardsSettings = $rewards->settings($actor);
        if (isset($_GET['location'])) $selectedLocation=$experience->location(ServiceLedger::number($_GET['location'],1,4294967295,'storefront ID'),true);
        foreach ($products as $product) {
            if ((string) $product['id'] === ($_GET['product'] ?? $_POST['id'] ?? '')) $selected = $product;
        }
    }
    if (isset($_GET['reference'])) {
        $selectedOrder = $service->listing($kind,null,$actor,['reference'=>$_GET['reference']]);
    }
    $results = $service->listing($kind,null,$actor,array_intersect_key($_GET,array_flip(['before_id','status'])));
    $orders = $results['orders'];
    $nextPage = $results['next_before_id'];
} catch (Throwable $error) {
    $errorMessage = $errorMessage ?: $publicError($error);
}
?>
<!doctype html>
<html lang="en">
<head>
    <?php require __DIR__ . '/layout/header-propt.inc.php'; ?>
    <title>Store and parcel dispatch | ADILDATA</title>
</head>
<body>
<div id="main-wrapper" class="show">
    <?php require __DIR__ . '/layout/header.inc.php'; require __DIR__ . '/layout/sidebar.inc.php'; ?>
    <main class="content-body"><div class="container-fluid">
        <h1 class="h3 mb-3">Store and parcel dispatch</h1>
        <nav class="mb-4">
            <a class="btn <?= $kind==='store'?'btn-primary':'btn-light' ?>" href="<?= $e($url.'?kind=store') ?>">Store</a>
            <a class="btn <?= $kind==='parcel'?'btn-primary':'btn-light' ?>" href="<?= $e($url.'?kind=parcel') ?>">Parcel dispatch</a>
        </nav>
        <?php if ($flash): ?><p class="alert alert-success" role="status"><?= $e($flash) ?></p><?php endif ?>
        <?php if ($errorMessage): ?><p class="alert alert-danger" role="alert"><?= $e($errorMessage) ?></p><?php endif ?>
        <?php if ($kind==='store'): ?>
            <section class="card" id="catalog"><div class="card-body">
                <h2 class="h4"><?= $selected?'Edit product':'Add product' ?></h2>
                <form method="post" action="<?= $e($page) ?>" class="row">
                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="action" value="product">
                    <input type="hidden" name="id" value="<?= $e($selected['id'] ?? '') ?>">
                    <input type="hidden" name="expected_stock" value="<?= $e($selected['stock'] ?? '') ?>">
                    <?php foreach (['sku'=>'SKU','name'=>'Name','price'=>'Price (NGN)','stock'=>'Stock'] as $field=>$label): ?>
                        <div class="form-group col-sm-6 col-lg-3"><label for="catalog-<?= $field ?>"><?= $label ?></label>
                        <input class="form-control" id="catalog-<?= $field ?>" name="<?= $field ?>" type="<?= in_array($field,['price','stock'],true)?'number':'text' ?>"
                            <?= $field==='price'?'min="0.01" step="0.01"':($field==='stock'?'min="0" step="1"':'') ?>
                            value="<?= $e($selected[$field] ?? '') ?>" required></div>
                    <?php endforeach ?>
                    <div class="form-group col-12"><label for="catalog-description">Description</label>
                        <textarea class="form-control" id="catalog-description" name="description" maxlength="4000"><?= $e($selected['description'] ?? '') ?></textarea>
                    </div>
                    <div class="col-12"><label><input type="checkbox" name="active" value="1" <?= ($selected['active'] ?? true)?'checked':'' ?>> Visible in store</label></div>
                    <div class="col-12"><button type="submit" class="btn btn-primary">Save product</button>
                        <?php if ($selected): ?><a class="btn btn-light" href="<?= $e($page.'#catalog') ?>">Cancel edit</a><?php endif ?></div>
                </form>
                <div class="table-responsive mt-4"><table class="table"><thead><tr><th>Product</th><th>Price</th><th>Stock</th><th>Status</th><th>Action</th></tr></thead><tbody>
                <?php foreach ($products as $product): ?><tr>
                    <td><?= $e($product['name']) ?><br><small><?= $e($product['sku']) ?></small></td>
                    <td>NGN <?= $e($product['price']) ?></td><td><?= (int) $product['stock'] ?></td><td><?= $product['active']?'Visible':'Hidden' ?></td>
                    <td><a href="<?= $e($page.'&after_id='.$after.'&product='.$product['id'].'#catalog') ?>">Edit</a></td>
                </tr><?php endforeach ?>
                <?php if (!$products): ?><tr><td colspan="5">No products on this page.</td></tr><?php endif ?>
                </tbody></table></div>
                <?php if (count($products)===100): ?><a href="<?= $e($page.'&after_id='.$products[99]['id'].'#catalog') ?>">Next products</a><?php endif ?>
            </div></section>
            <section class="card" id="pricing"><div class="card-body">
                <h2 class="h4">Checkout fees</h2>
                <form method="post" action="<?= $e($page.'#pricing') ?>" class="row">
                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="action" value="pricing">
                    <input type="hidden" name="type" value="fees">
                    <?php foreach (['delivery_fee'=>'Delivery fee (NGN)','service_fee'=>'Service fee (NGN)','vat_rate'=>'VAT on service fee (%)'] as $field=>$label): ?>
                        <div class="form-group col-md-4"><label for="<?= $field ?>"><?= $label ?></label>
                            <input class="form-control" type="number" min="0" step="0.01" id="<?= $field ?>" name="<?= $field ?>"
                                value="<?= $e($storePricing['fees'][$field] ?? '0.00') ?>" required></div>
                    <?php endforeach ?>
                    <div class="col-12"><button class="btn btn-primary" type="submit">Save fees</button></div>
                </form>
            </div></section>
            <section class="card"><div class="card-body">
                <h2 class="h4">Promo codes</h2>
                <form method="post" action="<?= $e($page.'#pricing') ?>" class="row">
                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="action" value="pricing">
                    <input type="hidden" name="type" value="promotion">
                    <div class="form-group col-sm-6"><label for="promo-code">Code</label><input class="form-control" id="promo-code" name="code" maxlength="32" required></div>
                    <div class="form-group col-sm-6"><label for="promo-title">Title</label><input class="form-control" id="promo-title" name="title" maxlength="120" required></div>
                    <div class="form-group col-sm-6"><label for="promo-discount">Discount (NGN)</label><input class="form-control" id="promo-discount" name="discount" type="number" min="0.01" step="0.01" required></div>
                    <div class="form-group col-sm-6"><label for="promo-minimum">Minimum cart subtotal (NGN)</label><input class="form-control" id="promo-minimum" name="minimum_subtotal" type="number" min="0" step="0.01" value="0" required></div>
                    <div class="form-group col-sm-6"><label for="promo-location">Storefront</label><select class="form-control" id="promo-location" name="location_id"><option value="">All storefronts</option><?php foreach($locations as $location): ?><option value="<?= (int)$location['id'] ?>"><?= $e($location['name']) ?></option><?php endforeach ?></select></div>
                    <div class="col-12"><label><input type="checkbox" name="auto_apply" value="1"> Eligible for automatic selection</label></div>
                    <div class="col-12"><label><input type="checkbox" name="active" value="1" checked> Active</label></div>
                    <div class="col-12"><button class="btn btn-primary" type="submit">Save promo code</button></div>
                </form>
                <div class="table-responsive mt-3"><table class="table">
                    <thead><tr><th>Code</th><th>Title</th><th>Discount</th><th>Minimum</th><th>Status</th></tr></thead><tbody>
                    <?php foreach ($storePricing['promotions'] as $promo): ?><tr>
                        <td><?= $e($promo['code']) ?></td><td><?= $e($promo['title']) ?></td><td>NGN <?= $e($promo['discount']) ?></td>
                        <td>NGN <?= $e($promo['minimum_subtotal']) ?></td><td><?= $promo['active']?'Active':'Hidden' ?></td>
                    </tr><?php endforeach ?>
                    <?php if (!$storePricing['promotions']): ?><tr><td colspan="5">No promo codes.</td></tr><?php endif ?>
                    </tbody></table></div>
            </div></section>
            <section class="card" id="storefronts"><div class="card-body">
                <h2 class="h4">Storefronts and menus</h2>
                <?php foreach ($locations as $location): ?><p><a href="<?= $e($page.'&location='.$location['id'].'#storefronts') ?>"><?= $e($location['name']) ?></a> · <?= $e($location['city']) ?></p><?php endforeach ?>
                <form method="post" action="<?= $e($page.'#storefronts') ?>" class="row">
                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="location">
                    <input type="hidden" name="id" value="<?= $e($selectedLocation['id'] ?? '') ?>">
                    <?php foreach (['name'=>'Store name','city'=>'City','description'=>'Description','image_url'=>'Cover image HTTPS URL','latitude'=>'Latitude','longitude'=>'Longitude',
                        'prep_minutes'=>'Preparation minutes','base_fee'=>'Base delivery fee','per_km'=>'Delivery fee per km','max_km'=>'Maximum delivery km'] as $field=>$label): ?>
                        <div class="form-group col-sm-6"><label for="location-<?= $field ?>"><?= $label ?></label>
                            <input class="form-control" id="location-<?= $field ?>" name="<?= $field ?>" value="<?= $e($selectedLocation[$field] ?? '') ?>" <?= in_array($field,['name','city'],true)?'required':'' ?>></div>
                    <?php endforeach ?>
                    <div class="col-12"><label><input type="checkbox" name="active" value="1" <?= ($selectedLocation['active'] ?? 1)?'checked':'' ?>> Visible</label></div>
                    <div class="col-12"><button class="btn btn-primary" type="submit">Save storefront</button> <a href="<?= $e($page.'#storefronts') ?>">New storefront</a></div>
                </form>
                <?php if ($locations && $products): ?>
                <form method="post" action="<?= $e($page.'#storefronts') ?>" class="row mt-4">
                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="menu">
                    <div class="form-group col-sm-6"><label for="menu-product">Product</label><select class="form-control" id="menu-product" name="product_id">
                        <?php foreach ($products as $product): ?><option value="<?= (int)$product['id'] ?>"><?= $e($product['name'].' · '.$product['sku']) ?></option><?php endforeach ?>
                    </select></div>
                    <div class="form-group col-sm-6"><label for="menu-location">Storefront</label><select class="form-control" id="menu-location" name="location_id">
                        <?php foreach ($locations as $location): ?><option value="<?= (int)$location['id'] ?>"><?= $e($location['name']) ?></option><?php endforeach ?>
                    </select></div>
                    <div class="form-group col-sm-6"><label for="menu-category">Menu category</label><input class="form-control" id="menu-category" name="category" required></div>
                    <div class="form-group col-sm-6"><label for="menu-image">Product image HTTPS URL</label><input class="form-control" id="menu-image" name="image_url"></div>
                    <div class="col-12"><button class="btn btn-primary" type="submit">Save menu entry</button></div>
                </form><?php endif ?>
            </div></section>
            <section class="card"><div class="card-body">
                <h2 class="h4">Loyalty and spin rewards</h2>
                <form method="post" action="<?= $e($page) ?>" class="row">
                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="rewards">
                    <div class="col-md-6"><label><input type="checkbox" name="loyalty_enabled" value="1" <?= !empty($rewardsSettings['loyalty_enabled'])?'checked':'' ?>> Enable loyalty stamps</label></div>
                    <div class="col-md-6"><label><input type="checkbox" name="spin_enabled" value="1" <?= !empty($rewardsSettings['spin_enabled'])?'checked':'' ?>> Enable free spins</label></div>
                    <?php foreach (['stamp_target'=>'Stamps per reward','loyalty_discount'=>'Loyalty discount (NGN)','spin_chance'=>'Spin win percentage','spin_discount'=>'Spin discount (NGN)'] as $key=>$label): ?>
                        <div class="form-group col-sm-6"><label for="<?= $key ?>"><?= $label ?></label><input class="form-control" id="<?= $key ?>" name="<?= $key ?>" value="<?= $e($rewardsSettings[$key] ?? '0') ?>" required></div>
                    <?php endforeach ?>
                    <div class="col-12"><button class="btn btn-primary" type="submit">Save rewards</button></div>
                </form>
            </div></section>
        <?php endif ?>
        <?php if ($selectedOrder): $order=$selectedOrder['order']; ?>
            <section class="card" id="order"><div class="card-body">
                <h2 class="h4"><?= $e($order['reference']) ?></h2>
                <p><?= $e(ucfirst($order['status'])) ?> · NGN <?= $e($order['amount']) ?><?= $order['tracking']!==''?' · '.$e($order['tracking']):'' ?></p>
                <?php foreach (['pickup'=>'Pickup','dropoff'=>'Drop-off','delivery'=>'Delivery'] as $key=>$label): ?>
                    <?php if (isset($order['details'][$key])): $address=$order['details'][$key]; ?>
                        <h3 class="h6"><?= $label ?></h3>
                        <p><?= $e($address['name'].' · '.$address['phone']) ?><br><?= $e($address['address'].', '.$address['city'].', '.$address['state']) ?></p>
                    <?php endif ?>
                <?php endforeach ?>
                <?php if ($kind==='parcel'): ?><p><?= $e($order['details']['contents']) ?> · <?= (int) $order['details']['weight_grams'] ?> g</p><?php endif ?>
                <?php if (!empty($order['details']['gift_note'])): ?><p>Gift note · <?= $e($order['details']['gift_note']) ?></p><?php endif ?>
                <?php if (!empty($order['details']['rider_note'])): ?><p>Rider note · <?= $e($order['details']['rider_note']) ?></p><?php endif ?>
                <?php if (!empty($order['details']['items'])): ?><ul>
                    <?php foreach ($order['details']['items'] as $item): ?>
                        <li><?= (int) $item['quantity'] ?> × <?= $e($item['name']) ?> · NGN <?= $e($item['subtotal']) ?></li>
                    <?php endforeach ?>
                </ul><?php endif ?>
                <?php if (isset($order['details']['pricing'])): $breakdown=$order['details']['pricing']; ?>
                    <dl><?php foreach (['item_subtotal'=>'Items','delivery_fee'=>'Delivery','service_fee'=>'Service fee','vat'=>'VAT','discount'=>'Discount','total'=>'Total'] as $field=>$label): ?>
                        <dt><?= $label ?></dt><dd>NGN <?= $e($breakdown[$field]) ?></dd>
                    <?php endforeach ?></dl>
                <?php endif ?>
                <?php if ($changes=$transitions[$order['status']] ?? []): ?>
                    <form method="post" action="<?= $e($page.'&reference='.rawurlencode($order['reference']).'#order') ?>">
                        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="action" value="order">
                        <input type="hidden" name="reference" value="<?= $e($order['reference']) ?>">
                        <div class="form-group"><label for="next-status">Next status</label><select class="form-control" id="next-status" name="status">
                            <?php foreach ($changes as $status=>$label): ?><option value="<?= $e($status) ?>"><?= $e($label) ?></option><?php endforeach ?>
                        </select></div>
                        <?php if (isset($changes['quoted'])): ?>
                        <div class="form-group"><label for="parcel-amount">Quote (NGN)</label>
                            <input id="parcel-amount" class="form-control" name="amount" type="number" min="0.01" step="0.01" value="<?= $e($order['amount']!=='0.00'?$order['amount']:'') ?>">
                        </div><?php endif ?>
                        <div class="form-group"><label for="dispatch-tracking">Tracking reference</label><input id="dispatch-tracking" class="form-control" name="tracking" maxlength="120" value="<?= $e($order['tracking']) ?>"></div>
                        <div class="form-group"><label for="dispatch-note">Internal note</label><input id="dispatch-note" class="form-control" name="note" maxlength="255"></div>
                        <button class="btn btn-primary" type="submit">Update order</button>
                    </form>
                <?php endif ?>
                <h3 class="h6 mt-4">Status history</h3>
                <ul><?php foreach ($selectedOrder['events'] as $event): ?>
                    <li><?= $e(ucfirst($event['status']).' · '.$event['created_at'].($event['note']?' · '.$event['note']:'')) ?></li>
                <?php endforeach ?></ul>
            </div></section>
        <?php endif ?>
        <section class="card"><div class="card-body">
            <h2 class="h4"><?= $kind==='store'?'Store orders':'Parcel requests' ?></h2>
            <div class="table-responsive"><table class="table"><thead><tr><th>Reference</th><th>Status</th><th>Amount</th><th>Created</th></tr></thead><tbody>
            <?php foreach ($orders as $order): ?><tr>
                <td><a href="<?= $e($page.'&reference='.rawurlencode($order['reference']).'#order') ?>"><?= $e($order['reference']) ?></a></td>
                <td><?= $e(ucfirst($order['status'])) ?></td><td>NGN <?= $e($order['amount']) ?></td><td><?= $e($order['created_at']) ?></td>
            </tr><?php endforeach ?>
            <?php if (!$orders): ?><tr><td colspan="4">No orders on this page.</td></tr><?php endif ?>
            </tbody></table></div>
            <?php if ($nextPage): ?><a href="<?= $e($page.'&before_id='.$nextPage) ?>">Older orders</a><?php endif ?>
        </div></section>
    </div></main>
</div>
<?php require __DIR__ . '/layout/footer.inc.php'; require __DIR__ . '/layout/footer-propt.inc.php'; ?>
</body></html>
