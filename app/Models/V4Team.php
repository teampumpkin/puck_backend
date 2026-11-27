<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class V4Team extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'v4_teams';

    protected $fillable = [
        'team_name',
        'profile_photo',
        'administrator_first_name',
        'administrator_last_name',
        'email',
        'leagues',
        'website',
        'address',
        'team_years_running',
        'phone',
        'city',
        'state',
        'zipcode',
        'country',
        'academy_id',
        'conversation_id',
        'external_ref',
    ];

    protected $appends = ['members_count', 'player_members_count'];

    protected $casts = [
        'leagues' => 'array',
    ];

    public function academy()
    {
        return $this->belongsTo(V4Academy::class, 'academy_id');
    }

    public function members()
    {
        return $this->hasMany(TeamMember::class, 'team_id');
    }

    public function admins()
    {
        return $this->hasMany(V4TeamAdmin::class, 'team_id');
    }

    public function isMember($userId): bool
    {
        return $this->members()
            ->where('player_id', $userId)
            ->exists();
    }

    public function playerMembers()
    {
        return $this->hasMany(TeamMember::class, 'team_id')
            ->whereHas('player', function ($q) {
                $q->where('role', 'player');
            })
            ->with(['player', 'player.playerProfile']);
    }

    public function getMembersCountAttribute()
    {
        return $this->members()->count();
    }

    public function getPlayerMembersCountAttribute()
    {
        return $this->playerMembers()->count();
    }
}
