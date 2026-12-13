# WEB100–온오프CPA 공유 연동 실행 프롬프트

아래 문장을 온오프CPA 프로젝트 작업 채팅에 그대로 붙여 넣어 사용합니다.

```text
작업 경로: X:\cursor\1.ICRM\platform\cpa
연동 원본: X:\cursor\1.ICRM\platform\web100_2\build

WEB100 홈페이지를 복사하거나 온오프CPA SPA 안에 재개발하지 말고, 기존 WEB100 운영 앱을
https://onoffcpa.icrm.co.kr/web100/ 에서 공유하는 경로 게이트웨이로 연결해줘.

필수 조건:
1. deploy/nginx/web100-shared-location.conf를 운영 nginx HTTPS server 블록에 include할 수 있는지 먼저 검증한다.
2. WEB100 원본, 온오프CPA 메인, 로그인/관리자, /plugin, /api 경로를 덮어쓰지 않는다.
3. plugin/onoff-builder-bridge/imports/linkconnect/는 legacy 이름이지만 온오프CPA 전용 SPA다.
   linkconnect 저장소의 dist를 복사하지 말고 .cursor/rules/onoffcpa-spa-branding.mdc를 지킨다.
4. CPA 경로에는 카카오 상담 CTA를 표시하거나 kakao_click을 CPA 전환으로 기록하지 않는다.
5. 파트너 /r/{code}가 붙인 lkCode를 WEB100 상담 제출까지 보존한다.
6. WEB100 로컬 상담 DB에 신규 저장된 뒤에만 기존
   /plugin/linkconnect/api/receive.php로 DB 전환을 생성한다.
7. 폼 시작, 버튼 클릭, 카카오 클릭, 중복 제출은 CPA 전환이 아니다.
8. 캠페인명은 “홈페이지 제작 상담”, 유형은 CPA, 랜딩은
   https://onoffcpa.icrm.co.kr/web100/, 상태는 draft(검수중)로 준비한다.
9. 단가가 미확정이므로 공개·활성화하지 않는다. 현재 관리자 API가 양쪽 단가를 양수로
   요구하면 draft 저장용 1원 임시값만 쓰고 설명에 “단가 미확정·활성화 금지”를 명시한다.
10. 운영 nginx 반영, 캠페인 활성화, 파트너 공개, 단가 확정, 광고비 사용은 사용자 승인 전 금지한다.

검증:
- nginx -t
- 온오프CPA 기존 빌드/lint 및 scripts/assert-onoffcpa-spa-branding.sh
- WEB100 npm run lint, npm run build
- /web100/와 중첩 경로의 JS/CSS/이미지/API 200
- 응답 X-Robots-Tag noindex, canonical은 web100.icrm.co.kr 유지
- 직접 WEB100 방문은 기존대로 동작
- CPA 경로에는 카카오 CTA 없음
- 테스트 링크 클릭만으로 전환 0건
- 신규 상담 저장 성공 시 전환 1건
- 동일 전화번호 10분 내 재제출 시 추가 전환 0건

개인정보 원문과 운영 비밀값을 로그·문서·Git에 남기지 말고, 변경 파일·테스트 결과·배포 전
남은 승인 항목을 인수인계에 기록해줘.
```

## 캠페인 초안 입력값

- 이름: `홈페이지 제작 상담`
- 유형: `CPA`
- 카테고리: `홈페이지/마케팅`
- 상태: `draft` / `검수중`
- 랜딩 URL: `https://onoffcpa.icrm.co.kr/web100/`
- 설명: `WEB100 홈페이지 제작 상담 DB. 실제 상담 폼 신규 저장 성공만 전환. 카카오·클릭·폼 시작 제외. 단가 미확정으로 활성화 금지.`
- 허용 채널: 정책 확정 전 비워 두거나 `검수 후 확정`
- 금지 채널: `스팸, 브랜드 사칭, 허위·과장 광고, 무단 키워드 광고`
- 파트너 지급/광고주 차감 단가: 정책 확정 전 공개 금지. 관리자 검증상 필수이면 draft에만 각각 `1원`.

캠페인 활성화 후에만 파트너 링크를 생성할 수 있으므로, draft 단계에서는 운영 링크와 실제 정산 테스트를 수행하지 않습니다.
