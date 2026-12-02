<?php

namespace App\Tests\Service;

use App\Service\DocumentConversionException;
use App\Service\DocumentRasterizer;
use App\Service\ImageDownscaler;
use App\Tests\ImageFixturesTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

final class DocumentRasterizerTest extends TestCase
{
    use ImageFixturesTrait;

    private const A4_LANDSCAPE = [842, 595];
    private const A4_PORTRAIT = [595, 842];

    private DocumentRasterizer $rasterizer;

    protected function setUp(): void
    {
        $this->rasterizer = new DocumentRasterizer(new NullLogger(), new Filesystem());
        $this->createTempDir();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testIsAvailableOnAMachineWithBothConverters(): void
    {
        self::assertTrue($this->rasterizer->isAvailable());
    }

    public function testIsNotAvailableOnAMachineWithoutTheConverters(): void
    {
        $this->whileTheDocumentConvertersAreMissing(
            fn () => self::assertFalse($this->rasterizer->isAvailable())
        );
    }

    public function testPdfAndWordFilesAreDocuments(): void
    {
        self::assertTrue($this->rasterizer->isDocument($this->makePdf('flyer.pdf')));
        self::assertTrue($this->rasterizer->isDocument($this->makeRtf('brief.rtf')));
    }

    public function testPictureIsNoDocument(): void
    {
        self::assertFalse($this->rasterizer->isDocument($this->makeJpeg('photo.jpg')));
    }

    public function testPdfIsReplacedByAJpegOfItsFirstPageOnly(): void
    {
        $path = $this->makePdf('two-pages.pdf', [self::A4_LANDSCAPE, self::A4_PORTRAIT]);

        $this->rasterizer->replaceWithFirstPage($path);

        $image = getimagesize($path);
        self::assertSame('image/jpeg', $image['mime']);
        [$width, $height] = $image;
        self::assertSame(ImageDownscaler::START_EDGE, $width);
        self::assertLessThan($width, $height);
    }

    public function testWordDocumentIsReplacedByAJpegOfItsFirstPage(): void
    {
        $path = $this->makeRtf('brief.rtf');

        $this->rasterizer->replaceWithFirstPage($path);

        $image = getimagesize($path);
        self::assertSame('image/jpeg', $image['mime']);
        [$width, $height] = $image;
        self::assertSame(ImageDownscaler::START_EDGE, $height);
        self::assertLessThan($height, $width);
    }

    public function testDamagedDocumentIsRejectedAndLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Converting an uploaded document failed.');
        $rasterizer = new DocumentRasterizer($logger, new Filesystem());

        $this->expectException(DocumentConversionException::class);
        $rasterizer->replaceWithFirstPage($this->makeDamagedPdf('damaged.pdf'));
    }

    public function testConversionLeavesNoWorkFilesBehind(): void
    {
        $leftBefore = glob(sys_get_temp_dir() . '/km_document_*');

        $this->rasterizer->replaceWithFirstPage($this->makeRtf('brief.rtf'));

        self::assertSame($leftBefore, glob(sys_get_temp_dir() . '/km_document_*'));
    }
}
