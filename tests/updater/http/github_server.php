<?php
/** Stand-in for a PRIVATE repository on GitHub (test only; router script of a PHP web server in the folder that holds release.json and package.zip). */
$path = $_SERVER['REQUEST_URI'];
$token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (strpos($path, '/release-assets.githubusercontent.com/') === 0) {
    http_response_code($token === '' ? 200 : 400); // the real storage refuses requests that carry the token
    readfile('package.zip');
} elseif ($token === '') {
    http_response_code(404);
} elseif ($token !== 'Bearer github_pat_goodgoodgoodgood') {
    http_response_code(401);
} elseif (substr($path, -16) === '/releases/latest') {
    readfile('release.json');
} elseif (substr($path, -18) === '/releases/assets/7' && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/octet-stream') {
    header('Location: https://release-assets.githubusercontent.com/file', true, 302);
} else {
    echo '{}';
}
