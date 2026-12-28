<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class SessionTokenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('phone'); $t->string('fcm_token')->nullable(); $t->timestamps(); });
        DB::table('users')->insert(['id' => 1, 'name' => 'Player', 'phone' => '1']);
    }

    private function send(string $url, string $token)
    {
        // Each request starts without the user and token of the one before it.
        Auth::forgetGuards();
        foreach (['tymon.jwt', 'tymon.jwt.auth', 'tymon.jwt.manager', 'tymon.jwt.payload.factory', 'tymon.jwt.claim.factory', 'tymon.jwt.validators.payload'] as $name) {
            $this->app->forgetInstance($name);
        }
        JWTAuth::clearResolvedInstances();

        return $this->postJson($url, [], ['Authorization' => "Bearer $token", 'fcm-token' => 'phone']);
    }

    private function token(): string
    {
        return JWTAuth::fromUser(User::find(1));
    }

    public function test_a_token_is_exchanged_once_and_the_new_one_works(): void
    {
        $old = $this->token();
        $new = $this->send('/api/refresh-token', $old)->assertOk()->json('data.token');
        $this->assertNotSame($old, $new);
        $this->send('/api/refresh-token', $old)->assertStatus(401)->assertJsonPath('message', 'revoked');
        $this->send('/api/logout', $new)->assertOk();
        $this->send('/api/logout', $new)->assertStatus(401);
        $this->send('/api/refresh-token', $new)->assertStatus(401);
    }

    public function test_a_session_that_ended_can_be_renewed_for_90_days(): void
    {
        $token = $this->token();
        $this->travel(31)->days();
        $this->send('/api/logout', $token)->assertStatus(401);
        $token = $this->send('/api/refresh-token', $token)->assertOk()->json('data.token');
        $this->travel(60)->days();
        $this->send('/api/refresh-token', $token)->assertStatus(401);
    }

    public function test_a_revoked_token_is_refused_everywhere(): void
    {
        $token = $this->token();
        config(['jwt.revoked' => [hash('sha256', JWTAuth::setToken($token)->getPayload()->get('jti'))]]);
        $this->send('/api/logout', $token)->assertStatus(401);
        $this->send('/api/refresh-token', $token)->assertStatus(401)->assertJsonPath('message', 'revoked');
        // Requests that work without an account do not touch the owner's phone either.
        $this->send('/api/login', $token);
        $this->assertNull(DB::table('users')->value('fcm_token'));
        $this->send('/api/logout', $this->token())->assertOk();
    }

    public function test_a_deleted_account_or_a_false_token_gets_nothing(): void
    {
        $token = $this->token();
        $this->send('/api/refresh-token', 'a.b.c')->assertStatus(401);
        $this->postJson('/api/refresh-token')->assertStatus(401);
        DB::table('users')->delete();
        $this->send('/api/refresh-token', $token)->assertStatus(401)->assertJsonMissingPath('data.token');
    }
}
