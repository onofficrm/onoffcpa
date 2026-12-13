<?php
header('Content-Type: application/json; charset=utf-8');
if (!function_exists('curl_init')) {
    echo json_encode(array('ok' => false, 'error' => 'curl_missing'));
    exit;
}
$t0 = microtime(true);
$ch = curl_init('https://web100.icrm.co.kr/healthz');
curl_setopt_array($ch, array(
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 12,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
    CURLOPT_HTTPHEADER     => array('Host: web100.icrm.co.kr', 'Accept: application/json'),
));
$body = curl_exec($ch);
$err = curl_error($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$targets = array(
    'web100_healthz' => 'https://web100.icrm.co.kr/healthz',
    'google'         => 'https://www.google.com/generate_204',
    'self'           => 'https://onoffcpa.icrm.co.kr/plugin/linkconnect/config.php',
);
$checks = array();
foreach ($targets as $name => $url) {
    $t1 = microtime(true);
    $c = curl_init($url);
    curl_setopt_array($c, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY         => ($name === 'google'),
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
    ));
    curl_exec($c);
    $checks[$name] = array(
        'http' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE),
        'err'  => curl_error($c),
        'ms'   => (int) round((microtime(true) - $t1) * 1000),
    );
    curl_close($c);
}

echo json_encode(array(
    'ok'     => $code === 200,
    'web100' => array('http' => $code, 'err' => $err, 'ms' => (int) round((microtime(true) - $t0) * 1000), 'body' => substr((string) $body, 0, 80)),
    'checks' => $checks,
), JSON_UNESCAPED_UNICODE);