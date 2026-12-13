# WEB100 × 온오프CPA 공유 연동 — **마무리 (2026-12-14)**

> 이 프로젝트(web100_2 / platform/cpa 연동 작업)에서는 **운영 반영·E2E까지 완료**로 종료합니다.  
> 런북: `deploy/WEB100-CPA-OPERATIONS.md` · 캠페인 시드: `WEB100-CPA-INTEGRATION-PROMPT.md`

## 운영 아키텍처 (확정)

| 구분 | 내용 |
| --- | --- |
| 랜딩 URL | `https://onoffcpa.icrm.co.kr/web100/` |
| 게이트웨이 | **iframe** — `deploy/web100-gateway/index.html` → `https://web100.icrm.co.kr{path}?{query}&cpa_gateway=1` |
| DNS | `onoffcpa` A **`115.68.168.240`** 유지 (iwinv). iCRM edge/DNS 이전은 **미적용·보류** |
| WEB100 앱 | `web100.icrm.co.kr` 단일 빌드. `frame-ancestors`에 `onoffcpa.icrm.co.kr` 허용, `cpa_gateway=1` 시 CPA 모드 |
| 전환 | 신규 상담 WEB100 DB 저장 후 `ONOFFCPA_CONVERSION_URL`(`receive.php`) 서버 브리지 |

## 전환 규칙

- 파트너 `/r/{code}` → 랜딩 `lkCode` 보존.
- 카카오·클릭·폼 시작·10분 내 동일 전화 중복 → CPA 전환 제외.
- 캠페인 **CPA-WEB100** `홈페이지 제작 상담` — **draft** 유지. 활성화·공개·단가는 승인 후.

## 검증 (완료)

| 항목 | 결과 |
| --- | --- |
| WEB100 `lint` / `build` / `verify:cpa-integration` | PASS |
| 운영 `/web100/` iframe·GSC·세부어때·카카오 비표시 | PASS (Playwright) |
| E2E 클릭0 · 신규 상담1 · 중복0 | PASS — WEB100 `scripts/cpa-web100-e2e.ps1` |
| `web100.icrm.co.kr` healthz·주요 경로 | PASS (2026-12-14 재점검) |
| 온오프CPA FTP 배포 | GitHub `deploy-web100-cpa-hotfix.yml` |

## 후속 (온오프CPA·영업 쪽, 코드 작업 아님)

1. 광고주 **`marketing`(ADV-0010)** 계약 관리자 승인 후 `CPA-WEB100` mt 재지정(현재 draft는 `jangsookim` 연결).
2. E2E 온오프CPA DB pending 전환(WEB100E2E) 광고주 검수에서 무효 처리.
3. 사용자 승인 후에만 캠페인 활성화·파트너 공개·단가·정산.

## 배포·저장소

- **onoffcpa:** `https://github.com/onofficrm/onoffcpa` `main` push → `deploy-web100-cpa-hotfix`.
- **web100:** `C:\dev\web100` 빌드 → `deploy/push-web100-icrm.ps1`.
- 로컬 작업 전 `platform/cpa`는 `git pull` (NAS 사본 지연 가능).

## Git 주의

- `onoff_core_bridge.php` 등 CPA 저장소 내 미커밋/타 작업과 분리해 관리.