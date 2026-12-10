<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C15 Enmienda 1: las preguntas con correct_key fijada al prepararlas se revelan solas al
 * llegar closes_at (lazy, al leer el estado). Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_questions', function (Blueprint $table) {
            $table->boolean('auto_reveal')->default(false)->after('correct_key');
        });
    }

    public function down(): void
    {
        Schema::table('live_questions', function (Blueprint $table) {
            $table->dropColumn('auto_reveal');
        });
    }
};
