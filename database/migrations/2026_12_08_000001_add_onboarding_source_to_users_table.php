<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('onboarding_source', 20)->nullable()->after('onboarding_dismissed_at');
        });

        // Backfill (contract C1.2): users with a pending onboarding who belong to a
        // non-public, non-quiz group they did not create came in through an invitation.
        DB::table('users')
            ->whereNull('onboarding_completed_at')
            ->whereNull('onboarding_dismissed_at')
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('group_user')
                    ->join('groups', 'groups.id', '=', 'group_user.group_id')
                    ->whereColumn('group_user.user_id', 'users.id')
                    ->where(function ($category) {
                        $category->whereNull('groups.category')
                            ->orWhereNotIn('groups.category', ['public', 'quiz']);
                    })
                    ->where(function ($creator) {
                        $creator->whereNull('groups.created_by')
                            ->orWhereColumn('groups.created_by', '!=', 'users.id');
                    });
            })
            ->update(['onboarding_source' => 'invite']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('onboarding_source');
        });
    }
};
