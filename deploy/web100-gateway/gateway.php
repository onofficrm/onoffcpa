<?php
/**
 * Apache-friendly /web100/ reverse proxy to web100.icrm.co.kr (no mod_proxy required).
 */
declare(strict_types=1);

$origin = 'https://web100.icrm.co.kr';
$prefix = '/web100';
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = $uri;
if (strpos($path, $prefix) === 0) {
    $path = substr($path, strlen($prefix)) ?: '/';
}
if ($path === '' || $path[0] !== '/') {
    $path = '/' . $path;
}

$query = (string) ($_SERVER['QUERY_STRING'] ?? '');
$target = $origin . $path . ($query !== '' ? '?' . $query : '');

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$headers = array(
    'Host: web100.icrm.co.kr',
    'X-Forwarded-Host: ' . ($_SERVER['HTTP_HOST'] ?? 'onoffcpa.icrm.co.kr'),
    'X-Forwarded-Proto: ' . ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http'),
    'X-Forwarded-Prefix: ' . $prefix,
    'X-Real-IP: ' . ($_SERVER['REMOTE_ADDR'] ?? ''),
    'Accept-Encoding: identity',
);

$body = file_get_contents('php://input');
$forwardAllow = array('accept', 'accept-language', 'content-type', 'cookie', 'user-agent');
foreach ($_SERVER as $key => $value) {
    if (strpos($key, 'HTTP_') !== 0) {
        continue;
    }
    $name = str_replace('_', '-', substr($key, 5));
    $lower = strtolower($name);
    if (!in_array($lower, $forwardAllow, true)) {
        continue;
    }
    $headers[] = $name . ': ' . $value;
}

if (!function_exists('curl_init')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'WEB100 gateway: PHP curl extension required';
    exit;
}

$ch = curl_init($target);
curl_setopt_array($ch, array(
    CURLOPT_CUSTOMREQUEST    => $method,
    CURLOPT_HTTPHEADER       => $headers,
    CURLOPT_RETURNTRANSFER   => true,
    CURLOPT_HEADER           => true,
    CURLOPT_FOLLOWLOCATION   => false,
    CURLOPT_CONNECTTIMEOUT   => 8,
    CURLOPT_TIMEOUT          => 25,
    CURLOPT_IPRESOLVE        => CURL_IPRESOLVE_V4,
));
if ($body !== false && $body !== '' && !in_array($method, array('GET', 'HEAD'), true)) {
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
}

$raw = curl_exec($ch);
if ($raw === false) {
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'WEB100 gateway upstream error';
    exit;
}

$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
curl_close($ch);

$rawHeaders = substr($raw, 0, $headerSize);
$rawBody = substr($raw, $headerSize);

http_response_code($status);
header('X-Robots-Tag: noindex, nofollow', true);

foreach (explode("\r\n", $rawHeaders) as $line) {
    if ($line === '' || stripos($line, 'HTTP/') === 0) {
        continue;
    }
    if (stripos($line, 'transfer-encoding:') === 0) {
        continue;
    }
    if (stripos($line, 'content-encoding:') === 0) {
        continue;
    }
    header($line, stripos($line, 'set-cookie:') === 0);
}

$contentType = '';
if (preg_match('/^content-type:\s*(.+)$/im', $rawHeaders, $m)) {
    $contentType = strtolower(trim($m[1]));
}

if (strpos($contentType, 'text/html') !== false) {
  $inject = '<base href="' . $prefix . '/" />'
      . '<style>a[href*="kakao"]{display:none!important}</style>';
    if (stripos($rawBody, '<base href="/"') !== false) {
        $rawBody = preg_replace(
            '/<base\s+href="\/"\s*\/?>/i',
            $inject,
            $rawBody,
            1
        ) ?? $rawBody;
    } elseif (stripos($rawBody, '<head') !== false) {
        $rawBody = preg_replace(
            '/<head([^>]*)>/i',
            '<head$1>' . $inject,
            $rawBody,
            1
        ) ?? $rawBody;
    }
}

echo $rawBody;