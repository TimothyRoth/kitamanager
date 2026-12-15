<?php

namespace App\Tests;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Generated pictures and documents in a temporary folder of their own.
 */
trait ImageFixturesTrait
{
    private string $tmpDir;

    private function createTempDir(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/km_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir);
    }

    private function removeTempDir(): void
    {
        (new Filesystem())->remove($this->tmpDir);
    }

    /**
     * @param int $noise number of random pixels; they keep the file from compressing well
     */
    private function makeJpeg(string $name, int $width = 120, int $height = 80, int $quality = 90, int $noise = 0): string
    {
        $path = $this->tmpDir . '/' . $name;
        $image = imagecreatetruecolor($width, $height);
        for ($i = 0; $i < $noise; $i++) {
            $colour = imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255));
            imagesetpixel($image, random_int(0, $width - 1), random_int(0, $height - 1), $colour);
        }
        imagejpeg($image, $path, $quality);

        return $path;
    }

    /**
     * @param array<array{int, int}> $pageSizes width and height in points, one entry per empty page
     */
    /**
     * For kernel tests: a JPEG in the user's folder of the uploads.
     *
     * @return string its address
     */
    private function storedJpeg(int $userId, string $name, int $width = 120, int $height = 80): string
    {
        $folder = static::getContainer()->getParameter('uploads_directory') . '/' . $userId;
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        copy($this->makeJpeg($name, $width, $height), $folder . '/' . $name);

        return '/uploads/' . $userId . '/' . $name;
    }

    private function makeGif(string $name, int $width = 120, int $height = 80): string
    {
        $path = $this->tmpDir . '/' . $name;
        $image = imagecreate($width, $height);
        imagecolorallocate($image, 200, 40, 40);
        imagegif($image, $path);

        return $path;
    }

    /**
     * A PNG that is transparent everywhere but in its middle.
     */
    private function makeTransparentPng(string $name, int $width = 120, int $height = 80): string
    {
        $path = $this->tmpDir . '/' . $name;
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, (int) ($width / 4), (int) ($height / 4), (int) ($width * 3 / 4), (int) ($height * 3 / 4), imagecolorallocatealpha($image, 40, 90, 200, 0));
        imagepng($image, $path);

        return $path;
    }

    private function makePdf(string $name, array $pageSizes = [[842, 595]]): string
    {
        $pageNumbers = range(3, count($pageSizes) + 2);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => sprintf('<< /Type /Pages /Kids [%s 0 R] /Count %d >>', implode(' 0 R ', $pageNumbers), count($pageSizes)),
        ];
        foreach (array_values($pageSizes) as $index => [$width, $height]) {
            $objects[$pageNumbers[$index]] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] >>', $width, $height);
        }

        $pdf = "%PDF-1.4\n";
        $crossReferences = "0000000000 65535 f \n";
        foreach ($objects as $number => $body) {
            $crossReferences .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= sprintf("%d 0 obj\n%s\nendobj\n", $number, $body);
        }
        $size = count($objects) + 1;
        $pdf .= sprintf("xref\n0 %d\n%strailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", $size, $crossReferences, $size, strlen($pdf));

        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $pdf);

        return $path;
    }

    /**
     * A one-page PDF filled with a picture of random pixels: its first page
     * becomes a JPEG far above the size a TV can show.
     */
    private function makeNoisyPdf(string $name): string
    {
        $width = 800;
        $height = 565;
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /XObject << /Noise 4 0 R >> >> /Contents 5 0 R >>',
            4 => $this->pdfStream(
                sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8', $width, $height),
                random_bytes($width * $height * 3)
            ),
            5 => $this->pdfStream('', 'q 842 0 0 595 0 0 cm /Noise Do Q'),
        ];

        $pdf = "%PDF-1.4\n";
        $crossReferences = "0000000000 65535 f \n";
        foreach ($objects as $number => $body) {
            $crossReferences .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= sprintf("%d 0 obj\n%s\nendobj\n", $number, $body);
        }
        $pdf .= sprintf("xref\n0 6\n%strailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", $crossReferences, strlen($pdf));

        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $pdf);

        return $path;
    }

    private function pdfStream(string $dictionary, string $bytes): string
    {
        return sprintf("<< %s /Length %d >>\nstream\n%s\nendstream", $dictionary, strlen($bytes), $bytes);
    }

    /**
     * Runs the action as on a machine that has neither LibreOffice nor poppler.
     */
    private function whileTheDocumentConvertersAreMissing(callable $action): void
    {
        $path = getenv('PATH');
        putenv('PATH=/nowhere');

        try {
            $action();
        } finally {
            putenv('PATH=' . $path);
        }
    }

    private function makeDamagedPdf(string $name): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, "%PDF-1.4\nnothing a PDF reader could use");

        return $path;
    }

    /**
     * A two-page text document in a format Word reads and writes.
     */
    private function makeRtf(string $name): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, '{\\rtf1\\ansi Elternbrief\\page Zweite Seite}');

        return $path;
    }
}
