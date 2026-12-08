<?php

return [
    /*
    | Rotacion de plantillas predictivas (T45).
    | Se elige la plantilla activa menos usada en el grupo durante los ultimos N dias.
    */
    'rotation_window_days' => 30,

    /*
    | Plantilla con mas peso en partidos destacados (resultado del partido).
    | Su uso cuenta la mitad en esos partidos, asi sale mas a menudo sin monopolizar.
    */
    'featured_match_template_id' => 44,

    /*
    | Semilla del desempate. null = aleatorio; un entero = determinista (tests).
    */
    'rotation_seed' => null,
];
