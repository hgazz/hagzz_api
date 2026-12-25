<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LoginCodeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'services.chataman.token' => 'test', 'services.chataman.base_url' => 'https://chataman.example']);
        DB::purge('sqlite');
        Schema::create('sports', function (Blueprint $t) { $t->id(); $t->text('name'); });
        Schema::create('user_sport', function (Blueprint $t) { $t->id(); $t->integer('user_id'); $t->integer('sport_id'); $t->string('level')->nullable(); });
        DB::statement('PRAGMA foreign_keys = ON');
        Schema::create('cities', function (Blueprint $t) { $t->id(); $t->text('name'); $t->integer('country_id'); });
        Schema::create('areas', function (Blueprint $t) { $t->id(); $t->text('name'); $t->foreignId('city_id')->constrained(); });
        DB::table('cities')->insert([['id' => 3, 'name' => 'Doha', 'country_id' => 4], ['id' => 15, 'name' => 'Cairo', 'country_id' => 1]]);
        DB::table('areas')->insert([['id' => 9, 'name' => 'The Pearl', 'city_id' => 3], ['id' => 12, 'name' => 'Maadi', 'city_id' => 15]]);
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('phone'); $t->string('gender')->nullable(); $t->date('birth_date')->nullable(); $t->integer('country_id')->nullable();
            $t->foreignId('city_id')->nullable()->constrained(); $t->foreignId('area_id')->nullable()->constrained(); $t->string('country_code')->nullable(); $t->boolean('is_verify')->default(false); $t->string('otp')->nullable(); $t->string('language')->nullable(); $t->string('fcm_token')->nullable(); $t->timestamps(); });
        DB::table('users')->insert([['id' => 1, 'name' => 'Owner', 'phone' => '01017799580'], ['id' => 2, 'name' => 'Reviewer', 'phone' => '01070809633']]);
        Http::fake(['*' => Http::response(['statusCode' => 200, 'data' => ['success' => true, 'reached_meta' => true]])]);
    }

    public function test_a_real_number_gets_a_random_code_on_whatsapp(): void
    {
        foreach (['login', 'resendCode'] as $route) {
            $this->postJson("/api/$route", ['phone' => '01017799580', 'country_code' => '+20'])->assertOk();
            $otp = (string) DB::table('users')->where('id', 1)->value('otp');
            Http::assertSent(fn ($request) => $request['phone'] === '+201017799580'
                && $request['template']['components'][0]['parameters'][0]['text'] === $otp);
        }
        Http::assertSentCount(2);
    }

    public function test_the_store_reviewer_number_gets_no_message(): void
    {
        $this->postJson('/api/login', ['phone' => '01070809633', 'country_code' => '+20'])->assertOk();
        $this->assertSame('12345', (string) DB::table('users')->where('id', 2)->value('otp'));
        Http::assertNothingSent();
    }

    public function test_the_store_reviewer_account_is_created_when_it_is_missing(): void
    {
        DB::table('users')->where('id', 2)->delete();
        $this->postJson('/api/login', ['phone' => '1070809633', 'country_code' => '+20'])->assertOk();
        $user = DB::table('users')->where('phone', '1070809633')->first();
        $this->assertSame(['12345', 1, 15, 12, '1995-01-01'], [$user->otp, (int) $user->country_id, (int) $user->city_id, (int) $user->area_id, substr($user->birth_date, 0, 10)]);
        Http::assertNothingSent();
    }
}
