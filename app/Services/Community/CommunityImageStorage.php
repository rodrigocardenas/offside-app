<?php

namespace App\Services\Community;

use App\Facades\CloudflareImages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * C14: imagen de una publicacion. Misma logica que los avatares: Cloudflare Images si esta
 * activado (con vuelta a local si falla) o disco "public". image_path guarda "cloudflare:<id>"
 * o la ruta local ("community/<archivo>").
 */
class CommunityImageStorage
{
    private const CLOUDFLARE_PREFIX = 'cloudflare:';

    public function store(UploadedFile $file): string
    {
        if (config('cloudflare.enabled')) {
            try {
                $id = CloudflareImages::upload($file, 'community_'.time());
                if ($id) {
                    return self::CLOUDFLARE_PREFIX.$id;
                }
            } catch (\Throwable $e) {
                Log::warning('Community image: Cloudflare upload failed, using local storage', ['error' => $e->getMessage()]);
            }
        }

        $name = 'post_'.now()->format('YmdHis').'_'.Str::random(8).'.'.$file->extension();

        return $file->storeAs('community', $name, 'public');
    }

    public function delete(?string $path): void
    {
        if (! $path) {
            return;
        }

        try {
            if (str_starts_with($path, self::CLOUDFLARE_PREFIX)) {
                CloudflareImages::delete(substr($path, strlen(self::CLOUDFLARE_PREFIX)));
            } else {
                Storage::disk('public')->delete($path);
            }
        } catch (\Throwable $e) {
            Log::warning('Community image: delete failed', ['path' => $path, 'error' => $e->getMessage()]);
        }
    }

    public function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (str_starts_with($path, self::CLOUDFLARE_PREFIX)) {
            try {
                return CloudflareImages::getUrl(substr($path, strlen(self::CLOUDFLARE_PREFIX))) ?: null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        return asset('storage/'.$path);
    }
}
