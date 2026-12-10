<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C15: Desafio en vivo. Aditiva: solo crea tablas nuevas. Tiempos con milisegundos (3) para
 * medir la velocidad de respuesta en servidor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);
            $table->string('code', 6)->unique();
            $table->string('status', 10)->default('draft'); // draft|live|ended
            $table->string('overlay_key', 40);
            $table->foreignId('community_post_id')->nullable()->constrained('community_posts')->nullOnDelete();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'starts_at']);
        });

        Schema::create('live_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('live_session_id')->constrained('live_sessions')->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(1);
            $table->string('text', 140);
            $table->json('options');
            $table->string('correct_key', 1)->nullable();
            $table->string('status', 10)->default('pending'); // pending|open|closed|revealed
            $table->unsignedSmallInteger('duration_s')->default(20);
            $table->timestamp('opened_at', 3)->nullable();
            $table->timestamp('closes_at', 3)->nullable();
            $table->timestamps(3);

            $table->index(['live_session_id', 'status', 'opened_at']);
            $table->index(['live_session_id', 'position']);
        });

        Schema::create('live_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('live_question_id')->constrained('live_questions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('option_key', 1);
            $table->unsignedInteger('response_ms');
            $table->boolean('is_correct')->nullable();
            $table->unsignedSmallInteger('points')->default(0);
            $table->timestamp('created_at', 3)->nullable();

            $table->unique(['live_question_id', 'user_id']);
            $table->index(['user_id', 'live_question_id']);
            $table->index(['live_question_id', 'option_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_answers');
        Schema::dropIfExists('live_questions');
        Schema::dropIfExists('live_sessions');
    }
};
