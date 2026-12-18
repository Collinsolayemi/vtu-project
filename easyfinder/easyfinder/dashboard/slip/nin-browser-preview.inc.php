<?php
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$portrait = null;
try {
    $portrait = \Adildata\NinSlipRenderer::image((string)($data['photo'] ?? ''));
} catch (RuntimeException $error) {
    if ($error->getCode() !== 422) throw $error;
}
$fields = [
    'NIN' => 'nin', 'First name' => 'first_name', 'Middle name' => 'middle_name',
    'Surname' => 'last_name', 'Date of birth' => 'date_of_birth', 'Gender' => 'gender',
];
if ($slipType === 'regular') {
    $fields += ['Tracking ID' => 'tracking_id', 'Address' => 'residence_adressline',
        'Local government area' => 'residence_lga', 'State' => 'residence_state'];
} else {
    $fields['Phone number'] = 'phone_number';
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($title) ?></title>
    <style>
        body { margin: 0; color: #172520; background: #f1f4f2; font: 16px/1.5 Arial, sans-serif; }
        nav, main { box-sizing: border-box; max-width: 800px; margin: 0 auto; padding: 20px; }
        nav { display: flex; flex-wrap: wrap; gap: 12px 24px; }
        a { color: #14543e; }
        main { background: #fff; border: 1px solid #c5d1c9; }
        h1 { margin: 0 0 20px; font-size: 24px; }
        .details { display: flex; flex-wrap: wrap; gap: 20px; align-items: flex-start; }
        img { width: 120px; max-height: 175px; object-fit: contain; }
        dl { flex: 1 1 260px; margin: 0; }
        dl div { display: grid; grid-template-columns: minmax(95px, 1fr) minmax(0, 2fr); gap: 12px; border-top: 1px solid #e2e7e3; padding: 8px 0; }
        dt { font-weight: 600; }
        dd { margin: 0; overflow-wrap: anywhere; }
        @media print { nav { display: none; } body { background: #fff; } }
    </style>
</head>
<body>
    <nav aria-label="Slip actions">
        <a href="<?= $download ?>">Download PDF</a>
        <a href="<?= $preview ?>" target="_blank" rel="noopener">Open PDF</a>
        <?= $provider ?>
        <a href="../nin_search_verification.php">Back to NIN slips</a>
    </nav>
    <main>
        <h1><?= $escape($title) ?></h1>
        <div class="details">
            <?php if ($portrait !== null): ?>
                <img src="<?= $escape($portrait) ?>" alt="Slip holder photo">
            <?php endif; ?>
            <dl>
                <?php foreach ($fields as $label => $field): ?>
                    <div><dt><?= $escape($label) ?></dt><dd><?= $escape($data[$field] ?? '') ?></dd></div>
                <?php endforeach; ?>
            </dl>
        </div>
    </main>
</body>
</html>
