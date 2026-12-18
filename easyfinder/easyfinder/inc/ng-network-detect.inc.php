<?php

function adildata_detect_ng_operator(string $phone): ?object
{
    $clean = preg_replace('/[\s()-]+/', '', trim($phone));
    if (preg_match('/^(?:\+?234)(\d{10})$/', $clean, $m)) {
        $clean = '0' . $m[1];
    }
    if (!preg_match('/^0(70|80|81|90|91)\d{8}$/', $clean)) {
        return null;
    }

    $p4 = substr($clean, 0, 4);
    $p5 = substr($clean, 0, 5);

    $mtn5 = ['07025', '07026'];
    $mtn4 = ['0703', '0704', '0706', '0803', '0806', '0810', '0813', '0814', '0816', '0903', '0906', '0913', '0916'];
    $airtel4 = ['0701', '0708', '0802', '0808', '0812', '0901', '0902', '0904', '0907', '0911', '0912'];
    $glo4 = ['0705', '0805', '0807', '0811', '0815', '0905', '0915'];
    $nineMobile4 = ['0809', '0817', '0818', '0908', '0909'];

    if (in_array($p5, $mtn5, true) || in_array($p4, $mtn4, true)) {
        $name = 'MTN Nigeria';
    } elseif (in_array($p4, $airtel4, true)) {
        $name = 'Airtel Nigeria';
    } elseif (in_array($p4, $glo4, true)) {
        $name = 'Glo Nigeria';
    } elseif (in_array($p4, $nineMobile4, true)) {
        $name = '9mobile (Etisalat) Nigeria';
    } else {
        $name = 'MTN Nigeria';
    }

    return (object) [
        'name' => $name,
        'logoUrls' => [],
        'senderCurrencySymbol' => '₦',
        'normalizedPhone' => $clean,
    ];
}
