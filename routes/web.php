<?php

use App\Http\Controllers\Admin\CompetitionController as AdminCompetitionController;
use App\Http\Controllers\Admin\TemplateQuestionController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\MobileOAuthController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\CompetitionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\MarketController;
use App\Http\Controllers\MatchesController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\RankingController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\WorldCupSocialController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

// Rutas públicas sin autenticación
Route::get('/.well-known/assetlinks.json', function () {
    $filePath = public_path('.well-known/assetlinks.json');
    if (! file_exists($filePath)) {
        abort(404);
    }
    $content = file_get_contents($filePath);

    return response($content, 200, [
        'Content-Type' => 'application/json',
        'Access-Control-Allow-Origin' => '*',
    ]);
})->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

// Ruta alternativa: /assetlinks.json (para Android App Links como fallback)
Route::get('/assetlinks.json', function () {
    $filePath = public_path('.well-known/assetlinks.json');
    if (! file_exists($filePath)) {
        abort(404);
    }
    $content = file_get_contents($filePath);

    return response($content, 200, [
        'Content-Type' => 'application/json',
        'Access-Control-Allow-Origin' => '*',
    ]);
})->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('login', [LoginController::class, 'login'])->middleware('rate-limit-users');
});

// Google OAuth Routes (accesibles para guests y autenticados)
Route::get('/auth/google', [GoogleAuthController::class, 'redirect'])->name('auth.google');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('auth.google.callback');

// C16: Iniciar sesion con Apple (el callback es un POST cross-site de Apple: sin CSRF)
Route::get('/auth/apple', [\App\Http\Controllers\Auth\AppleAuthController::class, 'redirect'])->middleware('throttle:20,1')->name('auth.apple');
Route::post('/auth/apple/callback', [\App\Http\Controllers\Auth\AppleAuthController::class, 'callback'])->middleware('throttle:20,1')->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)->name('auth.apple.callback');
Route::post('/api/auth/mobile/apple-login', [\App\Http\Controllers\Auth\AppleAuthController::class, 'nativeLogin'])->middleware('throttle:10,1')->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)->name('api.mobile.apple.login');

// Mobile OAuth Routes (para Capacitor - sin CSRF)
Route::post('/api/auth/mobile/google-login', [MobileOAuthController::class, 'mobileGoogleLogin'])->name('api.mobile.google.login')->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
Route::get('/api/auth/mobile/google-url', [MobileOAuthController::class, 'getGoogleAuthUrl'])->name('api.mobile.google.url');
// La app canjea aqui, en su WebView, el token de un solo uso del login con Google
Route::get('/auth/mobile/consume', [MobileOAuthController::class, 'consumeLoginToken'])->name('auth.mobile.consume')->middleware('throttle:20,1');

Route::post('logout', [LoginController::class, 'logout'])->name('logout')->middleware('auth');

// ─── Copa del Mundo 2026 — Flujo social (landing pública + voto) ────────────
// C15: Desafio en vivo (jugador sin instalar: solo nombre) + overlay del stream (clave)
Route::prefix('live')->name('live.')->group(function () {
    Route::get('/', [\App\Http\Controllers\LiveController::class, 'index'])->name('index');
    Route::get('/{code}', [\App\Http\Controllers\LiveController::class, 'show'])->name('show');
    Route::post('/{code}/join', [\App\Http\Controllers\LiveController::class, 'join'])->middleware('throttle:30,1')->name('join');
    Route::get('/{code}/overlay', [\App\Http\Controllers\LiveController::class, 'overlay'])->name('overlay');
    Route::get('/{code}/overlay/state', [\App\Http\Controllers\LiveController::class, 'overlayState'])->name('overlay.state');
    Route::middleware('auth')->group(function () {
        Route::get('/{code}/state', [\App\Http\Controllers\LiveController::class, 'state'])->name('state');
        Route::post('/{code}/questions/{question}/answer', [\App\Http\Controllers\LiveController::class, 'answer'])->middleware('throttle:30,1')->name('answer');
    });
});

Route::prefix('wc')->name('wc.')->group(function () {
    Route::get('/', [WorldCupSocialController::class, 'hoy'])->name('hoy');
    Route::get('/{match}', [WorldCupSocialController::class, 'landing'])->name('match');
    Route::post('/{match}/auth', [WorldCupSocialController::class, 'quickAuth'])->name('auth');
    Route::post('/{match}/votar', [WorldCupSocialController::class, 'votar'])->middleware('auth')->name('votar');
    Route::get('/{match}/resultado', [WorldCupSocialController::class, 'resultado'])->middleware('auth')->name('resultado');
});

// Protected Routes
Route::middleware(['auth'])->group(function () {
    // Página principal (grupos)
    Route::get('/', [GroupController::class, 'index'])->name('home');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Calendario de Partidos
    Route::get('/matches/calendar', [MatchesController::class, 'view'])->name('matches.calendar');

    // Grupos
    // GroupController no tiene destroy: sin except, DELETE /groups/{id} daba 500.
    Route::resource('groups', GroupController::class)->except(['destroy']);
    Route::post('groups/join', [GroupController::class, 'join'])->name('groups.join');
    Route::delete('groups/{group}/leave', [GroupController::class, 'leave'])->name('groups.leave');
    Route::delete('groups/{group}/members/{user}', [GroupController::class, 'removeMember'])->name('groups.members.remove');
    Route::post('groups/{group}/members/{user}/toggle-admin', [GroupController::class, 'toggleAdmin'])->name('groups.members.toggle-admin');
    Route::get('groups/by-match/{matchId}', [GroupController::class, 'getGroupsByMatch']);
    Route::get('groups/{group}/ranking-quiz', [GroupController::class, 'showQuizRanking'])->name('groups.ranking-quiz');  // 🎮 Quiz Ranking View
    Route::get('groups/{group}/quiz-ranking', [GroupController::class, 'getQuizRanking'])->name('groups.quiz-ranking');  // 🎮 Quiz Ranking API
    Route::get('groups/{group}/pre-matches', [GroupController::class, 'showPreMatches'])->name('groups.pre-matches');  // 🔥 Pre Matches
    Route::get('groups/{group}/pre-matches/data', [GroupController::class, 'preMatchesData'])->name('groups.pre-matches.data'); // C9 (antes de {preMatch})
    Route::get('groups/{group}/pre-matches/{preMatch}/data', [GroupController::class, 'preMatchDetailData'])->name('groups.pre-matches.detail-data'); // C10
    Route::get('groups/{group}/pre-matches/{preMatch}', [GroupController::class, 'showPreMatchDetail'])->name('groups.pre-matches.show');  // 🔥 Ver detalle
    Route::get('groups/{group}/summary', [\App\Http\Controllers\GroupSummaryController::class, 'show'])->name('groups.summary');  // 📊 Group Summary

    // Preguntas
    Route::resource('questions', QuestionController::class);
    Route::post('questions/{question}/answer', [QuestionController::class, 'answer'])->name('questions.answer');
    // C5: preguntas predictivas del grupo en JSON (islas Vue)
    Route::get('groups/{group}/questions', [\App\Http\Controllers\GroupQuestionController::class, 'index'])->name('groups.questions.index');
    Route::get('questions/{question}/results', [QuestionController::class, 'results'])->name('questions.results');

    // Feedback
    Route::post('feedback', [\App\Http\Controllers\FeedbackController::class, 'store'])->name('feedback.store');

    // Chat
    Route::get('/groups/{group}/chat/messages', [ChatController::class, 'messages'])->name('chat.messages'); // C11
    Route::post('/groups/{group}/chat', [ChatController::class, 'store'])->middleware('throttle:20,1')->name('chat.store');
    Route::post('/groups/{group}/chat/mark-as-read', [ChatController::class, 'markAsRead'])->name('chat.mark-as-read');
    Route::get('/groups/{group}/chat/unread-count', [ChatController::class, 'getUnreadCount'])->name('chat.unread-count');

    // Rankings
    Route::get('groups/{group}/ranking', [RankingController::class, 'groupRanking'])->name('rankings.group');
    Route::get('groups/{group}/ranking/data', [RankingController::class, 'groupRankingData'])->name('groups.ranking.data'); // C7
    Route::get('rankings/daily', [RankingController::class, 'dailyRanking'])->name('rankings.daily');
    Route::get('questions/{question}/ranking', [RankingController::class, 'questionRanking'])->name('rankings.question');
    Route::get('users/{user}/stats', [RankingController::class, 'userStats'])->name('rankings.user-stats');

    // Market
    Route::get('market', [MarketController::class, 'index'])->name('market.index');
    Route::get('market/{id}', [MarketController::class, 'show'])->name('market.show');

    // Rutas de perfil
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    // C14: Comunidad (muro)
    Route::view('/community', 'community.index')->name('community.index'); // T83: vista (isla CommunityFeed)
    Route::get('/community/data', [\App\Http\Controllers\CommunityController::class, 'data'])->name('community.data');
    Route::post('/community/posts/{post}/like', [\App\Http\Controllers\CommunityController::class, 'like'])->middleware('throttle:60,1')->name('community.like');
    Route::post('/community/posts/{post}/remind', [\App\Http\Controllers\CommunityController::class, 'remind'])->middleware('throttle:30,1')->name('community.remind');
    Route::get('/profile/data', [ProfileController::class, 'data'])->name('profile.data'); // C13
    Route::get('/profile/google/link', [\App\Http\Controllers\Auth\GoogleAuthController::class, 'link'])->middleware('throttle:10,1')->name('profile.google.link'); // C13
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/profile/clubs/{competitionId}', [ProfileController::class, 'getClubsByCompetition'])->name('profile.clubs');
    Route::get('/profile/national-teams', [ProfileController::class, 'getNationalTeams'])->name('profile.national-teams');

    // Onboarding
    Route::patch('/onboarding', [OnboardingController::class, 'update'])->name('onboarding.update');
    Route::patch('/onboarding/favorite-team', [OnboardingController::class, 'updateFavoriteTeam'])->name('onboarding.favorite-team');

    // Rutas de configuración
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::put('/settings/notifications', [SettingsController::class, 'updateNotifications'])->name('settings.notifications.update');

    Route::resource('competitions', CompetitionController::class);

    // Invitaciones (contrato C2): el GET solo muestra la confirmacion, el POST une.
    Route::get('/groups/invite/{code}', [GroupController::class, 'showInvite'])->name('groups.invite');
    Route::get('/invite/{code}', [GroupController::class, 'showInvite'])->name('invite'); // Atajo para deep links
    Route::post('/invite/{code}', [GroupController::class, 'acceptInvite'])->name('invite.accept');

    Route::get('/test-questions', [GroupController::class, 'testGenerateQuestions'])->middleware(['auth']);

    // Handle question reactions (like/dislike)
    Route::post('/questions/{question}/react', [QuestionController::class, 'react'])->name('questions.react');

    // Update reward or penalty
    Route::post('/groups/{group}/reward-or-penalty', [\App\Http\Controllers\GroupController::class, 'updateRewardOrPenalty'])->name('groups.updateRewardOrPenalty');

    // API endpoints for modal
    Route::get('groups/by-match/{matchId}', [GroupController::class, 'getGroupsByMatch']);
});

Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/cloudflare-images', [AdminController::class, 'cloudflareImagesDashboard'])->name('cloudflare-dashboard');
    Route::get('/competitions/{competition}/teams', [AdminCompetitionController::class, 'getTeams'])->name('competitions.teams');
    Route::get('/competitions/{competition}/matches', [AdminCompetitionController::class, 'getMatches'])->name('competitions.matches');
    Route::get('/matches/{match}', [AdminCompetitionController::class, 'getMatch'])->name('matches.show');
    Route::resource('template-questions', TemplateQuestionController::class);

    // C15: Desafio en vivo
    Route::prefix('live')->name('live.')->controller(\App\Http\Controllers\Admin\LiveSessionController::class)->scopeBindings()->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{session}/edit', 'edit')->name('edit');
        Route::put('/{session}', 'update')->name('update');
        Route::delete('/{session}', 'destroy')->name('destroy');
        Route::post('/{session}/questions', 'storeQuestion')->name('questions.store');
        Route::put('/{session}/questions/{question}', 'updateQuestion')->name('questions.update');
        Route::delete('/{session}/questions/{question}', 'destroyQuestion')->name('questions.destroy');
        Route::post('/{session}/start', 'start')->name('start');
        Route::post('/{session}/end', 'end')->name('end');
        Route::post('/{session}/next', 'next')->name('next'); // C15 Enmienda 1
        Route::post('/{session}/questions/{question}/open', 'open')->name('questions.open');
        Route::post('/{session}/questions/{question}/close', 'close')->name('questions.close');
        Route::post('/{session}/questions/{question}/reveal', 'reveal')->name('questions.reveal');
        Route::get('/{session}/control-state', 'controlState')->name('control-state');
        Route::get('/{session}/winners', 'winners')->name('winners');
    });

    // C14: gestor de Comunidad
    Route::post('/community/{community}/pin', [\App\Http\Controllers\Admin\CommunityPostController::class, 'pin'])->name('community.pin');
    Route::post('/community/{community}/publish', [\App\Http\Controllers\Admin\CommunityPostController::class, 'publish'])->name('community.publish');
    Route::resource('community', \App\Http\Controllers\Admin\CommunityPostController::class)->except('show')->parameters(['community' => 'community']);
});

// Ruta para servir avatares
Route::get('/avatars/{filename}', function ($filename) {
    // 1. WHITELIST CHECK: Only allow safe filenames
    // Pattern: alphanumeric, dot, dash, underscore (max 255 chars)
    if (! preg_match('/^[a-zA-Z0-9._-]{1,255}$/', $filename)) {
        abort(403, 'Invalid filename format');
    }

    // 2. SAFE PATH CONSTRUCTION
    $basePath = storage_path('app/public/avatars');
    $path = $basePath.DIRECTORY_SEPARATOR.$filename;

    // 3. PATH VALIDATION: Ensure path is within avatars directory
    // This prevents directory traversal even if filename validation fails
    $realPath = realpath($path);
    $realBasePath = realpath($basePath);

    if (! $realPath || ! $realBasePath || strpos($realPath, $realBasePath) !== 0) {
        abort(403, 'Access denied');
    }

    // 4. FILE EXISTENCE CHECK
    if (! file_exists($realPath) || ! is_file($realPath)) {
        abort(404, 'Avatar not found');
    }

    // 5. FILE TYPE VALIDATION (optional but recommended)
    $allowed_mimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $mime = mime_content_type($realPath);
    if (! in_array($mime, $allowed_mimes)) {
        abort(403, 'Invalid file type');
    }

    // 6. SAFE FILE DELIVERY
    $file = file_get_contents($realPath);

    return response($file, 200)
        ->header('Content-Type', $mime)
        ->header('Cache-Control', 'public, max-age=31536000')
        ->header('X-Content-Type-Options', 'nosniff')
        ->header('Content-Disposition', 'inline; filename="'.basename($realPath).'"');
})->where('filename', '[a-zA-Z0-9._-]{1,255}');

// Ruta para limpiar cache del service worker
Route::get('/clear-cache', function () {
    return view('clear-cache');
})->name('clear-cache');

// 🌍 Sincronización de Timezone - Ruta protegida por autenticación web
Route::middleware('auth')->post('/timezone/sync', function (\Illuminate\Http\Request $request) {
    $request->validate([
        'timezone' => 'required|string|timezone',
    ]);

    $user = $request->user();
    $oldTimezone = $user->timezone;

    $updated = $user->update([
        'timezone' => $request->timezone,
    ]);

    if ($updated) {
        \Illuminate\Support\Facades\Log::info("✅ Timezone actualizado para usuario {$user->id} ({$user->name}): {$oldTimezone} → {$request->timezone}");
    } else {
        \Illuminate\Support\Facades\Log::error("❌ Error al actualizar timezone para usuario {$user->id}");
    }

    return response()->json([
        'success' => $updated,
        'message' => $updated ? 'Zona horaria actualizada correctamente' : 'Error al actualizar',
        'timezone' => $request->timezone,
        'previous_timezone' => $oldTimezone,
        'synced_at' => now()->toIso8601String(),
    ]);
})->name('timezone.sync');
