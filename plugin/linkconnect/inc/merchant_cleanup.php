<?php
if (!defined('_GNUBOARD_')) {
    exit;
}

if (!function_exists('lc_merchant_cleanup_should_keep')) {
    /**
     * @param array<string,mixed> $merchant
     * @param array{keep_company_needles?:list<string>} $options
     */
    function lc_merchant_cleanup_should_keep(array $merchant, array $options = array())
    {
        $company = trim((string) ($merchant['mt_company'] ?? ''));
        $mb_id = strtolower(trim((string) ($merchant['mb_id'] ?? '')));

        $needles = isset($options['keep_company_needles']) && is_array($options['keep_company_needles'])
            ? $options['keep_company_needles']
            : array('주대성', '이동훈');

        foreach ($needles as $needle) {
            $needle = trim((string) $needle);
            if ($needle !== '' && mb_strpos($company, $needle, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        if ($company === 'admin' || $mb_id === 'admin') {
            return true;
        }

        return false;
    }
}

if (!function_exists('lc_merchant_purge_system')) {
    /**
     * 광고주 및 종속 데이터를 시스템 권한으로 삭제합니다.
     *
     * @return array{ok:bool,message:string,campaignsDeleted?:int,campaignsEnded?:int}
     */
    function lc_merchant_purge_system($mt_id)
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }

        $mt_id = (int) $mt_id;
        if ($mt_id <= 0) {
            return array('ok' => false, 'message' => '광고주 ID가 필요합니다.');
        }

        $merchant = lc_get_merchant_by_id($mt_id);
        if (!$merchant) {
            return array('ok' => false, 'message' => '광고주를 찾을 수 없습니다.');
        }

        $cp_table = lc_table('campaigns');
        $cv_table = lc_table('conversions');
        $campaigns_deleted = 0;
        $campaigns_ended = 0;

        $cp_ids = array();
        $cp_result = lc_sql_query(" SELECT cp_id FROM `{$cp_table}` WHERE mt_id = '{$mt_id}' ", false);
        if ($cp_result) {
            while ($row = sql_fetch_array($cp_result)) {
                if (is_array($row) && !empty($row['cp_id'])) {
                    $cp_ids[] = (int) $row['cp_id'];
                }
            }
        }

        foreach ($cp_ids as $cp_id) {
            lc_sql_query(" DELETE FROM `{$cv_table}` WHERE cp_id = '{$cp_id}' ", false);

            if (function_exists('lc_campaign_delete')) {
                $del = lc_campaign_delete($cp_id, array('system' => true));
                if (!empty($del['ok'])) {
                    $campaigns_deleted++;
                    continue;
                }
                lc_sql_query(" UPDATE `{$cp_table}` SET cp_status = 'ended', cp_updated_at = NOW() WHERE cp_id = '{$cp_id}' ", false);
                $campaigns_ended++;
            }
        }

        $purge_tables = array(
            array('wallet_transactions', 'mt_id'),
            array('inquiries', 'mt_id'),
            array('channel_reports', 'mt_id'),
            array('call_requests', 'mt_id'),
            array('call_recording_requests', 'mt_id'),
            array('call_logs', 'mt_id'),
        );

        foreach ($purge_tables as $pair) {
            $table = lc_table($pair[0]);
            $col = $pair[1];
            if (lc_db_table_exists($table)) {
                lc_sql_query(" DELETE FROM `{$table}` WHERE `{$col}` = '{$mt_id}' ", false);
            }
        }

        $mc_table = lc_table('merchant_contracts');
        if (lc_db_table_exists($mc_table)) {
            $mc_ids = array();
            $mc_result = lc_sql_query(" SELECT mc_id FROM `{$mc_table}` WHERE mc_mt_id = '{$mt_id}' ", false);
            if ($mc_result) {
                while ($row = sql_fetch_array($mc_result)) {
                    if (is_array($row) && !empty($row['mc_id'])) {
                        $mc_ids[] = (int) $row['mc_id'];
                    }
                }
            }

            $addendum_table = lc_table('merchant_contract_addenda');
            if (lc_db_table_exists($addendum_table)) {
                lc_sql_query(" DELETE FROM `{$addendum_table}` WHERE mt_id = '{$mt_id}' ", false);
            }

            $log_table = lc_table('merchant_contract_logs');
            if (lc_db_table_exists($log_table)) {
                lc_sql_query(" DELETE FROM `{$log_table}` WHERE mt_id = '{$mt_id}' ", false);
            }

            if (function_exists('lc_merchant_contract_status_log_table')) {
                $status_log_table = lc_merchant_contract_status_log_table();
                if (lc_db_table_exists($status_log_table)) {
                    lc_sql_query(" DELETE FROM `{$status_log_table}` WHERE mt_id = '{$mt_id}' ", false);
                }
            }

            lc_sql_query(" DELETE FROM `{$mc_table}` WHERE mc_mt_id = '{$mt_id}' ", false);
        }

        $ad_apply_assets = lc_table('merchant_ad_apply_assets');
        if (lc_db_table_exists($ad_apply_assets)) {
            lc_sql_query(" DELETE FROM `{$ad_apply_assets}` WHERE maaa_mt_id = '{$mt_id}' ", false);
        }

        $mt_table = lc_table('merchants');
        lc_sql_query(" DELETE FROM `{$mt_table}` WHERE mt_id = '{$mt_id}' LIMIT 1 ", false);

        return array(
            'ok'               => true,
            'message'          => '광고주가 삭제되었습니다.',
            'campaignsDeleted' => $campaigns_deleted,
            'campaignsEnded'   => $campaigns_ended,
            'mtId'             => $mt_id,
            'company'          => (string) ($merchant['mt_company'] ?? ''),
            'mbId'             => (string) ($merchant['mb_id'] ?? ''),
        );
    }
}

if (!function_exists('lc_merchant_cleanup_keep_only')) {
    /**
     * 지정 보존 대상(기본: 주대성·이동훈·admin) 외 광고주를 삭제합니다.
     *
     * @param array{
     *   keep_company_needles?:list<string>,
     *   dry_run?:bool
     * } $options
     * @return array{ok:bool,message:string,dryRun:bool,kept:array,removed:array,failed:array}
     */
    function lc_merchant_cleanup_keep_only(array $options = array())
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }

        $dry_run = !empty($options['dry_run']);
        $mt_table = lc_table('merchants');

        $merchant_rows = array();
        $result = lc_sql_query(" SELECT mt_id, mb_id, mt_company, mt_status FROM `{$mt_table}` ", false);
        if ($result) {
            while ($row = sql_fetch_array($result)) {
                if (is_array($row)) {
                    $merchant_rows[] = $row;
                }
            }
        }

        $kept = array();
        $removed = array();
        $failed = array();

        foreach ($merchant_rows as $merchant) {
            $mt_id = (int) ($merchant['mt_id'] ?? 0);
            $item = array(
                'mtId'    => $mt_id,
                'company' => (string) ($merchant['mt_company'] ?? ''),
                'mbId'    => (string) ($merchant['mb_id'] ?? ''),
            );

            if (lc_merchant_cleanup_should_keep($merchant, $options)) {
                $kept[] = $item;
                continue;
            }

            if ($dry_run) {
                $removed[] = array_merge($item, array('dryRun' => true));
                continue;
            }

            $purge = lc_merchant_purge_system($mt_id);
            if (!empty($purge['ok'])) {
                $removed[] = array_merge($item, array(
                    'campaignsDeleted' => (int) ($purge['campaignsDeleted'] ?? 0),
                    'campaignsEnded'   => (int) ($purge['campaignsEnded'] ?? 0),
                ));
            } else {
                $failed[] = array_merge($item, array('reason' => (string) ($purge['message'] ?? 'purge_failed')));
            }
        }

        $message = ($dry_run ? '[DRY RUN] ' : '')
            . '광고주 정리: 유지 ' . count($kept) . '곳, 삭제 ' . count($removed) . '곳';
        if (count($failed) > 0) {
            $message .= ', 실패 ' . count($failed) . '곳';
        }

        return array(
            'ok'      => count($failed) === 0,
            'message' => $message,
            'dryRun'  => $dry_run,
            'kept'    => $kept,
            'removed' => $removed,
            'failed'  => $failed,
        );
    }
}