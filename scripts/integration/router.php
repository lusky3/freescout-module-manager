<?php

$freescoutDir = getenv('FREESCOUT_DIR');
if ($freescoutDir === false || $freescoutDir === '') {
    $freescoutDir = '/tmp/fs-testbed/fs';
}

$publicDir = rtrim($freescoutDir, '/') . '/public';
$requestUri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
$uriPath = urldecode((string) parse_url($requestUri, PHP_URL_PATH));

if ($uriPath !== '/' && is_file($publicDir . $uriPath)) {
    return false;
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $publicDir . '/index.php';
unset($_SERVER['PATH_INFO']);

chdir($publicDir);
require $publicDir . '/index.php';
