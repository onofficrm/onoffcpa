<?php
/**
 * 자매 사이트(링크커넥트 등) peer 동기화 통화로그 — 파트너/캠페인 연결 정리
 *
 * /plugin/linkconnect/install/repair_peer_sync_call_logs.php?action=run&token=...
 * &dryRun=1 (선택)
 */
require_once dirname(__DIR__) . '/_common.php';

header('Content-Type: application/json; charset=utf-8');

$expected_token = 'peer-sync-repair-7c4a91e2b0d3586f';
$given = isset($_REQUEST['token']) ? (string) $_REQUEST['token'] : '';
$token_ok = ($given !== '' && hash_equals($expected_token, $given));
$admin_ok = function_exists('lc_is_super_admin') && lc_is_super_admin();
if (!$token_ok && !$admin_ok) {
    http_response_code(403);
    echo json_encode(array('ok' => false, 'error' => 'FORBIDDEN'), JSON_UNESCAPED_UNICODE);
    exit;
}

$action = isset($_REQUEST['action']) ? (string) $_REQUEST['action'] : '';
if ($action !== 'run') {
    echo json_encode(array(
        'ok' => true,
        'message' => 'action=run&token=... (&dryRun=1)',
        'note' => 'clog_peer_sync=1 로그에서 로컬 pt/cp/mt/cv 연결만 제거합니다.',
    ), JSON_UNESCAPED_UNICODE);
    exit;
}

$dry_run = isset($_REQUEST['dryRun']) && (string) $_REQUEST['dryRun'] === '1';
if (!function_exists('lc_call_logs_repair_peer_sync_bindings')) {
    echo json_encode(array('ok' => false, 'error' => 'call.php 미배포'), JSON_UNESCAPED_UNICODE);
    exit;
}

$result = lc_call_logs_repair_peer_sync_bindings(array(
    'dryRun' => $dry_run,
));
if (function_exists('lc_admin_log_write')) {
    lc_admin_log_write('call_repair_peer_sync', 'call_log', 0, (string) ($result['message'] ?? 'peer sync repair'), $result);
}

echo json_encode($result, JSON_UNESCAPED_UNICODE);