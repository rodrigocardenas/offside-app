<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C21: participantes del Pre Match (quienes se unen). Backfill: creador (si es miembro del
     * grupo) + autores de propuestas + votantes de cada pre match existente.
     */
    public function up(): void
    {
        Schema::create('pre_match_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pre_match_id')->constrained('pre_matches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['pre_match_id', 'user_id']);
        });

        $now = now();

        // Creador que sigue siendo miembro del grupo.
        DB::statement('
            INSERT IGNORE INTO pre_match_participants (pre_match_id, user_id, created_at, updated_at)
            SELECT pm.id, pm.created_by, ?, ?
            FROM pre_matches pm
            JOIN group_user gu ON gu.group_id = pm.group_id AND gu.user_id = pm.created_by
        ', [$now, $now]);

        // Autores de propuestas.
        DB::statement('
            INSERT IGNORE INTO pre_match_participants (pre_match_id, user_id, created_at, updated_at)
            SELECT DISTINCT p.pre_match_id, p.user_id, ?, ?
            FROM pre_match_propositions p
        ', [$now, $now]);

        // Votantes.
        DB::statement('
            INSERT IGNORE INTO pre_match_participants (pre_match_id, user_id, created_at, updated_at)
            SELECT DISTINCT p.pre_match_id, v.user_id, ?, ?
            FROM pre_match_votes v
            JOIN pre_match_propositions p ON p.id = v.pre_match_proposition_id
        ', [$now, $now]);
    }

    public function down(): void
    {
        Schema::dropIfExists('pre_match_participants');
    }
};
