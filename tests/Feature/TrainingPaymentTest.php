<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TrainingPaymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'services.s3.url' => 'https://media.example.test']);
        DB::purge('sqlite');
        Http::fake();
        $tables = [
            'countries' => ['name'], 'cities' => ['name', 'country_id'], 'areas' => ['name', 'city_id'],
            'addresses' => ['address', 'academy_id', 'city_id', 'area_id', 'country_id', 'longitude', 'latitude', 'active'],
            'academies' => ['commercial_name', 'logo', 'phone', 'percentage', 'status'], 'sports' => ['name', 'icon', 'status'],
            'academy_sport' => ['academy_id', 'sport_id'], 'coaches' => ['name', 'image', 'gender'],
            'follows' => ['user_id', 'followable_type', 'followable_id'], 'favorites' => ['user_id', 'training_id'],
            'users' => ['name', 'phone', 'image', 'country_id', 'fcm_token', 'language'],
            'trainings' => ['name', 'description', 'price', 'discount_price', 'max_players', 'level', 'gender', 'age_group', 'address_id', 'coach_id', 'academy_id', 'sport_id', 'active', 'classes_days', 'classes_number', 'start_time', 'end_time'],
            't_classes' => ['training_id', 'date', 'start_time'],
            'joins' => ['user_id', 'training_id', 'invoice_id', 'price', 'net_amount'],
            'invoices' => ['user_id', 'training_id', 'order_number', 'status', 'amount', 'paid_amount', 'net_amount', 'payment_status', 'payment_order_id', 'payment_method', 'user_type', 'is_canceled'],
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $t) use ($columns) {
                $t->id();
                foreach ($columns as $column) { $t->text($column)->nullable(); }
                $t->timestamps();
            });
        }
        (require database_path('migrations/2026_12_25_000001_create_training_payments_table.php'))->up();
        DB::table('countries')->insert([['id' => 1, 'name' => '{"en":"Egypt"}'], ['id' => 4, 'name' => '{"en":"Qatar"}']]);
        DB::table('academies')->insert(['id' => 1, 'commercial_name' => '{"en":"Arena"}', 'percentage' => 10]);
        DB::table('users')->insert(['id' => 1, 'name' => 'Omar', 'phone' => '0100', 'country_id' => 1]);
        foreach ([1 => 1, 2 => 4] as $id => $country) {
            DB::table('addresses')->insert(['id' => $id, 'address' => '{"en":"Street"}', 'academy_id' => 1, 'country_id' => $country]);
            DB::table('trainings')->insert(['id' => $id, 'name' => '{"en":"Swim"}', 'price' => 1500, 'discount_price' => 300, 'max_players' => 5, 'academy_id' => 1, 'address_id' => $id, 'active' => 1]);
        }
    }

    public function test_each_training_shows_the_currency_and_payment_of_its_country(): void
    {
        $this->getJson('/api/trainingDetails/1')->assertOk()
            ->assertJsonPath('data.training.currency', 'EGP')->assertJsonPath('data.training.payment_method', 'at_academy');
        $this->getJson('/api/trainingDetails/2')->assertOk()
            ->assertJsonPath('data.training.currency', 'QAR')->assertJsonPath('data.training.payment_method', 'online');
    }

    public function test_an_egyptian_price_is_never_charged_in_riyals(): void
    {
        $this->signedIn()->postJson('/api/payment', ['training_id' => 1])->assertStatus(400)->assertJsonStructure(['errors' => ['price']]);
    }

    public function test_joining_in_egypt_is_unpaid_and_outside_the_settlement(): void
    {
        // Even an app that claims it was paid, or sends its own price.
        $this->signedIn()->postJson('/api/addJoin', ['training_id' => 1, 'price' => 1, 'payment_status' => 'Paid', 'payment_order_id' => 'x'])->assertOk();
        $invoice = DB::table('invoices')->sole();
        $this->assertEquals([1200, 0, 1080], [$invoice->amount, $invoice->paid_amount, $invoice->net_amount]);
        $this->assertSame(['pending', 'Pending', 'offline'], [$invoice->status, $invoice->payment_status, $invoice->user_type]);
        $this->assertEquals(1200, DB::table('joins')->value('price'));
    }

    public function test_joining_in_qatar_needs_a_payment(): void
    {
        $this->signedIn()->postJson('/api/addJoin', ['training_id' => 2, 'payment_status' => 'Pending'])->assertStatus(400);
        $this->assertSame(0, DB::table('joins')->count());
        $this->signedIn()->postJson('/api/addJoin', ['training_id' => 2, 'payment_status' => 'Paid', 'payment_order_id' => 'sc-1', 'invoice_id' => 'sc-1'])->assertOk();
        $this->assertSame(['paid', 'online', 'sc-1'], array_values((array) DB::table('invoices')->select('status', 'user_type', 'payment_order_id')->first()));
    }

    public function test_geidea_books_the_training_only_after_it_confirms_the_payment(): void
    {
        $orders = [];
        $this->geidea($orders);
        $this->getJson('/api/trainingDetails/1')->assertJsonPath('data.training.payment_method', 'geidea');
        // The app can no longer say by itself that it was paid.
        $this->signedIn()->postJson('/api/addJoin', ['training_id' => 1, 'payment_status' => 'Paid', 'payment_order_id' => 'x'])->assertStatus(400);

        $started = $this->signedIn()->postJson('/api/training-payments', ['training_id' => 1])->assertOk();
        $reference = $started->json('data.reference');
        $this->assertSame('https://www.merchant.geidea.net/hpp/checkout/?session-1', $started->json('data.url'));
        Http::assertSent(function ($request) use ($reference) {
            if (! str_ends_with($request->url(), '/direct/session')) { return false; }
            $signed = 'public'.'1200.00'.'EGP'.$reference.$request['timestamp'];

            return $request['signature'] === base64_encode(hash_hmac('sha256', $signed, 'secret', true))
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('public:secret'))
                && $request['amount'] == 1200 && str_starts_with($request['callbackUrl'], 'https://');
        });

        $paid = ['orderId' => 'g-1', 'merchantReferenceId' => $reference, 'status' => 'Success', 'detailedStatus' => 'Paid', 'amount' => 1200.0, 'currency' => 'EGP'];
        $wrong = [[], ['status' => 'Failed'] + $paid, ['amount' => 1.0] + $paid, ['currency' => 'USD'] + $paid, ['merchantReferenceId' => 'other'] + $paid];
        foreach ($wrong as $order) {
            $orders = [$order];
            $this->postJson('/api/geidea/callback', ['order' => $paid])->assertNoContent();
            $this->signedIn()->postJson("/api/training-payments/$reference/confirm")->assertOk()->assertJsonPath('data.status', 'pending');
        }
        $this->assertSame(0, DB::table('joins')->count());

        $orders = [['status' => 'Failed'] + $paid, $paid];
        $this->postJson('/api/geidea/callback', ['order' => ['merchantReferenceId' => $reference]])->assertNoContent();
        $this->signedIn()->postJson("/api/training-payments/$reference/confirm")->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame(1, DB::table('joins')->count());
        $invoice = DB::table('invoices')->sole();
        $this->assertSame(['paid', 'online', 'g-1'], [$invoice->status, $invoice->user_type, $invoice->payment_order_id]);
        $this->assertEquals([1200, 1080], [$invoice->amount, $invoice->net_amount]);
    }

    public function test_a_payment_made_earlier_is_found_instead_of_charging_again(): void
    {
        $orders = [];
        $this->geidea($orders);
        $reference = $this->signedIn()->postJson('/api/training-payments', ['training_id' => 1])->json('data.reference');
        $orders = [['orderId' => 'g-1', 'merchantReferenceId' => $reference, 'status' => 'Success', 'detailedStatus' => 'Paid', 'amount' => 1200, 'currency' => 'EGP']];
        $this->signedIn()->postJson('/api/training-payments', ['training_id' => 1])->assertStatus(400);
        $this->assertSame(1, DB::table('joins')->count());
    }

    public function test_only_the_payer_can_check_a_payment_and_qatar_does_not_use_geidea(): void
    {
        $orders = [];
        $this->geidea($orders);
        $reference = $this->signedIn()->postJson('/api/training-payments', ['training_id' => 1])->json('data.reference');
        DB::table('users')->insert(['id' => 2, 'name' => 'Sara', 'phone' => '0200']);
        $this->actingAs(User::find(2), 'api')->postJson("/api/training-payments/$reference/confirm")->assertStatus(404);
        $this->signedIn()->postJson('/api/training-payments', ['training_id' => 2])->assertStatus(400);
    }

    public function test_qatar_payment_is_refused_clearly_until_the_server_has_its_keys(): void
    {
        config(['services.skipcash.key_id' => null, 'services.skipcash.secret' => null]);
        $this->signedIn()->postJson('/api/payment', ['training_id' => 2])->assertStatus(400)->assertJsonStructure(['errors' => ['price']]);
    }

    public function test_no_secret_or_database_copy_is_kept_in_the_code(): void
    {
        $this->assertSame([], glob(public_path('*.sql')));
        $this->assertDoesNotMatchRegularExpression("/env\('[A-Z_]*(PASSWORD|SECRET|TOKEN|KEY|KEY_ID)', *'[^']+'/", file_get_contents(config_path('services.php')));
    }

    private function geidea(array &$orders): void
    {
        config(['services.geidea.public_key' => 'public', 'services.geidea.api_password' => 'secret']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            '*/direct/session' => Http::response(['session' => ['id' => 'session-1']]),
            '*/direct/order*' => function () use (&$orders) { return Http::response(['orders' => $orders]); },
            '*' => Http::response([]),
        ]);
    }

    private function signedIn(): static
    {
        return $this->actingAs(User::find(1), 'api');
    }
}
