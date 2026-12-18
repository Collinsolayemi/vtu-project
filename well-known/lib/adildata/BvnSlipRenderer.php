<?php

namespace Adildata;

use Dompdf\Cpdf;
use RuntimeException;

if (!class_exists(NinSlipRenderer::class, false)) {
    require_once __DIR__ . '/NinSlipRenderer.php';
}

final class BvnSlipRenderer
{
    private const PAGE_HEIGHT = 841.89;
    private const ASSETS = __DIR__ . '/bvn-assets/';
    private const FONTS = __DIR__ . '/../nin-pdf/fonts/';

    public static function pdf(array $identity): string
    {
        $variant = strtolower(trim((string) ($identity['variant'] ?? $identity['slip_type'] ?? '')));
        if ($variant === 'premium') {
            $variant = 'advanced';
        } elseif ($variant === 'standard' || ($variant === '' && !empty($identity['bvn']))) {
            $variant = stripos((string) ($identity['type'] ?? ''), 'advanced') !== false || stripos((string) ($identity['type'] ?? ''), 'premium') !== false ? 'advanced' : 'basic';
        }
        $bvn = preg_replace('/[\s-]/', '', (string) ($identity['bvn'] ?? ''));
        if (!in_array($variant, ['basic', 'advanced'], true) || !preg_match('/^[0-9]{11}$/D', $bvn)) {
            throw new RuntimeException('The saved record is not a supported BVN slip.', 422);
        }

        if (!class_exists(Cpdf::class, false)) {
            require_once dirname(__DIR__) . '/nin-pdf/Cpdf.php';
        }
        $cache = rtrim(sys_get_temp_dir(), '/\\') . '/adildata-nin-pdf';
        if (!is_dir($cache) && !@mkdir($cache, 0700, true) && !is_dir($cache)) {
            throw new RuntimeException('PDF temporary storage is unavailable.', 503);
        }
        $pdf = new Cpdf([0, 0, 595.28, self::PAGE_HEIGHT], false, $cache, $cache);
        $pdf->addInfo('Title', $variant === 'advanced' ? 'BVN Advanced Slip (Premium)' : 'BVN Basic Slip');
        $pdf->addInfo('Producer', 'ADILDATA');
        $issued = self::date((string) ($identity['issued_at'] ?? $identity['created_at'] ?? ''));
        $bvn = substr($bvn, 0, 4) . ' ' . substr($bvn, 4, 3) . ' ' . substr($bvn, 7);
        $photo = self::photo((string) ($identity['photo'] ?? ''));
        if ($variant === 'basic') {
            self::basic($pdf, $identity, $bvn, $issued, $photo);
        } else {
            self::premium($pdf, $identity, $bvn, $issued, $photo);
        }
        return $pdf->output();
    }

    private static function basic(Cpdf $pdf, array $identity, string $bvn, ?\DateTimeImmutable $issued, ?\GdImage $photo): void
    {
        $header = self::ASSETS . 'basic-header.jpg';
        self::requireAsset($header);
        $pdf->addJpegFromFile($header, 35.516, self::PAGE_HEIGHT - 108.656, 145.545, 58.14);
        self::text($pdf, 206.417, 83.7, 11.2, 'The Bank Verification Number has successfully been verified.', 'Helvetica-Bold');
        self::portrait($pdf, $photo, 'basic-holder', 34.766, 144.395, 180, 240);
        if ($issued) {
            self::text($pdf, 416.7, 137.7, 9, 'Date: ' . $issued->format(DATE_ATOM), 'Helvetica-Bold');
        }
        $pdf->setStrokeColor([0.467, 0.467, 0.467]);
        $pdf->setLineStyle(0.75);
        $pdf->rectangle(34.766, self::PAGE_HEIGHT - 109.406, 525.747, 59.64);
        $left = 238.39;
        $middle = 351.002;
        $right = 560.138;
        $top = 144.02;
        $rowsTop = 164.01;
        $rowHeight = 23.739;
        $rows = [
            'BVN' => $bvn, 'NIN' => $identity['nin'] ?? '',
            'First Name' => $identity['first_name'] ?? '', 'Last Name' => $identity['last_name'] ?? '',
            'Middle Name' => $identity['middle_name'] ?? '', 'Phone' => $identity['phone_number'] ?? '',
            'Email' => $identity['email'] ?? '', 'Date of birth' => self::displayDate($identity['date_of_birth'] ?? ''),
            'Gender' => self::gender($identity), 'Enrollment Bank' => $identity['enrollment_bank'] ?? '',
            'Enrollment Branch' => $identity['enrollment_branch'] ?? '', 'Registration Date' => self::displayDate($identity['registration_date'] ?? ''),
            'Address' => $identity['address'] ?? '',
        ];
        $bottom = $rowsTop + count($rows) * $rowHeight;
        $pdf->rectangle($left, self::PAGE_HEIGHT - $bottom, $right - $left, $bottom - $top);
        $pdf->line($middle, self::PAGE_HEIGHT - $rowsTop, $middle, self::PAGE_HEIGHT - $bottom);
        self::text($pdf, 354.256, 157.8, 9, 'Personal Information', 'Helvetica-Bold', 0, [0.467, 0.467, 0.467]);
        $index = 0;
        foreach ($rows as $label => $value) {
            $y = $rowsTop + $index++ * $rowHeight;
            $pdf->line($left, self::PAGE_HEIGHT - $y, $right, self::PAGE_HEIGHT - $y);
            self::text($pdf, 246.266, $y + 15.1, 9, $label, 'Helvetica-Bold');
            self::text($pdf, 358.878, $y + 15.1, 9, (string) $value, 'Helvetica', 193);
        }
    }

    private static function premium(Cpdf $pdf, array $identity, string $bvn, ?\DateTimeImmutable $issued, ?\GdImage $photo): void
    {
        self::text($pdf, 155.83, 41.57, 11, 'Please find below your new High Resolution BVN Slip.', 'Helvetica-Bold');
        self::text($pdf, 138.4, 55.74, 11, 'You may cut it out of the paper, fold and laminate as desired.', 'Helvetica-Bold');
        self::text($pdf, 135.95, 69.92, 11, 'Please DO NOT allow others to make copies of your BVN Slip.', 'Helvetica-Bold');
        $front = self::ASSETS . 'premium-front.png';
        $back = self::ASSETS . 'premium-back.png';
        self::requireAsset($front);
        self::requireAsset($back);
        $pdf->addPngFromFile($front, 170.08, self::PAGE_HEIGHT - 303.31, 246.61, 147.4);
        $pdf->addPngFromFile($back, 171.78, self::PAGE_HEIGHT - 462.05, 248.03, 150.24);
        self::portrait($pdf, $photo, 'premium-holder', 180, 201.26, 51.02, 68.03);
        $pdf->setFillTransparency('Normal', 0.38);
        self::portrait($pdf, $photo, 'premium-holder-ghost', 180, 257.95, 28.35, 39.75);
        $pdf->setFillTransparency('Normal', 1);
        $otherNames = trim(($identity['first_name'] ?? '') . ' ' . ($identity['middle_name'] ?? ''));
        self::text($pdf, 247.75, 216.12, 7, mb_strtoupper((string) ($identity['last_name'] ?? ''), 'UTF-8'), 'Helvetica-Bold', 153);
        self::text($pdf, 247.75, 240.21, 7, mb_strtoupper($otherNames, 'UTF-8'), 'Helvetica-Bold', 153);
        self::text($pdf, 247.75, 264.61, 8, self::displayDate($identity['date_of_birth'] ?? ''), 'Helvetica-Bold', 62);
        self::text($pdf, 314.65, 263.47, 8, self::gender($identity), 'Helvetica-Bold', 36);
        self::text($pdf, 357.17, 263.76, 8, $issued ? $issued->format('d M Y') : '', 'Helvetica-Bold', 53);
        self::requireAsset(self::ASSETS . 'ocrb10.afm');
        self::requireAsset(self::ASSETS . 'ocrb10.pfb');
        $pdf->selectFont(self::ASSETS . 'ocrb10', 'WinAnsiEncoding');
        $pdf->setColor([0.035, 0.157, 0.435]);
        $pdf->addText(229.61, self::PAGE_HEIGHT - 293.95, 18, $bvn, 0, 0, -2.18);
    }

    private static function text(Cpdf $pdf, float $x, float $y, float $size, string $value,
        string $font, float $width = 0, array $color = [0, 0, 0]): void
    {
        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? '';
        if ($value === '') return;
        $pdf->selectFont(self::FONTS . $font, 'WinAnsiEncoding');
        while ($width > 0 && $size > 4 && $pdf->getTextWidth($size, $value) > $width) $size -= 0.25;
        if ($width > 0 && $pdf->getTextWidth($size, $value) > $width) {
            while ($value !== '' && $pdf->getTextWidth($size, $value . '...') > $width) {
                $value = mb_substr($value, 0, -1, 'UTF-8');
            }
            $value .= '...';
        }
        $pdf->setColor($color);
        $pdf->addText($x, self::PAGE_HEIGHT - $y, $size, $value);
    }

    private static function photo(string $encoded): ?\GdImage
    {
        if ($encoded === '' || !function_exists('imagecreatefromstring')) return null;
        try {
            $bytes = base64_decode(explode(',', NinSlipRenderer::image($encoded), 2)[1], true);
            return @imagecreatefromstring($bytes) ?: null;
        } catch (RuntimeException $error) {
            return null;
        }
    }

    private static function portrait(Cpdf $pdf, ?\GdImage $photo, string $name, float $x, float $y, float $w, float $h): void
    {
        if (!$photo) return;
        $sourceWidth = imagesx($photo);
        $sourceHeight = imagesy($photo);
        $ratio = $w / $h;
        $width = max(1, (int) round(min($sourceWidth, $sourceHeight * $ratio)));
        $height = max(1, (int) round(min($sourceHeight, $sourceWidth / $ratio)));
        $cropped = imagecrop($photo, ['x' => intdiv($sourceWidth - $width, 2), 'y' => intdiv($sourceHeight - $height, 2),
            'width' => $width, 'height' => $height]);
        if ($cropped) {
            $pdf->addImagePng($cropped, $name, $x, self::PAGE_HEIGHT - $y - $h, $w, $h);
        }
    }

    private static function gender(array $identity): string
    {
        return match (strtolower(trim((string) ($identity['gender'] ?? '')))) {
            'female', 'f' => 'F',
            'male', 'm' => 'M',
            default => (string) ($identity['gender'] ?? ''),
        };
    }

    private static function date(string $value): ?\DateTimeImmutable
    {
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}(?:[ T].+)?$/D', $value)) return null;
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('Africa/Lagos'));
        } catch (\Exception $error) {
            return null;
        }
    }

    private static function displayDate(string $value): string
    {
        return self::date($value)?->format('d M Y') ?? $value;
    }

    private static function requireAsset(string $file): void
    {
        if (!is_readable($file)) throw new RuntimeException('The BVN slip artwork is unavailable.', 503);
    }
}
