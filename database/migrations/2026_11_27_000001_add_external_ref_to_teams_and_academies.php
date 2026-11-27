<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Client-supplied ref (EP URL or client code) used by the admin CSV import to
// link teams to academies and players to teams, and to make re-uploads idempotent.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['v4_teams', 'v4_academies'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('external_ref')->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        foreach (['v4_teams', 'v4_academies'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['external_ref']);
                $table->dropColumn('external_ref');
            });
        }
    }
};
