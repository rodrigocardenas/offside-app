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
            $table->unsignedTinyInteger('onboarding_step')->nullable()->after('notification_preferences');
            $table->timestamp('onboarding_completed_at')->nullable()->after('onboarding_step');
            $table->timestamp('onboarding_dismissed_at')->nullable()->after('onboarding_completed_at');
        });

        // Existing users must not see the onboarding wizard.
        DB::table('users')->update(['onboarding_completed_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['onboarding_step', 'onboarding_completed_at', 'onboarding_dismissed_at']);
        });
    }
};
