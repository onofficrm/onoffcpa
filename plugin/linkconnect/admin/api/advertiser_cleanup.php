<?php
/**
 * 광고주/데모 광고상품 정리 (admin/api 전용 — install/ 경로는 운영 호스팅에서 미노출)
 *
 * POST JSON:
 *   { "task": "merchants_keep_only", "dryRun": true }
 *   { "task": "demo_admin_campaigns", "dryRun": true }
 */
require_once __DIR__ . '/_common.php';

lc_api_require_admin();
lc_api_require_method('POST');

if (!lc_is_super_admin()) {
    lc_api_error('최고관리자만 실행할 수 있습니다.', 'FORBIDDEN', 403);
}

if (!lc_db_installed()) {
    lc_api_error('DB가 설치되지 않았습니다.', 'DB_NOT_READY', 400);
}

$body = lc_api_read_json_body();
$task = isset($body['task']) ? (string) $body['task'] : '';
$dry_run = !empty($body['dryRun']);

if ($task === 'merchants_keep_only') {
    if (!function_exists('lc_merchant_cleanup_keep_only')) {
        lc_api_error('merchant_cleanup 모듈이 없습니다. 배포 후 다시 시도하세요.', 'NOT_FOUND', 500);
    }
    $result = lc_merchant_cleanup_keep_only(array(
        'keep_company_needles' => array('주대성', '이동훈'),
        'dry_run'              => $dry_run,
    ));
    if (!$result['ok']) {
        lc_api_error($result['message'], 'CLEANUP_FAILED', 400);
    }
    lc_api_success($result);
}

if ($task === 'demo_admin_campaigns') {
    if (!function_exists('lc_campaign_cleanup_demo_admin_advertisers')) {
        lc_api_error('campaign_cleanup 모듈이 없습니다. 배포 후 다시 시도하세요.', 'NOT_FOUND', 500);
    }
    $result = lc_campaign_cleanup_demo_admin_advertisers(array(
        'keep_companies'    => array('주대성', '이동훈'),
        'dry_run'           => $dry_run,
        'suspend_merchants' => !$dry_run,
    ));
    if (!$result['ok']) {
        lc_api_error($result['message'], 'CLEANUP_FAILED', 400);
    }
    lc_api_success($result);
}

lc_api_error('task는 merchants_keep_only 또는 demo_admin_campaigns 입니다.', 'INVALID_TASK', 400);