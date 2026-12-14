# Upload partner landing hotfix (c/index.php + link.php) via iCRM VPS + lftp.
# Requires: $env:USERPROFILE\.config\onoffmarketing\ftp.env
#           $env:USERPROFILE\.ssh\onoff_server_ed25519
$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent (Split-Path -Parent $MyInvocation.MyCommand.Path)
$FtpEnv = if ($env:WEB100_CPA_FTP_ENV) { $env:WEB100_CPA_FTP_ENV } else { Join-Path $env:USERPROFILE '.config\onoffmarketing\ftp.env' }
$SshKey = Join-Path $env:USERPROFILE '.ssh\onoff_server_ed25519'
$Vps = 'root@115.68.230.52'
$Stamp = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ')
$Payload = Join-Path $env:TEMP "partner-landing-$Stamp"

if (-not (Test-Path $FtpEnv)) {
  throw "Missing FTP env: $FtpEnv (FTP_SERVER, FTP_USERNAME, FTP_PASSWORD)"
}
if (-not (Test-Path $SshKey)) { throw "SSH key not found: $SshKey" }

$files = @(
  'c/index.php',
  'plugin/linkconnect/inc/link.php',
  'plugin/linkconnect/partner/api/links.php'
)
foreach ($rel in $files) {
  $src = Join-Path $Root $rel
  if (-not (Test-Path $src)) { throw "Missing $src" }
}

New-Item -ItemType Directory -Force -Path $Payload | Out-Null
foreach ($rel in $files) {
  $dest = Join-Path $Payload $rel
  New-Item -ItemType Directory -Force -Path (Split-Path $dest) | Out-Null
  Copy-Item $src $dest -Force
}

$RemoteDir = "/var/tmp/partner-landing-$Stamp"
$RemoteEnv = "/tmp/partner-landing-ftp-$Stamp.env"
$sshI = @('-i', $SshKey, '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=accept-new')

scp @sshI -r "$Payload\*" "${Vps}:$RemoteDir/"
scp @sshI $FtpEnv "${Vps}:$RemoteEnv"
ssh @sshI $Vps "chmod 600 '$RemoteEnv'"

ssh @sshI $Vps @"
set -euo pipefail
set -a
source '$RemoteEnv'
set +a
REMOTE_ROOT=`${FTP_REMOTE_ROOT:-/public_html}
PORT=`${FTP_PORT:-21}
LOCAL='$RemoteDir'
put_one() {
  rel=`$1
  dir=`$(dirname "`$rel")
  base=`$(basename "`$rel")
  {
    echo 'set ftp:ssl-allow no'
    echo 'set net:timeout 180'
    echo "cd `$REMOTE_ROOT"
    if [[ "`$dir" != "." ]]; then
      echo "mkdir -p -f `$dir"
      echo "cd `$dir"
    fi
    echo "lcd `$LOCAL/`$dir"
    echo "put -O . `$base"
    echo 'bye'
  } | lftp -u "`$FTP_USERNAME","`$FTP_PASSWORD" -p "`$PORT" "`$FTP_SERVER"
}
put_one c/index.php
put_one plugin/linkconnect/inc/link.php
put_one plugin/linkconnect/partner/api/links.php
rm -rf '$RemoteDir' '$RemoteEnv'
echo PARTNER_LANDING_FTP_VIA_VPS_OK
"@

Write-Host 'PARTNER_LANDING_HOTFIX_FTP: OK — verify https://onoffcpa.icrm.co.kr/c/9d87bd4b16 redirects to /web100/'