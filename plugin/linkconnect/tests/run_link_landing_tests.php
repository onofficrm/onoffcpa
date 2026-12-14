<?php
/**
 * CPA 파트너 랜딩 URL / /c/ 리다이렉트 로직 점검 (DB 불필요)
 */
declare(strict_types=1);

define('G5_URL', 'https://onoffcpa.icrm.co.kr');
define('_GNUBOARD_', true);

require_once dirname(__DIR__) . '/inc/link.php';

function t_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$msg}\n");
}

$code = 'testcode99';

// 1) 전용 랜딩 없음 → /c/ 폼 URL
$fallback = lc_link_resolve_redirect_url(array(
    'lk_code'               => $code,
    'cp_landing_url'        => '',
    'cp_tracking_base_url'  => '',
));
t_assert(
    str_ends_with(rtrim($fallback, '/'), '/c/' . $code),
    'empty landing falls back to /c/{code}'
);

// 2) WEB100 절대 URL + lkCode
$web100 = lc_link_resolve_redirect_url(array(
    'lk_code'               => $code,
    'cp_landing_url'        => 'https://onoffcpa.icrm.co.kr/web100/',
    'cp_tracking_base_url'  => '',
));
t_assert(str_contains($web100, '/web100/'), 'web100 landing path');
t_assert(str_contains($web100, 'lkCode=' . rawurlencode($code)), 'web100 adds lkCode');

// 3) builder 상대 경로 (banktupt 등)
$bank = lc_link_resolve_redirect_url(array(
    'lk_code'               => $code,
    'cp_landing_url'        => '/merchant/banktupt/',
    'cp_tracking_base_url'  => '',
));
t_assert(str_contains($bank, '/merchant/banktupt/'), 'relative merchant landing');
t_assert(str_contains($bank, 'lkCode='), 'relative landing adds lkCode');

// 4) lkCode 이미 있으면 중복 안 붙임
$has = lc_link_resolve_redirect_url(array(
    'lk_code'               => $code,
    'cp_landing_url'        => 'https://onoffcpa.icrm.co.kr/web100/?lkCode=existing',
    'cp_tracking_base_url'  => '',
));
t_assert($has === 'https://onoffcpa.icrm.co.kr/web100/?lkCode=existing', 'preserve existing lkCode query');

// 5) partner landing helper = resolve when cp_landing_url key present
$partner = lc_link_partner_landing_url(array(
    'lk_code'               => $code,
    'cp_landing_url'        => 'https://onoffcpa.icrm.co.kr/web100/',
    'cp_tracking_base_url'  => '',
));
t_assert($partner === $web100, 'partner landing matches resolve for web100');

$c_url = lc_landing_public_url($code, '');
t_assert(
    strcasecmp(rtrim($partner, '/'), rtrim($c_url, '/')) !== 0,
    '/c/ URL differs from dedicated landing (redirect should run)'
);

// 6) 폼 전용 상품: redirect 대상이 /c/ 와 동일 → 루프 없음
$form_only = lc_link_resolve_redirect_url(array(
    'lk_code'               => $code,
    'cp_landing_url'        => '',
    'cp_tracking_base_url'  => '',
));
t_assert(
    strcasecmp(rtrim($form_only, '/'), rtrim($c_url, '/')) === 0,
    'form-only campaign stays on /c/ (no redirect loop)'
);

// 7) 독립 트래킹 도메인 호스트 치환 (메인→트래킹 base)
$track_base = 'https://traffic.example.com';
$mapped = lc_link_resolve_redirect_url(array(
    'lk_code'               => $code,
    'cp_landing_url'        => 'https://onoffcpa.icrm.co.kr/web100/',
    'cp_tracking_base_url'  => $track_base,
));
t_assert(str_contains($mapped, 'traffic.example.com'), 'tracking host applied to main-site landing');

fwrite(STDOUT, "\nAll link landing tests passed.\n");