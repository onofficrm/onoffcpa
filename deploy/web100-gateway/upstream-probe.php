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
echo json_encode(array(
    'ok'   => $code === 200,
    'http' => $code,
    'err'  => $err,
    'ms'   => (int) round((microtime(true) - $t0) * 1000),
    'body' => substr((string) $body, 0, 120),
), JSON_UNESCAPED_UNICODE);