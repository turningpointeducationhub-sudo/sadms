<?php declare(strict_types=1);

namespace App\Support;

/**
 * Turns the company's stored logo (tenants.logo_url, always a path produced by
 * UploadController: /uploads/YYYY/MM/<uuid>.<ext>) into an inline PNG data URI
 * for the PDF header.
 *
 * Never trusts the stored string: it must match the uploader's exact path shape,
 * must resolve (realpath) inside the uploads directory, and is decoded and
 * re-encoded through GD, so what reaches the PDF is a freshly-encoded raster
 * image, not the uploaded bytes. ANY problem (no GD, unsupported format such as
 * HEIC/AVIF/TIFF, missing file, oversize) returns null and the document simply
 * renders without a logo — a logo can never make a tax document fail to print.
 */
final class CompanyLogo
{
    public const PATTERN = '#^/uploads/\d{4}/\d{2}/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.[a-z0-9]{2,5}$#';

    private const MAX_BYTES = 5 * 1024 * 1024;
    /** Print size is ~14 mm tall; 2x pixel density keeps it sharp without bloating the PDF. */
    private const MAX_W = 480;
    private const MAX_H = 160;

    public static function dataUri(?string $logoUrl, ?string $publicDir = null): ?string
    {
        if ($logoUrl === null || $logoUrl === '' || !preg_match(self::PATTERN, $logoUrl)) {
            return null;
        }
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }

        $publicDir ??= self::publicDir();
        $root = realpath($publicDir . '/uploads');
        $file = realpath($publicDir . $logoUrl);
        if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
            return null;
        }
        if ((int) filesize($file) > self::MAX_BYTES || (int) filesize($file) === 0) {
            return null;
        }

        $bytes = @file_get_contents($file);
        $src = $bytes === false ? false : @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        if ($w < 1 || $h < 1) {
            return null;
        }
        $scale = min(1.0, self::MAX_W / $w, self::MAX_H / $h);
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        $ok = imagepng($dst, null, 6);
        $png = (string) ob_get_clean();

        return ($ok && $png !== '') ? 'data:image/png;base64,' . base64_encode($png) : null;
    }

    private static function publicDir(): string
    {
        if (defined('APP_PUBLIC_DIR')) {
            return APP_PUBLIC_DIR;
        }
        $base = dirname(__DIR__, 2);
        foreach (['public_html', 'public'] as $candidate) {
            if (is_dir($base . '/' . $candidate)) {
                return $base . '/' . $candidate;
            }
        }

        return $base . '/public';
    }
}
