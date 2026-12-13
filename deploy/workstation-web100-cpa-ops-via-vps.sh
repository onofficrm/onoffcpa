#!/usr/bin/env bash
# Upload WEB100×온오프CPA 운영 산출물 via Builder VPS when local FTP 21/22 is blocked.
# Sources ~/.config/onoffmarketing/ftp.env — never commit secrets.
#
# Usage:
#   WEB100_CPA_FTP_PROBE_ONLY=1 bash deploy/workstation-web100-cpa-ops-via-vps.sh
#   bash deploy/workstation-web100-cpa-ops-via-vps.sh
#
# After upload:
#   1) iwinv: include deploy/nginx/web100-shared-location.conf in HTTPS server (see WEB100-CPA-OPERATIONS.md)
#   2) Super-admin or seed token: apply_web100_cpa_campaign.php?action=run&advertiser_mb_id=...
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
FTP_ENV="${WEB100_CPA_FTP_ENV:-$HOME/.config/onoffmarketing/ftp.env}"
SSH_KEY="${SSH_KEY:-$HOME/.ssh/onoff_server_ed25519}"
SSH_HOST="${SSH_HOST:-root@115.68.230.52}"
REMOTE_DIR="${REMOTE_PAYLOAD_DIR:-/var/tmp/web100-cpa-ops-payload}"
PROBE_ONLY="${WEB100_CPA_FTP_PROBE_ONLY:-0}"

[[ -r "$FTP_ENV" ]] || { echo "BLOCKED: missing $FTP_ENV (FTP_SERVER, FTP_USERNAME, FTP_PASSWORD)" >&2; exit 2; }

FILES=(
  plugin/linkconnect/inc/campaign_web100.php
  plugin/linkconnect/install/apply_web100_cpa_campaign.php
  plugin/linkconnect/_common.php
  deploy/nginx/web100-shared-location.conf
)

if [[ "$PROBE_ONLY" != "1" ]]; then
  for rel in "${FILES[@]}"; do
    [[ -f "$ROOT/$rel" ]] || { echo "BLOCKED: missing $ROOT/$rel" >&2; exit 2; }
  done
fi

REMOTE_ENV="/tmp/web100-cpa-ftp.env.$$"
trap 'ssh -i "$SSH_KEY" -o BatchMode=yes "$SSH_HOST" "rm -f \"$REMOTE_ENV\"" 2>/dev/null || true' EXIT
scp -q -i "$SSH_KEY" -o BatchMode=yes "$FTP_ENV" "${SSH_HOST}:${REMOTE_ENV}"
ssh -i "$SSH_KEY" -o BatchMode=yes "$SSH_HOST" "chmod 600 '$REMOTE_ENV'"

if [[ "$PROBE_ONLY" == "1" ]]; then
  ssh -i "$SSH_KEY" -o BatchMode=yes "$SSH_HOST" \
    "REMOTE_ENV='$REMOTE_ENV'" bash -s <<'REMOTE'
set -euo pipefail
set -a
# shellcheck disable=SC1090
source "$REMOTE_ENV"
set +a
for v in FTP_SERVER FTP_USERNAME FTP_PASSWORD; do
  [[ -n "${!v:-}" ]] || { echo "missing $v"; exit 2; }
done
PORT="${FTP_PORT:-21}"
lftp -u "$FTP_USERNAME","$FTP_PASSWORD" -p "$PORT" "$FTP_SERVER" -e "pwd; cls -1 plugin/linkconnect/inc 2>/dev/null | head -3; bye"
echo "WEB100_CPA_FTP_PROBE_VIA_VPS: OK"
REMOTE
  echo "WEB100_CPA_FTP_PROBE: OK"
  exit 0
fi

echo "SYNC payload -> $SSH_HOST:$REMOTE_DIR"
rm -rf "$ROOT/.deploy/web100-cpa-payload"
mkdir -p "$ROOT/.deploy/web100-cpa-payload"
for rel in "${FILES[@]}"; do
  dest="$ROOT/.deploy/web100-cpa-payload/$rel"
  mkdir -p "$(dirname "$dest")"
  cp -a "$ROOT/$rel" "$dest"
done

rsync -az --delete --exclude '._*' \
  -e "ssh -i '$SSH_KEY' -o BatchMode=yes -o StrictHostKeyChecking=accept-new" \
  "$ROOT/.deploy/web100-cpa-payload/" "${SSH_HOST}:${REMOTE_DIR}/"

ssh -i "$SSH_KEY" -o BatchMode=yes "$SSH_HOST" \
  "REMOTE_DIR='$REMOTE_DIR' REMOTE_ENV='$REMOTE_ENV'" bash -s <<'REMOTE'
set -euo pipefail
set -a
# shellcheck disable=SC1090
source "$REMOTE_ENV"
set +a
for v in FTP_SERVER FTP_USERNAME FTP_PASSWORD; do
  [[ -n "${!v:-}" ]] || { echo "missing $v on VPS"; exit 2; }
done
REMOTE_ROOT="${FTP_REMOTE_ROOT:-/public_html}"
PORT="${FTP_PORT:-21}"
LOCAL="$REMOTE_DIR"

if ! command -v lftp >/dev/null 2>&1; then
  echo "BLOCKED: install lftp on VPS (apt install lftp)" >&2
  exit 3
fi

put_one() {
  local rel="$1"
  local dir base
  dir=$(dirname "$rel")
  base=$(basename "$rel")
  {
    echo "set ftp:ssl-allow no"
    echo "set net:timeout 180"
    echo "cd $REMOTE_ROOT"
    if [[ "$dir" != "." ]]; then
      echo "mkdir -p -f $dir"
      echo "cd $dir"
    fi
    echo "lcd $LOCAL/$dir"
    echo "put -O . $base"
    echo "bye"
  } | lftp -u "$FTP_USERNAME","$FTP_PASSWORD" -p "$PORT" "$FTP_SERVER"
}

put_one plugin/linkconnect/inc/campaign_web100.php
put_one plugin/linkconnect/install/apply_web100_cpa_campaign.php
put_one plugin/linkconnect/_common.php
put_one deploy/nginx/web100-shared-location.conf

echo "WEB100_CPA_FTP_VIA_VPS: OK"
REMOTE

echo "WEB100_CPA_OPS_FTP: OK"
echo "Next: iwinv Nginx include for web100-shared-location.conf, then apply_web100_cpa_campaign.php (advertiser_mb_id)."