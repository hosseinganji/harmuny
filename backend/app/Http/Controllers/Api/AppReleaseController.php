<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AndroidRelease;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** Tells the Android app whether a newer version is out, and hands out its APK. No sign-in needed. */
class AppReleaseController extends Controller
{
    public function android(AndroidRelease $releases): JsonResponse
    {
        $latest = $releases->latest();

        return response()->json($latest ? $latest + ['url' => url('/api/app/android/apk')] : null)
            ->header('Cache-Control', 'no-store');
    }

    public function apk(AndroidRelease $releases): Response
    {
        $path = $releases->apkPath();
        if (! $path) {
            // Not copied here yet: GitHub has it.
            return redirect('https://github.com/'.config('music.android.repo').'/releases/latest/download/harmony.apk');
        }

        return response()->download($path, 'harmony.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-cache',
        ]);
    }
}
