<?php

namespace Database\Seeders;

use App\Models\Competition;
use App\Models\Group;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ChampionsLeaguePublicGroupSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $admin = User::query()
                ->where('is_admin', true)
                ->orWhereHas('roles', function ($query): void {
                    $query->where('name', 'admin');
                })
                ->orderBy('id')
                ->first();

            if (!$admin) {
                throw new RuntimeException(
                    'Create or promote an admin user before seeding the public Champions group.'
                );
            }

            $competition = Competition::firstOrCreate(
                ['type' => 'champions'],
                ['name' => 'Champions League']
            );

            $existingGroup = Group::public()
                ->active()
                ->where('competition_id', $competition->id)
                ->first();

            if ($existingGroup) {
                $this->command?->info("An active public Champions group already exists: {$existingGroup->name}");
                return;
            }

            $seasonStartYear = now()->month >= 7 ? now()->year : now()->year - 1;
            $seasonEndYear = $seasonStartYear + 1;
            $seasonLabel = $seasonStartYear . '/' . substr((string) $seasonEndYear, -2);
            $expiresAt = now()
                ->setDate($seasonEndYear, 6, 30)
                ->endOfDay();

            do {
                $code = Str::upper(Str::random(6));
            } while (Group::where('code', $code)->exists());

            $group = Group::create([
                'name' => "Champions League {$seasonLabel} | Offside Club",
                'code' => $code,
                'created_by' => $admin->id,
                'competition_id' => $competition->id,
                'category' => 'public',
                'expires_at' => $expiresAt,
            ]);

            $group->users()->syncWithoutDetaching([
                $admin->id => ['is_admin' => true],
            ]);

            $this->command?->info("Created public Champions group: {$group->name}");
        });
    }
}