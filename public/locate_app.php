<?php
/**
 * Finds the private application folder (the one that contains app/bootstrap.php).
 *
 * Checked in this order:
 *  1. ../                       (local development: repository layout)
 *  2. ../../shifacare-private   (Namecheap: public_html/clinic -> /home/USER/shifacare-private)
 *  3. ../shifacare-private      (Namecheap if the app sits directly in public_html)
 *  4. ./private                 (fallback inside the public folder, blocked by .htaccess)
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    $candidates = [
        __DIR__ . '/..',
        __DIR__ . '/../../shifacare-private',
        __DIR__ . '/../shifacare-private',
        __DIR__ . '/private',
    ];
    foreach ($candidates as $candidate) {
        if (is_file($candidate . '/app/bootstrap.php')) {
            define('APP_ROOT', realpath($candidate));
            break;
        }
    }
    if (!defined('APP_ROOT')) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Setup error: the private application folder was not found. See docs/NAMECHEAP_DEPLOYMENT.md (step 14).";
        exit;
    }
}
require APP_ROOT . '/app/bootstrap.php';
