<?php

namespace Adildata;

use Dompdf\Cpdf;
use RuntimeException;

final class VirtualNinSlipRenderer
{
    public static function pdf(array $slip, string $artwork): string
    {
        if (!class_exists(Cpdf::class, false)) require_once dirname(__DIR__) . '/nin-pdf/Cpdf.php';
        $cache = rtrim(sys_get_temp_dir(), '/\\') . '/adildata-nin-pdf';
        if (!is_dir($cache) && !@mkdir($cache, 0700, true) && !is_dir($cache)) {
            throw new RuntimeException('PDF temporary storage is unavailable.', 503);
        }
        $height = 595.28;
        $pdf = new Cpdf([0, 0, 841.89, $height], false, $cache, $cache);
        $pdf->addInfo('Title', 'Virtual NIN Slip');
        $pdf->addInfo('Producer', 'ADILDATA');
        $fonts = dirname(__DIR__) . '/nin-pdf/fonts/';
        $text = static function (float $x, float $top, float $size, string $value, string $font = 'Helvetica',
            float $width = 0) use ($pdf, $height, $fonts): void {
            $value = preg_replace('/[\r\n\t]+/', ' ', trim($value));
            $pdf->selectFont($fonts . $font, 'WinAnsiEncoding');
            if ($width > 0) {
                while ($size > 5 && $pdf->getTextWidth($size, $value) > $width) $size -= 0.25;
            }
            $pdf->addText($x, $height - $top - $size, $size, $value);
        };
        $png = static function (string $name, float $x, float $top, float $w, float $h) use ($pdf, $height, $artwork): void {
            $path = $artwork . '/' . $name . '.png';
            if (is_readable($path)) $pdf->addPngFromFile($path, $x, $height - $top - $h, $w, $h);
        };
        $picture = static function (string $value, string $key, float $x, float $top, float $w, float $h)
            use ($pdf, $height): void {
            try {
                $source = NinSlipRenderer::image($value);
                $image = @imagecreatefromstring(base64_decode(explode(',', $source, 2)[1], true));
            } catch (RuntimeException $error) {
                return;
            }
            if (!$image) return;
            $scale = min($w / imagesx($image), $h / imagesy($image));
            $width = imagesx($image) * $scale;
            $imageHeight = imagesy($image) * $scale;
            $pdf->addImagePng($image, $key, $x + ($w - $width) / 2, $height - $top - $imageHeight, $width, $imageHeight);
            imagedestroy($image);
        };

        $pdf->setStrokeColor([0.79, 0.81, 0.8]);
        $pdf->rectangle(36, $height - 438, 770, 400);
        $pdf->selectFont($fonts . 'Helvetica-Bold', 'WinAnsiEncoding');
        $pdf->setColor([0.92, 0.93, 0.92]);
        foreach ([[66, 340], [216, 346], [493, 368]] as [$x, $top]) {
            $pdf->addText($x, $height - $top, 37, (string) ($slip['nin'] ?? ''), -33);
        }
        $pdf->setColor([0.1, 0.13, 0.11]);
        $png('nimc-icon', 379, 54, 84, 46);
        $text(324, 108, 17, 'Verification-as-a-Service', 'Helvetica-Bold');
        $pdf->rectangle(59, $height - 318, 368, 174);
        $png('coat-of-arm', 218, 153, 48, 33);
        $picture((string) ($slip['photo'] ?? ''), 'virtual-portrait', 72, 194, 87, 96);
        $given = (string) ($slip['first_name'] ?? '');
        $surname = (string) ($slip['last_name'] ?? '');
        $birth = (string) ($slip['date_of_birth'] ?? '');
        if ($birth !== '') {
            try { $birth = strtoupper((new \DateTimeImmutable($birth))->format('j M Y')); } catch (\Exception $error) {}
        }
        $text(171, 194, 8, 'Surname/Nom');
        $text(171, 205, 11, $surname, 'Helvetica-Bold', 148);
        $text(171, 222, 8, 'Given Names');
        $text(171, 233, 11, $given, 'Helvetica-Bold', 148);
        $text(171, 251, 8, 'Date of Birth');
        $text(171, 262, 11, $birth, 'Helvetica-Bold', 148);
        $text(358, 186, 10, 'NGA', 'Helvetica-Bold');
        $qr = (string) ($slip['qrcode'] ?? '');
        $picture($qr, 'virtual-small-qr', 335, 200, 73, 73);
        $text(135, 299, 10, 'This document has been verified by NIMC', 'Helvetica-Bold');
        $text(450, 192, 10, 'Surname/Nom');
        $text(450, 207, 20, mb_strtoupper($surname), 'Helvetica-Bold', 165);
        $text(450, 243, 10, 'Given Names');
        $text(450, 258, 20, mb_strtoupper($given), 'Helvetica-Bold', 165);
        $picture($qr, 'virtual-large-qr', 627, 155, 152, 152);

        $x = 60;
        $pdf->setColor([0.94, 0.95, 0.94]);
        $pdf->filledRectangle($x, $height - 372, 720, 26);
        $pdf->setColor([0.1, 0.13, 0.11]);
        $fields = [
            ['Timestamp', $slip['ts'] ?? '', 150], ['Transaction ID', $slip['txid'] ?? '', 212],
            ['Verification Type', 'TOKEN', 110], ['Verification Status', 'OK', 110],
            ['Verification Agent ID', $slip['agent_id'] ?? '', 138],
        ];
        foreach ($fields as [$label, $value, $width]) {
            $pdf->rectangle($x, $height - 401, $width, 55);
            $text($x + 8, 354, 9, $label, 'Helvetica-Bold');
            $text($x + 8, 381, 9, (string) $value, 'Helvetica', $width - 16);
            $x += $width;
        }
        return $pdf->output();
    }
}
