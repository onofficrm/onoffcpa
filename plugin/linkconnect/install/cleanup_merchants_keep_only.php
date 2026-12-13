<?php
/**
 * 광고주 목록 정리 — 주대성·이동훈·admin 만 유지
 *
 * 브라우저(최고관리자): /plugin/linkconnect/install/cleanup_merchants_keep_only.php?action=run
 * CLI: php scripts/cleanup-merchants-keep-only.php
 */
require_once dirname(__DIR__) . '/_common.php';

if (is_file(LC_PLUGIN_PATH . '/inc/merchant_cleanup.php')) {
    require_once LC_PLUGIN_PATH . '/inc/merchant_cleanup.php';
}

$is_cli = php_sapi_name() === 'cli';
$action = isset($_REQUEST['action']) ? (string) $_REQUEST['action'] : 'form';

if (!function_exists('lc_cleanup_merchants_token_ok')) {
    function lc_cleanup_merchants_token_ok()
    {
        if (!function_exists('g5site_cfg')) {
            return false;
        }
        $expected = g5site_cfg('linkconnect_seed_token', '');
        if ($expected === '') {
            $expected = g5site_cfg('linkconnect_install_token', '');
        }
        if ($expected === '') {
            return false;
        }
        $given = isset($_REQUEST['token']) ? (string) $_REQUEST['token'] : '';

        return $given !== '' && hash_equals($expected, $given);
    }
}

$token_ok = lc_cleanup_merchants_token_ok();

if (!$is_cli && $action === 'run' && !$token_ok && !lc_is_super_admin()) {
    alert('최고관리자만 실행할 수 있습니다.', G5_URL);
}

if ($action === 'run' || $is_cli) {
    if (!function_exists('lc_merchant_cleanup_keep_only')) {
        if ($is_cli) {
            fwrite(STDERR, "lc_merchant_cleanup_keep_only not found.\n");
            exit(1);
        }
        alert('merchant_cleanup.php를 로드할 수 없습니다.');
    }

    $dry_run = isset($_REQUEST['dry_run']) && (string) $_REQUEST['dry_run'] === '1';
    if ($is_cli && in_array('--dry-run', $argv ?? array(), true)) {
        $dry_run = true;
    }

    $result = lc_merchant_cleanup_keep_only(array(
        'keep_company_needles' => array('주대성', '이동훈'),
        'dry_run'              => $dry_run,
    ));

    if ($is_cli) {
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(!empty($result['ok']) ? 0 : 1);
    }

    if (empty($result['ok'])) {
        alert($result['message']);
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok' => true, 'data' => $result), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="ko">
<head>
  <meta charset="UTF-8">
  <title>광고주 목록 정리</title>
</head>
<body style="font-family:sans-serif;max-width:640px;margin:2rem auto;padding:1rem;">
  <h1>광고주 목록 정리</h1>
  <p><strong>주대성</strong>, <strong>이동훈</strong>, <strong>admin</strong> 광고주만 남기고 나머지를 삭제합니다.</p>
  <p><a href="?action=run">실행</a> · <a href="?action=run&amp;dry_run=1">미리보기(dry run)</a></p>
</body>
</html>