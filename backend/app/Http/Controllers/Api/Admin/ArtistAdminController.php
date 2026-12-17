<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\ArtistIndex;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin fixes the automatic clean-up can't make: two names for one artist, or a better name. */
class ArtistAdminController extends Controller
{
    /** File every song of one artist under another (or a new name), now and for songs still to come. */
    public function merge(Request $request, ArtistIndex $index): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'string', 'max:191'],
            'into' => ['required', 'string', 'max:191', 'different:from'],
        ]);

        return response()->json(['name' => trim($data['into']), 'changed' => $index->merge($data['from'], $data['into'])]);
    }
}
