<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VenueBooking;
use App\Models\VenueCustomer;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class VenueBookingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'jwt.secret' => str_repeat('test-secret-', 4), 'services.s3.url' => 'https://media.example.test']);
        DB::purge('sqlite');
        $this->createSchema();

        // 12:00 in Cairo (UTC+2 in January); the server itself runs on UTC+3.
        $this->travelToUtc('2027-01-10 10:00:00');

        DB::table('academies')->insert(['id' => 1, 'commercial_name' => '{"en":"Arena","ar":"أرينا"}', 'status' => 'active']);
        DB::table('sports')->insert(['id' => 17, 'name' => '{"en":"Padel","ar":"بادل"}', 'status' => 'active']);
        DB::table('venues')->insert(['id' => 1, 'academy_id' => 1, 'name' => '{"en":"Nasr City","ar":"مدينة نصر"}', 'address' => 'Nasr City', 'timezone' => 'Africa/Cairo', 'currency' => 'EGP', 'active' => 1]);
        $this->space(['id' => 1]);
        $this->space(['id' => 2, 'opens_at' => '18:00:00', 'closes_at' => '02:00:00', 'slot_minutes' => 60]);
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Omar', 'phone' => '0100', 'language' => 'en', 'country_id' => 1],
            ['id' => 2, 'name' => 'Sara', 'phone' => '0200', 'language' => 'ar', 'country_id' => 1],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_visitors_can_browse_courts_with_their_next_free_times(): void
    {
        $response = $this->getJson('/api/venue-spaces?sport_id=17', ['lang' => 'ar'])->assertOk();
        $space = $response->json('data.spaces.0');
        $this->assertSame('ملعب', $space['name']);
        $this->assertSame('أرينا', $space['academy']['commercial_name']);
        $this->assertSame('2027-01-10T12:30:00', $space['next_slots'][0]['starts_at']);
        $this->getJson('/api/venue-spaces?sport_id=4')->assertOk()->assertJsonPath('data.total', 0);
    }

    public function test_players_see_the_courts_of_their_own_country(): void
    {
        $list = fn (int $user) => $this->actingAs(User::find($user), 'api')->getJson('/api/venue-spaces')->assertOk()->json('data.total');
        DB::table('users')->where('id', 2)->update(['country_id' => 4]);
        $this->assertSame(2, $list(1));
        $this->assertSame(0, $list(2));
        DB::table('venues')->update(['currency' => 'QAR']);
        $this->assertSame(0, $list(1));
        $this->assertSame(2, $list(2));
    }

    public function test_inactive_courts_are_hidden_and_cannot_be_booked(): void
    {
        DB::table('venues')->update(['active' => 0]);
        $this->getJson('/api/venue-spaces')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/venue-spaces/1')->assertStatus(404);
        $this->book()->assertStatus(404);
    }

    public function test_slots_show_past_booked_and_free_times(): void
    {
        $this->book()->assertOk();
        $slots = collect($this->getJson('/api/venue-spaces/1/slots?date=2027-01-10')->assertOk()->json('data.slots'))->pluck('status', 'starts_at');
        $this->assertSame('past', $slots['2027-01-10T12:00:00']);
        $this->assertSame('available', $slots['2027-01-10T13:00:00']);
        $this->assertSame('booked', $slots['2027-01-10T18:00:00']);
        $this->assertSame('booked', $slots['2027-01-10T18:30:00']);
        $this->assertSame('available', $slots['2027-01-10T19:00:00']);
        $this->assertCount(28, $slots);
    }

    public function test_the_server_sets_price_and_payment(): void
    {
        $this->book(['duration_minutes' => 90, 'total_amount' => 1, 'paid_amount' => 450, 'status' => 'completed'])->assertOk()
            ->assertJsonPath('data.booking.total_amount', 450)
            ->assertJsonPath('data.booking.paid_amount', 0)
            ->assertJsonPath('data.booking.status', 'confirmed');
        $this->assertDatabaseHas('venue_bookings', ['source' => 'app', 'academy_id' => 1, 'starts_at' => '2027-01-10 18:00:00', 'ends_at' => '2027-01-10 19:30:00']);
    }

    public function test_overlapping_bookings_are_refused_until_cancelled(): void
    {
        $id = $this->book()->assertOk()->json('data.booking.id');
        $this->book(['starts_at' => '2027-01-10T18:30:00'], 2)->assertStatus(409)->assertJsonPath('errors.reason', 'slot_taken');
        $this->book(['starts_at' => '2027-01-10T19:00:00'], 2)->assertOk();
        $this->actingAsUser(1)->postJson("/api/venue-bookings/{$id}/cancel")->assertOk()->assertJsonPath('data.booking.status', 'cancelled');
        $this->book([], 2)->assertOk();
    }

    /** @dataProvider refusedRequests */
    public function test_invalid_times_are_refused(array $data, string $reason): void
    {
        $this->book($data)->assertStatus(400)->assertJsonPath('errors.reason', $reason);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public static function refusedRequests(): array
    {
        return [
            'already started' => [['starts_at' => '2027-01-10T12:00:00'], 'in_the_past'],
            'too far ahead' => [['starts_at' => '2027-03-10T18:00:00'], 'too_far_ahead'],
            'not a multiple of the slot' => [['duration_minutes' => 45], 'invalid_duration'],
            'off the slot grid' => [['starts_at' => '2027-01-10T18:10:00'], 'outside_hours'],
            'past closing' => [['starts_at' => '2027-01-10T21:30:00'], 'outside_hours'],
            'before opening' => [['starts_at' => '2027-01-11T07:00:00'], 'outside_hours'],
        ];
    }

    public function test_a_court_that_closes_after_midnight_can_be_booked_late(): void
    {
        $slots = collect($this->getJson('/api/venue-spaces/2/slots?date=2027-01-10')->json('data.slots'));
        $this->assertSame('2027-01-11T01:00:00', $slots->last()['starts_at']);
        $this->book(['venue_space_id' => 2, 'starts_at' => '2027-01-11T01:00:00'])->assertOk();
        $this->book(['venue_space_id' => 2, 'starts_at' => '2027-01-11T02:00:00'])->assertStatus(400);
        $this->assertSame('booked', $this->getJson('/api/venue-spaces/2/slots?date=2027-01-10')->json('data.slots.7.status'));
    }

    public function test_players_only_see_and_cancel_their_own_bookings(): void
    {
        $id = $this->book()->json('data.booking.id');
        $this->actingAsUser(2)->getJson('/api/venue-bookings')->assertOk()->assertJsonCount(0, 'data.upcoming');
        $this->actingAsUser(2)->postJson("/api/venue-bookings/{$id}/cancel")->assertStatus(404);
        $this->actingAsUser(1)->getJson('/api/venue-bookings')->assertOk()->assertJsonCount(1, 'data.upcoming')->assertJsonPath('data.upcoming.0.can_cancel', true);
        $this->travelToUtc('2027-01-10 17:30:00');
        $this->actingAsUser(1)->getJson('/api/venue-bookings')->assertJsonCount(0, 'data.upcoming')->assertJsonCount(1, 'data.past');
    }

    public function test_paid_or_started_bookings_cannot_be_cancelled(): void
    {
        $id = $this->book()->json('data.booking.id');
        VenueBooking::whereKey($id)->update(['paid_amount' => 100]);
        $this->actingAsUser(1)->postJson("/api/venue-bookings/{$id}/cancel")->assertStatus(400)->assertJsonPath('errors.reason', 'paid_cannot_cancel');
        VenueBooking::whereKey($id)->update(['paid_amount' => 0]);
        $this->travelToUtc('2027-01-10 16:00:00');
        $this->actingAsUser(1)->postJson("/api/venue-bookings/{$id}/cancel")->assertStatus(400)->assertJsonPath('errors.reason', 'cannot_cancel');
    }

    public function test_one_player_cannot_hold_unlimited_bookings(): void
    {
        config(['venues.max_open_bookings' => 2]);
        $this->book(['starts_at' => '2027-01-11T10:00:00'])->assertOk();
        $this->book(['starts_at' => '2027-01-11T11:00:00'])->assertOk();
        $this->book(['starts_at' => '2027-01-11T12:00:00'])->assertStatus(400)->assertJsonPath('errors.reason', 'too_many_bookings');
        $this->book(['starts_at' => '2027-01-11T12:00:00'], 2)->assertOk();
    }

    public function test_a_customer_registered_by_the_venue_is_linked_by_phone(): void
    {
        VenueCustomer::create(['academy_id' => 1, 'phone' => '0100', 'name' => 'Captain Omar']);
        $this->book()->assertOk();
        $this->assertDatabaseCount('venue_customers', 1);
        $this->assertDatabaseHas('venue_customers', ['user_id' => 1, 'name' => 'Captain Omar']);
    }

    public function test_booking_needs_an_account(): void
    {
        $this->postJson('/api/venue-bookings', [])->assertStatus(401);
        $this->getJson('/api/venue-bookings')->assertStatus(401);
    }

    private function book(array $data = [], int $user = 1)
    {
        return $this->actingAsUser($user)->postJson('/api/venue-bookings', $data + ['venue_space_id' => 1, 'starts_at' => '2027-01-10T18:00:00', 'duration_minutes' => 60]);
    }

    private function actingAsUser(int $id): self
    {
        $token = JWTAuth::fromUser(User::find($id));
        // One test runs several requests in one process; drop the previous player.
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return $this->withToken($token);
    }

    private function travelToUtc(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'UTC'));
    }

    private function space(array $values): void
    {
        DB::table('venue_spaces')->insert($values + ['venue_id' => 1, 'sport_id' => 17, 'name' => '{"en":"Court","ar":"ملعب"}', 'space_type' => 'court',
            'slot_minutes' => 30, 'hourly_price' => 300, 'opens_at' => '08:00:00', 'closes_at' => '22:00:00', 'active' => 1]);
    }

    private function createSchema(): void
    {
        Schema::create('countries', function (Blueprint $t) { $t->id(); $t->text('name'); });
        DB::table('countries')->insert([['id' => 1, 'name' => 'Egypt'], ['id' => 4, 'name' => 'Qatar']]);
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('phone'); $t->string('language')->nullable(); $t->integer('country_id')->nullable(); $t->string('fcm_token')->nullable(); $t->timestamps(); });
        Schema::create('academies', function (Blueprint $t) { $t->id(); $t->text('commercial_name'); $t->string('logo')->nullable(); $t->string('status'); $t->timestamps(); });
        Schema::create('follows', function (Blueprint $t) { $t->id(); $t->integer('user_id'); $t->string('followable_type'); $t->integer('followable_id'); });
        Schema::create('sports', function (Blueprint $t) { $t->id(); $t->text('name'); $t->string('icon')->nullable(); $t->string('status')->nullable(); });
        Schema::create('venues', function (Blueprint $t) { $t->id(); $t->integer('academy_id'); $t->text('name'); $t->string('phone')->nullable(); $t->string('address'); $t->string('timezone'); $t->string('currency'); $t->boolean('active'); });
        Schema::create('venue_spaces', function (Blueprint $t) { $t->id(); $t->integer('venue_id'); $t->integer('sport_id')->nullable(); $t->text('name'); $t->text('description')->nullable(); $t->string('space_type'); $t->integer('capacity')->nullable(); $t->integer('slot_minutes'); $t->decimal('hourly_price', 10, 2); $t->time('opens_at'); $t->time('closes_at'); $t->boolean('active'); });
        Schema::create('venue_customers', function (Blueprint $t) { $t->id(); $t->integer('academy_id'); $t->integer('user_id')->nullable(); $t->string('name'); $t->string('phone'); $t->string('email')->nullable(); $t->timestamps(); $t->unique(['academy_id', 'phone']); });
        Schema::create('venue_bookings', function (Blueprint $t) { $t->id(); $t->integer('academy_id'); $t->integer('venue_space_id'); $t->integer('venue_customer_id'); $t->string('reference')->unique(); $t->string('booking_type'); $t->string('title')->nullable(); $t->dateTime('starts_at'); $t->dateTime('ends_at'); $t->string('status'); $t->string('source'); $t->decimal('total_amount', 10, 2); $t->decimal('paid_amount', 10, 2)->default(0); $t->decimal('discount_amount', 10, 2)->default(0); $t->string('payment_method'); $t->text('notes')->nullable(); $t->timestamps(); });
    }
}
