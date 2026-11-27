<?php

namespace Tests\Feature\Import;

use App\Models\AcademyMember;
use App\Models\AcademyProfile;
use App\Models\PlayerProfile;
use App\Models\TeamMember;
use App\Models\TeamProfile;
use App\Models\V4Academy;
use App\Models\V4Team;
use App\Models\V4TeamAdmin;
use App\Models\V4User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminImportTest extends TestCase
{
    use RefreshDatabase;

    // The academies.csv template example row.
    private const ACADEMY_ROW = [
        'ref' => 'NSHA', 'academy_name' => 'North Star Hockey Academy',
        'admin_first_name' => 'Jane', 'admin_last_name' => 'Doe',
        'email' => 'admin@northstar.example.com', 'phone' => '+14165550101',
        'website' => 'https://northstar.example.com', 'address' => '100 Rink Rd',
        'city' => 'Toronto', 'state' => 'Ontario', 'country' => 'Canada', 'zip' => 'M5V 2T6',
        'leagues' => 'CSSHL;OHF', 'years_running' => '12',
    ];

    private const TEAM_ACADEMY_ROW = [
        'ref' => 'NSHA-U18', 'team_name' => 'North Star U18 Prep', 'academy_ref' => 'NSHA',
        'admin_first_name' => '', 'admin_last_name' => '', 'email' => '', 'phone' => '',
        'website' => '', 'address' => '', 'city' => 'Toronto', 'state' => 'Ontario',
        'country' => 'Canada', 'zip' => '', 'leagues' => 'CSSHL', 'years_running' => '5',
    ];

    private const TEAM_STANDALONE_ROW = [
        'ref' => 'LAKE-U16', 'team_name' => 'Lakeside Lightning U16 AAA', 'academy_ref' => '',
        'admin_first_name' => 'John', 'admin_last_name' => 'Smith',
        'email' => 'manager@lakeside.example.com', 'phone' => '+16045550102',
        'website' => 'https://lakeside.example.com', 'address' => '200 Arena Ave',
        'city' => 'Vancouver', 'state' => 'British Columbia', 'country' => 'Canada',
        'zip' => 'V6B 1A1', 'leagues' => 'BCEHL', 'years_running' => '8',
    ];

    // The players.csv template example rows.
    private const PLAYER_RYAN_ROW = [
        'first_name' => 'Ryan', 'last_name' => 'Taylor', 'date_of_birth' => '2008-03-15', 'gender' => 'male',
        'email' => 'ryan.taylor@example.com', 'phone' => '', 'position' => 'C', 'shoots' => 'L',
        'height_cm' => '180', 'weight_lbs' => '175', 'country' => 'Canada', 'state' => 'Ontario',
        'city' => 'Toronto', 'leagues' => 'CSSHL', 'team_refs' => 'NSHA-U18',
    ];

    private const PLAYER_MIA_ROW = [
        'first_name' => 'Mia', 'last_name' => 'Chen', 'date_of_birth' => '2010-07-02', 'gender' => 'female',
        'email' => '', 'phone' => '+16045550104', 'position' => 'G', 'shoots' => 'R',
        'height_cm' => '168', 'weight_lbs' => '140', 'country' => 'Canada', 'state' => 'British Columbia',
        'city' => 'Vancouver', 'leagues' => 'BCEHL', 'team_refs' => 'LAKE-U16',
    ];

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

    private function import(string $type, array $rows, bool $dryRun = false)
    {
        return $this->withHeaders($this->authAs($this->admin()))
            ->postJson("/api/v4/admin/import/{$type}", ['rows' => $rows, 'dry_run' => $dryRun]);
    }

    /** Academy NSHA and its team NSHA-U18, imported through the endpoint. Returns the academy user. */
    private function importNshaChain(): V4User
    {
        $this->import('academies', [self::ACADEMY_ROW]);
        $this->import('teams', [self::TEAM_ACADEMY_ROW]);

        return V4User::where('email', 'admin@northstar.example.com')->firstOrFail();
    }

    /** The user id in a faked chat request's bearer token. */
    private function tokenSub($req): int
    {
        return (int) \Tymon\JWTAuth\Facades\JWTAuth::setToken(substr($req->header('Authorization')[0], 7))->getPayload()->get('sub');
    }

    private function chatUpdates(): int
    {
        return Http::recorded(fn ($req) => str_ends_with($req->url(), '/conversation/update'))->count();
    }

    public function test_non_admin_gets_403_and_over_25_rows_gets_422(): void
    {
        $player = V4User::forceCreate(['first_name' => 'P', 'email' => Str::random(6).'@t.io', 'role' => 'player']);

        $this->withHeaders($this->authAs($player))
            ->postJson('/api/v4/admin/import/academies', ['rows' => [self::ACADEMY_ROW], 'dry_run' => true])
            ->assertStatus(403);

        $this->import('academies', array_fill(0, 26, self::ACADEMY_ROW), true)->assertStatus(422);
    }

    public function test_dry_run_writes_nothing_and_calls_nothing(): void
    {
        $second = array_merge(self::ACADEMY_ROW, ['ref' => 'LAKE', 'email' => 'lake@example.com', 'phone' => '']);

        $this->import('academies', [self::ACADEMY_ROW, $second], true)
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'create')
            ->assertJsonPath('results.0.id', null)
            ->assertJsonPath('results.1.index', 1)
            ->assertJsonPath('results.1.status', 'create');

        $this->assertSame(0, V4Academy::count());
        $this->assertSame(1, V4User::count());
        Http::assertNothingSent();
    }

    public function test_academy_import_creates_user_academy_profile_and_chat(): void
    {
        $res = $this->import('academies', [self::ACADEMY_ROW])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('results.0.index', 0)
            ->assertJsonPath('results.0.status', 'create')
            ->assertJsonPath('results.0.messages', []);

        $user = V4User::where('email', 'admin@northstar.example.com')->firstOrFail();
        $this->assertSame('academy', $user->role);
        $this->assertFalse($user->is_onboarded);
        $this->assertFalse($user->is_child);
        $this->assertSame('email', $user->provider);
        $this->assertSame('Jane', $user->first_name);

        $academy = V4Academy::where('external_ref', 'NSHA')->firstOrFail();
        $this->assertSame($academy->id, $res->json('results.0.id'));
        $this->assertSame('M5V 2T6', $academy->zipcode);
        $this->assertSame(12, $academy->academy_years_running);
        $this->assertSame(['CSSHL', 'OHF'], $academy->leagues);
        $this->assertSame('conv-1', $academy->conversation_id);
        $this->assertSame($academy->id, $user->academyProfile()->first()->academy_id);

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/conversation/create')
            && $req['participants'] === [$user->id]
            && $req['name'] === 'North Star Hockey Academy');
    }

    public function test_bad_phone_is_row_error(): void
    {
        $res = $this->import('academies', [array_merge(self::ACADEMY_ROW, ['phone' => '14165550101'])])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'error');

        $this->assertStringContainsString('+', implode(' ', $res->json('results.0.messages')));
        $this->assertSame(0, V4Academy::count());
    }

    public function test_academy_without_contact_is_needs_contact(): void
    {
        $this->import('academies', [array_merge(self::ACADEMY_ROW, ['email' => '', 'phone' => ''])])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'needs_contact')
            ->assertJsonPath('results.0.id', null);

        $this->assertSame(0, V4Academy::count());
        $this->assertSame(1, V4User::count());
        Http::assertNothingSent();
    }

    public function test_existing_ref_is_exists(): void
    {
        $this->import('academies', [self::ACADEMY_ROW])->assertJsonPath('results.0.status', 'create');

        $this->import('academies', [self::ACADEMY_ROW])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'exists');

        $this->assertSame(1, V4Academy::count());
    }

    public function test_existing_academy_account_gets_ref_link_only(): void
    {
        $owner = V4User::forceCreate(['first_name' => 'J', 'email' => 'admin@northstar.example.com', 'role' => 'academy']);
        $academy = V4Academy::create(['academy_name' => 'Own Academy']);
        AcademyProfile::create(['v4_user_id' => $owner->id, 'academy_id' => $academy->id]);

        $this->import('academies', [self::ACADEMY_ROW])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'link_only')
            ->assertJsonPath('results.0.id', $academy->id);

        $this->assertSame('NSHA', $academy->fresh()->external_ref);
        $this->assertSame('Own Academy', $academy->fresh()->academy_name);
        $this->assertSame(1, V4Academy::count());

        V4User::forceCreate(['first_name' => 'P', 'email' => 'player@example.com', 'role' => 'player']);
        $res = $this->import('academies', [array_merge(self::ACADEMY_ROW, ['ref' => 'PX', 'email' => 'player@example.com', 'phone' => ''])])
            ->assertJsonPath('results.0.status', 'error');

        $this->assertStringContainsString('player', $res->json('results.0.messages.0'));
        $this->assertSame(1, V4Academy::count());
    }

    public function test_academy_owned_team_has_no_login_and_academy_admin(): void
    {
        $this->import('academies', [self::ACADEMY_ROW]);
        $academyUser = V4User::where('email', 'admin@northstar.example.com')->firstOrFail();
        $teamUsers = V4User::where('role', 'team')->count();

        $res = $this->import('teams', [self::TEAM_ACADEMY_ROW])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'create')
            ->assertJsonPath('results.0.messages', []);

        $team = V4Team::where('external_ref', 'NSHA-U18')->firstOrFail();
        $this->assertSame($team->id, $res->json('results.0.id'));
        $this->assertSame(V4Academy::where('external_ref', 'NSHA')->value('id'), $team->academy_id);
        $this->assertSame(['CSSHL'], $team->leagues);
        $this->assertSame(5, $team->team_years_running);
        $this->assertSame('conv-1', $team->conversation_id);
        $this->assertSame($academyUser->id, V4TeamAdmin::where('team_id', $team->id)->value('admin_id'));
        $this->assertSame($teamUsers, V4User::where('role', 'team')->count());
        $this->assertSame(0, TeamProfile::count());

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/conversation/create')
            && $req['name'] === 'North Star U18 Prep'
            && $req['participants'] === [$academyUser->id]
            && $this->tokenSub($req) === $academyUser->id);
    }

    public function test_standalone_team_creates_team_user_and_profile(): void
    {
        $this->import('teams', [self::TEAM_STANDALONE_ROW])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'create');

        $user = V4User::where('email', 'manager@lakeside.example.com')->firstOrFail();
        $this->assertSame('team', $user->role);
        $this->assertFalse($user->is_onboarded);
        $this->assertSame('John', $user->first_name);
        $team = V4Team::where('external_ref', 'LAKE-U16')->firstOrFail();
        $this->assertNull($team->academy_id);
        $this->assertSame('V6B 1A1', $team->zipcode);
        $this->assertSame($team->id, $user->teamProfile()->first()->team_id);
        $this->assertSame(0, V4TeamAdmin::count());
        $this->assertSame('conv-1', $team->conversation_id);
    }

    public function test_unknown_academy_ref_is_error(): void
    {
        $this->import('teams', [self::TEAM_ACADEMY_ROW])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'error');

        $this->assertSame(0, V4Team::count());
    }

    public function test_standalone_team_without_contact_is_needs_contact(): void
    {
        $this->import('teams', [array_merge(self::TEAM_STANDALONE_ROW, ['email' => '', 'phone' => ''])])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'needs_contact');

        $this->assertSame(0, V4Team::count());
    }

    public function test_team_dry_run_existing_ref_and_link_only(): void
    {
        $this->import('teams', [self::TEAM_STANDALONE_ROW], true)->assertJsonPath('results.0.status', 'create');
        $this->assertSame(0, V4Team::count());
        Http::assertNothingSent();

        $this->import('teams', [self::TEAM_STANDALONE_ROW]);
        $this->import('teams', [self::TEAM_STANDALONE_ROW])->assertJsonPath('results.0.status', 'exists');

        $owner = V4User::forceCreate(['first_name' => 'O', 'email' => 'own@example.com', 'role' => 'team']);
        $team = V4Team::create(['team_name' => 'Own Team']);
        TeamProfile::create(['v4_user_id' => $owner->id, 'team_id' => $team->id]);
        $row = array_merge(self::TEAM_STANDALONE_ROW, ['ref' => 'OWN', 'email' => 'own@example.com', 'phone' => '']);

        $this->import('teams', [$row], true)->assertJsonPath('results.0.status', 'link_only');
        $this->assertNull($team->fresh()->external_ref);
        $this->import('teams', [$row])->assertJsonPath('results.0.status', 'link_only');
        $this->assertSame('OWN', $team->fresh()->external_ref);
        $this->import('teams', [array_merge($row, ['ref' => 'OWN2'])])->assertJsonPath('results.0.status', 'error');
    }

    public function test_chat_down_still_creates_rows(): void
    {
        // setUp's stub would win over a second fake, so start from a fresh factory.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['chat.test/*' => Http::response([], 500)]);
        $second = array_merge(self::TEAM_STANDALONE_ROW, ['ref' => 'LAKE-U18', 'email' => 'u18@lakeside.example.com', 'phone' => '']);

        $this->import('teams', [self::TEAM_STANDALONE_ROW, $second])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'create')
            ->assertJsonPath('results.0.messages', ['chat: group create failed'])
            ->assertJsonPath('results.1.status', 'create')
            ->assertJsonPath('results.1.messages', ['chat: skipped (chat service unavailable)']);

        $this->assertNull(V4Team::where('external_ref', 'LAKE-U16')->value('conversation_id'));
        // The first failure stops every later chat call in the run.
        $this->assertCount(1, Http::recorded());
    }

    public function test_concurrent_import_of_same_type_gets_409(): void
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('bulk-import:academies', 900);
        $lock->get();

        $this->import('academies', [self::ACADEMY_ROW])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Another import of academies is still running. Wait a minute and try again.');
        $this->assertSame(0, V4Academy::count());

        $lock->release();
        $this->import('academies', [self::ACADEMY_ROW])->assertStatus(200);
    }

    public function test_exists_without_chat_group_creates_it_on_commit_only(): void
    {
        $this->importNshaChain();
        V4Academy::query()->update(['conversation_id' => null]);
        V4Team::query()->update(['conversation_id' => null]);
        $sent = count(Http::recorded());

        $this->import('academies', [self::ACADEMY_ROW], true)->assertJsonPath('results.0.status', 'exists');
        $this->import('teams', [self::TEAM_ACADEMY_ROW], true)->assertJsonPath('results.0.status', 'exists');
        $this->assertCount($sent, Http::recorded());
        $this->assertNull(V4Academy::value('conversation_id'));

        $this->import('academies', [self::ACADEMY_ROW])
            ->assertJsonPath('results.0.status', 'exists')
            ->assertJsonPath('results.0.messages', ['ref NSHA already exists']);
        $this->import('teams', [self::TEAM_ACADEMY_ROW])->assertJsonPath('results.0.status', 'exists');
        $this->assertSame('conv-1', V4Academy::value('conversation_id'));
        $this->assertSame('conv-1', V4Team::value('conversation_id'));
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/conversation/create') && $req['name'] === 'North Star U18 Prep');

        // Once the group exists, a re-upload makes no chat calls.
        $sent = count(Http::recorded());
        $this->import('teams', [self::TEAM_ACADEMY_ROW])->assertJsonPath('results.0.status', 'exists');
        $this->assertCount($sent, Http::recorded());
    }

    public function test_player_import_full_chain(): void
    {
        $academyUser = $this->importNshaChain();
        // The fake gives every group the same id; split them so each batch is visible.
        V4Academy::where('external_ref', 'NSHA')->update(['conversation_id' => 'conv-academy']);
        V4Team::where('external_ref', 'NSHA-U18')->update(['conversation_id' => 'conv-team']);
        $mia = array_merge(self::PLAYER_MIA_ROW, ['team_refs' => 'NSHA-U18']);

        $res = $this->import('players', [self::PLAYER_RYAN_ROW, $mia])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'create')
            ->assertJsonPath('results.0.messages', [])
            ->assertJsonPath('results.1.status', 'create');

        $ryan = V4User::where('email', 'ryan.taylor@example.com')->firstOrFail();
        $miaUser = V4User::where('phone', '+16045550104')->firstOrFail();
        $this->assertSame($ryan->id, $res->json('results.0.id'));
        $this->assertSame('player', $ryan->role);
        $this->assertSame('2008-03-15', $ryan->date_of_birth->toDateString());
        $this->assertSame('Ontario', $ryan->state);
        $this->assertFalse($ryan->enable_private_account);
        $this->assertFalse($ryan->is_onboarded);
        $this->assertSame('phone', $miaUser->provider);

        $profile = $ryan->playerProfile;
        $this->assertSame('centre', $profile->position);
        $this->assertSame('left', $profile->handedness);
        $this->assertEquals(180, $profile->height);
        $this->assertEquals(175, $profile->weight);
        $this->assertSame('male', $profile->gender);
        $this->assertSame(['North Star U18 Prep'], $profile->teams);
        $this->assertSame(['CSSHL'], $profile->leagues);
        $this->assertSame('goalie', $miaUser->playerProfile->position);
        $this->assertSame('right', $miaUser->playerProfile->handedness);

        $team = V4Team::where('external_ref', 'NSHA-U18')->firstOrFail();
        foreach ([$ryan, $miaUser] as $player) {
            $this->assertSame($academyUser->id, TeamMember::where(['team_id' => $team->id, 'player_id' => $player->id])->value('added_by'));
            $this->assertSame($academyUser->id, AcademyMember::where(['academy_id' => $team->academy_id, 'player_id' => $player->id])->value('added_by'));
        }

        // One addParticipants call per conversation for the whole chunk, sent as the owner.
        $this->assertSame(2, $this->chatUpdates());
        foreach (['conv-team', 'conv-academy'] as $conversationId) {
            Http::assertSent(fn ($req) => str_ends_with($req->url(), '/conversation/update')
                && $req['conversationId'] === $conversationId
                && $req['addParticipants'] === [$ryan->id, $miaUser->id]
                && $this->tokenSub($req) === $academyUser->id);
        }
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/user/update') && $req['user_id'] === $ryan->id);
    }

    public function test_minor_imported_private(): void
    {
        $this->import('teams', [self::TEAM_STANDALONE_ROW]);
        $teamUser = V4User::where('email', 'manager@lakeside.example.com')->firstOrFail();
        $row = array_merge(self::PLAYER_MIA_ROW, ['date_of_birth' => now()->subYears(15)->toDateString()]);

        $this->import('players', [$row])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'create');

        $mia = V4User::where('phone', '+16045550104')->firstOrFail();
        $this->assertTrue($mia->enable_private_account);
        $this->assertSame($teamUser->id, TeamMember::where('player_id', $mia->id)->value('added_by'));
        $this->assertSame(0, AcademyMember::count());
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/conversation/update')
            && $req['addParticipants'] === [$mia->id]
            && $this->tokenSub($req) === $teamUser->id);
    }

    public function test_under_13_is_error(): void
    {
        $row = array_merge(self::PLAYER_RYAN_ROW, ['date_of_birth' => now()->subYears(12)->toDateString(), 'team_refs' => '']);

        $this->import('players', [$row])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'error')
            ->assertJsonPath('results.0.messages', ['under 13 not supported']);

        $this->assertNull(V4User::where('email', 'ryan.taylor@example.com')->first());
        $this->assertSame(0, PlayerProfile::count());
    }

    public function test_unknown_team_ref_is_error_and_no_user_created(): void
    {
        $this->import('teams', [self::TEAM_STANDALONE_ROW]);

        $res = $this->import('players', [array_merge(self::PLAYER_RYAN_ROW, ['team_refs' => 'LAKE-U16;NOPE'])])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'error');

        $this->assertStringContainsString('NOPE', $res->json('results.0.messages.0'));
        $this->assertSame(0, V4User::where('role', 'player')->count());
        $this->assertSame(0, PlayerProfile::count());
        $this->assertSame(0, TeamMember::count());
    }

    public function test_bad_date_of_birth_is_error(): void
    {
        $res = $this->import('players', [array_merge(self::PLAYER_RYAN_ROW, ['date_of_birth' => '03/15/2008', 'team_refs' => ''])])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'error');

        $this->assertStringContainsString('YYYY-MM-DD', implode(' ', $res->json('results.0.messages')));
        $this->assertSame(0, PlayerProfile::count());
    }

    public function test_reupload_is_link_only_without_duplicate_links(): void
    {
        $this->importNshaChain();
        $sent = count(Http::recorded());

        $this->import('players', [self::PLAYER_RYAN_ROW], true)->assertJsonPath('results.0.status', 'create');
        $this->assertSame(0, PlayerProfile::count());
        $this->assertSame(0, TeamMember::count());
        $this->assertCount($sent, Http::recorded());

        $first = $this->import('players', [self::PLAYER_RYAN_ROW])->assertJsonPath('results.0.status', 'create');
        $updates = $this->chatUpdates();

        $this->import('players', [array_merge(self::PLAYER_RYAN_ROW, ['position' => 'D'])])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'link_only')
            ->assertJsonPath('results.0.id', $first->json('results.0.id'));

        $this->assertSame(1, TeamMember::count());
        $this->assertSame(1, AcademyMember::count());
        $this->assertSame(1, PlayerProfile::count());
        $this->assertSame('centre', PlayerProfile::value('position'));
        // The join is re-sent for live links (the chat service ignores existing members), so a re-upload repairs a failed one.
        $this->assertSame($updates + 1, $this->chatUpdates());
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/conversation/update')
            && $req['addParticipants'] === [$first->json('results.0.id')]);

        // link_only still adds a link that is missing, without repeating the academy link.
        $this->import('teams', [self::TEAM_STANDALONE_ROW]);
        $this->import('players', [array_merge(self::PLAYER_RYAN_ROW, ['team_refs' => 'NSHA-U18;LAKE-U16'])])
            ->assertJsonPath('results.0.status', 'link_only');
        $this->assertSame(2, TeamMember::count());
        $this->assertSame(1, AcademyMember::count());
        $this->assertSame(['North Star U18 Prep'], PlayerProfile::first()->teams);
    }

    public function test_team_without_chat_group_still_links_and_says_so(): void
    {
        $this->importNshaChain();
        V4Academy::query()->update(['conversation_id' => 'conv-academy']);
        V4Team::query()->update(['conversation_id' => null]);
        $updates = $this->chatUpdates();

        $this->import('players', [self::PLAYER_RYAN_ROW])
            ->assertJsonPath('results.0.status', 'create')
            ->assertJsonPath('results.0.messages', ['chat: North Star U18 Prep has no chat group']);
        $this->import('players', [self::PLAYER_RYAN_ROW])
            ->assertJsonPath('results.0.status', 'link_only')
            ->assertJsonPath('results.0.messages', ['chat: North Star U18 Prep has no chat group']);

        $this->assertSame(1, TeamMember::count());
        $this->assertSame(1, AcademyMember::count());
        // Only the academy group is joined, once per run.
        $this->assertSame($updates + 2, $this->chatUpdates());
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/conversation/update')
            && $req['conversationId'] !== 'conv-academy');
    }

    public function test_contact_used_by_differently_named_player_is_error(): void
    {
        $this->importNshaChain();
        $other = V4User::forceCreate(['first_name' => 'Liam', 'last_name' => 'Taylor', 'email' => 'ryan.taylor@example.com', 'role' => 'player']);

        $this->import('players', [self::PLAYER_RYAN_ROW], true)
            ->assertJsonPath('results.0.status', 'error')
            ->assertJsonPath('results.0.messages', ['email or phone already used by player Liam Taylor']);
        $this->import('players', [self::PLAYER_RYAN_ROW])
            ->assertJsonPath('results.0.status', 'error')
            ->assertJsonPath('results.0.messages', ['email or phone already used by player Liam Taylor']);
        $this->assertSame(0, TeamMember::count());
        $this->assertSame(0, AcademyMember::count());

        // Same first + last name, ignoring case and spaces, is the same player.
        $other->forceFill(['first_name' => ' RYAN', 'last_name' => 'taylor '])->save();
        $this->import('players', [self::PLAYER_RYAN_ROW])->assertJsonPath('results.0.status', 'link_only');
        $this->assertSame(1, TeamMember::count());
    }

    public function test_contact_owned_by_other_role_is_error(): void
    {
        $this->importNshaChain();
        V4User::forceCreate(['first_name' => 'T', 'email' => 'ryan.taylor@example.com', 'role' => 'team']);

        $res = $this->import('players', [self::PLAYER_RYAN_ROW])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'error');

        $this->assertStringContainsString('team', $res->json('results.0.messages.0'));
        $this->assertSame(0, TeamMember::count());
        $this->assertSame(0, AcademyMember::count());
        $this->assertSame(0, PlayerProfile::count());
    }

    public function test_player_bad_values_and_missing_contact(): void
    {
        $base = array_merge(self::PLAYER_RYAN_ROW, ['team_refs' => '']);

        $res = $this->import('players', [
            array_merge($base, ['position' => 'X']),
            array_merge($base, ['shoots' => 'both']),
            array_merge($base, ['height_cm' => '5ft11']),
            array_merge($base, ['email' => '', 'phone' => '']),
            array_merge($base, ['position' => 'lw', 'shoots' => 'r']),
        ], true)->assertStatus(200);

        $this->assertSame(['error', 'error', 'error', 'needs_contact', 'create'], array_column($res->json('results'), 'status'));
        $this->assertStringContainsString('position', $res->json('results.0.messages.0'));
        $this->assertStringContainsString('shoots', $res->json('results.1.messages.0'));
        $this->assertStringContainsString('height', $res->json('results.2.messages.0'));
        $this->assertSame(1, V4User::count());
        Http::assertNothingSent();
    }

    public function test_player_chat_failures_keep_status(): void
    {
        $this->importNshaChain();

        // setUp's stub would win over a second fake, so start from a fresh factory.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['chat.test/conversation/update' => Http::response([], 500), 'chat.test/*' => Http::response([])]);
        $res = $this->import('players', [self::PLAYER_RYAN_ROW])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'create');
        $this->assertStringStartsWith('chat:', $res->json('results.0.messages.0'));
        $this->assertSame(1, TeamMember::count());

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['chat.test/*' => Http::response([], 500)]);
        $this->import('players', [array_merge(self::PLAYER_MIA_ROW, ['team_refs' => 'NSHA-U18'])])
            ->assertStatus(200)
            ->assertJsonPath('results.0.status', 'create')
            ->assertJsonPath('results.0.messages', ['chat: user sync failed']);
        $this->assertSame(0, $this->chatUpdates());
        $this->assertSame(2, TeamMember::count());
    }
}
