#!/usr/bin/env bash
# Saves payment keys in the server's settings file. Usage: keys.sh geidea|skipcash|keep-skipcash
#   geidea, skipcash: asks for the keys and saves them once the company accepts them.
#   keep-skipcash:    moves the SkipCash keys of the running version out of its code.
# The check opens a payment that nobody pays: nothing is charged.
# No key is shown or printed, or sent anywhere but to its own company.
set -euo pipefail
mode="$1"
cd "${2:-/home/hagzz/hagzz/infra}"

if docker info >/dev/null 2>&1; then dk() { docker "$@"; }; else dk() { sudo -n docker "$@"; }; fi
case "$mode" in
  geidea) names=(GEIDEA_PUBLIC_KEY GEIDEA_API_PASSWORD) ;;
  skipcash | keep-skipcash) names=(SKIPCASH_KEY_ID SKIPCASH_SECRET) ;;
  *) echo "Usage: keys.sh geidea|skipcash|keep-skipcash"; exit 1 ;;
esac
# Whether the api container is going to be given the keys. Prints no value.
passed() {
  dk compose config --format json </dev/null | python3 -c '
import json, sys
env = json.load(sys.stdin)["services"]["api"].get("environment") or {}
sys.exit(0 if all(env.get(n) for n in sys.argv[1:]) else 1)' "${names[@]}"
}
if [ "$mode" = keep-skipcash ] && passed; then echo "SkipCash keys are already saved."; exit 0; fi

file=$(grep -ls '^CHATAMAN_ACCESS_TOKEN=' .env .env.* *.env ../.env 2>/dev/null | grep -vE 'example|before-keys' || true)
if [ "$(printf '%s' "$file" | grep -c .)" != 1 ]; then
  echo "Expected one settings file, found: ${file:-none}. Nothing was changed."; exit 1
fi

if [ "$mode" = keep-skipcash ]; then
  code=$(dk compose exec -T -w /var/www/html api cat app/Services/Payment/PaymentService.php </dev/null)
  first=$(sed -nE "s/.*'KeyId' => \"([^\"]+)\".*/\1/p" <<<"$code")
  second=$(sed -nE 's/.*\$secretkey = "([^"]+)".*/\1/p' <<<"$code")
  [ -n "$first" ] && [ -n "$second" ] || { echo "No SkipCash keys in the running version. Nothing was changed."; exit 1; }
elif [ "$mode" = geidea ]; then
  read -rsp "Geidea Merchant Public Key (hidden): " first </dev/tty; echo
  read -rsp "Geidea API Password (hidden): " second </dev/tty; echo
else
  read -rsp "SkipCash Key ID (hidden): " first </dev/tty; echo
  read -rsp "SkipCash Secret Key (hidden): " second </dev/tty; echo
fi

MODE="$mode" FIRST="$first" SECOND="$second" FILE="$file" NAMES="${names[*]}" python3 - <<'PY'
import base64, datetime, hashlib, hmac, json, os, re, shutil, sys, urllib.error, urllib.request, uuid
mode, first, second, path = (os.environ[n].strip() for n in ('MODE', 'FIRST', 'SECOND', 'FILE'))
names = os.environ['NAMES'].split()
# The netcup console can paste a text twice, damage the second copy or turn on
# capitals. Geidea keys have a fixed shape, so the first copy is recognised.
if mode == 'geidea':
    first, second = (re.sub(r'^([0-9A-Fa-f]{8}(?:-[0-9A-Fa-f]{4}){3}-[0-9A-Fa-f]{12}).*$', lambda m: m[1].lower(), v) for v in (first, second))
if not all(re.fullmatch(r'[A-Za-z0-9+/=_.-]{20,2000}', v) for v in (first, second)):
    sys.exit('Those do not look like the right keys. Nothing was changed.')

def sign(text):
    return base64.b64encode(hmac.new(second.encode(), text.encode(), hashlib.sha256).digest()).decode()

def ask(company, url, authorization, data):
    request = urllib.request.Request(url, method='POST', data=json.dumps(data).encode(),
        headers={'Content-Type': 'application/json', 'Accept': 'application/json', 'Authorization': authorization})
    try:
        return json.load(urllib.request.urlopen(request, timeout=30))
    except urllib.error.HTTPError as error:
        sys.exit(f'{company} refused the keys (status {error.code}). Nothing was changed.')
    except (OSError, ValueError) as error:
        sys.exit(f'{company} could not be asked ({error}). Nothing was changed.')

if mode == 'geidea':
    now = datetime.datetime.now(datetime.timezone.utc).strftime('%m/%d/%Y %I:%M:%S %p')
    reference = 'key-check-' + uuid.uuid4().hex[:12]
    body = ask('Geidea', os.environ.get('GEIDEA_BASE_URL', 'https://api.merchant.geidea.net') + '/payment-intent/api/v2/direct/session',
        'Basic ' + base64.b64encode(f'{first}:{second}'.encode()).decode(),
        {'amount': 1.0, 'currency': 'EGP', 'timestamp': now, 'merchantReferenceId': reference, 'signature': sign(f'{first}1.00EGP{reference}{now}'),
         'paymentOperation': 'Pay', 'language': 'ar', 'callbackUrl': 'https://api.hagzz.el7lm.com/api/geidea/callback'})
    if not (body.get('session') or {}).get('id'):
        sys.exit(f"Geidea refused the keys: {body.get('detailedResponseMessage') or body.get('responseMessage')}. Nothing was changed.")
elif mode == 'skipcash':
    data = {'Uid': str(uuid.uuid4()), 'KeyId': first, 'Amount': '1', 'FirstName': 'Key', 'LastName': 'Check',
            'Phone': '+97400000000', 'Email': 'check@hagzz.com', 'TransactionId': '005'}
    body = ask('SkipCash', os.environ.get('SKIPCASH_BASE_URL', 'https://api.skipcash.app') + '/api/v1/payments',
        sign(','.join(f'{k}={v}' for k, v in data.items())), data)
    if not (body.get('resultObj') or {}).get('payUrl'):
        sys.exit(f"SkipCash refused the keys: {body.get('errorMessage')}. Nothing was changed.")

lines = [l for l in open(path).read().splitlines() if l.split('=')[0] not in names]
shutil.copy2(path, path + '.before-keys')
with open(path, 'w') as file:
    file.write('\n'.join(lines + [f'{n}={v}' for n, v in zip(names, (first, second))]) + '\n')
PY

# When the compose file names each setting it passes on, name these too.
override=docker-compose.override.yml
others=$(ls docker-compose.override.y*ml compose.override.y*ml 2>/dev/null | grep -vx "$override" || true)
ours='^(services:|  api:|    environment:|      (GEIDEA_PUBLIC_KEY|GEIDEA_API_PASSWORD|SKIPCASH_KEY_ID|SKIPCASH_SECRET): \$\{[A-Z_]+(:-)?\})$'
if ! passed && [ -z "$others" ] && { [ ! -e "$override" ] || ! grep -qvE "$ours" "$override"; }; then
  {
    printf 'services:\n  api:\n    environment:\n'
    for name in GEIDEA_PUBLIC_KEY GEIDEA_API_PASSWORD SKIPCASH_KEY_ID SKIPCASH_SECRET; do
      printf '      %s: ${%s:-}\n' "$name" "$name"
    done
  } > "$override"
fi
if ! passed; then
  mv "$file.before-keys" "$file"
  echo "The api service does not read $file, so the keys were removed again. Send this line to Claude."; exit 1
fi
rm -f "$file.before-keys"
echo "Saved. Now update the server."
