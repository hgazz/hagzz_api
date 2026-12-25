#!/usr/bin/env bash
# Finds where the WhatsApp code gets lost: did the app's request arrive, and
# what does Chataman answer? Sends ONE test message to the number you type.
# Changes nothing. Long numbers are masked and the key is never printed.
set -uo pipefail
cd "${1:-/home/hagzz/hagzz/infra}" || exit 1
if docker info >/dev/null 2>&1; then dk() { docker "$@"; }; else dk() { sudo -n docker "$@"; }; fi
mask() { sed -E 's/[0-9]{5,}/#####/g' | cut -c1-900; }

read -rp "WhatsApp number with country code (like +2010...): " phone </dev/tty
[[ $phone =~ ^\+[0-9]{8,15}$ ]] || { echo "Write it as + then digits only."; exit 1; }

dk compose exec -T -w /var/www/html -e TEST_PHONE="$phone" api php -r '
require "vendor/autoload.php"; $app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo "== Log: ", config("logging.default"), ", level ", config("logging.channels.single.level"), "\n";
echo "== Last accounts that changed (server time ", now(), ")\n";
foreach (App\Models\User::orderByDesc("updated_at")->limit(4)->get() as $u) {
    echo $u->updated_at, " | country ", $u->country_code, " | phone ", substr($u->phone, 0, 3), "... ", strlen($u->phone), " digits",
        str_ends_with(getenv("TEST_PHONE"), ltrim($u->phone, "0+")) ? " | THIS NUMBER" : "", "\n";
}
echo "== Test message\n";
Illuminate\Support\Facades\Event::listen(Illuminate\Http\Client\Events\ResponseReceived::class,
    fn ($e) => print("Chataman answered ".$e->response->status().": ".$e->response->body()."\n"));
try {
    app(App\Services\Chataman\ChatamanService::class)->sendOtp(getenv("TEST_PHONE"), "00000", "ar");
    echo "RESULT: accepted\n";
} catch (Throwable $e) {
    echo "RESULT: failed, ", class_basename($e), "\n";
    if (! str_contains($e->getMessage(), "request failed with status")) echo $e->getMessage(), "\n";
}' </dev/null 2>&1 | mask
