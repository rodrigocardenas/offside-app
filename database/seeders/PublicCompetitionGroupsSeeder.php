<?php

namespace Database\Seeders;

use App\Models\Competition;
use App\Models\Group;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Contrato C6: un grupo publico activo por competicion (Champions, La Liga, Premier League).
 * Idempotente: si ya hay un grupo publico activo de esa competicion, no crea otro.
 * No se registra en DatabaseSeeder: se ejecuta a mano con --class.
 */
class PublicCompetitionGroupsSeeder extends Seeder
{
    /** competitions.type => nombre de la competicion y prefijo del grupo, en orden de home. */
    public const COMPETITIONS = [
        'champions' => 'Champions League',
        'laliga' => 'La Liga',
        'premier' => 'Premier League',
    ];

    public function run(): void
    {
        $this->seedTypes(array_keys(self::COMPETITIONS));
    }

    /**
     * @param  array<int, string>  $types  subconjunto de las claves de COMPETITIONS
     */
    public function seedTypes(array $types): void
    {
        DB::transaction(function () use ($types): void {
            $admin = User::query()
                ->where('is_admin', true)
                ->orWhereHas('roles', function ($query): void {
                    $query->where('name', 'admin');
                })
                ->orderBy('id')
                ->first();

            if (! $admin) {
                throw new RuntimeException(
                    'Create or promote an admin user before seeding the public competition groups.'
                );
            }

            $seasonStartYear = now()->month >= 7 ? now()->year : now()->year - 1;
            $seasonEndYear = $seasonStartYear + 1;
            $seasonLabel = substr((string) $seasonStartYear, -2).'/'.substr((string) $seasonEndYear, -2);
            $expiresAt = now()->setDate($seasonEndYear, 6, 30)->endOfDay();

            foreach ($types as $type) {
                if (! isset(self::COMPETITIONS[$type])) {
                    throw new RuntimeException("Unknown competition type for public groups: {$type}");
                }

                $this->seedCompetitionGroup($type, self::COMPETITIONS[$type], $admin, $seasonLabel, $expiresAt);
            }
        });
    }

    private function seedCompetitionGroup(string $type, string $label, User $admin, string $seasonLabel, $expiresAt): void
    {
        $competition = Competition::firstOrCreate(['type' => $type], ['name' => $label]);

        $existingGroup = Group::public()
            ->active()
            ->where('competition_id', $competition->id)
            ->first();

        if ($existingGroup) {
            $this->command?->info("An active public {$label} group already exists: {$existingGroup->name}");

            return;
        }

        do {
            $code = Str::upper(Str::random(6));
        } while (Group::where('code', $code)->exists());

        $group = Group::create([
            'name' => "{$label} {$seasonLabel} | Offside Club",
            'code' => $code,
            'created_by' => $admin->id,
            'competition_id' => $competition->id,
            'category' => 'public',
            'expires_at' => $expiresAt,
        ]);

        $group->users()->syncWithoutDetaching([
            $admin->id => ['is_admin' => true],
        ]);

        $this->command?->info("Created public {$label} group: {$group->name} (id {$group->id})");
    }
}
