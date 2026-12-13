<?php

namespace Tests\Feature\Domains\Documents\Support;

use Illuminate\Http\UploadedFile;

final class StoreDocumentFixture
{
    public static function pdfBytes(): string
    {
        return self::buildPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>',
        ]);
    }

    public static function pdfUpload(string $name = 'contrat.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::pdfBytes());
    }

    /**
     * @param  array<int, string>  $objects
     */
    private static function buildPdf(array $objects): string
    {
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$body."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $maxObject = max(array_keys($objects));
        $pdf .= 'xref'."\n".'0 '.($maxObject + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($number = 1; $number <= $maxObject; $number++) {
            $pdf .= isset($offsets[$number])
                ? sprintf("%010d 00000 n \n", $offsets[$number])
                : "0000000000 65535 f \n";
        }

        $pdf .= 'trailer'."\n".'<< /Size '.($maxObject + 1).' /Root 1 0 R >>'."\n";
        $pdf .= 'startxref'."\n".$xrefOffset."\n%%EOF\n";

        return $pdf;
    }
}
