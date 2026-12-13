<?php
/**
 * WEB100 홈페이지 제작 상담 CPA draft 등록
 *
 * 브라우저: /plugin/linkconnect/install/apply_web100_cpa_campaign.php?action=run&advertiser_mb_id=...
 * CLI: php -f apply_web100_cpa_campaign.php (cwd = install/)
 */
require_once dirname(__DIR__) . '/_common.php';

$is_cli = php_sapi_name() === 'cli';
$action = isset($_REQUEST['action']) ? (string) $_REQUEST['action'] : 'form';

if (!function_exists('lc_apply_web100_token_ok')) {
    function lc_apply_web100_token_ok()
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

$token_ok = lc_apply_web100_token_ok();

if (!$is_cli && $action === 'run' && !$token_ok && !lc_is_super_admin()) {
    alert('최고관리자만 실행할 수 있습니다.', G5_URL);
}

if ($action === 'run' || $is_cli) {
    if (!function_exists('lc_campaign_ensure_web100_cpa')) {
        if ($is_cli) {
            fwrite(STDERR, "lc_campaign_ensure_web100_cpa not found.\n");
            exit(1);
        }
        alert('campaign_web100.php를 로드할 수 없습니다.');
    }

    $opts = array();
    if (isset($_REQUEST['advertiser_mb_id']) && trim((string) $_REQUEST['advertiser_mb_id']) !== '') {
        $opts['advertiser_mb_id'] = trim((string) $_REQUEST['advertiser_mb_id']);
    }
    if (isset($_REQUEST['mt_id']) && (int) $_REQUEST['mt_id'] > 0) {
        $opts['mt_id'] = (int) $_REQUEST['mt_id'];
    }
    if (isset($_REQUEST['activate']) && (string) $_REQUEST['activate'] === '1') {
        $opts['activate'] = true;
    }

    $result = lc_campaign_ensure_web100_cpa($opts);

    if ($is_cli) {
        if (!$result['ok']) {
            fwrite(STDERR, $result['message'] . PHP_EOL);
            exit(1);
        }
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    }

    if (!$result['ok']) {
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
  <title>WEB100 CPA draft 등록</title>
</head>
<body style="font-family:sans-serif;max-width:640px;margin:2rem auto;padding:1rem;">
  <h1>WEB100 CPA draft 등록</h1>
  <p>홈페이지 제작 상담(CPA-WEB100)을 <strong>draft(검수중)</strong>로만 등록합니다. 단가는 임시 1원입니다.</p>
  <form method="get">
    <input type="hidden" name="action" value="run" />
    <label>광고주 mb_id (필수)<br />
      <input name="advertiser_mb_id" style="width:100%;padding:0.5rem" placeholder="예: onoff_icrm01" />
    </label>
    <p style="margin-top:1rem"><button type="submit">등록 실행</button></p>
  </form>
</body>
</html>