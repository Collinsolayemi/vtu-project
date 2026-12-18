<?php

namespace Adildata;

use RuntimeException;

final class IdentitySlipPreview
{
    public static function png(string $pdf, int $page, ?array $slipData = null): string
    {
        if ($page < 1) {
            throw new RuntimeException('Page must be a positive integer.', 400);
        }

        $binary = getenv('IDENTITY_PDFTOPPM_PATH') ?: '/usr/bin/pdftoppm';
        if (function_exists('proc_open') && is_executable($binary) && is_file($binary)) {
            return self::renderWithPdftoppm($binary, $pdf, $page);
        }

        if (extension_loaded('imagick') && class_exists(\Imagick::class) && self::hasGhostscript()) {
            try {
                return self::renderWithImagick($pdf, $page);
            } catch (RuntimeException $error) {
                if ($error->getCode() === 404 || $slipData === null) {
                    throw $error;
                }
            } catch (\Throwable $error) {
                if ($slipData === null) {
                    // Fall through to GD renderer if available.
                }
            }
        }

        if ($slipData !== null && extension_loaded('gd')) {
            if ($page > 1) {
                throw new RuntimeException('This page does not exist in the slip PDF.', 404);
            }
            return self::renderWithGd($slipData);
        }

        throw new RuntimeException('The slip preview renderer is unavailable.', 503);
    }

    private static function renderWithPdftoppm(string $binary, string $pdf, int $page): string
    {
        $streams = [];
        try {
            for ($i = 0; $i < 3; $i++) {
                $stream = tmpfile();
                if ($stream === false) {
                    throw new RuntimeException('Private preview storage is unavailable.', 503);
                }
                $streams[] = $stream;
            }
            if (fwrite($streams[0], $pdf) !== strlen($pdf) || !rewind($streams[0])) {
                throw new RuntimeException('The PDF could not be prepared for preview.', 503);
            }
            $process = @proc_open(
                [$binary, '-q', '-png', '-singlefile', '-scale-to', '1600', '-f', (string) $page, '-l', (string) $page, '-'],
                $streams,
                $pipes,
                null,
                null,
                ['bypass_shell' => true]
            );
            if (!is_resource($process)) {
                throw new RuntimeException('The slip preview renderer could not start.', 503);
            }
            try {
                $deadline = hrtime(true) + 12_000_000_000;
                do {
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        break;
                    }
                    if (hrtime(true) >= $deadline) {
                        throw new RuntimeException('The slip preview took too long to render.', 503);
                    }
                    usleep(10000);
                } while (true);
            } finally {
                if (!empty($status['running'])) {
                    proc_terminate($process, 9);
                }
                proc_close($process);
            }
            if ($status['exitcode'] !== 0) {
                rewind($streams[2]);
                if (str_contains(strtolower((string) fread($streams[2], 512)), 'wrong page range')) {
                    throw new RuntimeException('This page does not exist in the slip PDF.', 404);
                }
                throw new RuntimeException('The saved PDF could not be rendered as an image.', 422);
            }

            rewind($streams[1]);
            $image = stream_get_contents($streams[1], 12 * 1024 * 1024);
            if (!is_string($image) || !str_starts_with($image, "\x89PNG\r\n\x1a\n")
                || !str_ends_with($image, "IEND\xae\x42\x60\x82")) {
                throw new RuntimeException('The slip renderer did not return a complete PNG.', 503);
            }
            return $image;
        } finally {
            foreach ($streams as $stream) {
                fclose($stream);
            }
        }
    }

    private static function hasGhostscript(): bool
    {
        foreach (['/usr/bin/gs', '/usr/local/bin/gs', '/opt/homebrew/bin/gs'] as $path) {
            if (is_file($path) && is_executable($path)) {
                return true;
            }
        }
        return false;
    }

    private static function renderWithImagick(string $pdf, int $page): string
    {
        $imagick = new \Imagick();
        $imagick->setResolution(150, 150);
        $imagick->readImageBlob($pdf . '[' . ($page - 1) . ']');
        $imagick->setImageFormat('png');
        $imagick->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
        $blob = $imagick->getImageBlob();
        $imagick->clear();
        $imagick->destroy();
        if (!is_string($blob) || !str_starts_with($blob, "\x89PNG\r\n\x1a\n")) {
            throw new RuntimeException('The slip renderer did not return a complete PNG.', 503);
        }
        return $blob;
    }

    private static function renderWithGd(array $data): string
    {
        $width = 1200;
        $height = 820;
        $img = imagecreatetruecolor($width, $height);
        if (!$img) {
            throw new RuntimeException('The slip preview renderer could not initialize GD.', 503);
        }

        $bg = imagecolorallocate($img, 246, 249, 247);
        $white = imagecolorallocate($img, 255, 255, 255);
        $green = imagecolorallocate($img, 18, 92, 58);
        $accent = imagecolorallocate($img, 30, 130, 82);
        $dark = imagecolorallocate($img, 24, 34, 30);
        $muted = imagecolorallocate($img, 95, 110, 102);
        $border = imagecolorallocate($img, 208, 220, 214);

        imagefilledrectangle($img, 0, 0, $width, $height, $bg);
        imagefilledrectangle($img, 36, 36, $width - 36, $height - 36, $white);
        imagerectangle($img, 36, 36, $width - 36, $height - 36, $border);

        // Header bar
        imagefilledrectangle($img, 36, 36, $width - 36, 126, $green);
        $isBvn = ($data['kind'] ?? '') === 'bvn' || isset($data['bvn']);
        $title = $isBvn
            ? (($data['variant'] ?? '') === 'advanced' ? 'BANK VERIFICATION NUMBER (BVN) - ADVANCED SLIP' : 'BANK VERIFICATION NUMBER (BVN) SLIP')
            : strtoupper((string) ($data['type'] ?? (($data['slip_type'] ?? 'NIN') . ' NIN SLIP')));
        imagestring($img, 5, 64, 62, 'FEDERAL REPUBLIC OF NIGERIA - IDENTITY SLIP PREVIEW', $white);
        imagestring($img, 4, 64, 90, $title, imagecolorallocate($img, 210, 240, 224));

        // Photo on left
        $photoX = 64;
        $photoY = 156;
        $photoW = 200;
        $photoH = 230;
        imagerectangle($img, $photoX, $photoY, $photoX + $photoW, $photoY + $photoH, $border);
        $photoRaw = self::decodeBase64Image((string) ($data['photo'] ?? $data['base64Image'] ?? $data['image'] ?? ''));
        if ($photoRaw !== null) {
            $photoRes = @imagecreatefromstring($photoRaw);
            if ($photoRes) {
                imagecopyresampled($img, $photoRes, $photoX + 2, $photoY + 2, 0, 0, $photoW - 4, $photoH - 4, imagesx($photoRes), imagesy($photoRes));
                imagedestroy($photoRes);
            }
        } else {
            imagestring($img, 3, $photoX + 55, $photoY + 105, 'NO PHOTO', $muted);
        }

        // QR code on bottom left if present
        $qrRaw = self::decodeBase64Image((string) ($data['qr_code'] ?? $data['qrcode'] ?? ''));
        if ($qrRaw !== null) {
            $qrRes = @imagecreatefromstring($qrRaw);
            if ($qrRes) {
                imagecopyresampled($img, $qrRes, $photoX, 415, 0, 0, 170, 170, imagesx($qrRes), imagesy($qrRes));
                imagedestroy($qrRes);
            }
        }

        // Fields
        $fields = $isBvn ? [
            'BVN' => $data['bvn'] ?? '',
            'Surname' => $data['last_name'] ?? $data['surname'] ?? '',
            'First Name' => $data['first_name'] ?? $data['firstname'] ?? '',
            'Middle Name' => $data['middle_name'] ?? $data['middlename'] ?? '',
            'Date of Birth' => $data['date_of_birth'] ?? $data['dob'] ?? '',
            'Gender' => $data['gender'] ?? '',
            'Phone' => $data['phone_number1'] ?? $data['phone_number'] ?? $data['phone'] ?? '',
            'Email' => $data['email'] ?? '',
            'Enrollment Bank' => $data['enrollment_bank'] ?? '',
            'Enrollment Branch' => $data['enrollment_branch'] ?? '',
            'Address' => $data['residential_address'] ?? $data['address'] ?? '',
            'Issued At' => $data['issued_at'] ?? date('Y-m-d H:i:s'),
        ] : [
            'NIN' => $data['nin'] ?? '',
            'Tracking ID' => $data['tracking_id'] ?? '',
            'Surname' => $data['surname'] ?? $data['last_name'] ?? '',
            'First Name' => $data['firstname'] ?? $data['first_name'] ?? '',
            'Middle Name' => $data['middlename'] ?? $data['middle_name'] ?? '',
            'Date of Birth' => $data['birthdate'] ?? $data['dob'] ?? '',
            'Gender' => $data['gender'] ?? '',
            'Phone' => $data['telephoneno'] ?? $data['phone'] ?? '',
            'Address' => $data['residence_address'] ?? $data['address'] ?? '',
            'State / LGA' => trim(((string) ($data['residence_state'] ?? '')) . ' / ' . ((string) ($data['residence_lga'] ?? '')), ' /'),
            'Slip Type' => strtoupper((string) ($data['slip_type'] ?? '')),
            'Issued At' => $data['issued_at'] ?? date('Y-m-d H:i:s'),
        ];

        $xLabel = 300;
        $xValue = 510;
        $y = 160;
        foreach ($fields as $label => $value) {
            $valStr = trim((string) $value);
            if ($valStr === '') {
                $valStr = '-';
            }
            if (strlen($valStr) > 58) {
                $valStr = substr($valStr, 0, 55) . '...';
            }
            imagestring($img, 4, $xLabel, $y, $label . ':', $muted);
            imagestring($img, 5, $xValue, $y, $valStr, $label === 'NIN' || $label === 'BVN' ? $accent : $dark);
            imageline($img, $xLabel, $y + 28, $width - 64, $y + 28, $border);
            $y += 44;
        }

        imagestring($img, 3, 64, $height - 68, 'Preview rendered cleanly. Use "Download PDF" or "Open / Print PDF" for the full printable document.', $muted);

        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        imagedestroy($img);

        if (!is_string($png) || !str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            throw new RuntimeException('The slip renderer did not return a complete PNG.', 503);
        }
        return $png;
    }

    private static function decodeBase64Image(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (str_starts_with($raw, 'data:image/')) {
            $comma = strpos($raw, ',');
            if ($comma !== false) {
                $raw = substr($raw, $comma + 1);
            }
        }
        $decoded = base64_decode($raw, true);
        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }
}
