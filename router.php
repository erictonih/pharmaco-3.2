<?php
/**
 * router.php — routeur du serveur de développement local (PHP built-in : `php -S 0.0.0.0:8080 -t public router.php`).
 * Sert les fichiers statiques de `public/` puis délègue le reste au routeur unique `api/index.php`.
 */
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($uri !== '/' && is_file(__DIR__ . '/public' . $uri)) { return false; }
require __DIR__ . '/api/index.php';
