<?php
/**
 * Signs a "billing due date" request the way the Monlam Studio WordPress plugin does (contract v1).
 *
 *   php sign-billing-request.php <endpoint-url> <domain>          prints a curl command (valid for 5 minutes)
 *   php sign-billing-request.php <endpoint-url> <domain> --send   sends it and prints the answer
 *
 * The site key is read from the MONLAM_SITE_KEY environment variable, or asked for, so it stays out of the shell history.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$send = in_array('--send', $argv, true);
$args = array_values(array_diff(array_slice($argv, 1), ['--send']));
if (count($args) !== 2) {
    fwrite(STDERR, "Usage: php sign-billing-request.php <endpoint-url> <domain> [--send]\n");
    exit(2);
}
list($url, $domain) = $args;
$key = (string) getenv('MONLAM_SITE_KEY');
if ($key === '') {
    fwrite(STDERR, 'Site key: ');
    $key = trim((string) fgets(STDIN));
}
if (!preg_match('/^[a-f0-9]{64}$/D', $key)) {
    fwrite(STDERR, "The site key must be 64 lowercase hex characters.\n");
    exit(2);
}

// lowercase host, no scheme, path, port or leading "www."
$domain = strtolower(trim($domain));
$domain = preg_replace(['#^[a-z][a-z0-9+.-]*://#', '#[/?\#].*$#s', '#:\d*$#', '#\.+$#', '#^www\.#'], '', $domain);
$ts = time();
$body = json_encode(['v' => 1, 'domain' => $domain, 'ts' => $ts, 'sig' => hash_hmac('sha256', $domain . "\n" . $ts, $key)]);

if (!$send) {
    echo 'curl -sS -i ' . escapeshellarg($url) . " -H 'Content-Type: application/json' -d " . escapeshellarg($body) . "\n";
    exit(0);
}
$context = stream_context_create(['http' => [
    'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $body, 'ignore_errors' => true, 'timeout' => 20, 'follow_location' => 0,
]]);
$answer = @file_get_contents($url, false, $context);
if ($answer === false) {
    fwrite(STDERR, "No answer from the endpoint.\n");
    exit(1);
}
echo $http_response_header[0] . "\n" . $answer . "\n";
