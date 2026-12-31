<?php

$freescoutDir = getenv('FREESCOUT_DIR');
if ($freescoutDir === false || $freescoutDir === '') {
    $freescoutDir = '/tmp/fs-testbed/fs';
}

$publicDir = realpath(rtrim($freescoutDir, '/') . '/public');
if ($publicDir === false) {
    http_response_code(500);
    exit;
}

$requestUri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
$uriPath = urldecode((string) parse_url($requestUri, PHP_URL_PATH));

if ($uriPath !== '/' && $uriPath !== '') {
    $segments = array_values(array_filter(explode('/', $uriPath), static function ($part) {
        return $part !== '';
    }));

    $current = $publicDir;
    $matched = !empty($segments);

    foreach ($segments as $segment) {
        if ($segment === '.' || $segment === '..' || !is_dir($current)) {
            $matched = false;
            break;
        }

        $entries = scandir($current);
        if ($entries === false) {
            $matched = false;
            break;
        }

        $idx = array_search($segment, $entries, true);
        if ($idx === false) {
            $matched = false;
            break;
        }

        $current .= DIRECTORY_SEPARATOR . $entries[$idx];
    }

    if ($matched && is_file($current)) {
        return false;
    }
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $publicDir . '/index.php';
unset($_SERVER['PATH_INFO']);

chdir($publicDir);
require $publicDir . '/index.php';
