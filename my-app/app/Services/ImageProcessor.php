<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Turns an uploaded photo into a resized large version (PDF quality) and a
 * small thumbnail, both JPEG, on the public disk. Plain GD — nothing beyond
 * what shared hosting ships with (no Imagick, no external binaries).
 *
 * Reads JPEG, PNG and WebP. HEIC can't be decoded by GD; the browser
 * converts it before upload (see resources/js/utils/prepareImage.js), and
 * a raw HEIC that still reaches here is refused with a clear message.
 */
class ImageProcessor
{
    public const LARGE_WIDTH = 1600;
    public const THUMB_WIDTH = 320;
    private const LARGE_QUALITY = 85;
    private const THUMB_QUALITY = 80;

    // Decoded size is width*height*4 bytes — cap it so one huge file can't
    // exhaust a shared host's memory_limit.
    private const MAX_PIXELS = 40_000_000;

    /**
     * @return array{path: string, thumbnail_path: string}
     *
     * @throws ImageProcessingException
     */
    public function process(UploadedFile $file, string $directory): array
    {
        $source = $this->load($file->getRealPath());

        $base = Str::uuid()->toString();
        $paths = [
            'path' => "{$directory}/{$base}.jpg",
            'thumbnail_path' => "{$directory}/{$base}-thumb.jpg",
        ];

        $large = $thumb = null;

        try {
            $large = $this->resizeToWidth($source, self::LARGE_WIDTH);
            $thumb = $this->resizeToWidth($source, self::THUMB_WIDTH);

            $disk = Storage::disk('public');
            $disk->put($paths['path'], $this->encode($large, self::LARGE_QUALITY));
            $disk->put($paths['thumbnail_path'], $this->encode($thumb, self::THUMB_QUALITY));
        } catch (\Throwable $e) {
            Storage::disk('public')->delete(array_values($paths));

            throw $e;
        } finally {
            imagedestroy($source);
            $large && imagedestroy($large);
            $thumb && imagedestroy($thumb);
        }

        return $paths;
    }

    private function load(string $path): \GdImage
    {
        if ($this->looksLikeHeic($path)) {
            throw new ImageProcessingException(
                'HEIC photos can\'t be processed here. Choose the photo again in Safari, or use a JPG, PNG or WEBP.'
            );
        }

        $info = @getimagesize($path);

        if ($info === false) {
            throw new ImageProcessingException('That file isn\'t a readable image. Use a JPG, PNG or WEBP photo.');
        }

        [$width, $height, $type] = $info;

        if ($width * $height > self::MAX_PIXELS) {
            throw new ImageProcessingException('That photo is too large to process. Use one under 40 megapixels.');
        }

        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false,
        };

        if ($image === false) {
            throw new ImageProcessingException('That photo couldn\'t be read. Use a JPG, PNG or WEBP.');
        }

        return $type === IMAGETYPE_JPEG ? $this->applyExifOrientation($image, $path) : $image;
    }

    private function looksLikeHeic(string $path): bool
    {
        $head = @file_get_contents($path, false, null, 0, 12);

        return $head !== false
            && strlen($head) >= 12
            && substr($head, 4, 4) === 'ftyp'
            && in_array(substr($head, 8, 4), ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1'], true);
    }

    // GD ignores EXIF, so a phone photo taken in portrait would otherwise
    // come out sideways.
    private function applyExifOrientation(\GdImage $image, string $path): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $orientation = @exif_read_data($path)['Orientation'] ?? 1;
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        if ($rotated === false) {
            return $image;
        }

        imagedestroy($image);

        return $rotated;
    }

    // Never upscales — a small photo keeps its own size.
    private function resizeToWidth(\GdImage $source, int $maxWidth): \GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $targetWidth = min($width, $maxWidth);
        $targetHeight = max(1, (int) round($height * $targetWidth / $width));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        // JPEG has no alpha: flatten transparent PNG/WebP onto white.
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $target;
    }

    private function encode(\GdImage $image, int $quality): string
    {
        ob_start();
        imagejpeg($image, null, $quality);

        return (string) ob_get_clean();
    }
}
