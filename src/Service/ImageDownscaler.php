<?php

namespace App\Service;

use App\Layout\Rendition;

/**
 * Makes uploaded images ready for the TV in place: upright and no larger
 * than the TV display limit (MAX_BYTES). Works on the temporary upload path
 * before ImageUploader moves the file into the public uploads directory.
 *
 * Deliberately processes ONE image per call/request: decoding a photo into
 * a GD bitmap needs a lot of memory, and handling images one by one is what
 * keeps bulk uploads from running the server out of memory.
 */
class ImageDownscaler
{
    /**
     * Maximum stored file size per image (TVs cannot handle larger files).
     * Matches the former "3M" validation constraint (10^6 bytes per MB).
     */
    public const MAX_BYTES = 3_000_000;

    /**
     * Hard cap for the uploaded original: anything above this is rejected
     * instead of downscaled (matches the "25M" form constraint).
     */
    public const MAX_ORIGINAL_BYTES = 25_000_000;

    /**
     * Decode guard: a decoded bitmap needs several bytes of memory per pixel,
     * so anything larger is rejected before any decoding happens.
     */
    private const MAX_MEGAPIXELS = 64;

    private const EXIF_UPRIGHT = 1;

    /** Longest edge of the first downscale attempt (4K displays). */
    public const START_EDGE = 3840;

    /** Give up shrinking below this longest edge. */
    private const MIN_EDGE = 1280;

    private const JPEG_QUALITY = 82;

    private const PNG_COMPRESSION = 9;

    /**
     * Renditions are made while the user waits for the article to be saved;
     * the highest compression takes four times as long for under 1 % less.
     */
    private const RENDITION_PNG_COMPRESSION = 6;

    public function needsTvPreparation(string $path): bool
    {
        clearstatcache(true, $path);

        return filesize($path) > self::MAX_BYTES || $this->isUprightOnlyThroughExif($path);
    }

    /**
     * @return bool whether the file had to be changed
     *
     * @throws ImageDownscaleException with a user-facing German message
     */
    public function prepareForTvIfNeeded(string $path): bool
    {
        if (!$this->needsTvPreparation($path)) {
            return false;
        }

        $this->prepareForTv($path);

        return true;
    }

    /**
     * Downscale the image at $path in place until it is <= MAX_BYTES.
     * The file may change format (PNG photos are re-encoded as JPEG unless
     * they use transparency); callers that derive the file extension from
     * the actual content (UploadedFile::guessExtension) pick this up
     * automatically.
     *
     * @throws ImageDownscaleException with a user-facing German message
     */
    public function prepareForTv(string $path): void
    {
        $mime = $this->mimeOfPreparableImage($path);
        $source = $this->decodeUpright($path, $mime);

        // Keep transparent PNGs as PNG; opaque PNGs become JPEG (much smaller).
        $keepPngAlpha = 'image/png' === $mime && $this->pngHasAlphaChannel($path);
        $this->replace($path, $this->encodeWithinLimit($source, $keepPngAlpha));
    }

    /**
     * Shrinks a JPEG or PNG in place until its longer edge has at most $edge
     * pixels. A GIF stays as it is: GD would reduce it to its first frame.
     *
     * @throws ImageDownscaleException with a user-facing German message
     */
    public function limitLongEdge(string $path, int $edge): void
    {
        [$width, $height] = $info = getimagesize($path);
        $mime = $info['mime'];
        if (!in_array($mime, ['image/jpeg', 'image/png'], true) || max($width, $height) <= $edge) {
            return;
        }

        $keepPngAlpha = 'image/png' === $mime && $this->pngHasAlphaChannel($path);
        $scaled = $this->scaleToEdge($this->decodeUpright($path, $mime), $edge, $keepPngAlpha);

        $this->replace($path, $this->encode($scaled, $keepPngAlpha, self::PNG_COMPRESSION));
    }

    /**
     * Writes the part of the image that the rendition names into $target, at
     * the rendition's size. Transparency is kept; a GIF gives its first frame.
     *
     * @throws ImageDownscaleException with a user-facing German message
     */
    public function writeRendition(string $source, string $target, Rendition $rendition): void
    {
        $info = @getimagesize($source);
        if (false === $info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/gif'], true)) {
            throw new ImageDownscaleException('Ein Bild des Artikels konnte nicht gelesen werden. Bitte entfernen Sie es und fügen Sie es erneut ein.');
        }
        if ($info[0] * $info[1] > self::MAX_MEGAPIXELS * 1_000_000) {
            throw new ImageDownscaleException(sprintf('Ein Bild des Artikels hat mehr als %d Megapixel. Bitte verkleinern Sie es selbst und fügen Sie es erneut ein.', self::MAX_MEGAPIXELS));
        }

        $image = 'image/gif' === $info['mime'] ? @imagecreatefromgif($source) : $this->decodeUpright($source, $info['mime']);
        if (false === $image) {
            throw new ImageDownscaleException('Die Bilddatei ist beschädigt und konnte nicht verarbeitet werden.');
        }

        $isTransparent = 'image/gif' === $info['mime'] ? imagecolortransparent($image) >= 0 : 'image/png' === $info['mime'] && $this->pngHasAlphaChannel($source);
        $part = imagecreatetruecolor($rendition->shownWidth, $rendition->shownHeight);
        if ($isTransparent) {
            imagealphablending($part, false);
            imagesavealpha($part, true);
            imagefill($part, 0, 0, imagecolorallocatealpha($part, 0, 0, 0, 127));
        }
        imagecopyresampled($part, $image, 0, 0, $rendition->left, $rendition->top, $rendition->shownWidth, $rendition->shownHeight, $rendition->width, $rendition->height);

        $this->replace($target, $this->encode($part, $isTransparent, self::RENDITION_PNG_COMPRESSION));
    }

    private function replace(string $path, string $encoded): void
    {
        if (false === @file_put_contents($path, $encoded)) {
            throw new ImageDownscaleException('Das verkleinerte Bild konnte nicht gespeichert werden. Bitte versuchen Sie es erneut.');
        }
        clearstatcache(true, $path);
    }

    /**
     * @return string 'image/jpeg' or 'image/png'
     */
    private function mimeOfPreparableImage(string $path): string
    {
        $info = @getimagesize($path);
        if (false === $info) {
            throw new ImageDownscaleException('Die Bilddatei konnte nicht gelesen werden. Bitte laden Sie ein gültiges Bild hoch.');
        }

        [$width, $height] = $info;
        $mime = $info['mime'] ?? '';

        if ('image/gif' === $mime) {
            // GD would reduce a GIF to its first frame and destroy the animation.
            throw new ImageDownscaleException(sprintf(
                'GIF-Dateien über %d MB können nicht automatisch verkleinert werden, ohne die Animation zu zerstören. Bitte verkleinern Sie das GIF selbst.',
                self::MAX_BYTES / 1_000_000
            ));
        }

        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            throw new ImageDownscaleException('Dieses Bildformat kann nicht automatisch verkleinert werden (unterstützt: JPEG, PNG).');
        }

        if ($width * $height > self::MAX_MEGAPIXELS * 1_000_000) {
            throw new ImageDownscaleException(sprintf(
                'Das Bild ist mit %d Megapixeln zu groß für die automatische Verkleinerung (max. %d Megapixel). Bitte verkleinern Sie es selbst.',
                (int) round($width * $height / 1_000_000),
                self::MAX_MEGAPIXELS
            ));
        }

        return $mime;
    }

    private function decodeUpright(string $path, string $mime): \GdImage
    {
        $source = 'image/jpeg' === $mime ? @imagecreatefromjpeg($path) : @imagecreatefrompng($path);
        if (false === $source) {
            throw new ImageDownscaleException('Die Bilddatei ist beschädigt und konnte nicht verarbeitet werden.');
        }

        return 'image/jpeg' === $mime ? $this->applyExifOrientation($source, $path) : $source;
    }

    /**
     * Shrinks the image step by step until its encoded form fits MAX_BYTES.
     */
    private function encodeWithinLimit(\GdImage $source, bool $keepPngAlpha): string
    {
        $edge = min(self::START_EDGE, max(imagesx($source), imagesy($source)));

        while (true) {
            $scaled = $this->scaleToEdge($source, $edge, $keepPngAlpha);
            $encoded = $this->encode($scaled, $keepPngAlpha, self::PNG_COMPRESSION);

            if (strlen($encoded) <= self::MAX_BYTES) {
                return $encoded;
            }

            if ($edge <= self::MIN_EDGE) {
                // Practically unreachable for JPEG; only extreme
                // transparency-heavy PNGs can end up here.
                throw new ImageDownscaleException('Das Bild konnte nicht ausreichend verkleinert werden. Bitte verkleinern Sie es selbst.');
            }

            $edge = max(self::MIN_EDGE, (int) round($edge * 0.75));
        }
    }

    private function scaleToEdge(\GdImage $source, int $edge, bool $preserveAlpha): \GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);

        if (max($width, $height) <= $edge) {
            return $source;
        }

        if ($width >= $height) {
            $scaled = imagescale($source, $edge, -1, IMG_BICUBIC);
        } else {
            $scaled = imagescale($source, (int) round($width * $edge / $height), $edge, IMG_BICUBIC);
        }

        if (false === $scaled) {
            throw new ImageDownscaleException('Das Bild konnte nicht verkleinert werden. Bitte versuchen Sie es erneut.');
        }

        if ($preserveAlpha) {
            imagealphablending($scaled, false);
            imagesavealpha($scaled, true);
        }

        return $scaled;
    }

    private function encode(\GdImage $image, bool $asPng, int $pngCompression): string
    {
        ob_start();
        $ok = $asPng
            ? imagepng($image, null, $pngCompression)
            : imagejpeg($image, null, self::JPEG_QUALITY);
        $encoded = ob_get_clean();

        if (!$ok || false === $encoded) {
            throw new ImageDownscaleException('Das Bild konnte nicht neu gespeichert werden. Bitte versuchen Sie es erneut.');
        }

        return $encoded;
    }

    /**
     * Phone photos often store their rotation only as EXIF metadata, which is
     * lost on re-encode. Bake the orientation into the pixels when the exif
     * extension is available; without it the image is left as-is.
     */
    private function applyExifOrientation(\GdImage $image, string $path): \GdImage
    {
        $orientation = $this->exifOrientation($path);

        if (self::EXIF_UPRIGHT === $orientation) {
            return $image;
        }

        // Mirrored variants (2, 4, 5, 7) flip first, then rotate.
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif (4 === $orientation) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };

        if (0 === $angle) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);
        if (false === $rotated) {
            throw new ImageDownscaleException('Das Bild konnte nicht gedreht werden. Bitte drehen Sie es selbst und laden Sie es erneut hoch.');
        }

        return $rotated;
    }

    /**
     * The TV engine ignores the EXIF orientation tag, so such a photo would
     * be shown sideways unless the rotation is baked into its pixels.
     */
    private function isUprightOnlyThroughExif(string $path): bool
    {
        return self::EXIF_UPRIGHT !== $this->exifOrientation($path);
    }

    private function exifOrientation(string $path): int
    {
        if (!function_exists('exif_read_data')) {
            return self::EXIF_UPRIGHT;
        }

        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? self::EXIF_UPRIGHT) : self::EXIF_UPRIGHT;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : self::EXIF_UPRIGHT;
    }

    /**
     * Cheap alpha detection without decoding: the PNG color type lives at a
     * fixed offset in the IHDR chunk. Types 4 (gray+alpha) and 6 (RGBA) have
     * an alpha channel; palette transparency (rare for photos this large) is
     * treated as opaque.
     */
    private function pngHasAlphaChannel(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            return false;
        }

        try {
            $header = fread($handle, 26);
        } finally {
            fclose($handle);
        }

        if (!is_string($header) || strlen($header) < 26) {
            return false;
        }

        $colorType = ord($header[25]);

        return 4 === $colorType || 6 === $colorType;
    }
}
