<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T44: id del equipo en api-sports.io (teams.external_id no es fiable).
 * Lo rellenan el importador y teams:audit-api-mapping --apply.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('teams', 'api_sports_id')) {
            return;
        }

        Schema::table('teams', function (Blueprint $table) {
            $table->unsignedInteger('api_sports_id')->nullable()->unique()->after('external_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('teams', 'api_sports_id')) {
            return;
        }

        Schema::table('teams', function (Blueprint $table) {
            $table->dropUnique(['api_sports_id']);
            $table->dropColumn('api_sports_id');
        });
    }
};
