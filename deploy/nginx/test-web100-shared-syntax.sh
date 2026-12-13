#!/usr/bin/env bash
# Syntax-check web100-shared-location.conf by wrapping it in a minimal server{} block.
# Does not reload nginx or touch production vhosts.
set -euo pipefail

SNIPPET="${SNIPPET:-$(cd "$(dirname "$0")" && pwd)/web100-shared-location.conf}"
OUT="/tmp/web100-onoffcpa-gateway-syntax-test.conf"

if [[ ! -f "$SNIPPET" ]]; then
  echo "Missing snippet: $SNIPPET" >&2
  exit 1
fi

{
  echo 'server {'
  echo '    listen 127.0.0.1:17999;'
  echo '    server_name onoffcpa-gateway-syntax-test;'
  cat "$SNIPPET"
  echo '}'
} >"$OUT"

MINIMAL="/tmp/web100-onoffcpa-gateway-minimal.conf"
{
  echo 'events { worker_connections 64; }'
  echo 'http {'
  echo "    include $OUT;"
  echo '}'
} >"$MINIMAL"

nginx -t -c "$MINIMAL" 2>&1
echo "Wrapped server block: $OUT"
echo "Note: production apply = include snippet inside the HTTPS server block for onoffcpa.icrm.co.kr on the origin host, then backup + nginx -t + reload."