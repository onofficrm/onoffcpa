<?php
/**
 * OnOff CPA 콜디비(Call DB) — 수동 운영
 *
 * - 관리자: 가상번호 풀 등록, 파트너 신청 배정, 통화내역 엑셀 업로드
 * - 파트너: 가상번호 신청 → 배정 번호로 홍보 → 통화내역 조회
 * - 광고주: 착신번호·콜디비 설정, 담당 가상번호 기준 통화내역 조회
 */
if (!defined('_GNUBOARD_')) {
    exit;
}

/* ───────────────────────────── 설정 ───────────────────────────── */

if (!function_exists('lc_call_enabled')) {
    function lc_call_enabled()
    {
        return lc_settings_get_bool('callEnabled', false);
    }
}

if (!function_exists('lc_call_admin_enabled_cp_id_set')) {
    /**
     * 관리자가 콜디비를 활성화한 캠페인 ID 집합.
     * (call_settings 행이 있고 cs_admin_enabled=1 — 기본값만으로는 true 취급하지 않음)
     *
     * @param array<int,int|string> $cp_ids 비우면 전체 조회
     * @return array<int,true>
     */
    function lc_call_admin_enabled_cp_id_set(array $cp_ids = array())
    {
        $set = array();
        if (!function_exists('lc_call_enabled') || !lc_call_enabled()) {
            return $set;
        }
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_settings'))) {
            return $set;
        }

        $ids = array();
        foreach ($cp_ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        $table = lc_table('call_settings');
        $where = ' cs_admin_enabled = 1 ';
        if (!empty($ids)) {
            $where .= ' AND cp_id IN (' . implode(',', array_map('intval', array_values($ids))) . ') ';
        }

        $result = lc_sql_query(" SELECT cp_id FROM `{$table}` WHERE {$where} ", false);
        if ($result) {
            while ($row = sql_fetch_array($result)) {
                $cp_id = (int) ($row['cp_id'] ?? 0);
                if ($cp_id > 0) {
                    $set[$cp_id] = true;
                }
            }
        }

        return $set;
    }
}

if (!function_exists('lc_campaign_call_enabled')) {
    /**
     * 단일 캠페인 콜디비 가능 여부.
     *
     * @param array<int,true>|null $enabled_set 미리 로드한 집합 (목록용)
     */
    function lc_campaign_call_enabled($cp_id, $enabled_set = null)
    {
        $cp_id = (int) $cp_id;
        if ($cp_id <= 0) {
            return false;
        }
        if (is_array($enabled_set)) {
            return !empty($enabled_set[$cp_id]);
        }

        $set = lc_call_admin_enabled_cp_id_set(array($cp_id));

        return !empty($set[$cp_id]);
    }
}

/* ───────────────────────────── 가상번호 풀 ───────────────────────────── */

if (!function_exists('lc_call_number_normalize')) {
    /**
     * 숫자만 남기고, 엑셀 등에서 앞자리 0이 빠진 번호를 복구.
     * 예: 50369821193 → 050369821193
     * 예: 1082776914 → 01082776914
     */
    function lc_call_number_normalize($number)
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $number);
        if ($digits === '') {
            return '';
        }

        // +82 / 82 국가번호 → 국내 0 번호
        if (preg_match('/^82(1[0-9]\d{8})$/', $digits, $m)) {
            $digits = '0' . $m[1];
        } elseif (preg_match('/^82(50[0-9]\d{8})$/', $digits, $m)) {
            $digits = '0' . $m[1];
        }

        // 050x 가상번호(12자리)에서 선행 0이 빠진 11자리 복구
        if (preg_match('/^50[0-9]\d{8}$/', $digits)) {
            $digits = '0' . $digits;
        }

        // 010~019 휴대폰: 선행 0이 빠진 10자리 복구 (1082776914 → 01082776914)
        if (preg_match('/^1[0-9]\d{8}$/', $digits)) {
            $digits = '0' . $digits;
        }

        return $digits;
    }
}

if (!function_exists('lc_call_number_dedupe_variants')) {
    /**
     * 중복 판정용 번호 변형(정규화본 + 선행 0 누락본).
     *
     * @return list<string>
     */
    function lc_call_number_dedupe_variants($number)
    {
        $normalized = lc_call_number_normalize($number);
        if ($normalized === '') {
            return array();
        }

        $variants = array($normalized);
        // 이미 DB에 0 없이 저장된 구 데이터와 매칭
        if (preg_match('/^0(1[0-9]\d{8})$/', $normalized, $m)) {
            $variants[] = $m[1];
        }
        if (preg_match('/^0(50[0-9]\d{8})$/', $normalized, $m)) {
            $variants[] = $m[1];
        }

        return array_values(array_unique($variants));
    }
}

if (!function_exists('lc_call_log_build_dedupe_key')) {
    /**
     * 정규화된 통화 내용 지문. providerCallId 와 무관하게 동일 통화 식별.
     */
    function lc_call_log_build_dedupe_key($virtual_number, $caller, $started_at, $duration, $result = '')
    {
        $vn = lc_call_number_normalize($virtual_number);
        $caller_n = lc_call_number_normalize($caller);
        $started = trim((string) $started_at);
        $duration = (int) $duration;
        $result = trim((string) $result);
        if ($vn === '' || $caller_n === '' || $started === '') {
            return '';
        }

        return substr(hash('sha256', $vn . '|' . $caller_n . '|' . $started . '|' . $duration . '|' . $result), 0, 40);
    }
}

if (!function_exists('lc_call_logs_ensure_dedupe_schema')) {
    /**
     * call_logs.clog_dedupe_key UNIQUE 컬럼 보장.
     *
     * @return array{ok:bool,message:string}
     */
    function lc_call_logs_ensure_dedupe_schema()
    {
        static $done = false;
        if ($done) {
            return array('ok' => true, 'message' => 'ready');
        }
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_logs'))) {
            return array('ok' => false, 'message' => 'call_logs 없음');
        }

        $clog = lc_table('call_logs');
        if (!lc_db_column_exists($clog, 'clog_dedupe_key')) {
            $alter = lc_sql_query(
                " ALTER TABLE `{$clog}`
                  ADD COLUMN `clog_dedupe_key` varchar(40) DEFAULT NULL AFTER `clog_provider_call_id`,
                  ADD UNIQUE KEY `uk_clog_dedupe_key` (`clog_dedupe_key`) ",
                false
            );
            if ($alter === false) {
                // 컬럼만 있고 인덱스 없는 경우 등 부분 적용 재시도
                if (!lc_db_column_exists($clog, 'clog_dedupe_key')) {
                    lc_sql_query(
                        " ALTER TABLE `{$clog}`
                          ADD COLUMN `clog_dedupe_key` varchar(40) DEFAULT NULL AFTER `clog_provider_call_id` ",
                        false
                    );
                }
                // UNIQUE 인덱스 별도 추가 (이미 있으면 무시)
                lc_sql_query(" ALTER TABLE `{$clog}` ADD UNIQUE KEY `uk_clog_dedupe_key` (`clog_dedupe_key`) ", false);
            }
        }

        $done = true;

        return array('ok' => true, 'message' => 'clog_dedupe_key ready');
    }
}

if (!function_exists('lc_call_logs_ensure_peer_sync_schema')) {
    /**
     * call_logs.clog_peer_sync — 자매 사이트(온오프CPA) 콜디비만 미러링, 로컬 파트너 미연결 표시.
     *
     * @return array{ok:bool,message:string}
     */
    function lc_call_logs_ensure_peer_sync_schema()
    {
        static $done = false;
        if ($done) {
            return array('ok' => true, 'message' => 'ready');
        }
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_logs'))) {
            return array('ok' => false, 'message' => 'call_logs 없음');
        }

        $clog = lc_table('call_logs');
        if (!lc_db_column_exists($clog, 'clog_peer_sync')) {
            lc_sql_query(
                " ALTER TABLE `{$clog}`
                  ADD COLUMN `clog_peer_sync` tinyint(1) NOT NULL DEFAULT 0 AFTER `cv_id` ",
                false
            );
        }

        $done = true;

        return array('ok' => true, 'message' => 'clog_peer_sync ready');
    }
}

if (!function_exists('lc_call_log_row_is_peer_sync_only')) {
    /**
     * @param array<string,mixed>|int $row_or_clog_id
     */
    function lc_call_log_row_is_peer_sync_only($row_or_clog_id)
    {
        if (is_array($row_or_clog_id)) {
            return !empty($row_or_clog_id['clog_peer_sync']);
        }
        $clog_id = (int) $row_or_clog_id;
        if ($clog_id <= 0 || !lc_db_installed() || !lc_db_table_exists(lc_table('call_logs'))) {
            return false;
        }
        if (!lc_db_column_exists(lc_table('call_logs'), 'clog_peer_sync')) {
            return false;
        }
        $row = lc_sql_fetch(" SELECT clog_peer_sync FROM `" . lc_table('call_logs') . "` WHERE clog_id = '{$clog_id}' LIMIT 1 ");

        return is_array($row) && !empty($row['clog_peer_sync']);
    }
}

if (!function_exists('lc_call_sync_sanitize_rows_for_peer')) {
    /**
     * 자매 사이트로 보낼 때 파트너·캠페인·광고주 식별자 제거 (통화 원본만).
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    function lc_call_sync_sanitize_rows_for_peer(array $rows)
    {
        $drop = array(
            'pt_id', 'ptId', 'partnerId', 'partnerCode', 'partnerName', 'partnerPrice',
            'cp_id', 'cpId', 'campaignId', 'mt_id', 'mtId', 'merchantId',
            'cn_id', 'cnId', 'car_id', 'carId', 'cv_id', 'cvId',
            'skipConversion', 'peerSyncOnly',
        );
        $out = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($drop as $key) {
                unset($row[$key]);
            }
            $out[] = $row;
        }

        return $out;
    }
}

if (!function_exists('lc_call_logs_repair_peer_sync_bindings')) {
    /**
     * clog_peer_sync=1 통화로그에서 로컬 파트너·캠페인·전환 연결을 제거(정책 정합).
     *
     * @param array{dryRun?:bool,limit?:int} $opts
     * @return array{ok:bool,message:string,scanned:int,cleared:int,dryRun?:bool}
     */
    function lc_call_logs_repair_peer_sync_bindings(array $opts = array())
    {
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_logs'))) {
            return array('ok' => false, 'message' => 'call_logs 없음', 'scanned' => 0, 'cleared' => 0);
        }
        if (function_exists('lc_call_logs_ensure_peer_sync_schema')) {
            lc_call_logs_ensure_peer_sync_schema();
        }
        $clog = lc_table('call_logs');
        if (!lc_db_column_exists($clog, 'clog_peer_sync')) {
            return array('ok' => false, 'message' => 'clog_peer_sync 컬럼 없음', 'scanned' => 0, 'cleared' => 0);
        }

        $dry_run = !empty($opts['dryRun']);
        $limit = isset($opts['limit']) ? max(1, (int) $opts['limit']) : 20000;
        $result = lc_sql_query(
            " SELECT clog_id FROM `{$clog}`
              WHERE clog_peer_sync = 1
                AND (pt_id > 0 OR cp_id > 0 OR mt_id > 0 OR cn_id > 0 OR car_id > 0 OR cv_id > 0)
              ORDER BY clog_id ASC
              LIMIT {$limit} ",
            false
        );
        if (!$result) {
            return array('ok' => false, 'message' => '조회 실패', 'scanned' => 0, 'cleared' => 0);
        }

        $ids = array();
        while ($row = sql_fetch_array($result)) {
            $id = (int) ($row['clog_id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $scanned = count($ids);
        if ($scanned === 0) {
            return array(
                'ok' => true,
                'message' => '정리할 peer 동기화 로그 없음',
                'scanned' => 0,
                'cleared' => 0,
                'dryRun' => $dry_run,
            );
        }

        if ($dry_run) {
            return array(
                'ok' => true,
                'message' => "peer 동기화 로그 {$scanned}건에서 파트너/캠페인 연결 해제 예정 (dryRun)",
                'scanned' => $scanned,
                'cleared' => $scanned,
                'dryRun' => true,
            );
        }

        $id_list = implode(',', array_map('intval', $ids));
        lc_sql_query(
            " UPDATE `{$clog}` SET
                pt_id = 0, cp_id = 0, mt_id = 0, cn_id = 0, car_id = 0, cv_id = 0
              WHERE clog_id IN ({$id_list}) ",
            false
        );

        return array(
            'ok' => true,
            'message' => "peer 동기화 로그 {$scanned}건 파트너·캠페인·전환 연결 해제",
            'scanned' => $scanned,
            'cleared' => $scanned,
            'dryRun' => false,
        );
    }
}

if (!function_exists('lc_call_number_format')) {
    /**
     * 표시용 하이픈 포맷. 예: 050369821000 → 0503-6982-1000
     */
    function lc_call_number_format($number)
    {
        $digits = lc_call_number_normalize($number);
        if ($digits === '') {
            return '';
        }

        $len = strlen($digits);
        if ($len === 12 && strpos($digits, '050') === 0) {
            return substr($digits, 0, 4) . '-' . substr($digits, 4, 4) . '-' . substr($digits, 8, 4);
        }
        if ($len === 11 && strpos($digits, '010') === 0) {
            return substr($digits, 0, 3) . '-' . substr($digits, 3, 4) . '-' . substr($digits, 7, 4);
        }
        if ($len === 11 && strpos($digits, '070') === 0) {
            return substr($digits, 0, 3) . '-' . substr($digits, 3, 4) . '-' . substr($digits, 7, 4);
        }
        if ($len === 10 && strpos($digits, '02') === 0) {
            return substr($digits, 0, 2) . '-' . substr($digits, 2, 4) . '-' . substr($digits, 6, 4);
        }
        if ($len === 11 && preg_match('/^0[3-6]\d/', $digits)) {
            return substr($digits, 0, 3) . '-' . substr($digits, 3, 4) . '-' . substr($digits, 7, 4);
        }

        return $digits;
    }
}

if (!function_exists('lc_call_number_repair_stored')) {
    /**
     * DB에 앞자리 0이 빠진 번호가 있으면 정규화 값으로 보정.
     */
    function lc_call_number_repair_stored($cn_id, $stored_number)
    {
        $cn_id = (int) $cn_id;
        $old = preg_replace('/[^0-9]/', '', (string) $stored_number);
        $fixed = lc_call_number_normalize($stored_number);
        if ($cn_id <= 0 || $fixed === '' || $fixed === $old) {
            return $fixed !== '' ? $fixed : $old;
        }

        $cn_table = lc_table('call_numbers');
        lc_sql_query(" UPDATE `{$cn_table}` SET
            cn_number = '" . lc_sql_escape($fixed) . "',
            cn_updated_at = NOW()
            WHERE cn_id = '{$cn_id}' ", false);

        if (lc_db_table_exists(lc_table('call_requests'))) {
            $car_table = lc_table('call_requests');
            lc_sql_query(" UPDATE `{$car_table}` SET
                car_virtual_number = '" . lc_sql_escape($fixed) . "'
                WHERE cn_id = '{$cn_id}' OR car_virtual_number = '" . lc_sql_escape($old) . "' ", false);
        }
        if (lc_db_table_exists(lc_table('call_logs'))) {
            $clog_table = lc_table('call_logs');
            lc_sql_query(" UPDATE `{$clog_table}` SET
                clog_virtual_number = '" . lc_sql_escape($fixed) . "'
                WHERE cn_id = '{$cn_id}' OR clog_virtual_number = '" . lc_sql_escape($old) . "' ", false);
        }

        return $fixed;
    }
}

if (!function_exists('lc_call_logs_repair_caller_duplicates')) {
    /**
     * 선행 0 누락으로 생긴 콜로그 중복을 정규화·병합.
     * - clog_caller 10자리 휴대폰 → 0 복구
     * - 동일(가상번호·시작시각·통화시간·정규화 발신번호) 중복은 작은 clog_id 유지, 나머지 삭제
     *   (둘 다 cv_id=0 인 CALL-* 미전환 로그만 삭제; 전환이 있으면 로그만 남겨둠)
     *
     * @return array{ok:bool,message:string,normalized:int,removed:int}
     */
    function lc_call_logs_repair_caller_duplicates($limit = 5000)
    {
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_logs'))) {
            return array('ok' => false, 'message' => 'call_logs 없음', 'normalized' => 0, 'removed' => 0);
        }

        lc_call_logs_ensure_dedupe_schema();

        $clog = lc_table('call_logs');
        $limit = max(1, (int) $limit);
        $normalized = 0;
        $removed = 0;
        $keyed = 0;
        $has_dedupe = lc_db_column_exists($clog, 'clog_dedupe_key');

        // 1) 발신번호 선행 0 복구
        $result = lc_sql_query(
            " SELECT clog_id, clog_caller FROM `{$clog}`
              WHERE clog_caller REGEXP '^[1-9][0-9]{9}$'
                 OR clog_caller REGEXP '^1[0-9]{9}$'
              ORDER BY clog_id ASC
              LIMIT {$limit} ",
            false
        );
        if ($result) {
            while ($row = sql_fetch_array($result)) {
                $clog_id = (int) ($row['clog_id'] ?? 0);
                $raw = (string) ($row['clog_caller'] ?? '');
                $fixed = lc_call_number_normalize($raw);
                if ($clog_id <= 0 || $fixed === '' || $fixed === $raw) {
                    continue;
                }
                lc_sql_query(
                    " UPDATE `{$clog}` SET clog_caller = '" . lc_sql_escape($fixed) . "'
                      WHERE clog_id = '{$clog_id}' ",
                    false
                );
                $normalized++;
            }
        }

        // 2) dedupe_key 백필
        if ($has_dedupe) {
            $key_result = lc_sql_query(
                " SELECT clog_id, clog_virtual_number, clog_caller, clog_started_at, clog_duration, clog_result, clog_dedupe_key
                  FROM `{$clog}`
                  WHERE clog_caller <> ''
                  ORDER BY clog_id ASC
                  LIMIT {$limit} ",
                false
            );
            if ($key_result) {
                while ($row = sql_fetch_array($key_result)) {
                    $clog_id = (int) ($row['clog_id'] ?? 0);
                    $key = lc_call_log_build_dedupe_key(
                        (string) ($row['clog_virtual_number'] ?? ''),
                        (string) ($row['clog_caller'] ?? ''),
                        (string) ($row['clog_started_at'] ?? ''),
                        (int) ($row['clog_duration'] ?? 0),
                        (string) ($row['clog_result'] ?? '')
                    );
                    if ($clog_id <= 0 || $key === '') {
                        continue;
                    }
                    $prev = (string) ($row['clog_dedupe_key'] ?? '');
                    if ($prev === $key) {
                        continue;
                    }
                    // 이미 같은 키가 있으면(중복) 미전환 로그만 삭제
                    $conflict = lc_sql_fetch(
                        " SELECT clog_id, cv_id FROM `{$clog}`
                          WHERE clog_dedupe_key = '" . lc_sql_escape($key) . "'
                            AND clog_id <> '{$clog_id}'
                          LIMIT 1 "
                    );
                    if ($conflict) {
                        $keep_id = (int) ($conflict['clog_id'] ?? 0);
                        $drop_id = $clog_id;
                        // 더 작은 id 유지
                        if ($keep_id > $drop_id) {
                            $tmp = $keep_id;
                            $keep_id = $drop_id;
                            $drop_id = $tmp;
                        }
                        $drop = lc_sql_fetch(" SELECT clog_id, cv_id FROM `{$clog}` WHERE clog_id = '{$drop_id}' LIMIT 1 ");
                        if ($drop && (int) ($drop['cv_id'] ?? 0) === 0) {
                            lc_sql_query(" DELETE FROM `{$clog}` WHERE clog_id = '{$drop_id}' AND cv_id = '0' LIMIT 1 ", false);
                            $removed++;
                        }
                        // keep 쪽에 키 보장
                        lc_sql_query(
                            " UPDATE `{$clog}` SET clog_dedupe_key = '" . lc_sql_escape($key) . "'
                              WHERE clog_id = '{$keep_id}' ",
                            false
                        );
                        continue;
                    }

                    lc_sql_query(
                        " UPDATE `{$clog}` SET clog_dedupe_key = '" . lc_sql_escape($key) . "'
                          WHERE clog_id = '{$clog_id}' ",
                        false
                    );
                    $keyed++;
                }
            }
        }

        // 3) 동일 내용 중복 제거 (미전환 로그만) — 키 없어도 동작
        $dup_sql = " SELECT a.clog_id AS keep_id, b.clog_id AS drop_id
            FROM `{$clog}` a
            INNER JOIN `{$clog}` b
              ON a.clog_virtual_number = b.clog_virtual_number
             AND a.clog_started_at = b.clog_started_at
             AND a.clog_duration = b.clog_duration
             AND a.clog_caller = b.clog_caller
             AND a.clog_id < b.clog_id
            WHERE b.cv_id = '0'
            ORDER BY b.clog_id ASC
            LIMIT {$limit} ";
        $dup_result = lc_sql_query($dup_sql, false);
        if ($dup_result) {
            while ($row = sql_fetch_array($dup_result)) {
                $drop_id = (int) ($row['drop_id'] ?? 0);
                if ($drop_id <= 0) {
                    continue;
                }
                lc_sql_query(" DELETE FROM `{$clog}` WHERE clog_id = '{$drop_id}' AND cv_id = '0' LIMIT 1 ", false);
                $removed++;
            }
        }

        return array(
            'ok'          => true,
            'message'     => "발신번호 정규화 {$normalized}건, 키 백필 {$keyed}건, 중복 제거 {$removed}건",
            'normalized'  => $normalized,
            'keyed'       => $keyed,
            'removed'     => $removed,
        );
    }
}

if (!function_exists('lc_call_numbers_list')) {
    function lc_call_numbers_list(array $filters = array())
    {
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_numbers'))) {
            return array();
        }

        $table = lc_table('call_numbers');
        $car = lc_table('call_requests');
        $pt = lc_table('partners');
        $cp = lc_table('campaigns');
        $cs = lc_table('call_settings');
        $where = ' 1=1 ';
        if (!empty($filters['status'])) {
            $where .= " AND n.cn_status = '" . lc_sql_escape($filters['status']) . "' ";
        }
        if (!empty($filters['q'])) {
            $q = lc_sql_escape($filters['q']);
            $where .= " AND (n.cn_number LIKE '%{$q}%' OR n.cn_memo LIKE '%{$q}%') ";
        }

        $order = 'n.cn_id DESC';
        if (!empty($filters['order']) && $filters['order'] === 'number_asc') {
            $order = 'n.cn_number ASC, n.cn_id ASC';
        }

        $has_requests = lc_db_table_exists($car);
        $has_settings = lc_db_table_exists($cs);
        $has_merchant_price = $has_settings && lc_db_column_exists($cs, 'cs_merchant_price');
        // 콜설정 단가 우선, 없으면 광고상품 단가로 표시 (미저장 cs_* = 0 인 기존 배정 보정)
        $partner_price_col = $has_settings
            ? 'COALESCE(NULLIF(s.cs_price, 0), NULLIF(c.cp_price, 0), 0)'
            : 'COALESCE(NULLIF(c.cp_price, 0), 0)';
        $merchant_price_col = $has_merchant_price
            ? 'COALESCE(NULLIF(s.cs_merchant_price, 0), NULLIF(c.cp_merchant_price, 0), NULLIF(c.cp_price, 0), 0)'
            : 'COALESCE(NULLIF(c.cp_merchant_price, 0), NULLIF(c.cp_price, 0), 0)';

        $rows = array();
        if ($has_requests) {
            $sql = " SELECT n.*,
                    r.car_id, r.pt_id AS assigned_pt_id, r.cp_id AS assigned_cp_id,
                    p.pt_code AS assigned_partner_code, p.pt_name AS assigned_partner_name,
                    c.cp_name AS assigned_campaign,
                    {$partner_price_col} AS assigned_partner_price,
                    {$merchant_price_col} AS assigned_advertiser_price
                FROM `{$table}` n
                LEFT JOIN `{$car}` r ON r.cn_id = n.cn_id AND r.car_status = '" . LC_CALL_REQ_ASSIGNED . "'
                LEFT JOIN `{$pt}` p ON p.pt_id = r.pt_id
                LEFT JOIN `{$cp}` c ON c.cp_id = r.cp_id
                LEFT JOIN `{$cs}` s ON s.cp_id = r.cp_id
                WHERE {$where}
                ORDER BY {$order}
                LIMIT 500 ";
        } else {
            $sql = " SELECT n.* FROM `{$table}` n WHERE {$where} ORDER BY {$order} LIMIT 500 ";
        }

        $result = lc_sql_query($sql, false);
        if ($result) {
            $backfilled = array();
            while ($row = sql_fetch_array($result)) {
                $cp_id = (int) ($row['assigned_cp_id'] ?? 0);
                $display_partner = (int) ($row['assigned_partner_price'] ?? 0);
                $display_advertiser = (int) ($row['assigned_advertiser_price'] ?? 0);
                // 표시 단가는 상품가 fallback 인데 call_settings 가 비어 있으면 한 번 저장
                if ($cp_id > 0 && $display_partner > 0 && empty($backfilled[$cp_id])
                    && function_exists('lc_call_settings_get') && function_exists('lc_call_assign_apply_price')) {
                    $settings = lc_call_settings_get($cp_id);
                    if ((int) ($settings['cs_price'] ?? 0) <= 0) {
                        $adv = $display_advertiser > 0 ? $display_advertiser : $display_partner;
                        $applied = lc_call_assign_apply_price($cp_id, $display_partner, $adv);
                        if (!empty($applied['ok'])) {
                            $row['assigned_partner_price'] = $display_partner;
                            $row['assigned_advertiser_price'] = $adv;
                        }
                    }
                    $backfilled[$cp_id] = true;
                }
                $rows[] = $row;
            }
        }

        return $rows;
    }
}

if (!function_exists('lc_call_number_get')) {
    function lc_call_number_get($cn_id)
    {
        if (!lc_db_installed()) {
            return null;
        }
        $table = lc_table('call_numbers');

        return lc_sql_fetch(" SELECT * FROM `{$table}` WHERE cn_id = '" . (int) $cn_id . "' LIMIT 1 ");
    }
}

if (!function_exists('lc_call_number_create')) {
    /**
     * @return array{ok:bool,message:string,cnId?:int}
     */
    function lc_call_number_create(array $payload)
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }

        $number = lc_call_number_normalize($payload['number'] ?? '');
        if ($number === '') {
            return array('ok' => false, 'message' => '가상번호를 입력하세요.');
        }

        $table = lc_table('call_numbers');
        $exists = lc_sql_fetch(" SELECT cn_id FROM `{$table}` WHERE cn_number = '" . lc_sql_escape($number) . "' LIMIT 1 ");
        if ($exists) {
            return array('ok' => false, 'message' => '이미 등록된 번호입니다.');
        }

        lc_sql_query(" INSERT INTO `{$table}` SET
            cn_number = '" . lc_sql_escape($number) . "',
            cn_provider = '" . lc_sql_escape($payload['provider'] ?? lc_settings_get('callProvider', '')) . "',
            cn_provider_number_id = '" . lc_sql_escape($payload['providerNumberId'] ?? '') . "',
            cn_status = '" . lc_sql_escape($payload['status'] ?? LC_CALL_NUMBER_AVAILABLE) . "',
            cn_memo = '" . lc_sql_escape($payload['memo'] ?? '') . "',
            cn_created_at = NOW(),
            cn_updated_at = NOW() ", false);

        return array('ok' => true, 'message' => '가상번호가 등록되었습니다.', 'cnId' => (int) lc_sql_insert_id());
    }
}

if (!function_exists('lc_call_number_create_bulk')) {
    /**
     * 줄바꿈/콤마/공백으로 구분된 가상번호를 일괄 등록.
     *
     * @return array{ok:bool,message:string,created?:int,skipped?:int,errors?:array,cnIds?:array}
     */
    function lc_call_number_create_bulk($raw, $memo = '')
    {
        $parts = preg_split('/[\s,;|]+/u', (string) $raw);
        if (!is_array($parts)) {
            $parts = array();
        }

        $created = 0;
        $skipped = 0;
        $errors = array();
        $cn_ids = array();
        $seen = array();

        foreach ($parts as $part) {
            $number = lc_call_number_normalize($part);
            if ($number === '') {
                continue;
            }
            if (isset($seen[$number])) {
                $skipped++;
                continue;
            }
            $seen[$number] = true;

            $result = lc_call_number_create(array(
                'number' => $number,
                'memo'   => $memo,
            ));
            if (!empty($result['ok'])) {
                $created++;
                $cn_ids[] = (int) ($result['cnId'] ?? 0);
            } else {
                $skipped++;
                $errors[] = $number . ': ' . (string) ($result['message'] ?? '등록 실패');
            }
        }

        if ($created === 0 && $skipped === 0) {
            return array('ok' => false, 'message' => '등록할 가상번호를 입력하세요.');
        }
        if ($created === 0) {
            return array(
                'ok'      => false,
                'message' => '등록된 번호가 없습니다. ' . (string) ($errors[0] ?? ''),
                'created' => 0,
                'skipped' => $skipped,
                'errors'  => array_slice($errors, 0, 10),
            );
        }

        $message = $created . '개 가상번호를 등록했습니다.';
        if ($skipped > 0) {
            $message .= ' (' . $skipped . '개 건너뜀)';
        }

        return array(
            'ok'      => true,
            'message' => $message,
            'created' => $created,
            'skipped' => $skipped,
            'errors'  => array_slice($errors, 0, 10),
            'cnIds'   => $cn_ids,
        );
    }
}

if (!function_exists('lc_call_number_update')) {
    function lc_call_number_update($cn_id, array $payload)
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }
        $cn_id = (int) $cn_id;
        $number = lc_call_number_get($cn_id);
        if (!$number) {
            return array('ok' => false, 'message' => '번호를 찾을 수 없습니다.');
        }

        $table = lc_table('call_numbers');
        $sets = array();
        $messages = array();

        if (array_key_exists('status', $payload) && $payload['status'] !== null && $payload['status'] !== '') {
            $new_status = (string) $payload['status'];
            $allowed = array(
                LC_CALL_NUMBER_AVAILABLE,
                LC_CALL_NUMBER_PAUSED,
                LC_CALL_NUMBER_RELEASED,
                LC_CALL_NUMBER_ASSIGNED,
            );
            if (!in_array($new_status, $allowed, true)) {
                return array('ok' => false, 'message' => '허용되지 않은 상태입니다.');
            }

            $cur_status = (string) $number['cn_status'];
            if ($new_status === LC_CALL_NUMBER_ASSIGNED && $cur_status !== LC_CALL_NUMBER_ASSIGNED) {
                return array('ok' => false, 'message' => '배정은 「번호배정/직접배정」으로만 가능합니다.');
            }
            if ($cur_status === LC_CALL_NUMBER_ASSIGNED && $new_status !== LC_CALL_NUMBER_ASSIGNED) {
                if (function_exists('lc_call_number_release_assignment')) {
                    $released = lc_call_number_release_assignment($cn_id, '관리 상태 변경으로 회수');
                    if (empty($released['ok'])) {
                        return $released;
                    }
                    if (!empty($released['released'])) {
                        $messages[] = '배정을 회수했습니다.';
                    }
                }
            }
            $sets[] = "cn_status = '" . lc_sql_escape($new_status) . "'";
        }
        if (array_key_exists('memo', $payload) && $payload['memo'] !== null) {
            $sets[] = "cn_memo = '" . lc_sql_escape($payload['memo']) . "'";
        }
        if (array_key_exists('providerNumberId', $payload) && $payload['providerNumberId'] !== null) {
            $sets[] = "cn_provider_number_id = '" . lc_sql_escape($payload['providerNumberId']) . "'";
        }

        $has_price = array_key_exists('partnerPrice', $payload) || array_key_exists('advertiserPrice', $payload)
            || array_key_exists('price', $payload);
        if ($has_price) {
            $assignment = null;
            if (lc_db_table_exists(lc_table('call_requests'))) {
                $car_table = lc_table('call_requests');
                $assignment = lc_sql_fetch(" SELECT * FROM `{$car_table}`
                    WHERE cn_id = '{$cn_id}' AND car_status = '" . LC_CALL_REQ_ASSIGNED . "'
                    ORDER BY car_id DESC LIMIT 1 ");
            }
            if (!$assignment || (int) ($assignment['cp_id'] ?? 0) <= 0) {
                return array('ok' => false, 'message' => '배정된 번호만 단가를 수정할 수 있습니다.');
            }

            $partner_price = array_key_exists('partnerPrice', $payload)
                ? (int) $payload['partnerPrice']
                : (array_key_exists('price', $payload) ? (int) $payload['price'] : 0);
            $advertiser_price = array_key_exists('advertiserPrice', $payload) ? (int) $payload['advertiserPrice'] : 0;

            if ($partner_price <= 0 || $advertiser_price <= 0) {
                $settings = function_exists('lc_call_settings_get')
                    ? lc_call_settings_get((int) $assignment['cp_id'])
                    : array();
                if ($partner_price <= 0) {
                    $partner_price = (int) ($settings['cs_price'] ?? 0);
                }
                if ($advertiser_price <= 0) {
                    $advertiser_price = (int) ($settings['cs_merchant_price'] ?? $partner_price);
                }
            }

            $price_result = lc_call_assign_apply_price((int) $assignment['cp_id'], $partner_price, $advertiser_price);
            if (empty($price_result['ok'])) {
                return $price_result;
            }
            $messages[] = '단가를 수정했습니다.';
        }

        if ($sets) {
            $sets[] = 'cn_updated_at = NOW()';
            lc_sql_query(" UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE cn_id = '{$cn_id}' ", false);
            $messages[] = '수정되었습니다.';
        }

        if (!$messages) {
            return array('ok' => true, 'message' => '변경사항이 없습니다.');
        }

        return array('ok' => true, 'message' => implode(' ', array_unique($messages)));
    }
}

if (!function_exists('lc_call_number_release_assignment')) {
    /**
     * 번호에 연결된 활성 배정을 회수한다. (번호 상태는 변경하지 않음)
     *
     * @return array{ok:bool,message?:string,released:bool,carId?:int}
     */
    function lc_call_number_release_assignment($cn_id, $admin_memo = '')
    {
        $cn_id = (int) $cn_id;
        if ($cn_id <= 0 || !lc_db_installed() || !lc_db_table_exists(lc_table('call_requests'))) {
            return array('ok' => true, 'released' => false);
        }

        $car_table = lc_table('call_requests');
        $request = lc_sql_fetch(" SELECT * FROM `{$car_table}`
            WHERE cn_id = '{$cn_id}' AND car_status = '" . LC_CALL_REQ_ASSIGNED . "'
            ORDER BY car_id DESC LIMIT 1 ");
        if (!$request) {
            return array('ok' => true, 'released' => false);
        }

        $car_id = (int) $request['car_id'];
        lc_sql_query(" UPDATE `{$car_table}` SET
            car_status = '" . LC_CALL_REQ_REVOKED . "',
            car_admin_memo = '" . lc_sql_escape($admin_memo) . "',
            car_processed_at = NOW()
            WHERE car_id = '{$car_id}' ", false);

        return array(
            'ok'       => true,
            'released' => true,
            'carId'    => $car_id,
            'message'  => '배정을 회수했습니다.',
        );
    }
}

if (!function_exists('lc_call_number_delete')) {
    /**
     * 가상번호 풀에서 삭제. 배정 중이면 회수 후 삭제.
     *
     * @return array{ok:bool,message:string}
     */
    function lc_call_number_delete($cn_id)
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }
        $cn_id = (int) $cn_id;
        $number = lc_call_number_get($cn_id);
        if (!$number) {
            return array('ok' => false, 'message' => '번호를 찾을 수 없습니다.');
        }

        $released = false;
        if ((string) $number['cn_status'] === LC_CALL_NUMBER_ASSIGNED || function_exists('lc_call_number_release_assignment')) {
            $rel = lc_call_number_release_assignment($cn_id, '번호 삭제로 회수');
            if (empty($rel['ok'])) {
                return $rel;
            }
            $released = !empty($rel['released']);
        }

        $cn_table = lc_table('call_numbers');
        lc_sql_query(" DELETE FROM `{$cn_table}` WHERE cn_id = '{$cn_id}' LIMIT 1 ", false);

        return array(
            'ok'      => true,
            'message' => $released ? '배정을 회수하고 가상번호를 삭제했습니다.' : '가상번호를 삭제했습니다.',
        );
    }
}

/* ───────────────────────────── 캠페인 콜 설정 ───────────────────────────── */

if (!function_exists('lc_call_settings_defaults')) {
    function lc_call_settings_defaults($cp_id = 0, $mt_id = 0)
    {
        return array(
            'cs_id'             => 0,
            'cp_id'             => (int) $cp_id,
            'mt_id'             => (int) $mt_id,
            'cs_enabled'        => 0,
            'cs_alias'          => '',
            'cs_forward1'       => '',
            'cs_forward2'       => '',
            'cs_admin_enabled'  => 1,
            'cs_recording_mode' => lc_settings_get('callRecordingMode', 'normal'),
            'cs_coloring'       => '',
            'cs_call_ment'      => '',
            'cs_business_start' => '00:00',
            'cs_business_end'   => '23:59',
            'cs_holiday_weeks'  => '',
            'cs_holiday_days'   => '',
            'cs_price'          => 0,
            'cs_merchant_price' => 0,
            'cs_min_duration'   => (int) lc_settings_get_int('callMinDuration', 0),
            'cs_memo'           => '',
        );
    }
}

if (!function_exists('lc_call_settings_get')) {
    function lc_call_settings_get($cp_id, $mt_id = 0)
    {
        $cp_id = (int) $cp_id;
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_settings'))) {
            return lc_call_settings_defaults($cp_id, $mt_id);
        }

        $table = lc_table('call_settings');
        $row = lc_sql_fetch(" SELECT * FROM `{$table}` WHERE cp_id = '{$cp_id}' LIMIT 1 ");
        if (!$row) {
            return lc_call_settings_defaults($cp_id, $mt_id);
        }

        return $row;
    }
}

if (!function_exists('lc_call_settings_save')) {
    /**
     * 저장 범위(scope): 'merchant' = 광고주 편집 필드만, 'admin' = 관리자 필드만.
     */
    function lc_call_settings_save($cp_id, array $payload, $scope = 'admin')
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }
        $cp_id = (int) $cp_id;
        if ($cp_id <= 0) {
            return array('ok' => false, 'message' => '캠페인 정보가 없습니다.');
        }

        $cp_table = lc_table('campaigns');
        $campaign = lc_sql_fetch(" SELECT cp_id, mt_id FROM `{$cp_table}` WHERE cp_id = '{$cp_id}' LIMIT 1 ");
        if (!$campaign) {
            return array('ok' => false, 'message' => '캠페인을 찾을 수 없습니다.');
        }
        $mt_id = (int) $campaign['mt_id'];

        $table = lc_table('call_settings');
        if (!lc_db_table_exists($table)) {
            return array('ok' => false, 'message' => '콜 설정 테이블이 없습니다. DB 마이그레이션을 실행하세요.');
        }
        $before = lc_call_settings_get($cp_id, $mt_id);
        $existing = !empty($before['cs_id']);
        $has_merchant_price_col = lc_db_column_exists($table, 'cs_merchant_price');

        // 광고주가 편집 가능한 필드 (관리자도 수신번호 입력 가능)
        $merchant_fields = array(
            'cs_enabled'  => isset($payload['enabled']) ? (!empty($payload['enabled']) ? 1 : 0) : null,
            'cs_alias'    => isset($payload['alias']) ? (string) $payload['alias'] : null,
            'cs_forward1' => isset($payload['forward1']) ? lc_call_number_normalize($payload['forward1']) : null,
            'cs_forward2' => isset($payload['forward2']) ? lc_call_number_normalize($payload['forward2']) : null,
        );

        // 관리자 전용 필드
        $admin_fields = array(
            'cs_admin_enabled'  => isset($payload['adminEnabled']) ? (!empty($payload['adminEnabled']) ? 1 : 0) : null,
            'cs_recording_mode' => isset($payload['recordingMode']) ? (string) $payload['recordingMode'] : null,
            'cs_coloring'       => isset($payload['coloring']) ? (string) $payload['coloring'] : null,
            'cs_call_ment'      => isset($payload['callMent']) ? (string) $payload['callMent'] : null,
            'cs_business_start' => isset($payload['businessStart']) ? (string) $payload['businessStart'] : null,
            'cs_business_end'   => isset($payload['businessEnd']) ? (string) $payload['businessEnd'] : null,
            'cs_holiday_weeks'  => isset($payload['holidayWeeks']) ? (string) $payload['holidayWeeks'] : null,
            'cs_holiday_days'   => isset($payload['holidayDays']) ? (string) $payload['holidayDays'] : null,
            'cs_price'          => isset($payload['price'])
                ? (int) $payload['price']
                : (isset($payload['partnerPrice']) ? (int) $payload['partnerPrice'] : null),
            'cs_merchant_price' => $has_merchant_price_col
                ? (isset($payload['advertiserPrice'])
                    ? (int) $payload['advertiserPrice']
                    : (isset($payload['merchantPrice']) ? (int) $payload['merchantPrice'] : null))
                : null,
            'cs_min_duration'   => isset($payload['minDuration']) ? (int) $payload['minDuration'] : null,
            'cs_memo'           => isset($payload['memo']) ? (string) $payload['memo'] : null,
        );

        $fields = array();
        if ($scope === 'merchant' || $scope === 'all') {
            $fields = array_merge($fields, $merchant_fields);
        }
        if ($scope === 'admin' || $scope === 'all') {
            $fields = array_merge($fields, $admin_fields);
            // 관리자도 수신번호 1·2 설정 가능
            foreach (array('cs_forward1', 'cs_forward2', 'cs_alias', 'cs_enabled') as $fwd_col) {
                if (array_key_exists($fwd_col, $merchant_fields) && $merchant_fields[$fwd_col] !== null) {
                    $fields[$fwd_col] = $merchant_fields[$fwd_col];
                }
            }
        }

        $sets = array();
        foreach ($fields as $col => $val) {
            if ($val === null) {
                continue;
            }
            if (is_int($val)) {
                $sets[] = "`{$col}` = '" . (int) $val . "'";
            } else {
                $sets[] = "`{$col}` = '" . lc_sql_escape($val) . "'";
            }
        }

        if ($existing) {
            if (!$sets) {
                return array('ok' => true, 'message' => '변경사항이 없습니다.', 'settings' => $before);
            }
            $sets[] = 'cs_updated_at = NOW()';
            $updated = lc_sql_query(" UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE cp_id = '{$cp_id}' ", false);
            if ($updated === false) {
                return array('ok' => false, 'message' => '콜 설정 저장 실패: ' . lc_sql_error());
            }
        } else {
            $base = lc_call_settings_defaults($cp_id, $mt_id);
            $merged = array();
            foreach ($fields as $col => $val) {
                if ($val !== null) {
                    $merged[$col] = $val;
                }
            }
            $insert = array(
                'cp_id' => $cp_id,
                'mt_id' => $mt_id,
            );
            $insert_cols = array('cs_enabled','cs_alias','cs_forward1','cs_forward2','cs_admin_enabled','cs_recording_mode','cs_coloring','cs_call_ment','cs_business_start','cs_business_end','cs_holiday_weeks','cs_holiday_days','cs_price','cs_min_duration','cs_memo');
            if ($has_merchant_price_col) {
                $insert_cols[] = 'cs_merchant_price';
            }
            foreach ($insert_cols as $col) {
                $insert[$col] = array_key_exists($col, $merged) ? $merged[$col] : $base[$col];
            }
            $cols = array();
            foreach ($insert as $col => $val) {
                if (is_int($val)) {
                    $cols[] = "`{$col}` = '" . (int) $val . "'";
                } else {
                    $cols[] = "`{$col}` = '" . lc_sql_escape($val) . "'";
                }
            }
            $cols[] = 'cs_created_at = NOW()';
            $cols[] = 'cs_updated_at = NOW()';
            $inserted = lc_sql_query(" INSERT INTO `{$table}` SET " . implode(', ', $cols) . " ", false);
            if ($inserted === false) {
                // 동시 요청으로 이미 생성된 경우 UPDATE로 재시도
                if ($sets) {
                    $sets[] = 'cs_updated_at = NOW()';
                    $updated = lc_sql_query(" UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE cp_id = '{$cp_id}' ", false);
                    if ($updated === false) {
                        return array('ok' => false, 'message' => '콜 설정 저장 실패: ' . lc_sql_error());
                    }
                } else {
                    return array('ok' => false, 'message' => '콜 설정 저장 실패: ' . lc_sql_error());
                }
            }
        }

        $after = lc_call_settings_get($cp_id, $mt_id);
        if (empty($after['cs_id'])) {
            return array('ok' => false, 'message' => '콜 설정이 저장되지 않았습니다. DB 상태를 확인해 주세요.');
        }

        if ($scope === 'merchant' && function_exists('lc_call_notify_admin_forward_changed')) {
            lc_call_notify_admin_forward_changed($cp_id, $mt_id, $before, $after);
        }

        return array('ok' => true, 'message' => '콜 설정이 저장되었습니다.', 'settings' => $after);
    }
}

if (!function_exists('lc_call_notify_admin_forward_changed')) {
    /**
     * 광고주가 수신번호(착신번호)를 변경하면 관리자에게 중요알림.
     */
    function lc_call_notify_admin_forward_changed($cp_id, $mt_id, array $before, array $after)
    {
        if (!function_exists('lc_notification_create')) {
            return;
        }

        $old1 = (string) ($before['cs_forward1'] ?? '');
        $old2 = (string) ($before['cs_forward2'] ?? '');
        $new1 = (string) ($after['cs_forward1'] ?? '');
        $new2 = (string) ($after['cs_forward2'] ?? '');

        if ($old1 === $new1 && $old2 === $new2) {
            return;
        }

        $cp_id = (int) $cp_id;
        $mt_id = (int) $mt_id;
        $cp_name = '';
        $mt_name = '';

        $cp_table = lc_table('campaigns');
        $cp = lc_sql_fetch(" SELECT cp_name FROM `{$cp_table}` WHERE cp_id = '{$cp_id}' LIMIT 1 ");
        if ($cp) {
            $cp_name = (string) $cp['cp_name'];
        }

        if ($mt_id > 0) {
            $mt_table = lc_table('merchants');
            $mt = lc_sql_fetch(" SELECT mt_company FROM `{$mt_table}` WHERE mt_id = '{$mt_id}' LIMIT 1 ");
            if ($mt) {
                $mt_name = (string) $mt['mt_company'];
            }
        }

        $fmt = function ($n) {
            $n = trim((string) $n);
            return $n !== '' ? $n : '(없음)';
        };

        $body = sprintf(
            '%s / %s — 수신1: %s → %s, 수신2: %s → %s',
            $mt_name !== '' ? $mt_name : ('광고주#' . $mt_id),
            $cp_name !== '' ? $cp_name : ('캠페인#' . $cp_id),
            $fmt($old1),
            $fmt($new1),
            $fmt($old2),
            $fmt($new2)
        );
        if (function_exists('mb_substr')) {
            $body = mb_substr($body, 0, 480);
        } else {
            $body = substr($body, 0, 480);
        }

        lc_notification_create(array(
            'center'   => 'admin',
            'userId'   => 0,
            'type'     => 'call',
            'priority' => 'critical',
            'title'    => '광고주 콜디비 수신번호 변경',
            'body'     => $body,
            'link'     => '/admin/call',
            'refType'  => 'campaign',
            'refId'    => $cp_id,
        ));
    }
}

/* ───────────────────────────── 가상번호 신청 / 배정 ───────────────────────────── */

if (!function_exists('lc_call_request_get')) {
    function lc_call_request_get($car_id)
    {
        if (!lc_db_installed()) {
            return null;
        }
        $table = lc_table('call_requests');

        return lc_sql_fetch(" SELECT * FROM `{$table}` WHERE car_id = '" . (int) $car_id . "' LIMIT 1 ");
    }
}

if (!function_exists('lc_call_requests_list')) {
    function lc_call_requests_list(array $filters = array())
    {
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_requests'))) {
            return array();
        }

        $car = lc_table('call_requests');
        $pt = lc_table('partners');
        $cp = lc_table('campaigns');

        $where = ' 1=1 ';
        if (!empty($filters['status'])) {
            $where .= " AND r.car_status = '" . lc_sql_escape($filters['status']) . "' ";
        }
        if (!empty($filters['pt_id'])) {
            $where .= " AND r.pt_id = '" . (int) $filters['pt_id'] . "' ";
        }
        if (!empty($filters['cp_id'])) {
            $where .= " AND r.cp_id = '" . (int) $filters['cp_id'] . "' ";
        }

        $rows = array();
        $sql = " SELECT r.*, p.pt_code, p.pt_name, c.cp_name
            FROM `{$car}` r
            LEFT JOIN `{$pt}` p ON p.pt_id = r.pt_id
            LEFT JOIN `{$cp}` c ON c.cp_id = r.cp_id
            WHERE {$where}
            ORDER BY r.car_id DESC LIMIT 500 ";
        $result = lc_sql_query($sql, false);
        if ($result) {
            while ($row = sql_fetch_array($result)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}

if (!function_exists('lc_call_request_create')) {
    /**
     * 파트너가 캠페인에 대해 가상번호 신청.
     */
    function lc_call_request_create($pt_id, $cp_id, $memo = '')
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }
        $pt_id = (int) $pt_id;
        $cp_id = (int) $cp_id;
        if ($pt_id <= 0 || $cp_id <= 0) {
            return array('ok' => false, 'message' => '파트너/캠페인 정보가 필요합니다.');
        }

        $cp_table = lc_table('campaigns');
        $campaign = lc_sql_fetch(" SELECT cp_id, mt_id FROM `{$cp_table}` WHERE cp_id = '{$cp_id}' LIMIT 1 ");
        if (!$campaign) {
            return array('ok' => false, 'message' => '캠페인을 찾을 수 없습니다.');
        }

        $table = lc_table('call_requests');
        $dup = lc_sql_fetch(" SELECT car_id FROM `{$table}` WHERE pt_id = '{$pt_id}' AND cp_id = '{$cp_id}' AND car_status IN ('" . LC_CALL_REQ_PENDING . "','" . LC_CALL_REQ_ASSIGNED . "') LIMIT 1 ");
        if ($dup) {
            return array('ok' => false, 'message' => '이 캠페인에는 이미 가상번호가 있습니다. 파트너는 캠페인당 번호 1개만 받을 수 있습니다. 다른 캠페인을 선택하세요.');
        }

        lc_sql_query(" INSERT INTO `{$table}` SET
            pt_id = '{$pt_id}',
            cp_id = '{$cp_id}',
            mt_id = '" . (int) $campaign['mt_id'] . "',
            car_status = '" . LC_CALL_REQ_PENDING . "',
            car_request_memo = '" . lc_sql_escape($memo) . "',
            car_created_at = NOW() ", false);

        $car_id = (int) lc_sql_insert_id();

        if (function_exists('lc_notification_create')) {
            lc_notification_create(array(
                'center'  => 'admin',
                'type'    => 'call',
                'title'   => '가상번호 신청',
                'body'    => '파트너 #' . $pt_id . ' · 캠페인 #' . $cp_id,
                'link'    => '/admin/call',
                'refType' => 'call_request',
                'refId'   => $car_id,
            ));
        }

        return array('ok' => true, 'message' => '가상번호를 신청했습니다. 관리자 배정을 기다려주세요.', 'carId' => $car_id);
    }
}

if (!function_exists('lc_call_request_assign')) {
    /**
     * 관리자가 신청에 가상번호 배정.
     */
    function lc_call_request_assign($car_id, $cn_id, $admin_memo = '')
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }
        $car_id = (int) $car_id;
        $cn_id = (int) $cn_id;

        $request = lc_call_request_get($car_id);
        if (!$request) {
            return array('ok' => false, 'message' => '신청 내역을 찾을 수 없습니다.');
        }
        if ($request['car_status'] === LC_CALL_REQ_ASSIGNED) {
            return array('ok' => false, 'message' => '이미 배정된 신청입니다.');
        }

        $number = lc_call_number_get($cn_id);
        if (!$number) {
            return array('ok' => false, 'message' => '가상번호를 찾을 수 없습니다.');
        }
        if ($number['cn_status'] !== LC_CALL_NUMBER_AVAILABLE) {
            return array('ok' => false, 'message' => '사용 가능한 번호가 아닙니다. (현재: ' . $number['cn_status'] . ')');
        }

        $car_table = lc_table('call_requests');
        $cn_table = lc_table('call_numbers');

        // 동시 선택 방지: 행 잠금 후 available 일 때만 선점
        lc_sql_begin();
        $locked = lc_sql_fetch(" SELECT * FROM `{$cn_table}` WHERE cn_id = '{$cn_id}' LIMIT 1 FOR UPDATE ");
        if (!$locked || (string) $locked['cn_status'] !== LC_CALL_NUMBER_AVAILABLE) {
            lc_sql_rollback();
            return array('ok' => false, 'message' => '다른 파트너가 이미 선택한 번호입니다. 다른 번호를 골라주세요.');
        }

        lc_sql_query(" UPDATE `{$cn_table}` SET
            cn_status = '" . LC_CALL_NUMBER_ASSIGNED . "',
            cn_updated_at = NOW()
            WHERE cn_id = '{$cn_id}' AND cn_status = '" . LC_CALL_NUMBER_AVAILABLE . "' ", false);

        $after = lc_sql_fetch(" SELECT cn_status, cn_number FROM `{$cn_table}` WHERE cn_id = '{$cn_id}' LIMIT 1 ");
        if (!$after || (string) $after['cn_status'] !== LC_CALL_NUMBER_ASSIGNED) {
            lc_sql_rollback();
            return array('ok' => false, 'message' => '다른 파트너가 이미 선택한 번호입니다. 다른 번호를 골라주세요.');
        }

        lc_sql_query(" UPDATE `{$car_table}` SET
            car_status = '" . LC_CALL_REQ_ASSIGNED . "',
            cn_id = '{$cn_id}',
            car_virtual_number = '" . lc_sql_escape($after['cn_number']) . "',
            car_admin_memo = '" . lc_sql_escape($admin_memo) . "',
            car_processed_at = NOW()
            WHERE car_id = '{$car_id}' ", false);
        lc_sql_commit();

        if (function_exists('lc_notification_create')) {
            lc_notification_create(array(
                'center'  => 'partner',
                'userId'  => (int) $request['pt_id'],
                'type'    => 'call',
                'title'   => '가상번호 배정 완료',
                'body'    => $after['cn_number'] . ' 번호가 배정되었습니다.',
                'link'    => '/partner/call',
                'refType' => 'call_request',
                'refId'   => $car_id,
            ));
        }

        return array(
            'ok'      => true,
            'message' => '가상번호를 배정했습니다.',
            'number'  => $after['cn_number'],
            'cpId'    => (int) $request['cp_id'],
            'carId'   => $car_id,
        );
    }
}

if (!function_exists('lc_call_claim_resolve_price')) {
    /**
     * 파트너 번호 선택 시 적용할 콜 파트너 단가.
     * cs_price > 캠페인 cp_price > 전역 callDefaultPrice
     */
    function lc_call_claim_resolve_price($cp_id)
    {
        $prices = function_exists('lc_call_claim_resolve_prices')
            ? lc_call_claim_resolve_prices($cp_id)
            : array('partner' => 0, 'advertiser' => 0);

        return (int) ($prices['partner'] ?? 0);
    }
}

if (!function_exists('lc_call_claim_resolve_prices')) {
    /**
     * 파트너/관리자 배정 시 기본 콜 단가 쌍.
     * 콜설정 > 광고상품 단가 > 전역 기본값.
     *
     * @return array{partner:int,advertiser:int}
     */
    function lc_call_claim_resolve_prices($cp_id)
    {
        $cp_id = (int) $cp_id;
        if ($cp_id <= 0) {
            return array('partner' => 0, 'advertiser' => 0);
        }

        $settings = function_exists('lc_call_settings_get') ? lc_call_settings_get($cp_id) : array();
        $partner = (int) ($settings['cs_price'] ?? 0);
        $advertiser = (int) ($settings['cs_merchant_price'] ?? 0);

        $cp_table = lc_table('campaigns');
        $campaign = lc_sql_fetch(" SELECT cp_price, cp_merchant_price FROM `{$cp_table}` WHERE cp_id = '{$cp_id}' LIMIT 1 ");
        if ($partner <= 0) {
            $partner = $campaign ? (int) ($campaign['cp_price'] ?? 0) : 0;
        }
        if ($advertiser <= 0) {
            $advertiser = $campaign ? (int) ($campaign['cp_merchant_price'] ?? 0) : 0;
        }
        if ($partner <= 0) {
            $partner = function_exists('lc_settings_get_int') ? (int) lc_settings_get_int('callDefaultPrice', 0) : 0;
        }
        if ($advertiser <= 0) {
            $advertiser = $partner;
        }

        return array('partner' => $partner, 'advertiser' => $advertiser);
    }
}

if (!function_exists('lc_call_request_claim_by_partner')) {
    /**
     * 파트너가 풀에서 사용 가능한 가상번호를 선택해 즉시 배정.
     *
     * @return array{ok:bool,message:string,carId?:int,number?:string,cpId?:int}
     */
    function lc_call_request_claim_by_partner($pt_id, $cp_id, $cn_id, $memo = '')
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }

        $pt_id = (int) $pt_id;
        $cp_id = (int) $cp_id;
        $cn_id = (int) $cn_id;
        if ($pt_id <= 0 || $cp_id <= 0 || $cn_id <= 0) {
            return array('ok' => false, 'message' => '캠페인과 가상번호를 모두 선택하세요.');
        }

        $cp_table = lc_table('campaigns');
        $campaign = lc_sql_fetch(" SELECT cp_id, mt_id, cp_name FROM `{$cp_table}` WHERE cp_id = '{$cp_id}' LIMIT 1 ");
        if (!$campaign) {
            return array('ok' => false, 'message' => '캠페인을 찾을 수 없습니다.');
        }

        $car_table = lc_table('call_requests');
        $dup = lc_sql_fetch(" SELECT car_id FROM `{$car_table}` WHERE pt_id = '{$pt_id}' AND cp_id = '{$cp_id}' AND car_status IN ('" . LC_CALL_REQ_PENDING . "','" . LC_CALL_REQ_ASSIGNED . "') LIMIT 1 ");
        if ($dup) {
            return array('ok' => false, 'message' => '이 캠페인에는 이미 가상번호가 있습니다. 파트너는 캠페인당 번호 1개만 받을 수 있습니다. 다른 캠페인을 선택하세요.');
        }

        $number = lc_call_number_get($cn_id);
        if (!$number || $number['cn_status'] !== LC_CALL_NUMBER_AVAILABLE) {
            return array('ok' => false, 'message' => '선택 가능한 번호가 아닙니다. 목록을 새로고침 후 다시 골라주세요.');
        }

        lc_sql_query(" INSERT INTO `{$car_table}` SET
            pt_id = '{$pt_id}',
            cp_id = '{$cp_id}',
            mt_id = '" . (int) $campaign['mt_id'] . "',
            car_status = '" . LC_CALL_REQ_PENDING . "',
            car_request_memo = '" . lc_sql_escape($memo) . "',
            car_created_at = NOW() ", false);
        $car_id = (int) lc_sql_insert_id();
        if ($car_id <= 0) {
            return array('ok' => false, 'message' => '번호 선택 요청 생성에 실패했습니다.');
        }

        $assign = lc_call_request_assign($car_id, $cn_id, '파트너 선택');
        if (empty($assign['ok'])) {
            lc_sql_query(" UPDATE `{$car_table}` SET
                car_status = '" . LC_CALL_REQ_REJECTED . "',
                car_admin_memo = '" . lc_sql_escape((string) ($assign['message'] ?? '배정 실패')) . "',
                car_processed_at = NOW()
                WHERE car_id = '{$car_id}' ", false);

            return array('ok' => false, 'message' => (string) ($assign['message'] ?? '번호 배정에 실패했습니다.'));
        }

        $prices = lc_call_claim_resolve_prices($cp_id);
        $price_note = '';
        if ((int) ($prices['partner'] ?? 0) > 0) {
            $price_result = lc_call_assign_apply_price($cp_id, (int) $prices['partner'], (int) ($prices['advertiser'] ?? 0));
            if (empty($price_result['ok'])) {
                $price_note = ' (단가 적용 실패: 관리자 확인 필요)';
            }
        } else {
            $price_note = ' (콜 단가는 관리자 설정 후 수익 집계됩니다)';
        }

        if (function_exists('lc_notification_create')) {
            lc_notification_create(array(
                'center'  => 'admin',
                'type'    => 'call',
                'title'   => '파트너 가상번호 선택',
                'body'    => '파트너 #' . $pt_id . ' · ' . (string) ($campaign['cp_name'] ?? ('캠페인 #' . $cp_id)) . ' · ' . (string) $assign['number'],
                'link'    => '/admin/call',
                'refType' => 'call_request',
                'refId'   => $car_id,
            ));
        }

        return array(
            'ok'      => true,
            'message' => (string) $assign['number'] . ' 번호가 배정되었습니다.' . $price_note,
            'carId'   => $car_id,
            'number'  => (string) $assign['number'],
            'cpId'    => $cp_id,
        );
    }
}

if (!function_exists('lc_call_assign_apply_price')) {
    /**
     * 가상번호 배정 시 콜설정(cs_*) 단가·활성화만 적용.
     * 광고상품(cp_price/cp_merchant_price)은 덮어쓰지 않는다 — 폼 DB CPA와 콜 단가를 분리 유지.
     *
     * @return array{ok:bool,message:string}
     */
    function lc_call_assign_apply_price($cp_id, $partner_price, $advertiser_price = 0)
    {
        $cp_id = (int) $cp_id;
        $partner_price = (int) $partner_price;
        $advertiser_price = (int) $advertiser_price;
        if ($cp_id <= 0) {
            return array('ok' => false, 'message' => '캠페인 정보가 없습니다.');
        }
        if ($partner_price <= 0) {
            return array('ok' => false, 'message' => '파트너 단가를 입력하세요.');
        }
        if ($advertiser_price <= 0) {
            $advertiser_price = $partner_price;
        }
        if ($advertiser_price < $partner_price) {
            return array('ok' => false, 'message' => '광고주 단가는 파트너 단가 이상이어야 합니다.');
        }

        $save = lc_call_settings_save($cp_id, array(
            'adminEnabled'    => true,
            'price'           => $partner_price,
            'advertiserPrice' => $advertiser_price,
        ), 'admin');
        if (empty($save['ok'])) {
            return $save;
        }

        $after = is_array($save['settings'] ?? null) ? $save['settings'] : lc_call_settings_get($cp_id);
        if ((int) ($after['cs_price'] ?? 0) !== $partner_price) {
            return array('ok' => false, 'message' => '파트너 단가가 저장되지 않았습니다. 다시 시도해 주세요.');
        }
        if (lc_db_table_exists(lc_table('call_settings')) && lc_db_column_exists(lc_table('call_settings'), 'cs_merchant_price')
            && (int) ($after['cs_merchant_price'] ?? 0) !== $advertiser_price) {
            return array('ok' => false, 'message' => '광고주 단가가 저장되지 않았습니다. 다시 시도해 주세요.');
        }

        return array('ok' => true, 'message' => '콜 단가가 적용되었습니다.', 'settings' => $after);
    }
}

if (!function_exists('lc_call_request_reject')) {
    function lc_call_request_reject($car_id, $admin_memo = '')
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }
        $car_id = (int) $car_id;
        $request = lc_call_request_get($car_id);
        if (!$request) {
            return array('ok' => false, 'message' => '신청 내역을 찾을 수 없습니다.');
        }

        $table = lc_table('call_requests');
        lc_sql_query(" UPDATE `{$table}` SET
            car_status = '" . LC_CALL_REQ_REJECTED . "',
            car_admin_memo = '" . lc_sql_escape($admin_memo) . "',
            car_processed_at = NOW()
            WHERE car_id = '{$car_id}' ", false);

        if (function_exists('lc_notification_create')) {
            lc_notification_create(array(
                'center'  => 'partner',
                'userId'  => (int) $request['pt_id'],
                'type'    => 'call',
                'title'   => '가상번호 신청 반려',
                'body'    => $admin_memo !== '' ? $admin_memo : '신청이 반려되었습니다.',
                'link'    => '/partner/call',
                'refType' => 'call_request',
                'refId'   => $car_id,
            ));
        }

        return array('ok' => true, 'message' => '신청을 반려했습니다.');
    }
}

if (!function_exists('lc_call_request_revoke')) {
    /**
     * 배정된 번호 회수 → 번호를 다시 available 로.
     */
    function lc_call_request_revoke($car_id, $admin_memo = '')
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }
        $car_id = (int) $car_id;
        $request = lc_call_request_get($car_id);
        if (!$request) {
            return array('ok' => false, 'message' => '신청 내역을 찾을 수 없습니다.');
        }

        $car_table = lc_table('call_requests');
        $cn_table = lc_table('call_numbers');

        lc_sql_query(" UPDATE `{$car_table}` SET car_status = '" . LC_CALL_REQ_REVOKED . "', car_admin_memo = '" . lc_sql_escape($admin_memo) . "', car_processed_at = NOW() WHERE car_id = '{$car_id}' ", false);
        if ((int) $request['cn_id'] > 0) {
            lc_sql_query(" UPDATE `{$cn_table}` SET cn_status = '" . LC_CALL_NUMBER_AVAILABLE . "', cn_updated_at = NOW() WHERE cn_id = '" . (int) $request['cn_id'] . "' ", false);
        }

        return array('ok' => true, 'message' => '번호를 회수했습니다.');
    }
}

if (!function_exists('lc_call_assignment_by_number')) {
    /**
     * 활성 배정(가상번호 → 파트너/캠페인) 조회.
     */
    function lc_call_assignment_by_number($virtual_number)
    {
        if (!lc_db_installed()) {
            return null;
        }
        $number = lc_call_number_normalize($virtual_number);
        if ($number === '') {
            return null;
        }
        $table = lc_table('call_requests');

        // 선행 0이 빠진 레거시 배정도 매칭
        $candidates = array($number);
        if (strlen($number) === 12 && $number[0] === '0') {
            $candidates[] = substr($number, 1);
        }
        $in = array();
        foreach (array_unique($candidates) as $cand) {
            $in[] = "'" . lc_sql_escape($cand) . "'";
        }

        $row = lc_sql_fetch(" SELECT * FROM `{$table}`
            WHERE car_virtual_number IN (" . implode(',', $in) . ")
              AND car_status = '" . LC_CALL_REQ_ASSIGNED . "'
            ORDER BY car_id DESC LIMIT 1 ");
        if ($row) {
            return $row;
        }

        // call_numbers → cn_id 로 배정 재조회 (번호 표기 불일치 보완)
        if (lc_db_table_exists(lc_table('call_numbers'))) {
            $cn_table = lc_table('call_numbers');
            $cn = lc_sql_fetch(" SELECT cn_id, cn_number FROM `{$cn_table}`
                WHERE cn_number IN (" . implode(',', $in) . ")
                ORDER BY cn_id DESC LIMIT 1 ");
            if ($cn && (int) ($cn['cn_id'] ?? 0) > 0) {
                $by_cn = lc_sql_fetch(" SELECT * FROM `{$table}`
                    WHERE cn_id = '" . (int) $cn['cn_id'] . "'
                      AND car_status = '" . LC_CALL_REQ_ASSIGNED . "'
                    ORDER BY car_id DESC LIMIT 1 ");
                if ($by_cn) {
                    return $by_cn;
                }
            }
        }

        return null;
    }
}

if (!function_exists('lc_call_campaign_by_forward')) {
    /**
     * 착신번호(포워딩)로 콜설정 캠페인 조회.
     */
    function lc_call_campaign_by_forward($callee)
    {
        $callee = lc_call_number_normalize($callee);
        if ($callee === '' || !lc_db_table_exists(lc_table('call_settings'))) {
            return null;
        }
        $table = lc_table('call_settings');
        $candidates = array($callee);
        if (strlen($callee) === 11 && $callee[0] === '0') {
            $candidates[] = substr($callee, 1);
        } elseif (strlen($callee) === 10 && $callee[0] !== '0') {
            $candidates[] = '0' . $callee;
        }
        $in = array();
        foreach (array_unique($candidates) as $cand) {
            $in[] = "'" . lc_sql_escape($cand) . "'";
        }
        $sql_in = implode(',', $in);

        return lc_sql_fetch(" SELECT * FROM `{$table}`
            WHERE cs_forward1 IN ({$sql_in}) OR cs_forward2 IN ({$sql_in})
            ORDER BY cs_id DESC LIMIT 1 ");
    }
}

if (!function_exists('lc_call_partner_for_campaign')) {
    /**
     * 캠페인에 배정된 파트너(활성 가상번호) 1건.
     */
    function lc_call_partner_for_campaign($cp_id)
    {
        $cp_id = (int) $cp_id;
        if ($cp_id <= 0 || !lc_db_table_exists(lc_table('call_requests'))) {
            return null;
        }
        $table = lc_table('call_requests');

        return lc_sql_fetch(" SELECT * FROM `{$table}`
            WHERE cp_id = '{$cp_id}' AND car_status = '" . LC_CALL_REQ_ASSIGNED . "'
            ORDER BY car_id DESC LIMIT 1 ");
    }
}

if (!function_exists('lc_call_logs_rematch_unmatched')) {
    /**
     * pt_id=0 미매칭 통화로그를 가상번호 배정(우선) · 착신번호 포워딩(보조) 기준으로 재연결.
     *
     * @return array{ok:bool,message:string,scanned:int,matched:int,matchedByVirtual:int,matchedByForward:int,unchanged:int,normalized:int,items?:array}
     */
    function lc_call_logs_rematch_unmatched(array $opts = array())
    {
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_logs'))) {
            return array('ok' => false, 'message' => 'call_logs 테이블이 없습니다.', 'scanned' => 0, 'matched' => 0, 'matchedByVirtual' => 0, 'matchedByForward' => 0, 'unchanged' => 0, 'normalized' => 0);
        }

        $clog = lc_table('call_logs');
        $only_unmatched = !isset($opts['onlyUnmatched']) || !empty($opts['onlyUnmatched']);
        $limit = isset($opts['limit']) ? max(1, (int) $opts['limit']) : 5000;
        $peer_sync_clause = '';
        if (function_exists('lc_call_logs_ensure_peer_sync_schema')) {
            lc_call_logs_ensure_peer_sync_schema();
            if (lc_db_column_exists($clog, 'clog_peer_sync')) {
                $peer_sync_clause = ' AND clog_peer_sync = 0 ';
            }
        }

        $where = $only_unmatched ? " pt_id = '0' " : ' 1=1 ';
        // pt_id=0 이어도 cp만 있는 경우 재시도 허용
        if ($only_unmatched) {
            $where = " (pt_id = '0' OR cp_id = '0') ";
        }
        $where .= $peer_sync_clause;

        $summary = array(
            'ok' => true,
            'message' => '',
            'scanned' => 0,
            'matched' => 0,
            'matchedByVirtual' => 0,
            'matchedByForward' => 0,
            'unchanged' => 0,
            'normalized' => 0,
            'items' => array(),
        );

        if (function_exists('lc_call_logs_repair_caller_duplicates')) {
            $summary['callerRepair'] = lc_call_logs_repair_caller_duplicates($limit);
        }

        $result = lc_sql_query(" SELECT clog_id, clog_virtual_number, clog_callee, pt_id, cp_id, mt_id, cn_id, car_id
            FROM `{$clog}`
            WHERE {$where}
            ORDER BY clog_id ASC
            LIMIT {$limit} ", false);
        if (!$result) {
            return array('ok' => false, 'message' => '통화로그 조회 실패', 'scanned' => 0, 'matched' => 0, 'matchedByVirtual' => 0, 'matchedByForward' => 0, 'unchanged' => 0, 'normalized' => 0);
        }

        while ($row = sql_fetch_array($result)) {
            $summary['scanned']++;
            $clog_id = (int) $row['clog_id'];
            $raw_vn = (string) ($row['clog_virtual_number'] ?? '');
            $vn = lc_call_number_normalize($raw_vn);
            $callee = lc_call_number_normalize((string) ($row['clog_callee'] ?? ''));
            if ($vn === '' && $callee === '') {
                $summary['unchanged']++;
                continue;
            }

            $sets = array();
            if ($vn !== '' && $vn !== $raw_vn) {
                $sets[] = "clog_virtual_number = '" . lc_sql_escape($vn) . "'";
                $summary['normalized']++;
            }

            $pt_id = (int) ($row['pt_id'] ?? 0);
            $cp_id = (int) ($row['cp_id'] ?? 0);
            $mt_id = (int) ($row['mt_id'] ?? 0);
            $cn_id = (int) ($row['cn_id'] ?? 0);
            $car_id = (int) ($row['car_id'] ?? 0);
            $how = '';

            $assignment = $vn !== '' ? lc_call_assignment_by_number($vn) : null;
            if ($assignment) {
                $pt_id = (int) ($assignment['pt_id'] ?? 0);
                $cp_id = (int) ($assignment['cp_id'] ?? 0);
                $mt_id = (int) ($assignment['mt_id'] ?? 0);
                $cn_id = (int) ($assignment['cn_id'] ?? 0);
                $car_id = (int) ($assignment['car_id'] ?? 0);
                $how = 'virtual';
                $summary['matchedByVirtual']++;
            } else {
                $fwd = $callee !== '' ? lc_call_campaign_by_forward($callee) : null;
                if ($fwd) {
                    $cp_id = (int) ($fwd['cp_id'] ?? 0);
                    $mt_id = (int) ($fwd['mt_id'] ?? 0);
                    $partner_asg = lc_call_partner_for_campaign($cp_id);
                    if ($partner_asg) {
                        $pt_id = (int) ($partner_asg['pt_id'] ?? 0);
                        if ($cn_id <= 0) {
                            $cn_id = (int) ($partner_asg['cn_id'] ?? 0);
                        }
                        if ($car_id <= 0) {
                            $car_id = (int) ($partner_asg['car_id'] ?? 0);
                        }
                    }
                    $how = 'forward';
                    $summary['matchedByForward']++;
                }
            }

            if ($how === '') {
                if ($sets) {
                    lc_sql_query(" UPDATE `{$clog}` SET " . implode(', ', $sets) . " WHERE clog_id = '{$clog_id}' ", false);
                }
                $summary['unchanged']++;
                continue;
            }

            $sets[] = "pt_id = '{$pt_id}'";
            $sets[] = "cp_id = '{$cp_id}'";
            $sets[] = "mt_id = '{$mt_id}'";
            $sets[] = "cn_id = '{$cn_id}'";
            $sets[] = "car_id = '{$car_id}'";

            lc_sql_query(" UPDATE `{$clog}` SET " . implode(', ', $sets) . " WHERE clog_id = '{$clog_id}' ", false);
            $summary['matched']++;
            if (count($summary['items']) < 30) {
                $summary['items'][] = array(
                    'clogId' => $clog_id,
                    'virtualNumber' => $vn,
                    'callee' => $callee,
                    'how' => $how,
                    'ptId' => $pt_id,
                    'cpId' => $cp_id,
                );
            }
        }

        $summary['message'] = sprintf(
            '스캔 %d건 · 매칭 %d건 (가상번호 %d · 착신/포워딩 %d) · 유지 %d건 · 번호정규화 %d건',
            $summary['scanned'],
            $summary['matched'],
            $summary['matchedByVirtual'],
            $summary['matchedByForward'],
            $summary['unchanged'],
            $summary['normalized']
        );

        return $summary;
    }
}

if (!function_exists('lc_call_logs_backfill_conversions')) {
    /**
     * 매칭됐지만 전환(cv_id)이 없는 통화로그에 콜디비 전환 생성.
     * (붙여넣기 시 skipConversion / 재매칭만 한 경우 복구용)
     *
     * @param array{limit?:int,cpId?:int,mtId?:int,virtualNumber?:string,force?:bool,dryRun?:bool} $opts
     * @return array{ok:bool,message:string,scanned:int,created:int,skipped:int,failed:int,reasons?:array}
     */
    function lc_call_logs_backfill_conversions(array $opts = array())
    {
        $summary = array(
            'ok' => true,
            'message' => '',
            'scanned' => 0,
            'created' => 0,
            'skipped' => 0,
            'failed' => 0,
            'reasons' => array(),
            'samples' => array(),
        );

        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_logs'))) {
            return array('ok' => false, 'message' => '통화로그 테이블 없음', 'scanned' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0);
        }

        $clog = lc_table('call_logs');
        $limit = isset($opts['limit']) ? max(1, (int) $opts['limit']) : 3000;
        $force = !empty($opts['force']);
        $dry_run = !empty($opts['dryRun']);
        $where = " cv_id = '0' AND cp_id > '0' AND pt_id > '0' ";
        if (function_exists('lc_call_logs_ensure_peer_sync_schema')) {
            lc_call_logs_ensure_peer_sync_schema();
            if (lc_db_column_exists($clog, 'clog_peer_sync')) {
                $where .= " AND clog_peer_sync = 0 ";
            }
        }
        if (!empty($opts['cpId'])) {
            $where .= " AND cp_id = '" . (int) $opts['cpId'] . "' ";
        }
        if (!empty($opts['mtId'])) {
            $where .= " AND mt_id = '" . (int) $opts['mtId'] . "' ";
        }
        if (!empty($opts['virtualNumber'])) {
            $vn = lc_call_number_normalize((string) $opts['virtualNumber']);
            if ($vn !== '') {
                $where .= " AND clog_virtual_number = '" . lc_sql_escape($vn) . "' ";
            }
        }

        $result = lc_sql_query(" SELECT clog_id, clog_caller, clog_duration, clog_result, clog_started_at, clog_virtual_number, pt_id, cp_id, mt_id
            FROM `{$clog}`
            WHERE {$where}
            ORDER BY clog_id ASC
            LIMIT {$limit} ", false);
        if (!$result) {
            return array('ok' => false, 'message' => '조회 실패', 'scanned' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0);
        }

        $check_opts = $force ? array('ignoreEnabled' => true) : array();

        while ($row = sql_fetch_array($result)) {
            $summary['scanned']++;
            $clog_id = (int) ($row['clog_id'] ?? 0);
            $cp_id = (int) ($row['cp_id'] ?? 0);
            $pt_id = (int) ($row['pt_id'] ?? 0);
            $duration = (int) ($row['clog_duration'] ?? 0);
            $call_result = (string) ($row['clog_result'] ?? '');
            $check = lc_call_should_create_conversion($cp_id, $call_result, $duration, $check_opts);
            if (empty($check['create'])) {
                $summary['skipped']++;
                $reason = (string) ($check['reason'] ?? 'unknown');
                if (!isset($summary['reasons'][$reason])) {
                    $summary['reasons'][$reason] = 0;
                }
                $summary['reasons'][$reason]++;
                if (count($summary['samples']) < 12) {
                    $summary['samples'][] = array(
                        'clogId' => $clog_id,
                        'cpId' => $cp_id,
                        'mtId' => (int) ($row['mt_id'] ?? 0),
                        'result' => $call_result,
                        'duration' => $duration,
                        'reason' => $reason,
                        'startedAt' => (string) ($row['clog_started_at'] ?? ''),
                        'virtualNumber' => (string) ($row['clog_virtual_number'] ?? ''),
                    );
                }
                continue;
            }

            if ($dry_run) {
                $summary['created']++;
                continue;
            }

            $normalized = function_exists('lc_call_normalize_result')
                ? lc_call_normalize_result($call_result, $duration)
                : $call_result;
            $conv = lc_call_conversion_create(array(
                'clog_id'   => $clog_id,
                'pt_id'     => $pt_id,
                'cp_id'     => $cp_id,
                'caller'    => (string) ($row['clog_caller'] ?? ''),
                'duration'  => $duration,
                'result'    => $normalized,
                'started_at'=> (string) ($row['clog_started_at'] ?? date('Y-m-d H:i:s')),
                'price'     => (int) ($check['advertiserPrice'] ?? $check['price'] ?? 0),
                'partnerPrice' => (int) ($check['partnerPrice'] ?? $check['price'] ?? 0),
            ));

            if (!empty($conv['ok']) && !empty($conv['cvId'])) {
                lc_sql_query(" UPDATE `{$clog}` SET cv_id = '" . (int) $conv['cvId'] . "' WHERE clog_id = '{$clog_id}' AND cv_id = '0' ", false);
                $summary['created']++;
            } else {
                $summary['failed']++;
                $fail_reason = '생성실패:' . (string) ($conv['message'] ?? '');
                if (!isset($summary['reasons'][$fail_reason])) {
                    $summary['reasons'][$fail_reason] = 0;
                }
                $summary['reasons'][$fail_reason]++;
            }
        }

        $summary['message'] = sprintf(
            '콜디비 생성 스캔 %d · 신규 %d · 조건제외 %d · 실패 %d%s',
            $summary['scanned'],
            $summary['created'],
            $summary['skipped'],
            $summary['failed'],
            $force ? ' · force' : ''
        );

        return $summary;
    }
}

if (!function_exists('lc_call_numbers_ensure_from_logs')) {
    /**
     * 미매칭 로그의 가상번호를 풀에 없으면 등록(available).
     *
     * @return array{ok:bool,message:string,created:int,exists:int}
     */
    function lc_call_numbers_ensure_from_logs()
    {
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_logs')) || !lc_db_table_exists(lc_table('call_numbers'))) {
            return array('ok' => false, 'message' => '테이블 없음', 'created' => 0, 'exists' => 0);
        }
        $clog = lc_table('call_logs');
        $created = 0;
        $exists = 0;
        $result = lc_sql_query(" SELECT DISTINCT clog_virtual_number FROM `{$clog}` WHERE pt_id = '0' AND clog_virtual_number <> '' ", false);
        if (!$result) {
            return array('ok' => false, 'message' => '조회 실패', 'created' => 0, 'exists' => 0);
        }
        while ($row = sql_fetch_array($result)) {
            $vn = lc_call_number_normalize((string) ($row['clog_virtual_number'] ?? ''));
            if ($vn === '') {
                continue;
            }
            $res = lc_call_number_create(array(
                'number' => $vn,
                'memo' => '미매칭 통화로그에서 자동 등록',
            ));
            if (!empty($res['ok'])) {
                $created++;
            } else {
                $exists++;
            }
        }

        return array(
            'ok' => true,
            'message' => "풀 등록 신규 {$created} · 기존/스킵 {$exists}",
            'created' => $created,
            'exists' => $exists,
        );
    }
}

/* ───────────────────────────── 통화로그 / 전환 생성 ───────────────────────────── */

if (!function_exists('lc_call_normalize_result')) {
    function lc_call_normalize_result($result, $duration)
    {
        $result = strtolower(trim((string) $result));
        $result = preg_replace('/\s+/u', '', $result);
        $map = array(
            'success' => LC_CALL_RESULT_SUCCESS, 'answered' => LC_CALL_RESULT_SUCCESS, 'completed' => LC_CALL_RESULT_SUCCESS, 'connect' => LC_CALL_RESULT_SUCCESS,
            '통화성공' => LC_CALL_RESULT_SUCCESS, '성공' => LC_CALL_RESULT_SUCCESS, '연결' => LC_CALL_RESULT_SUCCESS, '착신' => LC_CALL_RESULT_SUCCESS,
            'missed' => LC_CALL_RESULT_MISSED, 'noanswer' => LC_CALL_RESULT_MISSED, 'no-answer' => LC_CALL_RESULT_MISSED,
            '부재중' => LC_CALL_RESULT_MISSED, '부재' => LC_CALL_RESULT_MISSED, '무응답' => LC_CALL_RESULT_MISSED,
            'busy' => LC_CALL_RESULT_BUSY, '통화중' => LC_CALL_RESULT_BUSY,
            'fail' => LC_CALL_RESULT_FAIL, 'failed' => LC_CALL_RESULT_FAIL, 'canceled' => LC_CALL_RESULT_FAIL,
            '통화실패' => LC_CALL_RESULT_FAIL, '실패' => LC_CALL_RESULT_FAIL, '거절' => LC_CALL_RESULT_FAIL,
            '결번' => LC_CALL_RESULT_FAIL, '결 번' => LC_CALL_RESULT_FAIL,
        );
        if (isset($map[$result])) {
            return $map[$result];
        }

        return (int) $duration > 0 ? LC_CALL_RESULT_SUCCESS : LC_CALL_RESULT_MISSED;
    }
}

if (!function_exists('lc_call_ingest_log')) {
    /**
     * 콜업체 웹훅/조회로 받은 통화 1건 적재 + 조건 충족 시 전환 생성.
     *
     * @param array $payload {
     *   providerCallId, virtualNumber, caller, callee,
     *   startedAt, duration, result, recordingUrl, recordingId
     * }
     * @return array{ok:bool,message:string,clogId?:int,cvCode?:string,duplicate?:bool}
     */
    function lc_call_ingest_log(array $payload)
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }

        $provider_call_id = trim((string) ($payload['providerCallId'] ?? $payload['callId'] ?? ''));
        $virtual_number = lc_call_number_normalize($payload['virtualNumber'] ?? $payload['calledNumber'] ?? $payload['did'] ?? '');
        $caller = lc_call_number_normalize($payload['caller'] ?? $payload['from'] ?? $payload['callerNumber'] ?? '');
        $callee = lc_call_number_normalize($payload['callee'] ?? $payload['to'] ?? '');
        $duration_raw = $payload['duration'] ?? $payload['durationSec'] ?? 0;
        if (is_string($duration_raw)) {
            if (preg_match('/(\d+)/', $duration_raw, $dm)) {
                $duration = (int) $dm[1];
            } else {
                $duration = 0;
            }
        } else {
            $duration = (int) $duration_raw;
        }
        $result = lc_call_normalize_result($payload['result'] ?? $payload['status'] ?? '', $duration);
        $recording_url = trim((string) ($payload['recordingUrl'] ?? $payload['recordUrl'] ?? ''));
        $recording_id = trim((string) ($payload['recordingId'] ?? $payload['recordId'] ?? ''));

        $started_at = '';
        $raw_started = (string) ($payload['startedAt'] ?? $payload['startTime'] ?? $payload['calledAt'] ?? '');
        if ($raw_started !== '') {
            $ts = strtotime($raw_started);
            if ($ts !== false) {
                $started_at = date('Y-m-d H:i:s', $ts);
            }
        }
        if ($started_at === '') {
            $started_at = date('Y-m-d H:i:s');
        }

        if ($virtual_number === '') {
            return array('ok' => false, 'message' => '가상번호(virtualNumber)가 필요합니다.');
        }

        $peer_sync_only = !empty($payload['peerSyncOnly']);

        $clog_table = lc_table('call_logs');
        lc_call_logs_ensure_dedupe_schema();
        if (function_exists('lc_call_logs_ensure_peer_sync_schema')) {
            lc_call_logs_ensure_peer_sync_schema();
        }
        $has_dedupe = lc_db_column_exists($clog_table, 'clog_dedupe_key');
        $has_peer_sync = lc_db_column_exists($clog_table, 'clog_peer_sync');
        $dedupe_key = lc_call_log_build_dedupe_key($virtual_number, $caller, $started_at, $duration, $result);

        // 중복 통화 방지 (provider call id)
        if ($provider_call_id !== '') {
            $exists = lc_sql_fetch(" SELECT clog_id FROM `{$clog_table}` WHERE clog_provider_call_id = '" . lc_sql_escape($provider_call_id) . "' LIMIT 1 ");
            if ($exists) {
                return array('ok' => true, 'message' => '이미 수신된 통화입니다.', 'clogId' => (int) $exists['clog_id'], 'duplicate' => true);
            }
        } else {
            // provider call id 미제공 시 UNIQUE 충돌 방지용 합성 키 생성
            $provider_call_id = 'auto-' . date('YmdHis') . '-' . substr(md5(uniqid('', true) . $virtual_number . $caller . $started_at), 0, 12);
        }

        // 내용 지문(정규화 번호 기준) — DB UNIQUE 로 재발 방지
        if ($has_dedupe && $dedupe_key !== '') {
            $by_key = lc_sql_fetch(
                " SELECT clog_id, clog_caller FROM `{$clog_table}`
                  WHERE clog_dedupe_key = '" . lc_sql_escape($dedupe_key) . "'
                  LIMIT 1 "
            );
            if ($by_key) {
                $dup_id = (int) ($by_key['clog_id'] ?? 0);
                if ($dup_id > 0 && $caller !== '' && (string) ($by_key['clog_caller'] ?? '') !== $caller) {
                    lc_sql_query(
                        " UPDATE `{$clog_table}` SET clog_caller = '" . lc_sql_escape($caller) . "'
                          WHERE clog_id = '{$dup_id}' ",
                        false
                    );
                }

                return array('ok' => true, 'message' => '이미 수신된 통화입니다.', 'clogId' => $dup_id, 'duplicate' => true);
            }
        }

        // 번호 표기만 다른 동일 통화 중복 방지 (선행 0 누락 등 · 구 데이터)
        if ($caller !== '') {
            $caller_variants = lc_call_number_dedupe_variants($caller);
            $caller_in = array();
            foreach ($caller_variants as $variant) {
                $caller_in[] = "'" . lc_sql_escape($variant) . "'";
            }
            if ($caller_in) {
                $content_dup = lc_sql_fetch(
                    " SELECT clog_id, clog_caller FROM `{$clog_table}`
                      WHERE clog_virtual_number = '" . lc_sql_escape($virtual_number) . "'
                        AND clog_started_at = '" . lc_sql_escape($started_at) . "'
                        AND clog_duration = '{$duration}'
                        AND clog_caller IN (" . implode(',', $caller_in) . ")
                      ORDER BY clog_id ASC
                      LIMIT 1 "
                );
                if ($content_dup) {
                    $dup_id = (int) ($content_dup['clog_id'] ?? 0);
                    $stored_caller = (string) ($content_dup['clog_caller'] ?? '');
                    if ($dup_id > 0 && $caller !== '' && $stored_caller !== $caller) {
                        $sets = "clog_caller = '" . lc_sql_escape($caller) . "'";
                        if ($has_dedupe && $dedupe_key !== '') {
                            $sets .= ", clog_dedupe_key = '" . lc_sql_escape($dedupe_key) . "'";
                        }
                        lc_sql_query(
                            " UPDATE `{$clog_table}` SET {$sets} WHERE clog_id = '{$dup_id}' ",
                            false
                        );
                    }

                    return array(
                        'ok'        => true,
                        'message'   => '이미 수신된 통화입니다.',
                        'clogId'    => $dup_id,
                        'duplicate' => true,
                    );
                }
            }
        }

        if ($peer_sync_only) {
            $pt_id = 0;
            $cp_id = 0;
            $mt_id = 0;
            $cn_id = 0;
            $car_id = 0;
        } else {
            $assignment = lc_call_assignment_by_number($virtual_number);
            $pt_id = $assignment ? (int) $assignment['pt_id'] : 0;
            $cp_id = $assignment ? (int) $assignment['cp_id'] : 0;
            $mt_id = $assignment ? (int) $assignment['mt_id'] : 0;
            $cn_id = $assignment ? (int) $assignment['cn_id'] : 0;
            $car_id = $assignment ? (int) $assignment['car_id'] : 0;
        }

        $dedupe_sql = '';
        if ($has_dedupe) {
            $dedupe_sql = $dedupe_key !== ''
                ? ", clog_dedupe_key = '" . lc_sql_escape($dedupe_key) . "'"
                : ', clog_dedupe_key = NULL';
        }
        $peer_sync_sql = ($has_peer_sync && $peer_sync_only) ? ', clog_peer_sync = 1' : '';

        lc_sql_query(" INSERT INTO `{$clog_table}` SET
            clog_provider_call_id = '" . lc_sql_escape($provider_call_id) . "'{$dedupe_sql},
            cn_id = '{$cn_id}',
            car_id = '{$car_id}',
            pt_id = '{$pt_id}',
            cp_id = '{$cp_id}',
            mt_id = '{$mt_id}',
            clog_virtual_number = '" . lc_sql_escape($virtual_number) . "',
            clog_caller = '" . lc_sql_escape($caller) . "',
            clog_callee = '" . lc_sql_escape($callee) . "',
            clog_started_at = '" . lc_sql_escape($started_at) . "',
            clog_duration = '{$duration}',
            clog_result = '" . lc_sql_escape($result) . "',
            clog_recording_url = '" . lc_sql_escape($recording_url) . "',
            clog_recording_id = '" . lc_sql_escape($recording_id) . "',
            cv_id = '0'{$peer_sync_sql},
            clog_created_at = NOW() ", false);

        $clog_id = (int) lc_sql_insert_id();

        // INSERT 실패(동시성/UNIQUE 충돌) 방어: 기존 로그 재조회
        if ($clog_id <= 0) {
            $again = lc_sql_fetch(" SELECT clog_id FROM `{$clog_table}` WHERE clog_provider_call_id = '" . lc_sql_escape($provider_call_id) . "' LIMIT 1 ");
            if ($again) {
                return array('ok' => true, 'message' => '이미 수신된 통화입니다.', 'clogId' => (int) $again['clog_id'], 'duplicate' => true);
            }
            if ($has_dedupe && $dedupe_key !== '') {
                $again2 = lc_sql_fetch(
                    " SELECT clog_id FROM `{$clog_table}`
                      WHERE clog_dedupe_key = '" . lc_sql_escape($dedupe_key) . "' LIMIT 1 "
                );
                if ($again2) {
                    return array('ok' => true, 'message' => '이미 수신된 통화입니다.', 'clogId' => (int) $again2['clog_id'], 'duplicate' => true);
                }
            }

            return array('ok' => false, 'message' => '통화 기록 저장에 실패했습니다.');
        }

        $out = array('ok' => true, 'message' => '통화가 기록되었습니다.', 'clogId' => $clog_id);

        if ($peer_sync_only) {
            $out['message'] = '온오프CPA 동기화 통화 (로컬 파트너·캠페인 미연결)';

            return $out;
        }

        // 배정 없음 → 미매칭 로그만 남김 (관리자 확인용)
        if ($pt_id <= 0 && $cp_id <= 0) {
            $out['message'] = '배정되지 않은 가상번호 통화입니다. (미매칭)';

            return $out;
        }

        if (!empty($payload['skipConversion'])) {
            $out['message'] = '통화 기록됨 (전환 생성 생략)';

            return $out;
        }

        // 전환 생성 조건 판정
        $create = lc_call_should_create_conversion($cp_id, $result, $duration);
        if (!$create['create']) {
            $out['message'] = '통화 기록됨 (전환 생성 제외: ' . $create['reason'] . ')';

            return $out;
        }

        $conv = lc_call_conversion_create(array(
            'clog_id'   => $clog_id,
            'pt_id'     => $pt_id,
            'cp_id'     => $cp_id,
            'caller'    => $caller,
            'duration'  => $duration,
            'result'    => $result,
            'started_at' => $started_at,
            'price'     => (int) ($create['advertiserPrice'] ?? $create['price'] ?? 0),
            'partnerPrice' => (int) ($create['partnerPrice'] ?? $create['price'] ?? 0),
        ));

        if ($conv['ok'] && !empty($conv['cvId'])) {
            lc_sql_query(" UPDATE `{$clog_table}` SET cv_id = '" . (int) $conv['cvId'] . "' WHERE clog_id = '{$clog_id}' ", false);
            $out['cvCode'] = $conv['cvCode'] ?? '';
            $out['message'] = '통화 기록 및 콜DB 전환이 생성되었습니다.';
        } else {
            $out['message'] = '통화 기록됨 (전환 생성 실패: ' . ($conv['message'] ?? '') . ')';
        }

        return $out;
    }
}

if (!function_exists('lc_call_should_create_conversion')) {
    /**
     * @param array{ignoreEnabled?:bool} $opts
     * @return array{create:bool,reason:string,price:int,partnerPrice?:int,advertiserPrice?:int}
     */
    function lc_call_should_create_conversion($cp_id, $result, $duration, array $opts = array())
    {
        $settings = lc_call_settings_get((int) $cp_id);
        $result = lc_call_normalize_result($result, $duration);

        if (empty($opts['ignoreEnabled'])) {
            if (empty($settings['cs_admin_enabled'])) {
                return array('create' => false, 'reason' => '관리자 콜설정 비활성', 'price' => 0);
            }
            if (empty($settings['cs_enabled'])) {
                return array('create' => false, 'reason' => '광고주 콜디비 수신 OFF', 'price' => 0);
            }
        }

        $min = (int) ($settings['cs_min_duration'] ?? 0);
        // 부재중도 우선 콜디비(과금) 생성 후 광고주가 취소하는 흐름이 기본
        $create_on_missed = lc_settings_get_bool('callCreateOnMissed', true);

        if ($result === LC_CALL_RESULT_SUCCESS) {
            if ($min > 0 && (int) $duration < $min) {
                return array('create' => false, 'reason' => '최소 통화시간 미달(' . $duration . 's/' . $min . 's)', 'price' => 0);
            }
        } elseif ($result === LC_CALL_RESULT_MISSED) {
            if (!$create_on_missed) {
                return array('create' => false, 'reason' => '부재중 제외', 'price' => 0);
            }
        } else {
            return array('create' => false, 'reason' => '통화실패/통화중', 'price' => 0);
        }

        // 단가: 콜설정 파트너/광고주 단가 > 캠페인 단가 > 전역
        $partner_price = (int) ($settings['cs_price'] ?? 0);
        $merchant_price = (int) ($settings['cs_merchant_price'] ?? 0);
        $cp_table = lc_table('campaigns');
        $campaign = lc_sql_fetch(" SELECT * FROM `{$cp_table}` WHERE cp_id = '" . (int) $cp_id . "' LIMIT 1 ");
        if ($partner_price <= 0 && is_array($campaign) && function_exists('lc_campaign_resolve_partner_price')) {
            $partner_price = lc_campaign_resolve_partner_price($campaign);
        } elseif ($partner_price <= 0) {
            $partner_price = $campaign ? (int) ($campaign['cp_price'] ?? 0) : 0;
        }
        if ($merchant_price <= 0 && is_array($campaign) && function_exists('lc_campaign_resolve_merchant_price')) {
            $merchant_price = lc_campaign_resolve_merchant_price($campaign);
        } elseif ($merchant_price <= 0) {
            $merchant_price = $campaign ? (int) ($campaign['cp_merchant_price'] ?? 0) : 0;
        }
        if ($partner_price <= 0) {
            $partner_price = (int) lc_settings_get_int('callDefaultPrice', 0);
        }
        if ($merchant_price <= 0) {
            $merchant_price = $partner_price;
        }

        return array(
            'create' => true,
            'reason' => '',
            'price' => $merchant_price,
            'partnerPrice' => $partner_price,
            'advertiserPrice' => $merchant_price,
        );
    }
}

if (!function_exists('lc_call_conversion_create')) {
    /**
     * 콜 통화 기반 CPA 전환 생성 (cv_source = call).
     */
    function lc_call_conversion_create(array $payload)
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }

        $cp_id = (int) ($payload['cp_id'] ?? 0);
        $pt_id = (int) ($payload['pt_id'] ?? 0);
        if ($cp_id <= 0) {
            return array('ok' => false, 'message' => '캠페인 정보가 없습니다.');
        }

        $caller = (string) ($payload['caller'] ?? '');
        $duration = (int) ($payload['duration'] ?? 0);
        $result = (string) ($payload['result'] ?? '');
        $price = (int) ($payload['price'] ?? 0);
        $partner_price = (int) ($payload['partnerPrice'] ?? 0);
        $clog_id = (int) ($payload['clog_id'] ?? 0);
        $started_at = (string) ($payload['started_at'] ?? date('Y-m-d H:i:s'));

        $cv_code = lc_conversion_generate_code();
        $table = lc_table('conversions');
        $name = function_exists('lc_conversion_call_customer_name')
            ? lc_conversion_call_customer_name($caller)
            : '콜인입';
        $mm = floor($duration / 60);
        $ss = $duration % 60;
        $inquiry = '콜디비 통화 ' . sprintf('%d분 %d초', $mm, $ss) . ' (' . $result . ')';
        $campaign = function_exists('lc_campaign_get_by_id') ? lc_campaign_get_by_id($cp_id) : null;
        if ($partner_price <= 0) {
            $partner_price = is_array($campaign) ? lc_campaign_resolve_partner_price($campaign) : $price;
        }
        if ($price <= 0 && is_array($campaign) && function_exists('lc_campaign_resolve_merchant_price')) {
            $price = lc_campaign_resolve_merchant_price($campaign);
        }
        if ($price <= 0) {
            $price = $partner_price;
        }

        lc_sql_query(" INSERT INTO `{$table}` SET
            cv_code = '" . lc_sql_escape($cv_code) . "',
            pt_id = '{$pt_id}',
            cp_id = '{$cp_id}',
            lk_id = '0',
            cv_name = '" . lc_sql_escape($name) . "',
            cv_phone = '" . lc_sql_escape($caller) . "',
            cv_email = '',
            cv_region = '',
            cv_inquiry = '" . lc_sql_escape($inquiry) . "',
            cv_status = '" . lc_sql_escape(LC_STATUS_PENDING) . "',
            cv_price = '{$price}',
            cv_partner_price = '" . (int) $partner_price . "',
            cv_channel = '콜디비',
            cv_sub_id = '',
            cv_comment = '',
            cv_source = '" . LC_SOURCE_CALL . "',
            cv_call_id = '{$clog_id}',
            cv_call_duration = '{$duration}',
            cv_call_result = '" . lc_sql_escape($result) . "',
            cv_created_at = '" . lc_sql_escape($started_at) . "',
            cv_updated_at = NOW() ", false);

        $cv_id = (int) lc_sql_insert_id();
        if ($cv_id <= 0) {
            return array('ok' => false, 'message' => '콜DB 전환 생성 실패');
        }

        if (function_exists('lc_notification_emit_conversion')) {
            $meta = function_exists('lc_conversion_with_meta') ? lc_conversion_with_meta($cv_id) : lc_conversion_get_by_id($cv_id);
            if (is_array($meta)) {
                lc_notification_emit_conversion($meta, 'received');
            }
        }

        return array('ok' => true, 'message' => '콜DB 전환 생성됨', 'cvId' => $cv_id, 'cvCode' => $cv_code);
    }
}

if (!function_exists('lc_call_request_assign_direct')) {
    /**
     * 관리자가 파트너·캠페인에 가상번호를 직접 배정.
     * 규칙: 파트너는 캠페인당 번호 1개 (다른 캠페인은 각각 추가 배정 가능).
     * 같은 캠페인에 이미 배정된 경우 번호를 교체합니다.
     */
    function lc_call_request_assign_direct($pt_id, $cp_id, $cn_id, $admin_memo = '')
    {
        if (!lc_db_installed()) {
            return array('ok' => false, 'message' => 'DB가 설치되지 않았습니다.');
        }

        $pt_id = (int) $pt_id;
        $cp_id = (int) $cp_id;
        $cn_id = (int) $cn_id;
        if ($pt_id <= 0 || $cp_id <= 0 || $cn_id <= 0) {
            return array('ok' => false, 'message' => '파트너, 캠페인, 가상번호를 모두 선택해주세요.');
        }

        $pt_table = lc_table('partners');
        $partner = lc_sql_fetch(" SELECT pt_id FROM `{$pt_table}` WHERE pt_id = '{$pt_id}' LIMIT 1 ");
        if (!$partner) {
            return array('ok' => false, 'message' => '파트너를 찾을 수 없습니다.');
        }

        $cp_table = lc_table('campaigns');
        $campaign = lc_sql_fetch(" SELECT cp_id, mt_id FROM `{$cp_table}` WHERE cp_id = '{$cp_id}' LIMIT 1 ");
        if (!$campaign) {
            return array('ok' => false, 'message' => '캠페인을 찾을 수 없습니다.');
        }

        $car_table = lc_table('call_requests');
        $existing = lc_sql_fetch(" SELECT car_id, car_status, cn_id, car_virtual_number FROM `{$car_table}`
            WHERE pt_id = '{$pt_id}' AND cp_id = '{$cp_id}'
              AND car_status IN ('" . LC_CALL_REQ_PENDING . "','" . LC_CALL_REQ_ASSIGNED . "')
            ORDER BY car_id DESC LIMIT 1 ");

        if ($existing && $existing['car_status'] === LC_CALL_REQ_ASSIGNED) {
            $car_id = (int) $existing['car_id'];
            $old_cn = (int) ($existing['cn_id'] ?? 0);
            if ($old_cn === $cn_id) {
                return array(
                    'ok'      => true,
                    'message' => '이미 동일한 번호가 배정되어 있습니다.',
                    'number'  => (string) ($existing['car_virtual_number'] ?? ''),
                    'cpId'    => $cp_id,
                    'carId'   => $car_id,
                );
            }

            // 기존 배정 번호를 회수하고 새 번호로 교체
            if ($old_cn > 0) {
                $cn_table = lc_table('call_numbers');
                lc_sql_query(" UPDATE `{$cn_table}` SET
                    cn_status = '" . LC_CALL_NUMBER_AVAILABLE . "',
                    cn_updated_at = NOW()
                    WHERE cn_id = '{$old_cn}' AND cn_status = '" . LC_CALL_NUMBER_ASSIGNED . "' ", false);
            }
            lc_sql_query(" UPDATE `{$car_table}` SET
                car_status = '" . LC_CALL_REQ_PENDING . "',
                cn_id = '0',
                car_virtual_number = '',
                car_admin_memo = '" . lc_sql_escape($admin_memo !== '' ? $admin_memo : '관리자 번호 교체') . "',
                car_processed_at = NULL
                WHERE car_id = '{$car_id}' ", false);

            return lc_call_request_assign($car_id, $cn_id, $admin_memo !== '' ? $admin_memo : '관리자 직접 배정(캠페인 번호 교체)');
        }

        $car_id = 0;
        if ($existing && $existing['car_status'] === LC_CALL_REQ_PENDING) {
            $car_id = (int) $existing['car_id'];
        } else {
            lc_sql_query(" INSERT INTO `{$car_table}` SET
                pt_id = '{$pt_id}',
                cp_id = '{$cp_id}',
                mt_id = '" . (int) $campaign['mt_id'] . "',
                car_status = '" . LC_CALL_REQ_PENDING . "',
                car_request_memo = '관리자 직접 배정',
                car_created_at = NOW() ", false);
            $car_id = (int) lc_sql_insert_id();
            if ($car_id <= 0) {
                return array('ok' => false, 'message' => '배정 요청 생성에 실패했습니다.');
            }
        }

        return lc_call_request_assign($car_id, $cn_id, $admin_memo !== '' ? $admin_memo : '관리자 직접 배정');
    }
}

if (!function_exists('lc_call_logs_import_column_aliases')) {
    function lc_call_logs_import_column_aliases()
    {
        return array(
            // 가상번호 우선. 착신번호는 가상번호 열이 없을 때만 DID로 사용(하위호환).
            'virtualNumber'  => array('가상번호', 'virtualnumber', 'virtual_number', 'did', 'callednumber', 'called_number', '착신번호', '수신번호', '050'),
            'caller'         => array('발신번호', 'caller', 'from', '발신', '고객번호', '고객전화번호', 'caller_number'),
            'callee'         => array('착신번호', '수신번호', 'callee', 'to', '착신', '포워딩번호', '실번호'),
            'callDate'       => array('통화일자', '통화일', '통화날짜', 'calldate', 'call_date', 'date', '일자', '날짜'),
            'startedAt'      => array('통화시작시간', '통화시작', '통화일시', '시작일시', 'startedat', 'starttime', 'start_time', 'calledat', '일시', '시작시간'),
            'duration'       => array('통화시간초', '통화시간(초)', '통화시간', 'duration', 'durationsec', 'duration_sec', '초', '통화(초)'),
            'result'         => array('통화결과', '결과', 'result', 'status', '상태'),
            'providerCallId' => array('통화id', '통화고유id', 'providercallid', 'callid', 'call_id', '고유id'),
            'recordingUrl'   => array('녹음파일', '녹취url', '녹취파일', 'recordingurl', 'recording_url', 'recordurl', '녹취', '녹취주소', '녹음'),
        );
    }
}

if (!function_exists('lc_call_logs_import_normalize_header')) {
    function lc_call_logs_import_normalize_header($value)
    {
        $value = strtolower(trim((string) $value));
        $value = preg_replace('/\s+/u', '', $value);
        $value = str_replace(array('_', '-', '.', '(', ')', '（', '）'), '', $value);

        return $value;
    }
}

if (!function_exists('lc_call_logs_import_map_headers')) {
  /**
   * @param array<int,string> $headers
   * @return array<string,int>
   */
    function lc_call_logs_import_map_headers(array $headers)
    {
        $aliases = lc_call_logs_import_column_aliases();
        $map = array();
        foreach ($headers as $idx => $header) {
            $norm = lc_call_logs_import_normalize_header($header);
            if ($norm === '') {
                continue;
            }
            foreach ($aliases as $field => $names) {
                if (isset($map[$field])) {
                    continue;
                }
                foreach ($names as $name) {
                    if ($norm === lc_call_logs_import_normalize_header($name)) {
                        $map[$field] = (int) $idx;
                        break 2;
                    }
                }
            }
        }

        return $map;
    }
}

if (!function_exists('lc_call_logs_import_first_row_is_header')) {
    /**
     * 첫 행이 헤더인지 데이터인지 판별.
     *
     * @param array<int,string> $row
     */
    function lc_call_logs_import_first_row_is_header(array $row)
    {
        $first = trim((string) ($row[0] ?? ''));
        $first_digits = preg_replace('/\D+/', '', $first);
        // 첫 칸이 전화번호/가상번호처럼 보이면 데이터 행
        if ($first_digits !== '' && strlen($first_digits) >= 8 && preg_match('/^\d+$/', $first_digits)) {
            return false;
        }

        $map = lc_call_logs_import_map_headers($row);

        return isset($map['virtualNumber'])
            || isset($map['caller'])
            || isset($map['callDate'])
            || isset($map['startedAt'])
            || isset($map['result'])
            || isset($map['duration']);
    }
}

if (!function_exists('lc_call_logs_import_positional_map')) {
    /**
     * 헤더 없는 표준 콜업체 양식(발신/가상/착신/일자/시간/초/녹음/결과) 위치 매핑.
     *
     * @return array<string,int>
     */
    function lc_call_logs_import_positional_map($col_count)
    {
        $col_count = (int) $col_count;
        if ($col_count >= 8) {
            return array(
                'caller'        => 0,
                'virtualNumber' => 1,
                'callee'        => 2,
                'callDate'      => 3,
                'startedAt'     => 4,
                'duration'      => 5,
                'recordingUrl'  => 6,
                'result'        => 7,
            );
        }
        if ($col_count === 7) {
            // 녹음열 없음
            return array(
                'caller'        => 0,
                'virtualNumber' => 1,
                'callee'        => 2,
                'callDate'      => 3,
                'startedAt'     => 4,
                'duration'      => 5,
                'result'        => 6,
            );
        }
        if ($col_count === 6) {
            // 일자+시간 합침
            return array(
                'caller'        => 0,
                'virtualNumber' => 1,
                'callee'        => 2,
                'startedAt'     => 3,
                'duration'      => 4,
                'result'        => 5,
            );
        }

        return array();
    }
}

if (!function_exists('lc_call_logs_import_parse_rows')) {
    /**
     * 헤더+데이터 매트릭스를 통화 ingest payload 배열로 변환.
     * 헤더가 없어도 표준 8열(발신/가상/착신/일자/시간/초/녹음/결과)이면 자동 매핑.
     *
     * @param array<int,array<int,string>> $matrix
     * @return array{ok:bool,message:string,rows?:array<int,array<string,mixed>>,headers?:array<int,string>}
     */
    function lc_call_logs_import_matrix_to_rows(array $matrix)
    {
        if (!$matrix) {
            return array('ok' => false, 'message' => '붙여넣을 통화내역이 없습니다.');
        }

        $default_headers = array('발신번호', '가상번호', '착신번호', '통화일자', '통화시작시간', '통화시간(초)', '녹음파일', '통화결과');
        $has_header = lc_call_logs_import_first_row_is_header($matrix[0]);
        if ($has_header) {
            if (count($matrix) < 2) {
                return array('ok' => false, 'message' => '헤더와 데이터 행이 필요합니다.');
            }
            $headers = array_map('trim', $matrix[0]);
            $map = lc_call_logs_import_map_headers($headers);
            $start = 1;
        } else {
            $headers = $default_headers;
            $map = lc_call_logs_import_positional_map(count($matrix[0]));
            $start = 0;
        }

        if (!isset($map['virtualNumber'])) {
            return array(
                'ok' => false,
                'message' => $has_header
                    ? '가상번호 열을 찾을 수 없습니다. (가상번호 / virtualNumber 등)'
                    : '헤더가 없고 표준 열 순서(발신번호 가상번호 착신번호 통화일자 통화시작시간 …)와도 맞지 않습니다. 헤더를 포함하거나 표준 순서로 붙여넣어 주세요.',
            );
        }

        $rows = array();
        for ($i = $start, $n = count($matrix); $i < $n; $i++) {
            $line = $matrix[$i];
            $virtual = trim((string) ($line[$map['virtualNumber']] ?? ''));
            if ($virtual === '') {
                continue;
            }

            $started_at = isset($map['startedAt']) ? trim((string) ($line[$map['startedAt']] ?? '')) : '';
            $call_date = isset($map['callDate']) ? trim((string) ($line[$map['callDate']] ?? '')) : '';
            if ($call_date !== '' && $started_at !== '') {
                // 통화일자 + 통화시작시간 분리 양식 → 합침 (예: 2026-08-31 + 20:48:50)
                if (!preg_match('/\d{4}/', $started_at)) {
                    $started_at = $call_date . ' ' . $started_at;
                }
            } elseif ($call_date !== '' && $started_at === '') {
                $started_at = $call_date;
            }

            $duration_raw = isset($map['duration']) ? trim((string) ($line[$map['duration']] ?? '')) : '';
            $recording = isset($map['recordingUrl']) ? trim((string) ($line[$map['recordingUrl']] ?? '')) : '';
            // "다운로드" 같은 버튼 텍스트는 URL이 아님
            if ($recording !== ''
                && !preg_match('#^https?://#i', $recording)
                && !preg_match('#\.(mp3|wav|m4a|ogg)(\?|$)#i', $recording)
            ) {
                $recording = '';
            }

            $payload = array(
                'virtualNumber' => $virtual,
                'caller'        => isset($map['caller']) ? (string) ($line[$map['caller']] ?? '') : '',
                'callee'        => isset($map['callee']) ? (string) ($line[$map['callee']] ?? '') : '',
                'startedAt'     => $started_at,
                'duration'      => $duration_raw,
                'result'        => isset($map['result']) ? (string) ($line[$map['result']] ?? '') : '',
                'providerCallId'=> isset($map['providerCallId']) ? (string) ($line[$map['providerCallId']] ?? '') : '',
                'recordingUrl'  => $recording,
                'importRow'     => $i + 1,
            );

            // 해시 전에 번호 정규화 → 선행 0 유무가 달라도 동일 providerCallId
            $payload['virtualNumber'] = lc_call_number_normalize($payload['virtualNumber']);
            $payload['caller'] = lc_call_number_normalize($payload['caller']);
            $payload['callee'] = lc_call_number_normalize($payload['callee']);

            if ($payload['providerCallId'] === '') {
                // 날짜/행번호 없이 내용 해시만 사용 → 같은 통화내역 재등록 시 중복으로 처리
                $payload['providerCallId'] = 'import-' . substr(md5(
                    $payload['virtualNumber'] . '|' . $payload['caller'] . '|' . $payload['callee'] . '|'
                    . $payload['startedAt'] . '|' . $payload['duration'] . '|' . $payload['result']
                ), 0, 16);
            }

            $rows[] = $payload;
        }

        if (!$rows) {
            return array('ok' => false, 'message' => '등록할 통화 데이터가 없습니다.');
        }

        $suffix = $has_header ? '' : ' (헤더 없음 · 표준 열 순서 자동인식)';

        return array('ok' => true, 'message' => count($rows) . '건 파싱됨' . $suffix, 'rows' => $rows, 'headers' => $headers);
    }

    /**
     * CSV/TSV/공백구분 텍스트(붙여넣기) → 매트릭스.
     *
     * @return array<int,array<int,string>>
     */
    function lc_call_logs_import_text_to_matrix($raw)
    {
        $raw = (string) $raw;
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        $tab_count = substr_count($raw, "\t");
        $comma_count = substr_count($raw, ',');
        if ($tab_count > 0 && $tab_count >= $comma_count) {
            $mode = 'tab';
        } elseif ($comma_count > 0) {
            $mode = 'comma';
        } else {
            $mode = 'space';
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw);
        $matrix = array();
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($mode === 'space') {
                $row = preg_split('/\s+/u', $line, -1, PREG_SPLIT_NO_EMPTY);
            } else {
                $row = str_getcsv($line, $mode === 'tab' ? "\t" : ',');
            }
            if ($row && implode('', $row) !== '') {
                $matrix[] = array_map('trim', $row);
            }
        }

        return $matrix;
    }

    /**
     * 붙여넣기 텍스트(xlsx 복사본·CSV·TSV·공백구분)를 통화 ingest payload 배열로 변환.
     *
     * @return array{ok:bool,message:string,rows?:array<int,array<string,mixed>>,headers?:array<int,string>}
     */
    function lc_call_logs_import_parse_text($raw)
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return array('ok' => false, 'message' => '붙여넣을 통화내역이 없습니다.');
        }

        return lc_call_logs_import_matrix_to_rows(lc_call_logs_import_text_to_matrix($raw));
    }

    /**
     * 업로드 파일(xlsx/xls/csv)을 통화 ingest payload 배열로 변환.
     *
     * @return array{ok:bool,message:string,rows?:array<int,array<string,mixed>>,headers?:array<int,string>}
     */
    function lc_call_logs_import_parse_file($tmp_path, $filename)
    {
        if (!is_readable($tmp_path)) {
            return array('ok' => false, 'message' => '파일을 읽을 수 없습니다.');
        }

        $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
        $matrix = array();

        if (in_array($ext, array('xlsx', 'xls'), true) && defined('G5_LIB_PATH') && is_file(G5_LIB_PATH . '/PHPExcel/IOFactory.php')) {
            include_once G5_LIB_PATH . '/PHPExcel/IOFactory.php';
            try {
                $obj = PHPExcel_IOFactory::load($tmp_path);
                $sheet = $obj->getSheet(0);
                $highest_row = (int) $sheet->getHighestRow();
                $highest_col = $sheet->getHighestColumn();
                $col_count = PHPExcel_Cell::columnIndexFromString($highest_col);
                for ($r = 1; $r <= $highest_row; $r++) {
                    $row = array();
                    for ($c = 0; $c < $col_count; $c++) {
                        $cell = $sheet->getCellByColumnAndRow($c, $r);
                        $value = $cell ? trim((string) $cell->getFormattedValue()) : '';
                        $row[] = $value;
                    }
                    if (implode('', $row) !== '') {
                        $matrix[] = $row;
                    }
                }
            } catch (Exception $e) {
                return array('ok' => false, 'message' => '엑셀 파일을 읽지 못했습니다.');
            }
        } else {
            $raw = file_get_contents($tmp_path);
            if ($raw === false) {
                return array('ok' => false, 'message' => '파일을 읽을 수 없습니다.');
            }
            $matrix = lc_call_logs_import_text_to_matrix($raw);
        }

        return lc_call_logs_import_matrix_to_rows($matrix);
    }
}

if (!function_exists('lc_call_logs_import_bulk')) {
    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array{ok:bool,message:string,total:int,imported:int,duplicate:int,failed:int,unmatched:int,items:array<int,array<string,mixed>>}
     */
    function lc_call_logs_import_bulk(array $rows, $skip_conversion = false, array $opts = array())
    {
        $summary = array(
            'ok'        => true,
            'message'   => '',
            'total'     => count($rows),
            'imported'  => 0,
            'duplicate' => 0,
            'failed'    => 0,
            'unmatched' => 0,
            'items'     => array(),
        );

        // 기존 선행0 누락 중복을 먼저 정리해 재등록 시 충돌/잔여 중복을 줄임
        if (function_exists('lc_call_logs_repair_caller_duplicates')) {
            $summary['repair'] = lc_call_logs_repair_caller_duplicates(2000);
        }

        $peer_sync_only = !empty($opts['peerSyncOnly']);
        foreach ($rows as $row) {
            if ($skip_conversion) {
                $row['skipConversion'] = true;
            }
            if ($peer_sync_only) {
                $row['peerSyncOnly'] = true;
            }
            $res = lc_call_ingest_log($row);
            $item = array(
                'row'     => (int) ($row['importRow'] ?? 0),
                'virtualNumber' => (string) ($row['virtualNumber'] ?? ''),
                'ok'      => !empty($res['ok']),
                'message' => (string) ($res['message'] ?? ''),
                'clogId'  => (int) ($res['clogId'] ?? 0),
                'duplicate' => !empty($res['duplicate']),
            );
            $summary['items'][] = $item;

            if (!$res['ok']) {
                $summary['failed']++;
                continue;
            }
            if (!empty($res['duplicate'])) {
                $summary['duplicate']++;
                continue;
            }
            if (strpos((string) $res['message'], '미매칭') !== false) {
                $summary['unmatched']++;
            }
            $summary['imported']++;
        }

        $summary['message'] = sprintf(
            '총 %d건 · 신규 %d건 · 중복 %d건 · 실패 %d건 · 미매칭 %d건',
            $summary['total'],
            $summary['imported'],
            $summary['duplicate'],
            $summary['failed'],
            $summary['unmatched']
        );
        if ($summary['imported'] === 0 && $summary['duplicate'] > 0 && $summary['failed'] === 0) {
            $summary['message'] .= ' (이미 등록된 통화내역입니다. 아래 목록을 확인하세요)';
        }

        return $summary;
    }
}

if (!function_exists('lc_call_log_sync_peers')) {
    /**
     * @return array<int,string>
     */
    function lc_call_log_sync_peers()
    {
        if (!defined('LC_CALL_LOG_SYNC_PEERS')) {
            return array();
        }
        $raw = trim((string) LC_CALL_LOG_SYNC_PEERS);
        if ($raw === '') {
            return array();
        }
        $parts = preg_split('/\s*,\s*/', $raw);
        $out = array();
        foreach ($parts as $p) {
            $p = rtrim(trim((string) $p), '/');
            if ($p !== '' && preg_match('#^https?://#i', $p)) {
                $out[] = $p;
            }
        }

        return array_values(array_unique($out));
    }
}

if (!function_exists('lc_call_log_sync_secret_ok')) {
    function lc_call_log_sync_secret_ok($given)
    {
        if (!defined('LC_CALL_LOG_SYNC_SECRET') || LC_CALL_LOG_SYNC_SECRET === '') {
            return false;
        }

        return is_string($given) && $given !== '' && hash_equals((string) LC_CALL_LOG_SYNC_SECRET, $given);
    }
}

if (!function_exists('lc_call_logs_sync_to_peers')) {
    /**
     * onoffcpa에서 통화내역 import 성공 시 자매 사이트(링크커넥트·트렌드허브)로 동일 rows 전송.
     * 정책: 자매 사이트에는 콜디비(통화 로그)만 공유 — CPA 전환(광고주 DB)은 생성하지 않음.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param bool $skip_conversion 로컬 import 옵션(피어 전송에는 미사용)
     * @return array{ok:bool,enabled:bool,message?:string,peers:array<int,array<string,mixed>>}
     */
    function lc_call_logs_sync_to_peers(array $rows, $skip_conversion = false)
    {
        $out = array(
            'ok'      => true,
            'enabled' => false,
            'peers'   => array(),
            'message' => '',
        );

        if (!defined('LC_CALL_LOG_SYNC_ENABLED') || !LC_CALL_LOG_SYNC_ENABLED) {
            return $out;
        }
        if (!function_exists('lc_call_is_onoffcpa_host') || !lc_call_is_onoffcpa_host()) {
            return $out;
        }
        if (!$rows) {
            return $out;
        }

        $peers = lc_call_log_sync_peers();
        if (!$peers) {
            return $out;
        }

        $secret = defined('LC_CALL_LOG_SYNC_SECRET') ? (string) LC_CALL_LOG_SYNC_SECRET : '';
        if ($secret === '') {
            return array(
                'ok'      => false,
                'enabled' => true,
                'peers'   => array(),
                'message' => 'LC_CALL_LOG_SYNC_SECRET 미설정',
            );
        }

        $out['enabled'] = true;
        $all_ok = true;
        // 피어는 항상 통화 로그만 수신 (온오프CPA 로컬 전환 생성 여부와 무관)
        $peer_skip_conversion = true;
        $chunks = array_chunk($rows, 150);
        foreach ($peers as $base) {
            $peer = array(
                'url'       => $base,
                'ok'        => true,
                'message'   => '',
                'total'     => 0,
                'imported'  => 0,
                'duplicate' => 0,
                'failed'    => 0,
                'unmatched' => 0,
            );
            foreach ($chunks as $chunk) {
                if (function_exists('lc_call_sync_sanitize_rows_for_peer')) {
                    $chunk = lc_call_sync_sanitize_rows_for_peer($chunk);
                }
                $url = $base . '/plugin/linkconnect/api/call_logs_inbound.php';
                $body = json_encode(array(
                    'skipConversion' => $peer_skip_conversion ? 1 : 0,
                    'peerSyncOnly'   => 1,
                    'source'         => 'ONOFFCPA',
                    'rows'           => array_values($chunk),
                ), JSON_UNESCAPED_UNICODE);

                if (!function_exists('curl_init')) {
                    $peer['ok'] = false;
                    $peer['message'] = 'curl 미지원';
                    $all_ok = false;
                    break;
                }

                $ch = curl_init($url);
                if ($ch === false) {
                    $peer['ok'] = false;
                    $peer['message'] = 'curl init 실패';
                    $all_ok = false;
                    break;
                }
                curl_setopt_array($ch, array(
                    CURLOPT_POST           => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER     => array(
                        'Content-Type: application/json',
                        'Accept: application/json',
                        'X-LC-Call-Sync-Secret: ' . $secret,
                    ),
                    CURLOPT_POSTFIELDS     => $body,
                    CURLOPT_TIMEOUT        => 90,
                    CURLOPT_CONNECTTIMEOUT => 8,
                ));
                $resp = curl_exec($ch);
                $errno = curl_errno($ch);
                $err = curl_error($ch);
                $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($errno) {
                    $peer['ok'] = false;
                    $peer['message'] = 'curl: ' . $err;
                    $all_ok = false;
                    break;
                }
                $decoded = json_decode((string) $resp, true);
                if ($http < 200 || $http >= 300 || !is_array($decoded) || empty($decoded['ok'])) {
                    $peer['ok'] = false;
                    $msg = is_array($decoded) ? (string) ($decoded['error'] ?? $decoded['message'] ?? '') : '';
                    $peer['message'] = $msg !== '' ? $msg : ('HTTP ' . $http);
                    $all_ok = false;
                    break;
                }
                $data = isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : $decoded;
                $peer['total'] += (int) ($data['total'] ?? count($chunk));
                $peer['imported'] += (int) ($data['imported'] ?? 0);
                $peer['duplicate'] += (int) ($data['duplicate'] ?? 0);
                $peer['failed'] += (int) ($data['failed'] ?? 0);
                $peer['unmatched'] += (int) ($data['unmatched'] ?? 0);
                $peer['message'] = sprintf(
                    '신규 %d · 중복 %d · 실패 %d',
                    $peer['imported'],
                    $peer['duplicate'],
                    $peer['failed']
                );
            }
            $out['peers'][] = $peer;
        }

        $out['ok'] = $all_ok;
        $bits = array();
        foreach ($out['peers'] as $p) {
            $host = (string) (parse_url((string) $p['url'], PHP_URL_HOST) ?: $p['url']);
            $bits[] = $host . ($p['ok'] ? (' ' . $p['message']) : (' 실패:' . $p['message']));
        }
        $out['message'] = $bits ? implode(' / ', $bits) : '';

        return $out;
    }
}

/* ───────────────────────────── 통화로그 조회 ───────────────────────────── */

if (!function_exists('lc_call_logs_list')) {
    function lc_call_logs_list(array $filters = array())
    {
        if (!lc_db_installed() || !lc_db_table_exists(lc_table('call_logs'))) {
            return array();
        }

        $clog = lc_table('call_logs');
        $cp = lc_table('campaigns');
        $pt = lc_table('partners');

        $where = ' 1=1 ';
        if (!empty($filters['pt_id'])) {
            $where .= " AND l.pt_id = '" . (int) $filters['pt_id'] . "' ";
        }
        if (!empty($filters['cp_id'])) {
            $where .= " AND l.cp_id = '" . (int) $filters['cp_id'] . "' ";
        }
        if (!empty($filters['mt_id'])) {
            $where .= " AND l.mt_id = '" . (int) $filters['mt_id'] . "' ";
        }
        if (!empty($filters['result'])) {
            $where .= " AND l.clog_result = '" . lc_sql_escape($filters['result']) . "' ";
        }
        if (isset($filters['unmatched']) && $filters['unmatched']) {
            $where .= " AND l.pt_id = '0' ";
        }
        if (!empty($filters['virtual_number'])) {
            $vn = lc_call_number_normalize($filters['virtual_number']);
            if ($vn !== '') {
                $where .= " AND l.clog_virtual_number = '" . lc_sql_escape($vn) . "' ";
            }
        }

        $limit = isset($filters['limit']) ? (int) $filters['limit'] : 200;

        $rows = array();
        $sql = " SELECT l.*, c.cp_name, p.pt_code
            FROM `{$clog}` l
            LEFT JOIN `{$cp}` c ON c.cp_id = l.cp_id
            LEFT JOIN `{$pt}` p ON p.pt_id = l.pt_id
            WHERE {$where}
            ORDER BY l.clog_started_at DESC, l.clog_id DESC LIMIT {$limit} ";
        $result = lc_sql_query($sql, false);
        if ($result) {
            while ($row = sql_fetch_array($result)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}

if (!function_exists('lc_call_log_get')) {
    function lc_call_log_get($clog_id)
    {
        if (!lc_db_installed()) {
            return null;
        }
        $table = lc_table('call_logs');

        return lc_sql_fetch(" SELECT * FROM `{$table}` WHERE clog_id = '" . (int) $clog_id . "' LIMIT 1 ");
    }
}

if (!function_exists('lc_call_recording_url')) {
    /**
     * 녹취 URL (엑셀 업로드 시 저장된 URL만 사용)
     */
    function lc_call_recording_url($clog_id)
    {
        $log = lc_call_log_get($clog_id);
        if (!$log) {
            return array('ok' => false, 'message' => '통화 기록을 찾을 수 없습니다.');
        }
        if (!empty($log['clog_recording_url'])) {
            return array('ok' => true, 'url' => (string) $log['clog_recording_url']);
        }

        return array('ok' => false, 'message' => '녹취 URL이 없습니다. 엑셀 업로드 시 녹취URL 열을 포함해 주세요.');
    }
}

/* ───────────────────────────── to_api ───────────────────────────── */

if (!function_exists('lc_call_number_to_api')) {
    function lc_call_number_to_api(array $row)
    {
        $number = lc_call_number_repair_stored((int) ($row['cn_id'] ?? 0), (string) ($row['cn_number'] ?? ''));
        $partner_name = trim((string) ($row['assigned_partner_name'] ?? ''));
        $partner_code = trim((string) ($row['assigned_partner_code'] ?? ''));
        $assignee = $partner_name !== '' ? $partner_name : $partner_code;

        return array(
            'cnId'              => (int) $row['cn_id'],
            'number'            => lc_call_number_format($number),
            'numberRaw'         => lc_call_number_normalize($number),
            'provider'          => (string) $row['cn_provider'],
            'status'            => (string) $row['cn_status'],
            'memo'              => (string) $row['cn_memo'],
            'createdAt'         => date('Y.m.d', strtotime($row['cn_created_at'])),
            'assignee'          => $assignee,
            'assignedPartner'   => $assignee,
            'assignedCampaign'  => (string) ($row['assigned_campaign'] ?? ''),
            'partnerPrice'      => (int) ($row['assigned_partner_price'] ?? 0),
            'advertiserPrice'   => (int) ($row['assigned_advertiser_price'] ?? 0),
            'carId'             => (int) ($row['car_id'] ?? 0),
            'ptId'              => (int) ($row['assigned_pt_id'] ?? 0),
            'cpId'              => (int) ($row['assigned_cp_id'] ?? 0),
        );
    }
}

if (!function_exists('lc_call_request_to_api')) {
    function lc_call_request_to_api(array $row)
    {
        $virtual = lc_call_number_normalize((string) ($row['car_virtual_number'] ?? ''));

        return array(
            'carId'        => (int) $row['car_id'],
            'ptId'         => (int) $row['pt_id'],
            'partner'      => (string) ($row['pt_code'] ?? ($row['pt_name'] ?? '')),
            'cpId'         => (int) $row['cp_id'],
            'campaign'     => (string) ($row['cp_name'] ?? ''),
            'status'       => (string) $row['car_status'],
            'virtualNumber' => $virtual !== '' ? lc_call_number_format($virtual) : '',
            'requestMemo'  => (string) $row['car_request_memo'],
            'adminMemo'    => (string) $row['car_admin_memo'],
            'createdAt'    => date('Y.m.d H:i', strtotime($row['car_created_at'])),
            'processedAt'  => !empty($row['car_processed_at']) ? date('Y.m.d H:i', strtotime($row['car_processed_at'])) : '',
        );
    }
}

if (!function_exists('lc_call_is_onoffcpa_host')) {
    /**
     * 미매칭 발신번호 원문 열람 허용 호스트 (onoffcpa 전용).
     * LC_ONOFFCPA_PUBLIC_URL 상수는 사이트마다 덮어쓸 수 있어 하드코딩 허용 목록만 사용.
     */
    function lc_call_is_onoffcpa_host()
    {
        $allowed = array('onoffcpa.icrm.co.kr', 'onoffcpa.iwinv.net');
        $http_host = isset($_SERVER['HTTP_HOST']) ? strtolower((string) $_SERVER['HTTP_HOST']) : '';
        $http_host = preg_replace('/:\d+$/', '', $http_host);

        return $http_host !== '' && in_array($http_host, $allowed, true);
    }
}

if (!function_exists('lc_call_can_view_unmasked_unmatched_caller')) {
    /**
     * 미매칭 발신번호 원문 열람: onoffcpa 최고관리자만.
     */
    function lc_call_can_view_unmasked_unmatched_caller()
    {
        return function_exists('lc_is_super_admin')
            && lc_is_super_admin()
            && lc_call_is_onoffcpa_host();
    }
}

if (!function_exists('lc_call_mask_caller_privacy')) {
    /**
     * 미매칭 발신번호 마스킹: 중간 2자리 + 뒷 2자리를 ** 로 처리.
     * 예: 1075768091 → 1075**80**
     */
    function lc_call_mask_caller_privacy($phone)
    {
        $raw = trim((string) $phone);
        if ($raw === '') {
            return '';
        }
        // 이미 마스킹된 값이면 그대로
        if (strpos($raw, '*') !== false) {
            return $raw;
        }
        $digits = preg_replace('/[^0-9]/', '', $raw);
        if ($digits === '') {
            return $raw;
        }
        $len = strlen($digits);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        $chars = str_split($digits);
        // 뒷번호 2자리
        $chars[$len - 1] = '*';
        $chars[$len - 2] = '*';
        // 중간번호 2자리 (마지막 2자리와 겹치지 않게)
        $mid_start = (int) floor(($len - 2) / 2);
        if ($mid_start < 0) {
            $mid_start = 0;
        }
        if ($mid_start > $len - 4) {
            $mid_start = max(0, $len - 4);
        }
        $chars[$mid_start] = '*';
        $chars[$mid_start + 1] = '*';

        return implode('', $chars);
    }
}

if (!function_exists('lc_call_mask_caller_last4')) {
    /**
     * @deprecated lc_call_mask_caller_privacy 사용. 호환용 별칭.
     */
    function lc_call_mask_caller_last4($phone)
    {
        return lc_call_mask_caller_privacy($phone);
    }
}

if (!function_exists('lc_call_log_to_api')) {
    /**
     * @param bool $with_recording 관리자만 true (녹취 노출)
     * @param bool $mask true면 파트너용 전면 마스킹. false여도 미매칭은 onoffcpa 최고관리자 외 중간2+뒷2 마스킹.
     */
    function lc_call_log_to_api(array $row, $with_recording = false, $mask = true)
    {
        $caller = (string) $row['clog_caller'];
        $pt_id = (int) ($row['pt_id'] ?? 0);
        $is_unmatched = $pt_id <= 0;
        $caller_masked = false;

        if ($mask) {
            $caller_out = function_exists('lc_conversion_mask_phone')
                ? lc_conversion_mask_phone($caller)
                : lc_call_mask_caller_last4($caller);
            $caller_masked = true;
        } elseif ($is_unmatched && !lc_call_can_view_unmasked_unmatched_caller()) {
            $caller_out = lc_call_mask_caller_last4($caller);
            $caller_masked = true;
        } else {
            $caller_out = $caller;
        }

        $virtual = lc_call_number_normalize((string) ($row['clog_virtual_number'] ?? ''));
        $peer_sync = function_exists('lc_call_log_row_is_peer_sync_only')
            ? lc_call_log_row_is_peer_sync_only($row)
            : !empty($row['clog_peer_sync']);
        $out = array(
            'clogId'        => (int) $row['clog_id'],
            'virtualNumber' => $virtual !== '' ? lc_call_number_format($virtual) : '',
            'caller'        => $caller_out,
            'callerMasked'  => $caller_masked,
            'unmatched'     => $is_unmatched,
            'peerSync'      => $peer_sync,
            'campaign'      => $peer_sync ? '' : (string) ($row['cp_name'] ?? ''),
            'partner'       => $peer_sync ? '—' : (string) ($row['pt_code'] ?? '-'),
            'startedAt'     => !empty($row['clog_started_at']) ? date('Y.m.d H:i', strtotime($row['clog_started_at'])) : '',
            'duration'      => (int) $row['clog_duration'],
            'result'        => (string) $row['clog_result'],
            'cvId'          => (int) $row['cv_id'],
            'hasRecording'  => !empty($row['clog_recording_url']),
        );
        if ($with_recording) {
            $out['recordingUrl'] = (string) ($row['clog_recording_url'] ?? '');
        }

        return $out;
    }
}
