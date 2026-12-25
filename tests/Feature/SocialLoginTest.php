<?php

namespace Tests\Feature;

use App\Models\UserIdentity;
use Firebase\JWT\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class SocialLoginTest extends TestCase
{
    private \OpenSSLAsymmetricKey $key;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'jwt.secret' => str_repeat('test-secret-', 4), 'services.social.google.client_ids' => ['ios-client', 'web-client']]);
        DB::purge('sqlite');
        Schema::create('countries', function (Blueprint $t) { $t->id(); $t->text('name'); });
        Schema::create('sports', function (Blueprint $t) { $t->id(); $t->text('name'); $t->string('icon')->nullable(); });
        Schema::create('user_sport', function (Blueprint $t) { $t->id(); $t->integer('user_id'); $t->integer('sport_id'); $t->string('level')->nullable(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('phone'); $t->string('otp')->nullable(); $t->boolean('is_verify')->default(false); $t->string('image')->nullable(); $t->string('language')->nullable(); $t->integer('country_id')->nullable(); $t->string('fcm_token')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_12_25_000000_create_user_identities_table.php'))->up();
        DB::table('countries')->insert(['id' => 1, 'name' => 'Egypt']);
        DB::table('users')->insert(['id' => 1, 'name' => 'Omar', 'phone' => '01000000001', 'otp' => '54321', 'language' => 'ar', 'country_id' => 1]);

        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details($this->key)['rsa'];
        Http::fake(['*' => Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'use' => 'sig',
            'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])]]])]);
    }

    public function test_first_sign_in_links_the_phone_account_and_the_next_one_is_direct(): void
    {
        $first = $this->google()->assertOk()->assertJsonPath('data.needs_phone', true)->assertJsonPath('data.name', 'Omar G');
        $this->assertNull($first->json('data.token'));
        $this->verify($first->json('data.link_token'))->assertOk();
        $this->assertSame(1, UserIdentity::sole()->user_id);

        $token = $this->google()->assertOk()->assertJsonPath('data.user.id', 1)->json('data.token');
        $this->assertEquals(1, JWTAuth::setToken($token)->getPayload()->get('sub'));
    }

    public function test_apple_needs_the_nonce_of_the_same_device(): void
    {
        $claims = ['iss' => 'https://appleid.apple.com', 'aud' => 'com.unlimited.hagzz', 'nonce' => hash('sha256', 'raw')];
        $this->social('apple', $claims, 'raw')->assertOk()->assertJsonPath('data.needs_phone', true);
        $this->social('apple', $claims, 'other')->assertStatus(401);
        $this->social('apple', $claims)->assertStatus(401);
    }

    public function test_tokens_that_cannot_be_trusted_are_refused(): void
    {
        $this->google(['aud' => 'another-app'])->assertStatus(401);
        $this->google(['iss' => 'https://evil.example'])->assertStatus(401);
        $this->google(['exp' => time() - 10])->assertStatus(401);
        $this->postJson('/api/social-login', ['provider' => 'google', 'id_token' => 'nonsense'])->assertStatus(401);
        $this->postJson('/api/social-login', ['provider' => 'facebook', 'id_token' => 'x'])->assertStatus(400);

        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->google()->assertStatus(401);
        $this->assertSame(0, UserIdentity::count());
    }

    public function test_google_is_off_until_a_client_id_is_set(): void
    {
        config(['services.social.google.client_ids' => []]);
        $this->google()->assertStatus(401);
    }

    public function test_a_wrong_code_or_late_link_token_links_nothing(): void
    {
        $link = $this->google()->json('data.link_token');
        $this->verify($link, '99999')->assertStatus(400);
        $this->assertSame(0, UserIdentity::count());

        $this->travel(2)->hours();
        $this->verify($link)->assertOk();
        $this->assertSame(0, UserIdentity::count());
    }

    public function test_a_broken_link_token_does_not_block_the_phone_sign_in(): void
    {
        $this->assertNotEmpty($this->verify('garbage')->assertOk()->json('data.token'));
        $this->assertSame(0, UserIdentity::count());
    }

    private function google(array $claims = [])
    {
        return $this->social('google', $claims + ['iss' => 'https://accounts.google.com', 'aud' => 'ios-client', 'name' => 'Omar G']);
    }

    private function social(string $provider, array $claims, ?string $nonce = null)
    {
        $token = JWT::encode($claims + ['sub' => 'account-1', 'email' => 'o@example.test', 'iat' => time() - 60, 'exp' => time() + 600], $this->key, 'RS256', 'k1');

        return $this->postJson('/api/social-login', ['provider' => $provider, 'id_token' => $token, 'nonce' => $nonce], ['lang' => 'ar']);
    }

    private function verify(?string $link, string $otp = '54321')
    {
        return $this->postJson('/api/verify-otp', ['phone_number' => '01000000001', 'country_code' => '+20', 'otp' => $otp, 'link_token' => $link]);
    }
}
