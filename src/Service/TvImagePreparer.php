<?php

namespace App\Service;

/**
 * Turns an uploaded picture or document, in place, into an image the TV can show.
 * Documents are only accepted on a machine that can convert them.
 */
final readonly class TvImagePreparer
{
    private const IMAGE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/gif'];

    /**
     * A TV keeps four slides loaded, and a slide with a layout holds up to
     * four images. At half the edge of a photo slide, four of them take the
     * memory one photo takes, which is what the TVs are known to cope with.
     */
    private const LONGEST_EDGE_IN_A_LAYOUT = ImageDownscaler::START_EDGE / 2;

    public function __construct(
        private DocumentRasterizer $documentRasterizer,
        private ImageDownscaler $imageDownscaler,
    ) {
    }

    public function acceptsDocuments(): bool
    {
        return $this->documentRasterizer->isAvailable();
    }

    /**
     * @return string[]
     */
    public function acceptedMimeTypes(): array
    {
        return $this->acceptsDocuments()
            ? [...self::IMAGE_MIME_TYPES, ...DocumentRasterizer::MIME_TYPES]
            : self::IMAGE_MIME_TYPES;
    }

    public function unacceptedTypeMessage(): string
    {
        return $this->acceptsDocuments()
            ? 'Bitte laden Sie ein Foto (JPEG, PNG, GIF) oder ein Dokument (PDF, Word) hoch.'
            : 'Bitte laden Sie ein gültiges Foto hoch (JPEG, PNG, GIF).';
    }

    /**
     * @return bool whether an image had to be downscaled or turned upright
     *
     * @throws DocumentConversionException|ImageDownscaleException with a user-facing German message
     */
    public function prepareForTv(string $path): bool
    {
        if ($this->documentRasterizer->isDocument($path)) {
            $this->documentRasterizer->replaceWithFirstPage($path);
        }

        return $this->imageDownscaler->prepareForTvIfNeeded($path);
    }

    /**
     * For an image that shares its slide with text and other images.
     *
     * @throws DocumentConversionException|ImageDownscaleException with a user-facing German message
     */
    public function prepareForLayout(string $path): void
    {
        $this->prepareForTv($path);
        $this->imageDownscaler->limitLongEdge($path, self::LONGEST_EDGE_IN_A_LAYOUT);
    }
}
