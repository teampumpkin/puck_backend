<?php

namespace Tests\Feature\Import;

use App\Models\AcademyProfile;
use App\Models\TeamProfile;
use App\Models\V4Academy;
use App\Models\V4Otp;
use App\Models\V4Team;
use App\Models\V4User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class OnboardingAfterImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.chat.host' => 'http://chat.test']);
        Http::fake(['chat.test/*' => Http::response(['_id' => 'conv-1'])]);
    }

    private function user(array $a = []): V4User
    {
        return V4User::forceCreate(array_merge([
            'first_name' => 'U', 'email' => Str::random(6).'@t.io', 'role' => 'player', 'is_onboarded' => false,
        ], $a));
    }

    private function authAs(V4User $u): array
    {
        return ['Authorization' => 'Bearer '.auth('v4api')->login($u)];
    }

    public function test_academy_first_onboarding_updates_linked_academy(): void
    {
        $academy = V4Academy::create(['academy_name' => 'Old', 'conversation_id' => 'c1']);
        $user = $this->user(['role' => 'academy']);
        AcademyProfile::create(['v4_user_id' => $user->id, 'academy_id' => $academy->id, 'academy_name' => 'Old']);

        $this->withHeaders($this->authAs($user))->postJson('/api/v4/update-profile', [
            'academy_name' => 'New', 'is_onboarded' => true, 'terms_accepted' => true,
        ])->assertStatus(200);

        $this->assertSame(1, V4Academy::count());
        $this->assertSame('New', $academy->fresh()->academy_name);
        $this->assertSame($academy->id, $user->academyProfile()->first()->academy_id);
    }

    public function test_team_first_onboarding_updates_linked_team(): void
    {
        $team = V4Team::create(['team_name' => 'Old', 'conversation_id' => 'c1']);
        $user = $this->user(['role' => 'team']);
        TeamProfile::create(['v4_user_id' => $user->id, 'team_id' => $team->id, 'team_name' => 'Old']);

        $this->withHeaders($this->authAs($user))->postJson('/api/v4/update-profile', [
            'team_name' => 'New', 'is_onboarded' => true, 'terms_accepted' => true,
        ])->assertStatus(200);

        $this->assertSame(1, V4Team::count());
        $this->assertSame('New', $team->fresh()->team_name);
        $this->assertSame($team->id, $user->teamProfile()->first()->team_id);
    }

    public function test_new_academy_signup_still_creates_academy(): void
    {
        $user = $this->user(['role' => 'academy']);

        $this->withHeaders($this->authAs($user))->postJson('/api/v4/update-profile', [
            'academy_name' => 'Fresh', 'is_onboarded' => true, 'terms_accepted' => true,
        ])->assertStatus(200);

        $this->assertSame(1, V4Academy::count());
        $this->assertSame(V4Academy::first()->id, $user->academyProfile()->first()->academy_id);
    }

    public function test_new_team_signup_still_creates_team(): void
    {
        $user = $this->user(['role' => 'team']);

        $this->withHeaders($this->authAs($user))->postJson('/api/v4/update-profile', [
            'team_name' => 'Fresh', 'is_onboarded' => true, 'terms_accepted' => true,
        ])->assertStatus(200);

        $this->assertSame(1, V4Team::count());
        $this->assertSame(V4Team::first()->id, $user->teamProfile()->first()->team_id);
    }

    public function test_new_player_signup_stays_public_by_default(): void
    {
        $user = $this->user(['date_of_birth' => now()->subYears(15)->toDateString()]);

        $this->withHeaders($this->authAs($user))->postJson('/api/v4/update-profile', [
            'enable_private_account' => false, 'terms_accepted' => true,
        ])->assertStatus(200);

        $this->assertFalse((bool) $user->fresh()->enable_private_account);
    }

    public function test_imported_minor_stays_private(): void
    {
        $user = $this->user(['date_of_birth' => now()->subYears(15)->toDateString(), 'enable_private_account' => true]);

        $this->withHeaders($this->authAs($user))->postJson('/api/v4/update-profile', [
            'enable_private_account' => false, 'terms_accepted' => true,
        ])->assertStatus(200);

        $this->assertTrue((bool) $user->fresh()->enable_private_account);
    }

    public function test_adult_or_onboarded_user_can_go_public(): void
    {
        $adult = $this->user(['date_of_birth' => now()->subYears(20)->toDateString(), 'enable_private_account' => true]);
        $this->withHeaders($this->authAs($adult))->postJson('/api/v4/update-profile', [
            'enable_private_account' => false, 'terms_accepted' => true,
        ])->assertStatus(200);
        $this->assertFalse((bool) $adult->fresh()->enable_private_account);

        $minor = $this->user([
            'date_of_birth' => now()->subYears(15)->toDateString(), 'enable_private_account' => true,
            'is_onboarded' => true, 'terms_accepted' => true,
        ]);
        $this->withHeaders($this->authAs($minor))->postJson('/api/v4/update-profile', [
            'enable_private_account' => false,
        ])->assertStatus(200);
        $this->assertFalse((bool) $minor->fresh()->enable_private_account);
    }

    public function test_verify_otp_reports_academy_has_teams(): void
    {
        $academy = V4Academy::create(['academy_name' => 'A', 'conversation_id' => 'c1']);
        $user = $this->user(['role' => 'academy']);
        AcademyProfile::create(['v4_user_id' => $user->id, 'academy_id' => $academy->id, 'academy_name' => 'A']);

        $verify = function () use ($user) {
            V4Otp::forceCreate(['user_id' => $user->id, 'otp' => '123456', 'type' => 'email', 'provider' => 'smtp', 'requested_at' => now(), 'expire_at' => now()->addMinutes(5)]);

            return $this->postJson('/api/v4/verify-login-otp', ['email' => $user->email, 'otp' => '123456']);
        };

        $verify()->assertStatus(200)->assertJsonPath('user.academy_has_teams', false);

        V4Team::create(['team_name' => 'T', 'academy_id' => $academy->id, 'conversation_id' => 'c2']);

        $verify()->assertStatus(200)->assertJsonPath('user.academy_has_teams', true);
    }
}
