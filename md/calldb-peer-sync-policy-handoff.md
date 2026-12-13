# 콜디비 자매 사이트 동기화 정책 (온오프CPA ↔ 링크커넥트)

## 공유 범위

| 항목 | 온오프CPA → 링크커넥트/트렌드허브 |
|------|-----------------------------------|
| 통화 원본 (가상번호·발신·시간·결과·녹취 URL) | ✅ |
| 광고주 CPA 전환(DB) | ❌ (`skipConversion` 강제) |
| 로컬 파트너·캠페인 배정 | ❌ (`peerSyncOnly` → `clog_peer_sync=1`) |

## 코드 위치

- 발송: `lc_call_logs_sync_to_peers()` — `plugin/linkconnect/inc/call.php`
- 수신: `plugin/linkconnect/api/call_logs_inbound.php`
- 설정: `LC_CALL_LOG_SYNC_*` — `plugin/linkconnect/config.php`

## 배포 후 (링크커넥트·트렌드허브)

1. PHP hotfix 배포 (CallDB workflow 또는 동일 파일 FTP).
2. 스키마: 첫 peer 수신 시 `clog_peer_sync` 컬럼 자동 추가.
3. **과거에 잘못 파트너에 연결된 peer 로그** (`clog_peer_sync=1` 인데 `pt_id>0` 등):
   - 관리자 로그인 상태 또는 토큰으로  
     `/plugin/linkconnect/install/repair_peer_sync_call_logs.php?action=run&token=peer-sync-repair-7c4a91e2b0d3586f`
   - 또는 관리자 API `call.php` POST `action=repair_peer_sync` (`dryRun=1` 먼저 권장).

## SPA

UI 라벨(`peerSync`) 반영 시:

```bash
cd builder/linkconnect_source && npm run deploy:imports
```

## 참고

- 공동 입점 **광고주** 다중 플랫폼 동기화(`LC_MULTI_PLATFORM`)는 별도 경로이며, 이번 peer 콜 동기화와 무관합니다.
- 파트너 센터는 `pt_id` 필터로만 통화 로그를 보므로, `peerSync` 로그는 파트너에게 노출되지 않습니다.