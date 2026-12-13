# WEB100 × 온오프CPA 운영 반영 런북

> **상태 (2026-12-14):** 연동 **운영 반영·E2E 완료**. web100_2 프로젝트에서 개발 **종료** — 유지보수·캠페인 활성화는 운영 절차만.

> 코드·검증 산출물: `md/web100-cpa-shared-integration-handoff.md`, `WEB100-CPA-INTEGRATION-PROMPT.md`  
> Nginx 스니펫: `deploy/nginx/web100-shared-location.conf`

## 현재 스냅샷 (2026-12-14)

| 항목 | 상태 |
| --- | --- |
| `https://onoffcpa.icrm.co.kr/web100/` | **200, iframe 게이트웨이** (`deploy/web100-gateway/index.html` → `web100.icrm.co.kr?…&cpa_gateway=1`). iwinv 아웃바운드 차단으로 PHP 프록시는 사용 안 함 |
| E2E 클릭0·상담1·중복0 | **PASS** — WEB100 `scripts/cpa-web100-e2e.ps1` (`ONOFFCPA_ADMIN_PASSWORD`, 검증 후 `CPA-WEB100` draft 복귀) |
| DNS `onoffcpa` A | **`115.68.168.240` 유지** — 2026-12-14 iCRM edge 이전 시도 시 Let's Encrypt가 구 IP 캐시로 발급 실패·rate limit → 원복. edge 프록시는 방문자 IP가 VPS IP로 바뀌는 문제(`REMOTE_ADDR`)도 있어 보류 |
| 온오프CPA 오리진 | `115.68.168.240`, 응답 `Server: Apache` |
| 워크스테이션 → `rebuildonoff@115.68.168.240` SSH | **22 타임아웃/거부** → VPS 경유 FTP (`deploy/workstation-web100-cpa-ops-via-vps.sh`) |
| WEB100 운영 `.env` CPA 키 | `remote-install-web100.sh` 반영 **완료** (2026-12-14 재배포) |
| 로컬 `verify:cpa-integration` | PASS (`C:\dev\web100`, `npx tsx scripts/verify-cpa-integration.ts`) |
| Nginx 스니펫 구문 | `deploy/nginx/test-web100-shared-syntax.sh` 로 minimal `http{}` 래핑 시 **syntax ok** (iCRM VPS `nginx -t` 기준) |

**iwinv(115.68.168.240)에서 WEB100 VPS(115.68.230.52)로 PHP/cURL·mod_proxy 아웃바운드가 타임아웃**되는 경우가 확인되었습니다. 이 경우 `.htaccess` PHP 게이트웨이·Apache `[P]`는 동작하지 않습니다.

**현재 적용(2026-12-14):** `/web100/`(및 하위 경로)은 정적 `index.html`이 `https://web100.icrm.co.kr{경로}?{원래 쿼리}&cpa_gateway=1`을 전체 화면 iframe으로 띄웁니다. CPA 서버는 외부로 접속하지 않습니다. WEB100은 `Content-Security-Policy: frame-ancestors 'self' https://onoffcpa.icrm.co.kr`로 CPA에서만 삽입을 허용하고(관리자 경로는 차단 유지), iframe + `cpa_gateway=1`일 때 CPA 모드(카카오 숨김·RION 픽셀 끔·`lkCode` 전달)로 동작합니다. 상담 저장은 web100에 직접 들어가므로 CORS·공용 IP 제한 문제가 없습니다. 아래 DNS 이전은 **필요 없음**(대안으로만 보관).

**(대안, 미적용) 프록시 방식:** `onoffcpa.icrm.co.kr` A 레코드를 `115.68.230.52`로 변경 → iCRM VPS에 `onoffcpa.icrm.co.kr-edge.conf` + `snippets/web100-shared-location.conf` 활성화 → `certbot` → `nginx -t` → reload. 레거시 경로는 동일 conf의 `proxy_pass https://115.68.168.240` 로 유지. 다시 시도하려면 (1) 원 서버에 `X-Forwarded-For` 기반 실제 IP 복원 코드를 먼저 배포, (2) 인증서를 DNS 변경 **전에** 확보(`.well-known/acme-challenge/.htaccess`가 원 서버 챌린지를 `web100.icrm.co.kr`로 넘김), (3) 그다음 DNS 변경 + `deploy/enable-onoffcpa-edge-icrm.sh` 순서로 진행.

Apache-only 오리진(iwinv 단독 호스팅 유지 시)에서는 스니펫의 `sub_filter`를 그대로 쓰기 어렵습니다. iwinv에서 **HTTPS용 사용자 Nginx include**가 가능한지 호스팅 패널/지원으로 먼저 확인하세요. 불가하면 동일 동작의 리버스 프록시(Apache `mod_proxy`+`mod_substitute` 또는 별도 프록시) 대안을 검토합니다.

## 1. Nginx 백업·검증·반영 (승인 후)

**전제:** 오리진에 Nginx HTTPS `server` 블록 편집 권한(또는 동등 프록시).

1. 기존 vhost 백업 (파일명·경로는 호스팅마다 다름).
   - 예: `cp -a …/onoffcpa.icrm.co.kr.conf …/backups/onoffcpa-nginx-$(date +%Y%m%d%H%M%S).conf`
2. HTTPS `server { … }` **안쪽**에 `include …/web100-shared-location.conf;` 추가.
   - `/plugin`, `/api`, `/admin`, `/bbs`, `/plugin/onoff-builder-bridge` 등 기존 `location`보다 **덮어쓰지 않도록** 순서·우선순위 확인 (`^~ /web100/`).
3. 구문 검사: `nginx -t` → 성공 시에만 `nginx -s reload` (또는 호스팅 제공 reload 명령).
4. 로컬에서 스니펫만 검사:  
   `bash deploy/nginx/test-web100-shared-syntax.sh`

**FTP (로컬 21/22 차단 시 VPS 경유):**

```bash
# 연결만 확인
WEB100_CPA_FTP_PROBE_ONLY=1 bash deploy/workstation-web100-cpa-ops-via-vps.sh
# campaign_web100.php · apply_web100_cpa_campaign.php · _common.php · nginx 스니펫 업로드
bash deploy/workstation-web100-cpa-ops-via-vps.sh
```

`~/.config/onoffmarketing/ftp.env` (`FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`, 선택 `FTP_PORT`) — Git 금지, CI `FTP_*`와 동일 계정. 업로드 후 패널에서 `web100-shared-location.conf` include 경로 지정.

**SSH 우회:** iCRM VPS `115.68.230.52` 경유 FTP — `onoff-builder-2/docs/production/p6-onoff-icrm-site-operations.md` § FTP 반영 참고.

## 2. WEB100 운영 배포 (CPA 브리지 env)

`build/deploy/remote-install-web100.sh`가 아래 키를 `.env`에 없으면 추가합니다(값은 공개 엔드포인트).

- `CPA_PROXY_ORIGIN=https://onoffcpa.icrm.co.kr`
- `ONOFFCPA_CONVERSION_ENABLED=true`
- `ONOFFCPA_CONVERSION_URL=https://onoffcpa.icrm.co.kr/plugin/linkconnect/api/receive.php`

배포:

```powershell
cd C:\dev\web100; npm run build
powershell -ExecutionPolicy Bypass -File deploy/push-web100-icrm.ps1
```

## 3. draft 캠페인 등록 (활성화·공개 금지)

1. 온오프CPA에 `campaign_web100.php`·`install/apply_web100_cpa_campaign.php` 반영(FTP/CI deploy).
2. **광고주 `mt_id` 또는 `advertiser_mb_id` 확정** (온오프마케팅/WEB100 광고주).
3. 최고관리자 또는 seed 토큰으로 1회 실행:  
   `https://onoffcpa.icrm.co.kr/plugin/linkconnect/install/apply_web100_cpa_campaign.php?action=run&advertiser_mb_id={mb_id}`
4. 관리자 → 캠페인 목록에서 `CPA-WEB100`, 상태 **검수중(draft)**, 랜딩 `https://onoffcpa.icrm.co.kr/web100/` 확인.
5. **사용자 승인 전 금지:** `activate`, 파트너 링크·단가 확정·정산 테스트.

## 4. E2E 검증 (게이트웨이 + WEB100 배포 + draft 캠페인)

자동: WEB100 저장소 `npm run verify:cpa-e2e` → `scripts/cpa-web100-e2e.ps1` (환경 변수 `ONOFFCPA_ADMIN_PASSWORD`).

수동 체크리스트 (`WEB100-CPA-INTEGRATION-PROMPT.md` § 검증):

- `/web100/` 및 iframe 내 web100 자산·`/api/consultations` 200
- 직접 `web100.icrm.co.kr` 동작 유지, CPA 경로에 카카오 CTA 없음
- 테스트 파트너 링크 **클릭만** → 전환 0
- 신규 상담 1건 → 전환 1 (`cpaForwarded`)
- 동일 전화 10분 내 재제출 → 추가 전환 0
- WEB100 상담 DB·CPA pending 전환에서 테스트 개인정보 삭제/무효 처리

## 5. 승인 대기 항목

- Nginx(또는 대안 프록시) 운영 반영
- WEB100 재배포(CPA env)
- draft 캠페인 생성(광고주 ID)
- 이후: 단가 확정 · 활성화 · 파트너 공개 · 광고비