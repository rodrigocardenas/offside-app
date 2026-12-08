<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T45: plantillas activas/inactivas. La generacion de preguntas solo usa las activas;
 * questions:audit-templates --apply desactiva duplicados y no verificables (no borra nada).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('template_questions', 'is_active')) {
            return;
        }

        Schema::table('template_questions', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('is_featured');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('template_questions', 'is_active')) {
            return;
        }

        Schema::table('template_questions', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
