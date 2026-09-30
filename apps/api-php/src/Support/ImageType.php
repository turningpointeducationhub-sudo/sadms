<?php declare(strict_types=1);

namespace App\Support;

/**
 * Image format detection from the file's own bytes.
 *
 * The browser-supplied MIME type and the filename extension are both just
 * strings the client chose, and an attacker chooses them freely. A file named
 * `logo.png`, declared `image/png`, containing HTML with a <script> tag is
 * trivial to construct; served back from our own origin it becomes stored XSS
 * against whichever admin opens the product.
 *
 * SVG is deliberately absent. It is XML, it can carry <script>, and sanitising
 * it properly is a library-sized problem. A product photo has no need to be a
 * vector, so the risk buys nothing.
 */
final class ImageType
{
    /** @var array<int,array{offset:int,bytes:array,mime:string,ext:string,label:string}> */
    private const SIGNATURES = [
        ['offset' => 0, 'bytes' => [0xFF, 0xD8, 0xFF], 'mime' => 'image/jpeg', 'ext' => 'jpg', 'label' => 'JPEG'],
        ['offset' => 0, 'bytes' => [0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A], 'mime' => 'image/png', 'ext' => 'png', 'label' => 'PNG'],
        ['offset' => 0, 'bytes' => [0x47, 0x49, 0x46, 0x38], 'mime' => 'image/gif', 'ext' => 'gif', 'label' => 'GIF'],
        // RIFF....WEBP — the four size bytes in between are skipped (null).
        ['offset' => 0, 'bytes' => [0x52, 0x49, 0x46, 0x46, null, null, null, null, 0x57, 0x45, 0x42, 0x50],
         'mime' => 'image/webp', 'ext' => 'webp', 'label' => 'WebP'],
        // ISO base media: four length bytes precede 'ftyp'.
        ['offset' => 4, 'bytes' => [0x66, 0x74, 0x79, 0x70, 0x61, 0x76, 0x69, 0x66], 'mime' => 'image/avif', 'ext' => 'avif', 'label' => 'AVIF'],
        ['offset' => 4, 'bytes' => [0x66, 0x74, 0x79, 0x70, 0x68, 0x65, 0x69, 0x63], 'mime' => 'image/heic', 'ext' => 'heic', 'label' => 'HEIC'],
        // What an iPhone actually produces for a single still.
        ['offset' => 4, 'bytes' => [0x66, 0x74, 0x79, 0x70, 0x6D, 0x69, 0x66, 0x31], 'mime' => 'image/heif', 'ext' => 'heic', 'label' => 'HEIF'],
        ['offset' => 0, 'bytes' => [0x42, 0x4D], 'mime' => 'image/bmp', 'ext' => 'bmp', 'label' => 'BMP'],
        ['offset' => 0, 'bytes' => [0x49, 0x49, 0x2A, 0x00], 'mime' => 'image/tiff', 'ext' => 'tiff', 'label' => 'TIFF'],
        ['offset' => 0, 'bytes' => [0x4D, 0x4D, 0x00, 0x2A], 'mime' => 'image/tiff', 'ext' => 'tiff', 'label' => 'TIFF'],
    ];

    public const ACCEPTED_LABELS = 'JPEG, PNG, WebP, GIF, AVIF, HEIC, BMP or TIFF';

    public const ACCEPTED_MIMES = [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif',
        'image/avif', 'image/heic', 'image/heif', 'image/bmp', 'image/tiff',
    ];

    /** @return array{mime:string,ext:string,label:string}|null */
    public static function detect(string $data): ?array
    {
        foreach (self::SIGNATURES as $signature) {
            $length = count($signature['bytes']);

            if (strlen($data) < $signature['offset'] + $length) {
                continue;
            }

            $matches = true;
            for ($i = 0; $i < $length; $i++) {
                $expected = $signature['bytes'][$i];

                if ($expected !== null && ord($data[$signature['offset'] + $i]) !== $expected) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                return ['mime' => $signature['mime'], 'ext' => $signature['ext'], 'label' => $signature['label']];
            }
        }

        return null;
    }
}
