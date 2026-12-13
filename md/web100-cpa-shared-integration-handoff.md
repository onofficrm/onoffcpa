# WEB100 공유 연동 인수인계

## 상태

- 구현 완료, 운영 미반영.
- WEB100 원본을 복사하지 않고 `/web100/` 프록시 경로로 공유한다.
- Nginx include 후보: `deploy/nginx/web100-shared-location.conf`
- 별도 작업 프롬프트·캠페인 초안값: `WEB100-CPA-INTEGRATION-PROMPT.md`

## 전환 기준

- 파트너 `/r/{code}`가 WEB100 랜딩에 `lkCode`를 전달한다.
- WEB100 상담 DB에 신규 저장된 뒤에만 기존 `plugin/linkconnect/api/receive.php`를 호출한다.
- 카카오, CTA 클릭, 폼 시작, 10분 내 동일 전화번호 중복 제출은 CPA 전환에서 제외한다.
- 캠페인은 `홈페이지 제작 상담`, `draft`로만 준비한다. 단가·공개·활성화는 미승인 상태다.

## 검증

- WEB100 `npm run lint`: PASS
- WEB100 `npm run verify:cpa-integration`: PASS
- WEB100 `npm run build`: PASS
- 온오프CPA SPA 브랜드 가드 수동 동등 검사: PASS
  - `spa-brand.onoffcpa` 확인
  - HTML title/브랜드 확인
  - 번들 내 잘못된 링크커넥트 사이트 타이틀 없음
- 로컬 Windows에 `bash`와 `nginx`가 없어 원본 셸 가드는 워크스테이션 미실행.
- Nginx 스니펫 minimal 래핑 `nginx -t`: PASS (`deploy/nginx/test-web100-shared-syntax.sh`, iCRM VPS).
- 운영 `https://onoffcpa.icrm.co.kr/web100/`: **404** (게이트웨이 미반영).
- draft 캠페인 시드: `plugin/linkconnect/inc/campaign_web100.php`, `install/apply_web100_cpa_campaign.php` (운영 FTP/배포·광고주 ID 후 실행).
- FTP 경유 업로드: `deploy/workstation-web100-cpa-ops-via-vps.sh` (`WEB100_CPA_FTP_PROBE_ONLY=1`로 선점검).
- 운영 절차: `deploy/WEB100-CPA-OPERATIONS.md`
- WEB100 운영 `.env` `ONOFFCPA_*` / `CPA_PROXY_ORIGIN`: **2026-12-14 재배포 반영**.

## 운영 전 필수

1. 온오프CPA 서버의 실제 HTTPS server 블록과 include 위치 확인.
2. Nginx 설정 백업 후 include, `nginx -t`, reload.
3. WEB100 운영 환경에 `CPA_PROXY_ORIGIN`, `ONOFFCPA_CONVERSION_ENABLED`,
   `ONOFFCPA_CONVERSION_URL` 확인 후 WEB100 배포.
4. `/web100/` 및 중첩 경로 자산/API/noindex/canonical 검증.
5. 승인된 테스트 캠페인·파트너 링크로 클릭 0건 전환, 신규 상담 1건 전환,
   중복 제출 추가 0건을 확인하고 테스트 개인정보를 삭제.
6. 사용자 승인 후에만 캠페인 단가 확정·활성화·공개.

## Git 주의

- 이번 작업 전부터 `plugin/linkconnect/inc/onoff_core_bridge.php`에 미커밋 변경이 있었다.
  이 연동 작업에서는 해당 파일을 수정하지 않았다.
