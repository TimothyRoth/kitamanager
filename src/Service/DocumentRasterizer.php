<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Replaces an uploaded PDF or Word document in place by a JPEG of its first
 * page. Needs the programs "soffice" (LibreOffice) and "pdftoppm" (poppler)
 * on the machine; bin/update.sh installs them. A machine without them offers
 * no document upload (isAvailable).
 */
final readonly class DocumentRasterizer
{
    public const MIME_TYPES = [self::PDF, ...self::WORD_MIME_TYPES];

    private const PDF = 'application/pdf';

    private const WORD_MIME_TYPES = [
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.oasis.opendocument.text',
        'text/rtf',
    ];

    private const OFFICE_PROGRAM = 'soffice';
    private const PDF_PROGRAM = 'pdftoppm';

    private const JPEG_QUALITY = 90;

    /** Longest run granted to one program before it is stopped. */
    private const TIMEOUT_SECONDS = 45;

    public function __construct(
        private LoggerInterface $logger,
        private Filesystem $filesystem,
    ) {
    }

    public function isAvailable(): bool
    {
        $finder = new ExecutableFinder();

        return null !== $finder->find(self::OFFICE_PROGRAM) && null !== $finder->find(self::PDF_PROGRAM);
    }

    public function isDocument(string $path): bool
    {
        return in_array($this->mimeTypeOf($path), self::MIME_TYPES, true);
    }

    /**
     * @throws DocumentConversionException with a user-facing German message
     */
    public function replaceWithFirstPage(string $path): void
    {
        $workDirectory = sys_get_temp_dir() . '/km_document_' . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($workDirectory);

        try {
            $pdf = self::PDF === $this->mimeTypeOf($path) ? $path : $this->convertToPdf($path, $workDirectory);
            $this->filesystem->copy($this->renderFirstPage($pdf, $workDirectory), $path, true);
            clearstatcache(true, $path);
        } catch (ProcessException $e) {
            $this->logger->error('Converting an uploaded document failed.', ['exception' => $e]);

            throw new DocumentConversionException('Das Dokument konnte nicht in ein Bild umgewandelt werden. Bitte prüfen Sie, ob es beschädigt oder mit einem Passwort geschützt ist, oder laden Sie es als Bild hoch.', 0, $e);
        } finally {
            $this->filesystem->remove($workDirectory);
        }
    }

    private function mimeTypeOf(string $path): ?string
    {
        return MimeTypes::getDefault()->guessMimeType($path);
    }

    private function convertToPdf(string $path, string $workDirectory): string
    {
        $document = $workDirectory . '/document';
        $this->filesystem->copy($path, $document);

        // LibreOffice wants a writable profile and home directory, which the
        // web server's user has not, and two conversions at the same time must
        // not share a profile: each run gets its own inside the work directory.
        $this->run([
            self::OFFICE_PROGRAM,
            '--headless',
            '-env:UserInstallation=file://' . $workDirectory . '/profile',
            '--convert-to', 'pdf',
            '--outdir', $workDirectory,
            $document,
        ], ['HOME' => $workDirectory]);

        return $document . '.pdf';
    }

    private function renderFirstPage(string $pdf, string $workDirectory): string
    {
        $this->run([
            self::PDF_PROGRAM,
            '-f', '1',
            '-l', '1',
            '-singlefile',
            '-jpeg',
            '-jpegopt', 'quality=' . self::JPEG_QUALITY,
            '-scale-to', (string) ImageDownscaler::START_EDGE,
            $pdf,
            $workDirectory . '/page',
        ]);

        return $workDirectory . '/page.jpg';
    }

    /**
     * @param string[]              $command
     * @param array<string, string> $environment
     */
    private function run(array $command, array $environment = []): void
    {
        (new Process($command, null, $environment, null, self::TIMEOUT_SECONDS))->mustRun();
    }
}
