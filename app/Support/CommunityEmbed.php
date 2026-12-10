<?php

namespace App\Support;

/**
 * C14: parseo de embed_url con lista blanca de dominios. Nunca se guarda ni devuelve HTML:
 * el front construye el iframe (youtube-nocookie) o el embed oficial con provider + video_id.
 */
class CommunityEmbed
{
    private const HOSTS = [
        'youtube.com' => 'youtube', 'www.youtube.com' => 'youtube', 'm.youtube.com' => 'youtube',
        'youtu.be' => 'youtube',
        'tiktok.com' => 'tiktok', 'www.tiktok.com' => 'tiktok', 'm.tiktok.com' => 'tiktok',
        'instagram.com' => 'instagram', 'www.instagram.com' => 'instagram',
    ];

    /** @return array{provider:string,video_id:?string,url:string,thumbnail_url:?string}|null */
    public static function parse(?string $url): ?array
    {
        if (! is_string($url) || trim($url) === '' || strlen($url) > 500) {
            return null;
        }

        $parts = parse_url(trim($url));
        if (! $parts || ($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        $provider = self::HOSTS[$host] ?? null;
        if (! $provider) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $query);

        $id = match ($provider) {
            'youtube' => self::youtubeId($host, $path, $query),
            'tiktok' => preg_match('~^/@[A-Za-z0-9._]{1,40}/video/(\d{5,25})/?$~', $path, $m) ? $m[1] : null,
            'instagram' => preg_match('~^/(?:p|reel|reels)/([A-Za-z0-9_-]{5,40})/?$~', $path, $m) ? $m[1] : null,
        };

        if (! $id) {
            return null;
        }

        return [
            'provider' => $provider,
            'video_id' => $id,
            'url' => self::canonicalUrl($provider, $id, $path),
            'thumbnail_url' => $provider === 'youtube' ? "https://i.ytimg.com/vi/{$id}/hqdefault.jpg" : null,
        ];
    }

    public static function isValid(?string $url): bool
    {
        return self::parse($url) !== null;
    }

    private static function youtubeId(string $host, string $path, array $query): ?string
    {
        $candidate = null;
        if ($host === 'youtu.be') {
            $candidate = trim($path, '/');
        } elseif ($path === '/watch') {
            $candidate = is_string($query['v'] ?? null) ? $query['v'] : null;
        } elseif (preg_match('~^/(?:shorts|embed|live)/([^/]+)/?$~', $path, $m)) {
            $candidate = $m[1];
        }

        return is_string($candidate) && preg_match('/^[A-Za-z0-9_-]{11}$/', $candidate) ? $candidate : null;
    }

    private static function canonicalUrl(string $provider, string $id, string $path): string
    {
        return match ($provider) {
            'youtube' => "https://www.youtube.com/watch?v={$id}",
            'tiktok' => 'https://www.tiktok.com'.rtrim($path, '/'),
            'instagram' => 'https://www.instagram.com'.(str_starts_with($path, '/p/') ? "/p/{$id}/" : "/reel/{$id}/"),
        };
    }
}
