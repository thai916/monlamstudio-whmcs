<?php
/** Test only, appended to the stand-in init.php: sends the updater's HTTPS requests to a local folder server instead of GitHub (namespace functions win over PHP's own). */
namespace MonlamStudioWhmcs\Core;

function curl_init($url)
{
    $p = parse_url($url);
    return \curl_init('http://127.0.0.1:' . getenv('MDBS_GITHUB_PORT') . '/' . $p['host'] . $p['path']);
}
function curl_setopt_array($ch, $options)
{
    $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP;
    $options[CURLOPT_PROXY] = '';
    return \curl_setopt_array($ch, $options);
}
