<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Compatibilidad: delega en PublicCompetitionGroupsSeeder solo para Champions (contrato C6).
 */
class ChampionsLeaguePublicGroupSeeder extends Seeder
{
    public function run(): void
    {
        $seeder = new PublicCompetitionGroupsSeeder;

        if ($this->command) {
            $seeder->setCommand($this->command);
        }

        $seeder->seedTypes(['champions']);
    }
}
