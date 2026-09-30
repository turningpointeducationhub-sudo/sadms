<?php declare(strict_types=1);

namespace App\Support;

use App\Core\HttpException;

/**
 * Proof-of-Delivery image validation, decode, and re-encode — Vehicle
 * Planning Phase 6E1.
 *
 * Deliberately a NEW, separate class rather than an extension of
 * UploadController/AttendanceController: those two are unrelated, existing,
 * public-storage upload paths and this phase's own brief says explicitly
 * not to refactor them. This class shares only ImageType::detect() with
 * them — the one piece that is genuinely the same problem (is this file's
 * own content actually an image, regardless of what it claims to be).
 *
 * Every accepted file is fully decoded and re-encoded from scratch before
 * anything is written to disk. That is the actual security boundary, not
 * merely a size/format check: the OUTPUT bytes are built purely from
 * decoded pixel data, so no byte of the original upload — EXIF, a
 * polyglot payload, a parser-exploiting malformed header — survives into
 * storage. GD does not carry EXIF through a decode/re-encode cycle at all
 * (there is nothing to carry — the in-memory resource is pixel data only),
 * so EXIF stripping falls out of this design rather than needing its own
 * separate step.
 *
 * This class only ever returns processed bytes to its caller — it never
 * writes a file itself and never accepts or produces a filesystem path.
 * Storage location, random filenames, and path-traversal prevention are
 * PodEvidenceService's responsibility, not this one's; keeping the split
 * this way means a corrupt/hostile input can never reach a filesystem call
 * from within this class at all, by construction, not merely by care.
 */
final class PodImageProcessor
{
    /** Matches UploadController::MAX_BYTES — no new precedent, same cap. */
    public const MAX_RAW_BYTES = 5 * 1024 * 1024;

    /** Longer side of the re-encoded output, downscaled if the source exceeds it. */
    public const MAX_OUTPUT_SIDE_PX = 2000;

    /** Re-encoded photo output cap — a downscaled, re-compressed JPEG comfortably fits this. */
    public const MAX_OUTPUT_BYTES_PHOTO = 2 * 1024 * 1024;

    /** A signature canvas PNG has no business being anywhere near this large. */
    public const MAX_OUTPUT_BYTES_SIGNATURE = 200 * 1024;

    /**
     * Decompression-bomb guard, checked from the HEADER (getimagesize-style,
     * no full decode) before any full decode is attempted — a claimed
     * 50000x50000 1x1-compressed pixel grid is rejected here without ever
     * allocating a bitmap for it. 40 megapixels comfortably covers any real
     * phone camera photo (a 12 MP photo is 4000x3000 = 12,000,000) with
     * ample headroom, while still bounding worst-case decode memory.
     */
    public const MAX_INPUT_MEGAPIXELS = 40_000_000;

    /**
     * Deliberately narrower than ImageType::ACCEPTED_MIMES. GIF/BMP/TIFF/
     * AVIF are real image formats that class also detects, but a delivery
     * photo or a signature canvas has no legitimate reason to arrive as any
     * of them, and a narrower allow-list is a smaller attack surface — see
     * this phase's own audit, Section 5.
     */
    public const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    private const HEIC_HEIF_MIMES = ['image/heic', 'image/heif'];

    /**
     * @return array{bytes:string,mimeType:string,ext:string,width:int,height:int,byteSize:int}
     */
    public static function process(string $rawBytes, string $evidenceType): array
    {
        if ($rawBytes === '') {
            throw HttpException::businessRule('file', 'That file is empty.');
        }

        if (strlen($rawBytes) > self::MAX_RAW_BYTES) {
            throw HttpException::businessRule('file', 'That image is larger than 5 MB. Please choose a smaller one.');
        }

        // The decisive content check — never the client's declared type or
        // the filename extension. Mirrors UploadController's own use of
        // this exact method for the exact same reason.
        $detected = ImageType::detect($rawBytes);

        if ($detected === null) {
            throw HttpException::businessRule(
                'file',
                'That file is not a readable image. Supported formats are JPEG, PNG, or WebP.'
            );
        }

        if (in_array($detected['mime'], self::HEIC_HEIF_MIMES, true)) {
            // A named, explicit rejection rather than falling through to
            // the generic "unsupported format" message — this is the one
            // real-world case (an iPhone's default camera format) an
            // operator is likely to actually hit, and the message should
            // tell them what to do about it, not just that it failed. GD on
            // this stack cannot decode HEIC/HEIF at all, so silently
            // attempting it and failing later would surface as a confusing
            // "corrupt image" error instead of this clear, specific one.
            throw HttpException::businessRule(
                'file',
                'HEIC/HEIF photos are not supported yet. Please set your camera to JPEG (Settings → Camera → Formats → Most Compatible on iPhone), or choose an existing JPEG/PNG photo.'
            );
        }

        if (!in_array($detected['mime'], self::ALLOWED_MIMES, true)) {
            throw HttpException::businessRule(
                'file',
                'That image format is not supported here. Please use JPEG, PNG, or WebP.'
            );
        }

        // Header-only dimension check — deliberately BEFORE the full decode
        // below, so a hostile "small file, enormous claimed dimensions"
        // decompression bomb is rejected without ever allocating a bitmap.
        $sizeInfo = @getimagesizefromstring($rawBytes);
        if ($sizeInfo === false || $sizeInfo[0] <= 0 || $sizeInfo[1] <= 0) {
            throw HttpException::businessRule('file', 'That image could not be read. It may be corrupt — please try a different photo.');
        }

        [$sourceWidth, $sourceHeight] = $sizeInfo;
        if ($sourceWidth * $sourceHeight > self::MAX_INPUT_MEGAPIXELS) {
            throw HttpException::businessRule('file', 'That image\'s dimensions are too large. Please use a smaller photo.');
        }

        // The actual security boundary: full decode into a fresh in-memory
        // bitmap. Every byte of the original upload is discarded from this
        // point on — only decoded pixel data survives.
        $image = @imagecreatefromstring($rawBytes);
        if ($image === false) {
            throw HttpException::businessRule('file', 'That image could not be processed. It may be corrupt — please try a different photo.');
        }

        // No imagedestroy()/finally cleanup: GdImage has been a properly
        // refcounted, garbage-collected object since PHP 8.0 — imagedestroy()
        // has had no effect since then and is itself deprecated as of 8.5.
        $image = self::downscaleIfNeeded($image, $sourceWidth, $sourceHeight);
        $outWidth = imagesx($image);
        $outHeight = imagesy($image);

        $isSignature = $evidenceType === 'SIGNATURE';
        $cap = $isSignature ? self::MAX_OUTPUT_BYTES_SIGNATURE : self::MAX_OUTPUT_BYTES_PHOTO;

        $encoded = $isSignature
            ? self::encodePng($image)
            : self::encodeJpegUnderCap($image, $cap);

        if (strlen($encoded) > $cap) {
            throw HttpException::businessRule(
                'file',
                $isSignature
                    ? 'That signature image is unexpectedly large. Please clear and sign again.'
                    : 'That photo is too large even after compression. Please try a different photo.'
            );
        }

        return [
            'bytes' => $encoded,
            'mimeType' => $isSignature ? 'image/png' : 'image/jpeg',
            'ext' => $isSignature ? 'png' : 'jpg',
            'width' => $outWidth,
            'height' => $outHeight,
            'byteSize' => strlen($encoded),
        ];
    }

    /** @return \GdImage */
    private static function downscaleIfNeeded(\GdImage $image, int $width, int $height): \GdImage
    {
        $longestSide = max($width, $height);
        if ($longestSide <= self::MAX_OUTPUT_SIDE_PX) {
            return $image;
        }

        $scale = self::MAX_OUTPUT_SIDE_PX / $longestSide;
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        // No explicit interpolation algorithm: IMG_BICUBIC has been observed
        // to fail outright on some GD builds (returns false rather than a
        // scaled image), while the default (IMG_BILINEAR_FIXED) is broadly
        // reliable and entirely sufficient quality for a delivery photo or
        // signature. Correctness and portability across shared-hosting GD
        // builds matter more here than interpolation quality.
        $scaled = imagescale($image, $newWidth, $newHeight);
        if ($scaled === false) {
            throw HttpException::businessRule('file', 'That image could not be processed. It may be corrupt — please try a different photo.');
        }

        return $scaled;
    }

    /**
     * Stepped quality reduction until the encoded output fits under the
     * cap, or the lowest tried quality is reached — whichever comes first.
     * Callers check the returned length against the cap themselves and
     * reject if even the smallest attempt is still too big, rather than
     * this method silently returning an oversized result.
     */
    private static function encodeJpegUnderCap(\GdImage $image, int $cap): string
    {
        // Signature/transparency is irrelevant for JPEG output (photos are
        // never transparent); a plain white background matches what a real
        // camera photo already looks like against any residual alpha from
        // a source PNG/WebP.
        imagealphablending($image, false);
        imagesavealpha($image, false);

        $best = '';
        foreach ([85, 75, 65, 55, 45] as $quality) {
            $bytes = self::encodeJpeg($image, $quality);
            if ($best === '' || strlen($bytes) < strlen($best)) {
                $best = $bytes;
            }
            if (strlen($bytes) <= $cap) {
                return $bytes;
            }
        }

        return $best;
    }

    private static function encodeJpeg(\GdImage $image, int $quality): string
    {
        ob_start();
        $ok = imagejpeg($image, null, $quality);
        $bytes = ob_get_clean();

        if (!$ok || $bytes === false) {
            throw new \RuntimeException('JPEG encoding failed.');
        }

        return $bytes;
    }

    private static function encodePng(\GdImage $image): string
    {
        ob_start();
        // Compression level 6 (0-9 scale, PNG's default middle ground) —
        // this is lossless either way; the level only trades encode time
        // for output size, and a signature canvas is tiny regardless.
        $ok = imagepng($image, null, 6);
        $bytes = ob_get_clean();

        if (!$ok || $bytes === false) {
            throw new \RuntimeException('PNG encoding failed.');
        }

        return $bytes;
    }
}
