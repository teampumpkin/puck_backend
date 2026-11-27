<?php

namespace App\Services;

use App\Helpers\ChatUserSyncHelper;
use App\Models\AcademyMember;
use App\Models\AcademyProfile;
use App\Models\TeamMember;
use App\Models\TeamProfile;
use App\Models\V4Academy;
use App\Models\V4Team;
use App\Models\V4TeamAdmin;
use App\Models\V4User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Admin CSV import. Each row goes normalize -> validate -> resolve, then (unless a
 * dry run) commits in its own DB transaction, then makes its chat calls. A failing
 * row never stops the chunk. Statuses: create | link_only | needs_contact | exists | error.
 */
class BulkImportService
{
    private const LIST_COLUMNS = ['leagues', 'team_refs'];

    private const CONTACT_RULES = [
        'email' => 'nullable|email|max:255',
        'phone' => ['nullable', 'regex:/^\+[1-9]\d{7,14}$/'],
    ];

    // Excel strips the leading + from phones, so say exactly what is expected.
    private const PHONE_MESSAGE = 'phone must start with + and the country code, e.g. +14165550123';

    // Excel also rewrites dates (e.g. 03/15/2008), so name every expected format.
    private const MESSAGES = [
        'phone.regex' => self::PHONE_MESSAGE,
        'date_of_birth.date_format' => 'date_of_birth must be YYYY-MM-DD, e.g. 2008-03-15',
        'position.in' => 'position must be F, D, G, C, LW or RW',
        'shoots.in' => 'shoots must be L or R',
    ];

    // EP abbreviations -> the values the app stores; the full words pass through.
    private const VALUE_MAPS = [
        'position' => ['f' => 'forward', 'd' => 'defense', 'g' => 'goalie', 'c' => 'centre', 'lw' => 'left wing', 'rw' => 'right wing'],
        'shoots' => ['l' => 'left', 'r' => 'right'],
    ];

    private const CHAT_SKIPPED = 'chat: skipped (chat service unavailable)';

    // Set by the first failed chat call; later calls in the run are skipped, so a down chat
    // service costs one timeout per chunk instead of one per row. A re-upload repairs them.
    private bool $chatDown = false;

    /** @return array<int, array{index: int, status: string, messages: string[], id: int|null}> */
    public function run(string $type, array $rows, bool $dryRun): array
    {
        // shortcut: a dry run commits nothing, so a ref or contact repeated within one file reads
        // as `create` each time; the real run reports the repeats. Upgrade if clients hit it.
        $this->chatDown = false;
        $results = [];
        $chatBatches = []; // conversation_id => [owner, name, member ids, row indexes]
        foreach (array_values($rows) as $index => $row) {
            try {
                $row = $this->normalize($row);
                $result = match ($type) {
                    'academies' => $this->importAcademy($row, $dryRun),
                    'teams' => $this->importTeam($row, $dryRun),
                    'players' => $this->importPlayer($row, $dryRun, $index, $chatBatches),
                };
            } catch (\Throwable $e) {
                Log::warning('Bulk import row failed: '.$e->getMessage(), ['type' => $type, 'index' => $index]);
                $result = $this->result('error', [$e->getMessage()]);
            }
            if ($dryRun) {
                $result['id'] = null;
            }
            $results[] = ['index' => $index] + $result;
        }

        // One addParticipants per conversation for the whole chunk, after every row has committed.
        foreach ($chatBatches as $conversationId => $batch) {
            if ($this->chatDown) {
                $message = self::CHAT_SKIPPED;
            } elseif (!$this->addChatParticipants($batch['owner'], $conversationId, $batch['ids'])) {
                $this->chatDown = true;
                $message = "chat: add to {$batch['name']} failed";
            } else {
                continue;
            }
            foreach ($batch['rows'] as $i) {
                // A row in two skipped batches (team and academy) says it once.
                if (!in_array($message, $results[$i]['messages'], true)) {
                    $results[$i]['messages'][] = $message;
                }
            }
        }

        return $results;
    }

    private function importAcademy(array $row, bool $dryRun): array
    {
        $rules = self::CONTACT_RULES + [
            'ref' => 'required|string|max:255',
            'academy_name' => 'required|string|max:255',
            'admin_first_name' => 'nullable|string|max:255',
            'admin_last_name' => 'nullable|string|max:255',
            'website' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'zip' => 'nullable|string|max:20',
            'leagues' => 'nullable|array',
            'years_running' => 'nullable|integer|min:0',
        ];
        $row += array_fill_keys(array_keys($rules), null);
        if ($errors = $this->validate($row, $rules)) {
            return $this->result('error', $errors);
        }

        // Before contact resolution so a re-upload is idempotent.
        if ($existing = V4Academy::withTrashed()->where('external_ref', $row['ref'])->first()) {
            return $this->existing($existing, $row['ref'], $dryRun);
        }

        if (!$row['email'] && !$row['phone']) {
            return $this->result('needs_contact', ['email or phone is required for the academy login']);
        }

        if ($user = $this->findUserByContact($row['email'], $row['phone'])) {
            return $this->linkExisting($user, 'academy', $user->academyProfile?->academy, $row['ref'], $dryRun);
        }

        if ($dryRun) {
            return $this->result('create');
        }

        [$user, $academy] = DB::transaction(function () use ($row) {
            $user = $this->createUser([
                'role' => 'academy',
                'email' => $row['email'],
                'phone' => $row['phone'],
                'first_name' => $row['admin_first_name'],
                'last_name' => $row['admin_last_name'],
                'city' => $row['city'],
                'state' => $row['state'],
                'country' => $row['country'],
                'zip' => $row['zip'],
            ]);
            $profile = [
                'academy_name' => $row['academy_name'],
                'administrator_first_name' => $row['admin_first_name'],
                'administrator_last_name' => $row['admin_last_name'],
                'leagues' => $row['leagues'],
                'website' => $row['website'],
                'address' => $row['address'],
                'academy_years_running' => $row['years_running'],
            ];
            $academy = V4Academy::create($profile + [
                'email' => $row['email'],
                'phone' => $row['phone'],
                'city' => $row['city'],
                'state' => $row['state'],
                'zipcode' => $row['zip'],
                'country' => $row['country'],
                'external_ref' => $row['ref'],
            ]);
            $user->academyProfile()->create($profile + ['academy_id' => $academy->id]);

            return [$user, $academy];
        });

        return $this->result('create', $this->attachChatGroup($academy, $user), $academy->id);
    }

    /** Already imported. On commit, a live academy or team still without a chat group gets one now. */
    private function existing(Model $entity, string $ref, bool $dryRun): array
    {
        $messages = ["ref {$ref} already exists"];
        if (!$dryRun && !$entity->conversation_id && !$entity->trashed()) {
            $owner = $entity instanceof V4Team ? $this->teamOwner($entity) : $this->academyUser($entity->id);
            $messages = array_merge($messages, $owner ? $this->attachChatGroup($entity, $owner) : ['chat: group create failed']);
        }

        return $this->result('exists', $messages, $entity->id);
    }

    /** Creates the academy's or team's group chat and stores its id. Returns the row's chat messages. */
    private function attachChatGroup(Model $entity, V4User $owner): array
    {
        if ($this->chatDown) {
            return [self::CHAT_SKIPPED];
        }
        if ($conversationId = $this->createChatGroup($owner, $entity->team_name ?? $entity->academy_name)) {
            $entity->update(['conversation_id' => $conversationId]);

            return [];
        }
        $this->chatDown = true;

        return ['chat: group create failed'];
    }

    /** An existing login found by contact: stamp its entity with the ref (link_only) or explain why not. */
    private function linkExisting(V4User $user, string $role, ?Model $entity, string $ref, bool $dryRun): array
    {
        if ($user->role !== $role) {
            return $this->result('error', ["email or phone belongs to an existing {$user->role} account"]);
        }
        if (!$entity) {
            return $this->result('error', ["existing {$role} account has no linked {$role}"]);
        }
        if ($entity->external_ref !== null) {
            return $this->result('error', ["existing {$role} account is already linked to ref {$entity->external_ref}"]);
        }
        if (!$dryRun) {
            $entity->update(['external_ref' => $ref]);
        }

        return $this->result('link_only', [], $entity->id);
    }

    private function importTeam(array $row, bool $dryRun): array
    {
        $rules = self::CONTACT_RULES + [
            'ref' => 'required|string|max:255',
            'team_name' => 'required|string|max:255',
            'academy_ref' => 'nullable|string|max:255',
            'admin_first_name' => 'nullable|string|max:255',
            'admin_last_name' => 'nullable|string|max:255',
            'website' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'zip' => 'nullable|string|max:20',
            'leagues' => 'nullable|array',
            'years_running' => 'nullable|integer|min:0',
        ];
        $row += array_fill_keys(array_keys($rules), null);
        if ($errors = $this->validate($row, $rules)) {
            return $this->result('error', $errors);
        }

        if ($existing = V4Team::withTrashed()->where('external_ref', $row['ref'])->first()) {
            return $this->existing($existing, $row['ref'], $dryRun);
        }

        $academyUser = null;
        $academyId = null;
        if ($row['academy_ref']) {
            $academy = V4Academy::where('external_ref', $row['academy_ref'])->first();
            if (!$academy) {
                return $this->result('error', ["academy_ref {$row['academy_ref']} not found; import academies first"]);
            }
            $academyUser = $this->academyUser($academy->id);
            if (!$academyUser) {
                return $this->result('error', ["academy {$row['academy_ref']} has no login account"]);
            }
            $academyId = $academy->id;
        } elseif (!$row['email'] && !$row['phone']) {
            return $this->result('needs_contact', ['email or phone is required for the team login']);
        } elseif ($user = $this->findUserByContact($row['email'], $row['phone'])) {
            return $this->linkExisting($user, 'team', $user->teamProfile?->team, $row['ref'], $dryRun);
        }

        if ($dryRun) {
            return $this->result('create');
        }

        [$owner, $team] = DB::transaction(function () use ($row, $academyUser, $academyId) {
            $profile = [
                'team_name' => $row['team_name'],
                'administrator_first_name' => $row['admin_first_name'],
                'administrator_last_name' => $row['admin_last_name'],
                'leagues' => $row['leagues'],
                'website' => $row['website'],
                'address' => $row['address'],
                'team_years_running' => $row['years_running'],
            ];
            $team = V4Team::create($profile + [
                'email' => $row['email'],
                'phone' => $row['phone'],
                'city' => $row['city'],
                'state' => $row['state'],
                'zipcode' => $row['zip'],
                'country' => $row['country'],
                'academy_id' => $academyId,
                'external_ref' => $row['ref'],
            ]);
            if ($academyUser) {
                V4TeamAdmin::create(['team_id' => $team->id, 'admin_id' => $academyUser->id]);

                return [$academyUser, $team];
            }
            $user = $this->createUser([
                'role' => 'team',
                'email' => $row['email'],
                'phone' => $row['phone'],
                'first_name' => $row['admin_first_name'],
                'last_name' => $row['admin_last_name'],
                'city' => $row['city'],
                'state' => $row['state'],
                'country' => $row['country'],
                'zip' => $row['zip'],
            ]);
            $user->teamProfile()->create($profile + ['team_id' => $team->id]);

            return [$user, $team];
        });

        return $this->result('create', $this->attachChatGroup($team, $owner), $team->id);
    }

    /** The login that owns a team: its V4TeamAdmin (academy-owned), else its team_profiles user (standalone). */
    private function teamOwner(V4Team $team): ?V4User
    {
        $adminId = V4TeamAdmin::where('team_id', $team->id)->whereNotNull('admin_id')->orderBy('id')->value('admin_id');

        return $adminId
            ? V4User::find($adminId)
            : TeamProfile::where('team_id', $team->id)->first()?->user;
    }

    /** The login that owns an academy: its academy_profiles user. */
    private function academyUser(int $academyId): ?V4User
    {
        return AcademyProfile::where('academy_id', $academyId)->first()?->user;
    }

    /**
     * Creates the player (or finds them by contact, link_only) and adds every missing team and
     * academy membership. Chat joins are queued into $chatBatches for run() to send per conversation.
     */
    private function importPlayer(array $row, bool $dryRun, int $index, array &$chatBatches): array
    {
        $rules = self::CONTACT_RULES + [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'date_of_birth' => 'required|date_format:Y-m-d|before:today',
            'gender' => 'required|in:male,female,other',
            'position' => 'nullable|in:'.implode(',', self::VALUE_MAPS['position']),
            'shoots' => 'nullable|in:left,right',
            'height_cm' => 'nullable|numeric',
            'weight_lbs' => 'nullable|numeric',
            'country' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'leagues' => 'nullable|array',
            'team_refs' => 'nullable|array',
        ];
        $row += array_fill_keys(array_keys($rules), null);
        if ($errors = $this->validate($row, $rules)) {
            return $this->result('error', $errors);
        }
        $age = Carbon::parse($row['date_of_birth'])->age;
        if ($age < 13) {
            return $this->result('error', ['under 13 not supported']);
        }

        // Resolve every ref and owner before writing, so one bad ref writes nothing.
        $refs = $row['team_refs'] ?? [];
        $teams = V4Team::with('academy')->whereIn('external_ref', $refs)->get();
        if ($missing = array_diff($refs, $teams->pluck('external_ref')->all())) {
            return $this->result('error', ['team_refs not found: '.implode(', ', $missing).'; import teams first']);
        }
        $links = []; // [member model, member keys, chat entity, owner]
        foreach ($teams as $team) {
            $links[] = [TeamMember::class, ['team_id' => $team->id], $team, $this->teamOwner($team)];
            if ($team->academy) {
                $links[] = [AcademyMember::class, ['academy_id' => $team->academy_id], $team->academy, $this->academyUser($team->academy_id)];
            }
        }
        foreach ($links as [, , $entity, $owner]) {
            if (!$owner) {
                return $this->result('error', [($entity->team_name ?? $entity->academy_name).' has no login account']);
            }
        }

        if (!$row['email'] && !$row['phone']) {
            return $this->result('needs_contact', ['email or phone is required for the player login']);
        }
        $player = $this->findUserByContact($row['email'], $row['phone']);
        if ($player && $player->role !== 'player') {
            return $this->result('error', ["email or phone belongs to an existing {$player->role} account"]);
        }
        // A family email or phone shared by siblings must not merge two players into one account.
        $sameName = fn (?string $a, ?string $b) => mb_strtolower(trim($a ?? '')) === mb_strtolower(trim($b ?? ''));
        if ($player && !($sameName($player->first_name, $row['first_name']) && $sameName($player->last_name, $row['last_name']))) {
            return $this->result('error', ['email or phone already used by player '.trim("{$player->first_name} {$player->last_name}")]);
        }
        $status = $player ? 'link_only' : 'create';
        if ($dryRun) {
            return $this->result($status);
        }

        $player = DB::transaction(function () use ($row, $age, $teams, $links, $player) {
            if (!$player) {
                $player = $this->createUser([
                    'role' => 'player',
                    'email' => $row['email'],
                    'phone' => $row['phone'],
                    'first_name' => $row['first_name'],
                    'last_name' => $row['last_name'],
                    'date_of_birth' => $row['date_of_birth'],
                    'city' => $row['city'],
                    'state' => $row['state'],
                    'country' => $row['country'],
                    'enable_private_account' => $age < 18,
                ]);
                $player->playerProfile()->create([
                    'teams' => $teams->pluck('team_name')->all() ?: null,
                    'leagues' => $row['leagues'],
                    'handedness' => $row['shoots'],
                    'weight' => $row['weight_lbs'],
                    'height' => $row['height_cm'],
                    'position' => $row['position'],
                    'gender' => $row['gender'],
                ]);
            }
            // firstOrCreate skips trashed rows, so a removed member is re-added and a live one is kept.
            foreach ($links as [$member, $keys, , $owner]) {
                $member::firstOrCreate($keys + ['player_id' => $player->id], ['added_by' => $owner->id]);
            }

            return $player;
        });

        return $this->result($status, $this->queueChatJoins($player, $links, $index, $chatBatches), $player->id);
    }

    /**
     * After commit: syncs the player into chat, then queues every linked group, new or already live,
     * for run()'s one addParticipants call per conversation. Re-sending a live link is safe (the chat
     * service skips existing members) and repairs a join that failed on an earlier upload.
     * Returns the row's chat messages.
     */
    private function queueChatJoins(V4User $player, array $links, int $index, array &$chatBatches): array
    {
        $joins = array_filter($links, fn ($link) => $link[2]->conversation_id);
        $messages = [];
        foreach (array_diff_key($links, $joins) as [, , $entity]) {
            $messages[] = 'chat: '.($entity->team_name ?? $entity->academy_name).' has no chat group';
        }
        $messages = array_values(array_unique($messages));
        if (!$joins) {
            return $messages;
        }
        if ($this->chatDown) {
            return array_merge($messages, [self::CHAT_SKIPPED]);
        }
        // addParticipants fails the whole call with "Users not found" unless every id is a chat user.
        try {
            $synced = ChatUserSyncHelper::sync($player, JWTAuth::fromUser($player));
        } catch (\Throwable $e) {
            $synced = false;
        }
        if (!$synced) {
            $this->chatDown = true;
            Log::warning('Bulk import: chat user sync failed', ['user_id' => $player->id]);

            return array_merge($messages, ['chat: user sync failed']);
        }
        foreach ($joins as [, , $entity, $owner]) {
            $chatBatches[$entity->conversation_id] ??= ['owner' => $owner, 'name' => $entity->team_name ?? $entity->academy_name, 'ids' => [], 'rows' => []];
            $chatBatches[$entity->conversation_id]['ids'][$player->id] = $player->id;
            $chatBatches[$entity->conversation_id]['rows'][$index] = $index;
        }

        return $messages;
    }

    /** Trim, empty cell -> null, lowercase email, split `;` lists, map position and shoots. */
    private function normalize(array $row): array
    {
        foreach ($row as $key => $value) {
            $value = is_string($value) ? trim($value) : $value;
            if ($value !== null && $value !== '' && in_array($key, self::LIST_COLUMNS, true)) {
                $value = array_values(array_filter(array_map('trim', explode(';', $value)), 'strlen'));
            }
            if (is_string($value) && isset(self::VALUE_MAPS[$key])) {
                $value = self::VALUE_MAPS[$key][strtolower($value)] ?? strtolower($value);
            }
            $row[$key] = $value === '' || $value === [] ? null : $value;
        }
        if (isset($row['email'])) {
            $row['email'] = strtolower($row['email']);
        }

        return $row;
    }

    /** @return string[] flattened validation messages, empty when the row is valid */
    private function validate(array $row, array $rules): array
    {
        return Validator::make($row, $rules, self::MESSAGES)->errors()->all();
    }

    /** SoftDeletes already skips deleted users; LOWER() so a legacy mixed-case email still matches. */
    private function findUserByContact(?string $email, ?string $phone): ?V4User
    {
        return ($email ? V4User::whereRaw('LOWER(email) = ?', [strtolower($email)])->first() : null)
            ?? ($phone ? V4User::where('phone', $phone)->first() : null);
    }

    private function createUser(array $attrs): V4User
    {
        return V4User::create(array_merge($attrs, [
            'is_onboarded' => false,
            'is_child' => false,
            'provider' => empty($attrs['email']) ? 'phone' : 'email',
        ]));
    }

    /** Creates the group chat owned by $owner. Returns the conversation id, or null on any failure. */
    private function createChatGroup(V4User $owner, string $name): ?string
    {
        try {
            $token = JWTAuth::fromUser($owner);
            // conversation/create 404s with "Users not found" unless the owner exists in chat first.
            if (!ChatUserSyncHelper::sync($owner, $token)) {
                Log::warning('Bulk import: chat user sync failed', ['user_id' => $owner->id]);

                return null;
            }
            $response = Http::withToken($token)->timeout(10)
                ->post(rtrim(config('services.chat.host'), '/').'/conversation/create', [
                    'type' => 'group',
                    'participants' => [$owner->id],
                    'name' => $name,
                ]);
            if ($response->successful() && $response->json('_id')) {
                return $response->json('_id');
            }
            Log::warning('Bulk import: chat group create failed', ['user_id' => $owner->id, 'status' => $response->status()]);
        } catch (\Throwable $e) {
            Log::warning('Bulk import: chat group create failed: '.$e->getMessage(), ['user_id' => $owner->id]);
        }

        return null;
    }

    private function addChatParticipants(V4User $owner, ?string $conversationId, array $userIds): bool
    {
        if (!$conversationId) {
            return false;
        }
        try {
            $response = Http::withToken(JWTAuth::fromUser($owner))->timeout(10)
                ->put(rtrim(config('services.chat.host'), '/').'/conversation/update', [
                    'conversationId' => $conversationId,
                    'type' => 'group',
                    'addParticipants' => array_values($userIds),
                ]);
            if ($response->successful()) {
                return true;
            }
            Log::warning('Bulk import: chat add participants failed', ['conversation_id' => $conversationId, 'status' => $response->status()]);
        } catch (\Throwable $e) {
            Log::warning('Bulk import: chat add participants failed: '.$e->getMessage(), ['conversation_id' => $conversationId]);
        }

        return false;
    }

    private function result(string $status, array $messages = [], ?int $id = null): array
    {
        return ['status' => $status, 'messages' => $messages, 'id' => $id];
    }
}
