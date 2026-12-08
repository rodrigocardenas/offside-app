<?php

namespace Database\Seeders;

use App\Models\TemplateQuestion;
use Illuminate\Database\Seeder;

/**
 * T46: 10 plantillas predictivas verificables con api-sports. Idempotente por texto
 * (si ya existe, no la duplica ni la cambia). NO esta en DatabaseSeeder:
 *   php artisan db:seed --class=NewVerifiableTemplatesSeeder
 */
class NewVerifiableTemplatesSeeder extends Seeder
{
    /**
     * Marcadores fijos del "marcador exacto", siempre local-visitante.
     * El texto de la opcion es "{{home_team}} 2-1 {{away_team}}": deja claro a quien pertenece cada cifra.
     */
    public const EXACT_SCORES = ['1-0', '2-0', '2-1', '0-0', '1-1', '2-2', '0-1', '0-2', '1-2'];

    public static function templates(): array
    {
        $yesNo = [['text' => 'Sí', 'is_correct' => false], ['text' => 'No', 'is_correct' => false]];

        $exactScore = array_map(
            fn (string $score) => ['text' => "{{home_team}} {$score} {{away_team}}", 'is_correct' => false],
            self::EXACT_SCORES
        );
        $exactScore[] = ['text' => 'Otro resultado', 'is_correct' => false];

        return [
            '¿Marcarán ambos equipos?' => $yesNo,
            '¿Habrá más de 2 goles en el partido?' => [
                ['text' => 'Más de 2 goles', 'is_correct' => false],
                ['text' => '2 goles o menos', 'is_correct' => false],
            ],
            '¿Cuál será el marcador exacto?' => $exactScore,
            '¿Qué equipo tendrá más córners?' => [
                ['text' => '{{home_team}}', 'is_correct' => false],
                ['text' => 'Empate', 'is_correct' => false],
                ['text' => '{{away_team}}', 'is_correct' => false],
            ],
            '¿Habrá un penal fallado en el partido?' => $yesNo,
            '¿Se anulará algún gol por el VAR?' => $yesNo,
            '¿Cuántas tarjetas habrá en total?' => [
                ['text' => 'Menos de 2', 'is_correct' => false],
                ['text' => 'De 2 a 4', 'is_correct' => false],
                ['text' => 'Más de 4', 'is_correct' => false],
            ],
            '¿{{home_team}} terminará sin recibir goles?' => $yesNo,
            '¿Algún jugador marcará doblete?' => $yesNo,
            '¿Habrá remontada?' => $yesNo,
        ];
    }

    public function run(): void
    {
        foreach (self::templates() as $text => $options) {
            TemplateQuestion::firstOrCreate(
                ['type' => 'predictive', 'text' => $text],
                ['options' => $options, 'is_featured' => false, 'is_active' => true]
            );
        }

        $this->command?->info('NewVerifiableTemplatesSeeder: 10 plantillas predictivas verificadas/creadas.');
    }
}
