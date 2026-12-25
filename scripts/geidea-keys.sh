#!/usr/bin/env bash
# Saves the Geidea (Egypt) keys on the server after checking them with Geidea.
# The check opens a payment page for 1 EGP that nobody pays: nothing is charged.
# What you type is not shown, printed or sent anywhere but to Geidea.
set -euo pipefail
cd "${1:-/home/hagzz/hagzz/infra}"

if docker info >/dev/null 2>&1; then dk() { docker "$@"; }; else dk() { sudo -n docker "$@"; }; fi
# Whether the api container is going to be given the keys. Prints no value.
passed() {
  dk compose config --format json | python3 -c '
import json, sys
env = json.load(sys.stdin)["services"]["api"].get("environment") or {}
sys.exit(0 if env.get("GEIDEA_PUBLIC_KEY") and env.get("GEIDEA_API_PASSWORD") else 1)'
}

files=$(grep -ls '^CHATAMAN_ACCESS_TOKEN=' .env .env.* *.env ../.env 2>/dev/null | grep -v example || true)
if [ "$(printf '%s' "$files" | grep -c .)" != 1 ]; then
  echo "Expected one settings file, found: ${files:-none}. Nothing was changed."; exit 1
fi
echo "Settings file: $files"
read -rsp "Geidea Merchant Public Key (hidden): " key </dev/tty; echo
read -rsp "Geidea API Password (hidden): " password </dev/tty; echo

KEY="$key" PASSWORD="$password" FILE="$files" python3 - <<'PY'
import base64, datetime, hashlib, hmac, json, os, re, shutil, sys, urllib.error, urllib.request, uuid
key, password, path = (os.environ[n].strip() for n in ('KEY', 'PASSWORD', 'FILE'))
if not all(re.fullmatch(r'[A-Za-z0-9-]{20,80}', v) for v in (key, password)):
    sys.exit('Those do not look like Geidea keys. Nothing was changed.')
now = datetime.datetime.now(datetime.timezone.utc).strftime('%m/%d/%Y %I:%M:%S %p')
reference = 'key-check-' + uuid.uuid4().hex[:12]
base = os.environ.get('GEIDEA_BASE_URL', 'https://api.merchant.geidea.net')
signature = base64.b64encode(hmac.new(password.encode(), f'{key}1.00EGP{reference}{now}'.encode(), hashlib.sha256).digest()).decode()
request = urllib.request.Request(base + '/payment-intent/api/v2/direct/session', method='POST',
    headers={'Content-Type': 'application/json', 'Accept': 'application/json',
             'Authorization': 'Basic ' + base64.b64encode(f'{key}:{password}'.encode()).decode()},
    data=json.dumps({'amount': 1.0, 'currency': 'EGP', 'timestamp': now, 'merchantReferenceId': reference, 'signature': signature,
                     'paymentOperation': 'Pay', 'language': 'ar', 'callbackUrl': 'https://api.hagzz.el7lm.com/api/geidea/callback'}).encode())
try:
    body = json.load(urllib.request.urlopen(request, timeout=30))
except urllib.error.HTTPError as error:
    sys.exit(f'Geidea refused the keys (status {error.code}). Nothing was changed.')
except OSError as error:
    sys.exit(f'Geidea could not be reached ({error}). Nothing was changed.')
if not (body.get('session') or {}).get('id'):
    sys.exit(f"Geidea refused the keys: {body.get('detailedResponseMessage') or body.get('responseMessage')}. Nothing was changed.")
print('Geidea accepted the keys.')
lines = [l for l in open(path).read().splitlines() if not re.match(r'GEIDEA_(PUBLIC_KEY|API_PASSWORD)=', l)]
shutil.copy2(path, path + '.before-geidea')
with open(path, 'w') as file:
    file.write('\n'.join(lines + [f'GEIDEA_PUBLIC_KEY={key}', f'GEIDEA_API_PASSWORD={password}']) + '\n')
PY

override=docker-compose.override.yml
if ! passed && ! ls docker-compose.override.y*ml compose.override.y*ml >/dev/null 2>&1; then
  # The compose file names each setting it passes on, so name these two too.
  printf 'services:\n  api:\n    environment:\n      GEIDEA_PUBLIC_KEY: ${GEIDEA_PUBLIC_KEY}\n      GEIDEA_API_PASSWORD: ${GEIDEA_API_PASSWORD}\n' > "$override"
  passed || rm -f "$override"
fi
if ! passed; then
  mv "$files.before-geidea" "$files"
  echo "The api service does not read $files, so the keys were removed again. Send this line to Claude."; exit 1
fi
rm -f "$files.before-geidea"
echo "Saved. Now update the server."
