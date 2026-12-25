#!/usr/bin/env bash
# Two hidden trainings to try real payments with: 5 EGP in Egypt, 1 QAR in Qatar.
# Usage: test-trainings.sh <last digits of your phone> [off]
# They are inactive, so no list or search shows them. They only appear under
# "Saved" for your account and the other accounts used by the app's testers.
set -euo pipefail
cd "${INFRA:-/home/hagzz/hagzz/infra}"
if docker info >/dev/null 2>&1; then dk() { docker "$@"; }; else dk() { sudo -n docker "$@"; }; fi

dk compose exec -T -w /var/www/html -e DIGITS="${1:-}" -e MODE="${2:-on}" api php -r '
require "vendor/autoload.php"; $app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
$digits = getenv("DIGITS");
if (! preg_match("/^[0-9]{4,}$/", $digits)) { exit("Write at least the last 4 digits of your phone. Nothing was changed.\n"); }
$mine = DB::table("users")->where("phone", "like", "%".$digits)->pluck("id");
if ($mine->count() > 1) { exit("More than one account ends with these digits. Write the whole number without the country code. Nothing was changed.\n"); }
$users = $mine->merge(DB::table("user_identities")->pluck("user_id"));
// Courts can only be booked in the test version of the app so far.
if (Schema::hasTable("venue_customers")) { $users = $users->merge(DB::table("venue_customers")->whereNotNull("user_id")->pluck("user_id")); }
// The other accounts used on the same phones.
$phones = DB::table("users")->whereIn("id", $users)->whereNotNull("fcm_token")->where("fcm_token", "<>", "")->pluck("fcm_token");
$users = $users->merge(DB::table("users")->whereIn("fcm_token", $phones)->pluck("id"))->unique()->values();
if ($users->isEmpty()) { exit("No account was found. Nothing was changed.\n"); }

// Starts from an existing row, so every column the table has is filled.
$copy = function (string $table, $from, array $values) {
    $row = (array) $from; unset($row["id"]);
    return DB::table($table)->insertGetId($values + ["created_at" => now(), "updated_at" => now()] + $row);
};
$name = fn ($ar, $en) => json_encode(["ar" => $ar, "en" => $en], JSON_UNESCAPED_UNICODE);
DB::transaction(function () use ($copy, $name, $users) {
    $email = "payment-test@hagzz.invalid";
    $ids = DB::table("trainings")->where("academy_id", DB::table("academies")->where("email", $email)->value("id") ?? 0)->pluck("id");
    if (getenv("MODE") === "off") {
        DB::table("favorites")->whereIn("training_id", $ids)->delete();
        echo "Removed from Saved.\n"; return;
    }
    if ($ids->isEmpty()) {
        $model = DB::table("trainings")->where("active", 1)->orderByDesc("id")->first();
        $place = fn ($country) => DB::table("addresses")->where("country_id", $country)->orderBy("id")->value("id")
            ?? throw new RuntimeException("No address in country $country");
        // Its own academy: no real partner is told or paid for a test booking.
        $empty = array_fill_keys(["trade_license_number", "tax_number", "national_id_number", "owner_name", "facebook", "instagram", "linkedin", "website", "image", "logo",
            "bank_name", "beneficiary_name", "bank_account_number", "contract_link", "referral_code", "branch_to", "remember_token", "address", "name", "first_name", "last_name"], null);
        $owner = DB::table("academies")->find($model->academy_id);
        $academy = $copy("academies", $owner, ["email" => $email, "phone" => "0000000001", "password" => bcrypt(Illuminate\Support\Str::random(40)),
            "status" => "inactive", "percentage" => 100, "commercial_name" => $name("تجربة الدفع", "Payment test")]
            + (property_exists($owner, "app_name") ? ["app_name" => $name("تجربة الدفع", "Payment test")] : [])
            + array_intersect_key($empty, (array) $owner));
        $coach = $copy("coaches", DB::table("coaches")->find($model->coach_id), ["academy_id" => $academy, "active" => 0, "phone" => "0000000001",
            "name" => $name("تجربة", "Test"), "description" => $name("تجربة", "Test"), "image" => null]);
        foreach ([[1, 5, "تجربة دفع مصر", "Egypt payment test"], [4, 1, "تجربة دفع قطر", "Qatar payment test"]] as [$country, $price, $ar, $en]) {
            $ids[] = $training = $copy("trainings", $model, ["name" => $name($ar, $en), "description" => $name("للتجربة فقط", "For testing only"), "price" => $price,
                "discount_price" => 0, "max_players" => 1000, "active" => 0, "academy_id" => $academy, "coach_id" => $coach, "address_id" => $place($country)]);
            $class = DB::table("t_classes")->orderByDesc("id")->first();
            if ($class) { $copy("t_classes", $class, ["training_id" => $training, "date" => now()->addDays(7)->toDateString()]); }
        }
    }
    foreach ($users as $user) {
        foreach ($ids as $id) { DB::table("favorites")->updateOrInsert(["user_id" => $user, "training_id" => $id], ["created_at" => now(), "updated_at" => now()]); }
    }
    foreach (App\Models\Training::with("address")->whereIn("id", $ids)->get() as $t) {
        $currency = App\Support\Market::trainingCurrency($t);
        echo "Training {$t->id}: {$t->price} $currency, ", App\Support\Market::paymentMethod($currency), "\n";
    }
    $signIn = DB::table("user_identities")->pluck("provider", "user_id");
    echo "Last used accounts (YES = the trainings are in its Saved):\n";
    foreach (DB::table("users")->orderByRaw("id in (".$users->implode(",").") desc")->orderByDesc("updated_at")->limit(10)->get() as $u) {
        echo $users->contains($u->id) ? " YES" : " no ", " | phone ...", substr((string) $u->phone, -4), " | ", $signIn[$u->id] ?? "code", " | country {$u->country_id} | {$u->updated_at}\n";
    }
    echo "Ready\n";
});' </dev/null
