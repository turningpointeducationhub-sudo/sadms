<?php declare(strict_types=1);

/**
 * PSR-4 autoloader for the App namespace.
 *
 * Hand-written because shared hosting often has no Composer, and this is
 * fifteen lines against vendoring a dependency by hand.
 */
spl_autoload_register(static function (string $class): void {

    // FPDF is vendored as a single file with no namespace.
    if ($class === 'FPDF') {
        /*
         * FPDF 1.9 loads core font metrics from JSON files at runtime and
         * looks for them under FPDF_FONTPATH. Without this it dies with
         * "Could not load font definition file" the first time SetFont is
         * called — which is on the very first line of every document.
         */
        if (!defined('FPDF_FONTPATH')) {
            define('FPDF_FONTPATH', dirname(__DIR__) . '/vendor/font/');
        }

        require_once dirname(__DIR__) . '/vendor/fpdf.php';

        return;
    }

    if (!str_starts_with($class, 'App\\')) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, 4));
    $file = __DIR__ . '/' . $relative . '.php';

    if (is_readable($file)) {
        require $file;
    }
});
