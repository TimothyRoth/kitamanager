<?php

namespace App\Service;

/**
 * Turns an uploaded picture or document, in place, into an image the TV can show.
 * Documents are only accepted on a machine that can convert them.
 */
final readonly class TvImagePreparer
{
    private const IMAGE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/gif'];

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
            ? 'Bitte laden Sie ein Bild (JPEG, PNG, GIF), ein PDF oder ein Word-Dokument hoch.'
            : 'Bitte laden Sie ein gültiges Bild hoch (JPEG, PNG, GIF).';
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
}
