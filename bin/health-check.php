<?php

// Exits 0 when the login page renders in the current environment and, on a
// machine that has the document converters, a Word document can be turned
// into a picture; 1 otherwise.
// Run by bin/update.sh after every deployment.

use App\Kernel;
use App\Service\DocumentConversionException;
use App\Service\DocumentRasterizer;
use Psr\Log\NullLogger;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$status = $kernel->handle(Request::create('/admin'))->getStatusCode();

if (200 !== $status) {
    fwrite(STDERR, sprintf("The login page answers with HTTP %d. See var/log/ for the reason.\n", $status));
    exit(1);
}

echo "The login page loads.\n";

$rasterizer = new DocumentRasterizer(new NullLogger(), new Filesystem());

if (!$rasterizer->isAvailable()) {
    fwrite(STDERR, "WARNING: LibreOffice (soffice) or poppler (pdftoppm) is missing. PDF and Word uploads are switched off.\n");
    exit(0);
}

// A Word document passes through both converters: LibreOffice makes a PDF of
// it, poppler a picture of that.
$document = tempnam(sys_get_temp_dir(), 'km_health_');
file_put_contents($document, '{\rtf1\ansi Test}');

try {
    $rasterizer->replaceWithFirstPage($document);
} catch (DocumentConversionException $e) {
    fwrite(STDERR, sprintf("A Word document cannot be turned into a picture: %s\n", $e->getPrevious()->getMessage()));
    exit(1);
} finally {
    unlink($document);
}

echo "Documents are converted.\n";
