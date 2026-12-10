<?php

namespace Tests\Unit;

use App\Support\CommunityEmbed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CommunityEmbedTest extends TestCase
{
    public static function validUrls(): array
    {
        return [
            'youtube watch' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10s', 'youtube', 'dQw4w9WgXcQ'],
            'youtube mobile' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ'],
            'youtube shorts' => ['https://youtube.com/shorts/dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ'],
            'youtu.be' => ['https://youtu.be/dQw4w9WgXcQ?si=abc', 'youtube', 'dQw4w9WgXcQ'],
            'tiktok video' => ['https://www.tiktok.com/@offside.club/video/7301234567890123456?lang=es', 'tiktok', '7301234567890123456'],
            'instagram post' => ['https://www.instagram.com/p/C1a2B3c4D5e/', 'instagram', 'C1a2B3c4D5e'],
            'instagram reel' => ['https://instagram.com/reel/C1a2B3c4D5e', 'instagram', 'C1a2B3c4D5e'],
        ];
    }

    #[DataProvider('validUrls')]
    public function test_parses_whitelisted_urls(string $url, string $provider, string $id): void
    {
        $embed = CommunityEmbed::parse($url);

        $this->assertSame($provider, $embed['provider']);
        $this->assertSame($id, $embed['video_id']);
        $this->assertStringStartsWith('https://www.', $embed['url']);
    }

    public function test_youtube_has_thumbnail_and_canonical_url(): void
    {
        $this->assertSame([
            'provider' => 'youtube',
            'video_id' => 'dQw4w9WgXcQ',
            'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'thumbnail_url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
        ], CommunityEmbed::parse('https://youtu.be/dQw4w9WgXcQ'));
    }

    public static function invalidUrls(): array
    {
        return [
            'other domain' => ['https://vimeo.com/123456'],
            'lookalike domain' => ['https://youtube.com.evil.com/watch?v=dQw4w9WgXcQ'],
            'subdomain trick' => ['https://evil.youtu.be.example.com/dQw4w9WgXcQ'],
            'http' => ['http://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'javascript' => ['javascript:alert(1)'],
            'userinfo' => ['https://www.youtube.com@evil.com/watch?v=dQw4w9WgXcQ'],
            'youtube channel' => ['https://www.youtube.com/@offside'],
            'youtube bad id' => ['https://www.youtube.com/watch?v=<script>'],
            'tiktok profile' => ['https://www.tiktok.com/@offside.club'],
            'instagram profile' => ['https://www.instagram.com/offside/'],
            'empty' => [''],
            'garbage' => ['not a url'],
        ];
    }

    #[DataProvider('invalidUrls')]
    public function test_rejects_other_urls(string $url): void
    {
        $this->assertNull(CommunityEmbed::parse($url));
    }
}
