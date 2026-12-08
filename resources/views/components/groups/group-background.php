<?php

/*
 * Fondo de un grupo: UNICA fuente de verdad (T43).
 * Lo usan groups/show (hero), components/groups/group-card, el carrusel de preguntas
 * (group-match-questions -> GroupQuestions.vue) y el carrusel del home (featured-group -> FeaturedPublicGroup.vue).
 *
 * Prioridad:
 *   1. Grupo publico de una competicion con portada propia (champions / laliga / premier): esa portada,
 *      aunque el grupo tenga una portada subida, para que coincida con la tarjeta del home.
 *   2. Portada personalizada subida por el creador.
 *   3. Fondo por defecto segun el id (default-backgrounds.php).
 *
 * Uso:
 *   $background = require resource_path('views/components/groups/group-background.php');
 *   $url = $background['for']($group);            // URL absoluta del fondo
 *   $cover = $background['competition']($group);  // portada de competicion o null
 * (usar require, no require_once: devuelve el array cada vez).
 */

$competitionCovers = [
    'champions' => 'images/championsleague_portada.webp',
    'laliga' => 'images/laliga_portada.webp',
    'premier' => 'images/premier_portada.webp',
];

$competition = static function ($group) use ($competitionCovers): ?string {
    if (! $group || ! method_exists($group, 'isPublic') || ! $group->isPublic()) {
        return null;
    }

    $type = $group->competition?->type;

    return isset($competitionCovers[$type]) ? asset($competitionCovers[$type]) : null;
};

$for = static function ($group) use ($competition): string {
    $competitionCover = $competition($group);
    if ($competitionCover) {
        return $competitionCover;
    }

    $coverImageUrl = $group->getCoverImageUrl('large');
    if ($coverImageUrl && ! str_contains($coverImageUrl, 'group-default-cover')) {
        return $coverImageUrl;
    }

    return (require resource_path('views/components/groups/default-backgrounds.php'))((int) $group->id);
};

return [
    'covers' => array_map(static fn (string $path) => asset($path), $competitionCovers),
    'competition' => $competition,
    'for' => $for,
];
