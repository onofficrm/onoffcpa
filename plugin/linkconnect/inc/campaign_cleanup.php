<?php
if (!defined('_GNUBOARD_')) {
    exit;
}

if (!function_exists('lc_campaign_cleanup_merchant_should_keep')) {
    /**
     * @param array<string,mixed> $merchant
     * @param list<string>        $keep_company_needles
     */
    function lc_campaign_cleanup_merchant_should_keep(array $merchant, array $keep_company_needles)
    {
        $company = trim((string) ($merchant['mt_company'] ?? ''));
        if ($company === '') {
            return false;
        }
        foreach ($keep_company_needles as $needle) {
            $needle = trim((string) $needle);
            if ($needle === '') {
                continue;
            }
            if (mb_strpos($company, $needle, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('lc_campaign_cleanup_merchant_should_remove')) {
    /**
     * @param array<string,mixed> $merchant
     * @param list<string>        $keep_company_needles
     */
    function lc_campaign_cleanup_merchant_should_remove(array $merchant, array $keep_company_needles)
    {
        if (lc_campaign_cleanup_merchant_should_keep($merchant, $keep_company_needles)) {
            return false;
        }

        $company = trim((string) ($merchant['mt_company'] ?? ''));
        $mb_id = strtolower(trim((string) ($merchant['mb_id'] ?? '')));

        if ($company === '데모광고주' || $company === 'admin') {
            return true;
        }
        if ($mb_id === 'admin' || $mb_id === 'lc_advertiser') {
            return true;
        }

        return false;
    }
}

if (!function_exists('lc_campaign_cleanup_demo_admin_advertisers')) {
    /**
     * 데모광고주·admin 광고주의 광고상품을 제거하고 주대성 등 보존 대상은 유지합니다.
     *
     * @param array{
     *   keep_companies?:list<string>,
     *   dry_run?:bool,
     *   suspend_merchants?:bool
     * } $options
     * @return array{
     *   ok:bool,
     *   message:string,
     *   dryRun:bool,
     *   deleted:array<int,array{cpId:int,code:string,name:string}>,
     *   ended:array<int,array{cpId:int,code:string,name:string,reason:string}>,
     *   skipped:array<int,array{cpId:int,code:string,name:string,reason:string}>,
     *   merchantsSuspended:array<int,array{mtId:int,company:string,mbId:string}>
     * }
     */
    function lc_campaign_cleanup_demo_admin_advertisers(array $options = array())
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }

        $keep_companies = isset($options['keep_companies']) && is_array($options['keep_companies'])
            ? $options['keep_companies']
            : array('주대성', '이동훈');
        $dry_run = !empty($options['dry_run']);
        $suspend_merchants = !array_key_exists('suspend_merchants', $options) || !empty($options['suspend_merchants']);

        $mt_table = lc_table('merchants');
        $cp_table = lc_table('campaigns');

        $merchant_rows = array();
        $result = lc_sql_query(" SELECT mt_id, mb_id, mt_company, mt_status FROM `{$mt_table}` ", false);
        if ($result) {
            while ($row = sql_fetch_array($result)) {
                if (is_array($row)) {
                    $merchant_rows[] = $row;
                }
            }
        }

        $remove_mt_ids = array();
        foreach ($merchant_rows as $merchant) {
            if (lc_campaign_cleanup_merchant_should_remove($merchant, $keep_companies)) {
                $remove_mt_ids[(int) $merchant['mt_id']] = true;
            }
        }

        $deleted = array();
        $ended = array();
        $skipped = array();

        if (!empty($remove_mt_ids)) {
            $id_list = implode(',', array_map('intval', array_keys($remove_mt_ids)));
            $campaign_rows = array();
            $cp_result = lc_sql_query(" SELECT cp_id, cp_code, cp_name, mt_id FROM `{$cp_table}`
                WHERE mt_id IN ({$id_list}) ", false);
            if ($cp_result) {
                while ($row = sql_fetch_array($cp_result)) {
                    if (is_array($row)) {
                        $campaign_rows[] = $row;
                    }
                }
            }

            foreach ($campaign_rows as $campaign) {
                $cp_id = (int) ($campaign['cp_id'] ?? 0);
                if ($cp_id <= 0) {
                    continue;
                }
                $item = array(
                    'cpId'   => $cp_id,
                    'code'   => (string) ($campaign['cp_code'] ?? ''),
                    'name'   => (string) ($campaign['cp_name'] ?? ''),
                    'mtId'   => (int) ($campaign['mt_id'] ?? 0),
                );

                if ($dry_run) {
                    $skipped[] = array_merge($item, array('reason' => 'dry_run'));
                    continue;
                }

                if (!function_exists('lc_campaign_delete')) {
                    $skipped[] = array_merge($item, array('reason' => 'no_delete_fn'));
                    continue;
                }

                $del = lc_campaign_delete($cp_id, array('system' => true));
                if (!empty($del['ok'])) {
                    $deleted[] = $item;
                    continue;
                }

                $reason = (string) ($del['message'] ?? 'delete_failed');
                $end_ok = lc_sql_query(" UPDATE `{$cp_table}` SET cp_status = 'ended', cp_updated_at = NOW()
                    WHERE cp_id = '{$cp_id}' LIMIT 1 ", false);
                if ($end_ok) {
                    $ended[] = array_merge($item, array('reason' => $reason));
                } else {
                    $skipped[] = array_merge($item, array('reason' => $reason));
                }
            }
        }

        $merchants_suspended = array();
        if ($suspend_merchants && !$dry_run && function_exists('lc_merchant_update_status')) {
            foreach ($merchant_rows as $merchant) {
                if (!lc_campaign_cleanup_merchant_should_remove($merchant, $keep_companies)) {
                    continue;
                }
                $mt_id = (int) ($merchant['mt_id'] ?? 0);
                if ($mt_id <= 0) {
                    continue;
                }
                if ((string) ($merchant['mt_status'] ?? '') === LC_MERCHANT_STATUS_SUSPENDED) {
                    continue;
                }
                lc_merchant_update_status($mt_id, LC_MERCHANT_STATUS_SUSPENDED);
                $merchants_suspended[] = array(
                    'mtId'    => $mt_id,
                    'company' => (string) ($merchant['mt_company'] ?? ''),
                    'mbId'    => (string) ($merchant['mb_id'] ?? ''),
                );
            }
        }

        $message = ($dry_run ? '[DRY RUN] ' : '')
            . '데모광고주·admin 정리 완료: 삭제 ' . count($deleted) . '건, 종료 ' . count($ended) . '건';
        if (count($skipped) > 0) {
            $message .= ', 건너뜀 ' . count($skipped) . '건';
        }
        if (count($merchants_suspended) > 0) {
            $message .= ', 광고주 정지 ' . count($merchants_suspended) . '곳';
        }

        return array(
            'ok'                 => true,
            'message'            => $message,
            'dryRun'             => $dry_run,
            'deleted'            => $deleted,
            'ended'              => $ended,
            'skipped'            => $skipped,
            'merchantsSuspended' => $merchants_suspended,
            'removeMerchantIds'  => array_keys($remove_mt_ids),
        );
    }
}