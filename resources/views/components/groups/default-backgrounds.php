<?php

/*
 * Fondos por defecto de los grupos sin portada propia.
 * Unica fuente de verdad, usada por components/groups/group-card.blade.php y groups/show.blade.php.
 * Uso: $url = (require resource_path('views/components/groups/default-backgrounds.php'))($group->id);
 * (usar require, no require_once: se evalua una vez por tarjeta).
 */

return static function (int $groupId): string {
    $backgrounds = [
        'images/group_background_1.webp',
        'images/group_background_2.webp',
        'images/group_background_3.webp',
    ];

    return asset($backgrounds[max($groupId - 1, 0) % count($backgrounds)]);
};
