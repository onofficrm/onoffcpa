<?php
if (!defined('_GNUBOARD_')) {
    exit;
}

if (!function_exists('lc_web100_campaign_definition')) {
    /**
     * WEB100 홈페이지 제작 상담 CPA (공유 랜딩 /web100/).
     *
     * @return array<string,mixed>
     */
    function lc_web100_campaign_definition()
    {
        return array(
            'code'               => 'CPA-WEB100',
            'title'              => '홈페이지 제작 상담',
            'category'           => '홈페이지/마케팅',
            'price'              => 1,
            'merchant_price'     => 1,
            'approval_rate'      => '',
            'avg_time'           => '',
            'allowed_channels'   => '검수 후 확정',
            'forbidden_channels' => '스팸, 브랜드 사칭, 허위·과장 광고, 무단 키워드 광고',
            'description'        => 'WEB100 홈페이지 제작 상담 DB. 실제 상담 폼 신규 저장 성공만 전환. 카카오·클릭·폼 시작 제외. 단가 미확정·활성화 금지(임시 1원).',
            'badge'              => '',
            'recommended'        => false,
            'status'             => LC_STATUS_DRAFT,
        );
    }
}

if (!function_exists('lc_web100_landing_url')) {
    function lc_web100_landing_url()
    {
        if (defined('LC_ONOFFCPA_URL') && LC_ONOFFCPA_URL !== '') {
            return rtrim((string) LC_ONOFFCPA_URL, '/') . '/web100/';
        }
        if (defined('G5_URL') && G5_URL !== '') {
            return rtrim(G5_URL, '/') . '/web100/';
        }

        return 'https://onoffcpa.icrm.co.kr/web100/';
    }
}

if (!function_exists('lc_campaign_ensure_web100_cpa')) {
    /**
     * WEB100 CPA draft 캠페인을 생성/갱신한다. 기본은 검수중(draft)만.
     *
     * @param array{advertiser_mb_id?:string,mt_id?:int,activate?:bool} $options
     * @return array{ok:bool,message:string,cpId?:int,created?:bool}
     */
    function lc_campaign_ensure_web100_cpa(array $options = array())
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }

        $def = lc_web100_campaign_definition();
        $landing = lc_web100_landing_url();
        $table = lc_table('campaigns');

        $mt_id = isset($options['mt_id']) ? (int) $options['mt_id'] : 0;
        if ($mt_id <= 0) {
            $advertiser_mb = isset($options['advertiser_mb_id']) ? trim((string) $options['advertiser_mb_id']) : '';
            if ($advertiser_mb !== '' && function_exists('lc_get_merchant_by_mb_id')) {
                $merchant = lc_get_merchant_by_mb_id($advertiser_mb);
                $mt_id = is_array($merchant) ? (int) $merchant['mt_id'] : 0;
            }
        }

        $status = (string) $def['status'];
        if (!empty($options['activate']) && $mt_id > 0) {
            $status = LC_STATUS_ACTIVE;
        }

        $code_esc = lc_sql_escape((string) $def['code']);
        $keep = lc_sql_fetch(" SELECT * FROM `{$table}` WHERE cp_code = '{$code_esc}' LIMIT 1 ");

        if ($keep) {
            $cp_id = (int) $keep['cp_id'];
            $next_mt = $mt_id > 0 ? $mt_id : (int) $keep['mt_id'];
            $next_status = (string) $keep['cp_status'];
            if (!empty($options['activate']) && $next_mt > 0) {
                $next_status = LC_STATUS_ACTIVE;
            } elseif ($next_status === '' || ($next_status !== LC_STATUS_ACTIVE && empty($options['activate']))) {
                $next_status = $status;
            }

            lc_sql_query(" UPDATE `{$table}` SET
                mt_id = '{$next_mt}',
                cp_code = '{$code_esc}',
                cp_name = '" . lc_sql_escape((string) $def['title']) . "',
                cp_category = '" . lc_sql_escape((string) $def['category']) . "',
                cp_landing_url = '" . lc_sql_escape($landing) . "',
                cp_description = '" . lc_sql_escape((string) $def['description']) . "',
                cp_allowed_channels = '" . lc_sql_escape((string) $def['allowed_channels']) . "',
                cp_forbidden_channels = '" . lc_sql_escape((string) $def['forbidden_channels']) . "',
                cp_status = '" . lc_sql_escape($next_status) . "',
                cp_updated_at = NOW()
                WHERE cp_id = '{$cp_id}' ", false);

            return array(
                'ok'      => true,
                'message' => 'WEB100 CPA 캠페인을 갱신했습니다(상태·단가 활성화는 수동 승인 전까지 draft 유지).',
                'cpId'    => $cp_id,
                'created' => false,
            );
        }

        if ($mt_id <= 0) {
            return array(
                'ok'      => false,
                'message' => '광고주(mt_id 또는 advertiser_mb_id)를 지정해 주세요. draft 등록에 필요합니다.',
            );
        }

        if (!function_exists('lc_campaign_save')) {
            return array('ok' => false, 'message' => 'lc_campaign_save 를 사용할 수 없습니다.');
        }

        $saved = lc_campaign_save(array(
            'mtId'              => $mt_id,
            'name'              => (string) $def['title'],
            'category'          => (string) $def['category'],
            'type'              => 'cpa',
            'partnerPrice'      => (int) $def['price'],
            'advertiserPrice'   => (int) $def['merchant_price'],
            'allowedChannels'   => (string) $def['allowed_channels'],
            'forbiddenChannels' => (string) $def['forbidden_channels'],
            'description'       => (string) $def['description'],
            'landingUrl'        => $landing,
            'statusCode'        => (string) $def['status'],
        ), 0);

        if (empty($saved['ok']) || empty($saved['campaign']['id'])) {
            return array(
                'ok'      => false,
                'message' => isset($saved['message']) ? (string) $saved['message'] : 'WEB100 CPA 캠페인 생성에 실패했습니다.',
            );
        }

        $cp_id = (int) $saved['campaign']['id'];
        lc_sql_query(" UPDATE `{$table}` SET
            cp_code = '{$code_esc}',
            cp_landing_url = '" . lc_sql_escape($landing) . "',
            cp_status = '" . lc_sql_escape((string) $def['status']) . "'
            WHERE cp_id = '{$cp_id}' ", false);

        return array(
            'ok'      => true,
            'message' => 'WEB100 CPA 캠페인을 draft(검수중)로 등록했습니다.',
            'cpId'    => $cp_id,
            'created' => true,
        );
    }
}