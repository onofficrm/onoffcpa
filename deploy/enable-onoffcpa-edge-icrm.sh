#!/usr/bin/env bash
# Run on iCRM VPS (115.68.230.52) as root AFTER onoffcpa.icrm.co.kr DNS A -> this host.
set -euo pipefail

EDGE=/etc/nginx/sites-available/onoffcpa.icrm.co.kr-edge.conf
SNIP=/etc/nginx/snippets/web100-shared-location.conf
ENABLED=/etc/nginx/sites-enabled/onoffcpa.icrm.co.kr-edge.conf
ACME=/var/www/onoffcpa-edge/acme
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

[[ -f "$EDGE" ]] || { echo "Missing $EDGE"; exit 1; }
[[ -f "$SNIP" ]] || { echo "Missing $SNIP"; exit 1; }

mkdir -p "$ACME" /etc/nginx/snippets
cp -a "$EDGE" "/var/backups/onoffcpa.icrm.co.kr-edge.${STAMP}.conf" 2>/dev/null || true

HTTP_ONLY="/etc/nginx/sites-available/onoffcpa.icrm.co.kr-edge-http.conf"
cat >"$HTTP_ONLY" <<'NGX'
server {
    listen 80;
    listen [::]:80;
    server_name onoffcpa.icrm.co.kr;

    location ^~ /.well-known/acme-challenge/ {
        root /var/www/onoffcpa-edge/acme;
        default_type "text/plain";
        try_files $uri =404;
    }

    location / {
        return 503 'onoffcpa edge TLS pending';
        add_header Content-Type text/plain;
    }
}
NGX

ln -sf "$HTTP_ONLY" "$ENABLED"
nginx -t
systemctl reload nginx

if [[ ! -f /etc/letsencrypt/live/onoffcpa.icrm.co.kr/fullchain.pem ]]; then
  certbot certonly --webroot -w "$ACME" -d onoffcpa.icrm.co.kr \
    --agree-tos --register-unsafely-without-email --non-interactive
fi

ln -sf "$EDGE" "$ENABLED"
nginx -t
systemctl reload nginx

echo "ONOFFCPA_EDGE_ENABLE: OK"
curl -fsS -m 15 -o /dev/null -w 'web100=%{http_code}\n' https://127.0.0.1/web100/ -H 'Host: onoffcpa.icrm.co.kr' --insecure || true