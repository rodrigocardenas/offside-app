<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C14: Comunidad (muro). Aditiva: solo crea tablas nuevas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_posts', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20); // announcement|live|clip|repost
            $table->string('title', 120);
            $table->text('body')->nullable();
            $table->string('image_path')->nullable(); // "cloudflare:<id>" o ruta en el disco public
            $table->string('embed_url', 500)->nullable();
            $table->string('source_name', 120)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->timestamp('live_starts_at')->nullable();
            $table->boolean('is_pinned')->default(false);
            $table->string('status', 20)->default('draft'); // draft|published
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'is_pinned', 'published_at', 'id']);
            $table->index(['type', 'live_starts_at']);
        });

        Schema::create('community_post_likes', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['post_id', 'user_id']);
        });

        Schema::create('community_live_reminders', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['post_id', 'user_id']);
            $table->index(['notified_at', 'post_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_live_reminders');
        Schema::dropIfExists('community_post_likes');
        Schema::dropIfExists('community_posts');
    }
};
