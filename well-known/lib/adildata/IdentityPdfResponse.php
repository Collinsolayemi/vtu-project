<?php

namespace Adildata;

final class IdentityPdfResponse
{
    public static function discardOutput(int $level): void
    {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }

    public static function send(string $pdf, string $filename, bool $inline): void
    {
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
    }

    public static function privateHeaders(): void
    {
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
    }

    public static function sendDocument(string $pdf, string $filename, bool $inline, array $input, int $outputLevel, ?array $slipData = null): void
    {
        $format = $input['format'] ?? 'pdf';
        if ($format === 'pdf') {
            self::discardOutput($outputLevel);
            self::send($pdf, $filename, $inline);
            return;
        }
        if ($format !== 'png') {
            throw new \RuntimeException('Use format=pdf or format=png.', 400);
        }
        $page = $input['page'] ?? '1';
        if ((!is_string($page) && !is_int($page)) || !preg_match('/^[1-9][0-9]{0,5}$/D', (string) $page)) {
            throw new \RuntimeException('Page must be a positive integer.', 400);
        }
        require_once __DIR__ . '/IdentitySlipPreview.php';
        $image = IdentitySlipPreview::png($pdf, (int) $page, $slipData);
        self::discardOutput($outputLevel);
        header('Content-Type: image/png');
        header('Content-Disposition: inline; filename="' . basename($filename, '.pdf') . '-page-' . $page . '.png"');
        header('Content-Length: ' . strlen($image));
        echo $image;
    }
}
