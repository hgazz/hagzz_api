#!/usr/bin/env bash
# Shows why the WhatsApp code did not arrive. Only reads; sends nothing.
# Long numbers are masked and no key is printed, so the output can be shared.
set -uo pipefail
cd "${1:-/home/hagzz/hagzz/infra}" || exit 1
if docker info >/dev/null 2>&1; then dk() { docker "$@"; }; else dk() { sudo -n docker "$@"; }; fi
api() { dk compose exec -T -w /var/www/html api "$@" </dev/null; }

echo "== Settings"
api php -r '
require "vendor/autoload.php"; $app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$c = config("services.chataman");
echo "token: ", trim((string) $c["token"]) === "" ? "MISSING" : "set (".strlen(trim($c["token"]))." characters)", "\n";
echo "address: {$c["base_url"]}\nheader: {$c["token_header"]} {$c["token_prefix"]}\ntemplate: {$c["otp_template_name"]} ({$c["otp_template_language"]})\n";
$h = curl_init($c["base_url"]); curl_setopt_array($h, [CURLOPT_NOBODY => 1, CURLOPT_TIMEOUT => 10]); curl_exec($h);
echo "connection: ", curl_error($h) ?: "ok (".curl_getinfo($h, CURLINFO_RESPONSE_CODE).")", "\n";'

echo "== Last attempts"
{ api sh -c 'cat storage/logs/*.log 2>/dev/null'; dk compose logs --no-color --since 24h api 2>&1; } |
  grep -E "OTP|Chataman" | tail -8 | sed -E 's/[0-9]{5,}/#####/g' | cut -c1-600
