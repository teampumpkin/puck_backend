<?php

namespace Tests\Feature\Admin;

use App\Models\V4Team;
use App\Models\V4User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminUserUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.chat.host' => 'http://chat.test']);
        Http::fake(['chat.test/*' => Http::response(['_id' => 'conv-1'])]);
    }

    private function admin(): V4User
    {
        return V4User::forceCreate(['first_name' => 'A', 'email' => Str::random(6).'@t.io', 'role' => 'admin']);
    }

    private function authAs(V4User $u): array
    {
        return ['Authorization' => 'Bearer '.auth('v4api')->login($u)];
    }

    private function player(array $a = []): V4User
    {
        return V4User::forceCreate(array_merge(['first_name' => 'P', 'role' => 'player'], $a));
    }

    private function putBasic(V4User $user, array $basic)
    {
        return $this->withHeaders($this->authAs($this->admin()))
            ->putJson("/api/v4/admin/users/{$user->id}", ['basicInfo' => $basic]);
    }

    public function test_team_edit_without_contact_keys_keeps_login_contact(): void
    {
        $user = V4User::forceCreate(['first_name' => 'T', 'role' => 'team', 'email' => 'team@t.io', 'phone' => '+14165550100']);
        $team = V4Team::forceCreate(['team_name' => 'Old']);
        DB::table('team_profiles')->insert(['v4_user_id' => $user->id, 'team_id' => $team->id]);

        $this->putBasic($user, ['teamName' => 'Renamed', 'administratorFullName' => 'A B', 'administratorEmail' => '', 'organizationPhone' => ''])
            ->assertStatus(200);

        $this->assertSame('team@t.io', $user->fresh()->email);
        $this->assertSame('+14165550100', $user->fresh()->phone);
        $this->assertSame('Renamed', $team->fresh()->team_name);
    }

    public function test_admin_sets_contact_on_profile_without_one(): void
    {
        $user = $this->player();

        $this->putBasic($user, ['email' => 'claim@t.io', 'phone' => '+14165550111'])->assertStatus(200);

        $this->assertSame('claim@t.io', $user->fresh()->email);
        $this->assertSame('+14165550111', $user->fresh()->phone);
    }

    public function test_duplicate_email_rejected(): void
    {
        $this->player(['email' => 'dup@t.io']);
        $user = $this->player(['email' => 'mine@t.io']);

        $this->putBasic($user, ['email' => 'dup@t.io'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The email has already been taken.');

        $this->assertSame('mine@t.io', $user->fresh()->email);
    }

    public function test_duplicate_phone_rejected(): void
    {
        $this->player(['phone' => '+14165550122']);
        $user = $this->player(['phone' => '+14165550133']);

        $this->putBasic($user, ['phone' => '+14165550122'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The phone has already been taken.');

        $this->assertSame('+14165550133', $user->fresh()->phone);
    }

    public function test_contact_of_soft_deleted_user_can_be_reused(): void
    {
        $this->player(['email' => 'gone@t.io'])->delete();
        $user = $this->player(['email' => 'mine@t.io']);

        $this->putBasic($user, ['email' => 'gone@t.io'])->assertStatus(200);

        $this->assertSame('gone@t.io', $user->fresh()->email);
    }

    public function test_resaving_own_contact_passes(): void
    {
        $user = $this->player(['email' => 'me@t.io', 'phone' => '+14165550144']);

        $this->putBasic($user, ['email' => 'me@t.io', 'phone' => '+14165550144'])->assertStatus(200);
    }

    public function test_cannot_remove_last_login_contact(): void
    {
        $user = $this->player(['email' => 'only@t.io']);

        $this->putBasic($user, ['email' => '', 'phone' => ''])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A user needs an email or phone number to log in.');

        $this->assertSame('only@t.io', $user->fresh()->email);
    }
}
