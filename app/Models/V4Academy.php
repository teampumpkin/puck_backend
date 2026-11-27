<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class V4Academy extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'v4_academies';

    protected $fillable = [
        'academy_name',
        'profile_photo',
        'administrator_first_name',
        'administrator_last_name',
        'email',
        'phone',
        'leagues',
        'website',
        'address',
        'city',
        'state',
        'zipcode',
        'country',
        'academy_years_running',
        'conversation_id',
        'external_ref',
    ];

    protected $appends = ['members_count', 'player_members_count'];

    protected $casts = [
        'teams' => 'array',
        'leagues' => 'array',
    ];

    public function members()
    {
        return $this->hasMany(AcademyMember::class, 'academy_id');
    }

    public function admins()
    {
        return $this->hasMany(V4AcademyAdmin::class, 'academy_id');
    }

    public function teams()
    {
        return $this->hasMany(V4Team::class, 'academy_id');
    }

    public function isMember($userId): bool
    {
        return $this->members()
            ->where('team_id', $userId)
            ->exists();
    }

    public function playerMembers()
    {
        return $this->hasMany(AcademyMember::class, 'academy_id')
            ->whereHas('player', function ($q) {
                $q->where('role', 'player');
            })
            ->with(['player', 'player.playerProfile']);
    }

    public function getMembersCountAttribute()
    {
        return $this->members()->count();
    }

    public function adminAcademiesTeamsWithMember($playerId)
    {
        return $this->teams()->get()->map(fn($team) => [
            'team' => $team,
            'is_member' => TeamMember::where('player_id', $playerId)
                ->where('team_id', $team->id)
                ->exists(),
        ]);
    }

    public function adminAcademiesMembers($playerId)
    {
        $isMember = AcademyMember::where('academy_id', $this->id)
            ->where('player_id', $playerId)
            ->exists();
            
        return [[
            'academy' => $this,
            'is_member' => $isMember,
        ]];
    }

    public function getPlayerMembersCountAttribute()
    {
        return $this->playerMembers()->count();
    }
}
