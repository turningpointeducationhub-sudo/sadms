<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Clock;
use App\Core\Audit;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Support\ImageType;
use App\Support\Uuid;

/**
 * Image upload.
 *
 * The shortest path from the public internet to a file served off our own
 * origin, so nothing the client says about a file is trusted.
 */
final class UploadController
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function store(Request $request): never
    {
        $file = $_FILES['file'] ?? null;

        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw HttpException::businessRule('file', 'Choose an image to upload.');
        }

        // PHP's own limits fire before ours, so they need their own message —
        // otherwise a too-large file reports "could not be read".
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw HttpException::businessRule('file', 'That image is larger than 5 MB. Please choose a smaller one.');
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw HttpException::businessRule('file', 'That upload could not be read.');
        }

        if (($file['size'] ?? 0) === 0) {
            throw HttpException::businessRule('file', 'That file is empty.');
        }

        if ($file['size'] > self::MAX_BYTES) {
            throw HttpException::businessRule('file', 'That image is larger than 5 MB. Please choose a smaller one.');
        }

        // is_uploaded_file, not file_exists: it proves the path came from this
        // request's multipart body rather than being smuggled in.
        if (!is_uploaded_file($file['tmp_name'])) {
            throw HttpException::businessRule('file', 'That upload could not be verified.');
        }

        $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 32);

        /*
         * The decisive check. Everything above trusted the client; this does
         * not. An HTML document renamed to .png and declared image/png passes
         * every earlier gate and fails right here.
         */
        $detected = ImageType::detect($head);

        if ($detected === null) {
            throw HttpException::businessRule('file',
                'That file is not a readable image. Supported formats are ' . ImageType::ACCEPTED_LABELS . '.');
        }

        // Date-sharded: a single directory holding a hundred thousand files is
        // slow to list and unpleasant to back up, and the fix is far cheaper
        // now than after the files exist.
        $folder = Clock::businessDate('Y/m');
        $directory = self::uploadRoot() . '/' . $folder;

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create the upload directory.');
        }

        // The name is a generated UUID and the extension comes from what was
        // DETECTED — never from what was sent.
        $key = $folder . '/' . Uuid::v4() . '.' . $detected['ext'];
        $path = self::uploadRoot() . '/' . $key;

        if (!move_uploaded_file($file['tmp_name'], $path)) {
            throw new \RuntimeException('Could not store the uploaded file.');
        }

        chmod($path, 0644);

        Audit::record('uploaded', 'file', $key,
            sprintf('Uploaded %s image (%d KB)', $detected['label'], (int) round($file['size'] / 1024)));

        Response::json([
            // Served by Apache as a static file — no PHP involved, and
            // uploads/.htaccess makes the directory non-executable.
            'url' => '/uploads/' . $key,
            'key' => $key,
            'bytes' => (int) $file['size'],
            'format' => $detected['label'],
            'mime' => $detected['mime'],
        ], 201);
    }

    /**
     * The uploads directory inside whatever this deployment calls its web root.
     *
     * It is not always `public/`. Docker serves `public/`; Hostinger and most
     * shared hosts serve `public_html/`. Hardcoding one wrote every uploaded
     * image into a sibling folder that no web server maps — the file uploaded
     * fine, the row stored a URL, and the image 404'd forever with nothing in
     * any log to say why, because as far as PHP was concerned it had succeeded.
     *
     * The front controller knows the answer for certain: its own directory IS
     * the web root, so it publishes it. The probe below is only for CLI, where
     * no request has been served and there is nothing to inherit.
     */
    private static function uploadRoot(): string
    {
        if (defined('APP_PUBLIC_DIR')) {
            return APP_PUBLIC_DIR . '/uploads';
        }

        $base = dirname(__DIR__, 3);

        foreach (['public_html', 'public'] as $candidate) {
            if (is_dir($base . '/' . $candidate)) {
                return $base . '/' . $candidate . '/uploads';
            }
        }

        return $base . '/public/uploads';
    }
}
