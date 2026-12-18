<?php
// Only the QR encoder is bundled; image generation needs neither GD nor Imagick.
spl_autoload_register(function (string $class): void {
    foreach (['BaconQrCode\\' => '/bacon/bacon-qr-code/src/', 'DASPRiD\\Enum\\' => '/dasprid/enum/src/'] as $prefix => $directory) {
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) continue;
        $file = dirname(__DIR__) . '/lib/qrcode' . $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) require_once $file;
        return;
    }
});

function adildata_identity_qrcode(string $data): string {
    $matrix = \BaconQrCode\Encoder\Encoder::encode($data, \BaconQrCode\Common\ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
    $modules = $matrix->getWidth();
    $scale = 4; $margin = 4; $size = ($modules + $margin * 2) * $scale;
    $pixels = '';
    for ($y = -$margin; $y < $modules + $margin; $y++) {
        $line = '';
        for ($x = -$margin; $x < $modules + $margin; $x++) {
            $black = $x >= 0 && $y >= 0 && $x < $modules && $y < $modules && $matrix->get($x, $y) === 1;
            $line .= str_repeat($black ? "\x00" : "\xff", $scale);
        }
        $pixels .= str_repeat("\x00" . $line, $scale);
    }
    $chunk = fn(string $type, string $value) => pack('N', strlen($value)) . $type . $value . pack('N', crc32($type . $value));
    $compressed = gzcompress($pixels, 9);
    if ($compressed === false) throw new RuntimeException('NIN slip QR code could not be prepared.', 503);
    $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 0, 0, 0, 0)) . $chunk('IDAT', $compressed) . $chunk('IEND', '');
    return 'data:image/png;base64,' . base64_encode($png);
}
