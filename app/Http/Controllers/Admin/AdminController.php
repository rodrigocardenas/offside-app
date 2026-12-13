<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Answer;
use App\Models\CommunityPost;
use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\LiveSession;
use App\Models\Question;
use App\Models\Team;
use App\Models\TemplateQuestion;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AdminController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'role:admin']);
    }

    public function index()
    {
        $stats = [
            'questions_total' => Question::count(),
            'questions_featured' => Question::where('is_featured', true)->count(),
            'teams_total' => Team::count(),
            'template_questions_total' => TemplateQuestion::count(),
            'recent_questions' => Question::latest()->take(5)->get(),
            'recent_teams' => Team::latest()->take(5)->get(),
        ];

        // C17: contadores y proximo live (cache 60 s; cada valor falla de forma aislada a null)
        $stats += [
            'stats' => Cache::remember('admin:dashboard:stats', 60, fn () => $this->dashboardStats()),
            'nextLive' => Cache::remember('admin:dashboard:next-live', 60, fn () => $this->nextLive()),
        ];

        return view('admin.dashboard', $stats);
    }

    /** @return array<string, int|null> */
    private function dashboardStats(): array
    {
        return [
            'users_total' => $this->safe(fn () => User::count()),
            'users_new_7d' => $this->safe(fn () => User::where('created_at', '>=', now()->subDays(7))->count()),
            // No hay "ultimo acceso": se considera activo quien ha respondido alguna pregunta en 30 dias
            'users_active_30d' => $this->safe(fn () => Answer::where('created_at', '>=', now()->subDays(30))->distinct()->count('user_id')),
            'groups_total' => $this->safe(fn () => Group::count()),
            'questions_pending_verification' => $this->safe(fn () => Question::whereNull('result_verified_at')
                ->where('available_until', '<', now())->count()),
            'matches_upcoming_7d' => $this->safe(fn () => FootballMatch::whereBetween('date', [now(), now()->addDays(7)])->count()),
            'teams_total' => $this->safe(fn () => Team::count()),
            'template_questions_total' => $this->safe(fn () => TemplateQuestion::count()),
            'community_published' => $this->safe(fn () => CommunityPost::published()->count()),
        ];
    }

    /** @return array{id:int,title:string,starts_at:?string}|null */
    private function nextLive(): ?array
    {
        try {
            $live = LiveSession::query()
                ->where('status', '!=', 'ended')
                ->whereNotNull('starts_at')
                ->where(fn ($q) => $q->where('status', 'live')->orWhere('starts_at', '>=', now()))
                ->orderByRaw("status = 'live' desc")
                ->orderBy('starts_at')
                ->first(['id', 'title', 'starts_at']);

            return $live ? ['id' => $live->id, 'title' => $live->title, 'starts_at' => $live->starts_at->toIso8601String()] : null;
        } catch (\Throwable $e) {
            Log::warning('Admin dashboard: next live failed', ['message' => $e->getMessage()]);

            return null;
        }
    }

    private function safe(\Closure $query): ?int
    {
        try {
            return (int) $query();
        } catch (\Throwable $e) {
            Log::warning('Admin dashboard stat failed', ['message' => $e->getMessage()]);

            return null;
        }
    }
}
