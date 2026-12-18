<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Small WebP copies of heavy pictures, in public/light. The originals are never
 * touched. A missing copy is made after the page was sent, one per visit, so
 * new uploads become light by themselves; until then the original is shown.
 */
class LightImage
{
    public const LARGE = 1600;

    public const CARD = 800;

    /** Smaller files are fine as they are. */
    private const HEAVY = 150 * 1024;

    private static bool $queued = false;

    public static function media(?Media $media, int $width = self::LARGE): ?string
    {
        if (! $media) {
            return null;
        }

        return $media->disk === 'public'
            ? self::url($media->getPathRelativeToRoot(), $width)
            : $media->getUrl();
    }

    /** @param string $path Path on the public disk. */
    public static function url(string $path, int $width = self::LARGE): string
    {
        $disk = Storage::disk('public');
        $copy = self::copyName($path, $width);

        if ($copy && is_file(public_path($copy))) {
            return asset($copy);
        }
        if ($copy && ! self::$queued && ! app()->runningInConsole()) {
            self::$queued = true;
            app()->terminating(function () use ($path, $width) {
                self::$queued = false;
                rescue(fn () => Cache::lock('light-image', 60)->get(fn () => self::make($path, $width)));
            });
        }

        return $disk->url($path);
    }

    /** Make the copy if it is needed and missing. Returns true when one was made. */
    public static function make(string $path, int $width): bool
    {
        $copy = self::copyName($path, $width);
        if (! $copy || is_file(public_path($copy))) {
            return false;
        }

        $source = Storage::disk('public')->path($path);
        [$w, $h] = getimagesize($source) ?: [0, 0];
        if (! $w || $w * $h > 30_000_000) {
            return false;
        }

        $image = @imagecreatefromstring(file_get_contents($source));
        if (! $image) {
            return false;
        }

        $scale = min(1, $width / $w);
        $canvas = imagecreatetruecolor((int) round($w * $scale), (int) round($h * $scale));
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, imagesx($canvas), imagesy($canvas), $w, $h);

        $target = public_path($copy);
        @mkdir(dirname($target), 0755, true);
        $temporary = $target.'.'.Str::random(6);

        try {
            if (! imagewebp($canvas, $temporary, 80) || ! filesize($temporary)) {
                return false;
            }

            return rename($temporary, $target);
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            @unlink($temporary);
        }
    }

    /** Null when the picture needs no copy. The name changes when the file does. */
    private static function copyName(string $path, int $width): ?string
    {
        $file = Storage::disk('public')->path($path);
        if (! preg_match('/\.(png|jpe?g|webp)$/i', $path) || ! is_file($file) || filesize($file) < self::HEAVY || ! function_exists('imagewebp')) {
            return null;
        }

        $name = Str::limit(Str::slug(pathinfo($path, PATHINFO_FILENAME)), 60, '') ?: 'image';

        return 'light/'.$name.'-'.substr(md5($path.'|'.filemtime($file)), 0, 8)."-{$width}.webp";
    }
}
