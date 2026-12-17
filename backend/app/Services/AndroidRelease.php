<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The newest Android app, as published on GitHub releases (an asset named harmony.apk). The server keeps a copy
 * of the APK, so members in Iran download it from here: GitHub is slow or blocked there.
 */
class AndroidRelease
{
    private const CACHE = 'android-release';

    /** @return array{version: string, notes: ?string, published_at: ?string, size: int}|null */
    public function latest(): ?array
    {
        return Cache::get(self::CACHE);
    }

    /** Where the copy of the newest APK is kept, once downloaded. */
    public function apkPath(): ?string
    {
        $release = $this->latest();
        $path = $release ? $this->pathFor($release['version']) : null;

        return $path && is_file($path) ? $path : null;
    }

    /** Ask GitHub for the newest release and download its APK if it is new. Returns the version, or null. */
    public function refresh(): ?string
    {
        $repo = config('music.android.repo');
        try {
            $release = Http::timeout(20)->acceptJson()->get("https://api.github.com/repos/{$repo}/releases/latest")->throw()->json();
        } catch (\Throwable $e) {
            Log::info('Android release check failed', ['error' => $e->getMessage()]);

            return $this->latest()['version'] ?? null;
        }
        $version = ltrim((string) ($release['tag_name'] ?? ''), 'vV');
        $asset = collect($release['assets'] ?? [])->firstWhere('name', 'harmony.apk');
        if ($version === '' || ! $asset) {
            return null;
        }

        $path = $this->pathFor($version);
        if (! is_file($path) || filesize($path) !== (int) $asset['size']) {
            File::ensureDirectoryExists(dirname($path));
            $partial = $path.'.part';
            try {
                Http::timeout(600)->withOptions(['sink' => $partial])->get($asset['browser_download_url'])->throw();
            } catch (\Throwable $e) {
                File::delete($partial);
                Log::warning('Android APK download failed', ['version' => $version, 'error' => $e->getMessage()]);

                return $this->latest()['version'] ?? null;
            }
            if (filesize($partial) !== (int) $asset['size']) {
                File::delete($partial);

                return $this->latest()['version'] ?? null;
            }
            rename($partial, $path);
            // Only the newest is kept.
            foreach (File::glob(dirname($path).'/harmony-*.apk') as $old) {
                if ($old !== $path) {
                    File::delete($old);
                }
            }
        }

        Cache::forever(self::CACHE, [
            'version' => $version,
            'notes' => $release['body'] ?? null,
            'published_at' => $release['published_at'] ?? null,
            'size' => (int) $asset['size'],
        ]);

        return $version;
    }

    private function pathFor(string $version): string
    {
        return storage_path('app/private/android/harmony-'.preg_replace('/[^0-9A-Za-z.\-]/', '', $version).'.apk');
    }
}
