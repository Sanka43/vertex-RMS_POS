<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M10d §d3.3-4: decode with GD, refuse non-images and sides over 4000 px, re-encode to WebP (max 1200 px,
 * quality 80) plus a 400 px thumbnail. Re-encoding drops EXIF and anything appended to the file.
 * Stored on the public disk under tenants/{tenantId}/menu/{uuid}.webp; client filenames are never used.
 */
class MenuImageService
{
    public const MAX_SOURCE_SIDE = 4000;

    public const MAX_SOURCE_PIXELS = 16_000_000;

    public function __construct(private TenantManager $tenants) {}

    /** @return array{image_path: string, thumb_path: string} */
    public function store(UploadedFile $file): array
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        // Read the header first: GD would allocate the full bitmap while decoding a tiny file that claims huge sides.
        $size = @getimagesizefromstring($bytes);
        if (! $size || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages(['image' => 'The file is not a valid JPG, PNG or WebP image.']);
        }
        if ($size[0] > self::MAX_SOURCE_SIDE || $size[1] > self::MAX_SOURCE_SIDE || $size[0] * $size[1] > self::MAX_SOURCE_PIXELS) {
            throw ValidationException::withMessages(['image' => 'The image may be at most '.self::MAX_SOURCE_SIDE.' px on each side.']);
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            throw ValidationException::withMessages(['image' => 'The file is not a valid JPG, PNG or WebP image.']);
        }

        $base = 'tenants/'.$this->tenants->current()->id.'/menu/'.Str::uuid();
        $paths = ['image_path' => "{$base}.webp", 'thumb_path' => "{$base}_thumb.webp"];
        $disk = Storage::disk('public');
        $disk->put($paths['image_path'], self::webp($src, 1200));
        $disk->put($paths['thumb_path'], self::webp($src, 400));
        imagedestroy($src);

        return $paths;
    }

    public function delete(?string ...$paths): void
    {
        $paths = array_values(array_filter($paths));
        if ($paths) {
            Storage::disk('public')->delete($paths);
        }
    }

    public static function url(?string $path): ?string
    {
        return $path === null ? null : Storage::disk('public')->url($path);
    }

    private static function webp(\GdImage $src, int $max): string
    {
        [$w, $h] = [imagesx($src), imagesy($src)];
        $scale = min(1, $max / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopyresampled($out, $src, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        ob_start();
        imagewebp($out, null, 80);
        imagedestroy($out);

        return (string) ob_get_clean();
    }
}
