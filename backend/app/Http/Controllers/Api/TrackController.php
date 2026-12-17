<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlaylistResource;
use App\Http\Resources\TrackResource;
use App\Models\Play;
use App\Models\Playlist;
use App\Models\Track;
use App\Services\ArtistIndex;
use App\Support\MusicMetadata;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use App\Support\TextNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TrackController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'sort' => ['nullable', 'in:recent,oldest,title,artist,popular,duration'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = Track::query()
            ->search($request->query('q'))
            ->when($request->query('artist'), fn ($q, $artist) => $q->byArtist($artist))
            ->when($request->query('channel'), fn ($q, $id) => $q->where('channel_id', $id));

        match ($request->query('sort', 'recent')) {
            'oldest' => $query->orderBy('posted_at'),
            'title' => $query->orderBy('title'),
            'artist' => $query->orderBy('artist')->orderBy('title'),
            'popular' => $query->orderByDesc('play_count'),
            'duration' => $query->orderByDesc('duration'),
            default => $query->orderByDesc('posted_at')->orderByDesc('id'),
        };

        return TrackResource::collection($query->paginate($request->integer('per_page', 50)));
    }

    public function show(Track $track): TrackResource
    {
        return new TrackResource($track);
    }

    /**
     * Delta feed of the whole catalog for the offline library.
     * Returns every track changed since `since`, including deleted ones.
     */
    public function sync(Request $request): JsonResponse
    {
        $request->validate(['since' => ['nullable', 'date']]);
        $since = $request->query('since') ? Carbon::parse($request->query('since')) : null;
        $serverTime = now();

        $tracks = Track::withTrashed()
            ->when($since, fn ($q) => $q->where('updated_at', '>', $since), fn ($q) => $q->whereNull('deleted_at'))
            ->orderBy('id')
            ->get();

        return response()->json([
            'server_time' => $serverTime->toIso8601String(),
            'full' => ! $since,
            // Plays don't touch updated_at (it versions artwork), so counts travel separately, always in full.
            'play_counts' => Track::query()->where('play_count', '>', 0)->pluck('play_count', 'id'),
            'play_badge_min' => config('music.play_count_badge_min'),
            'tracks' => TrackResource::collection($tracks->reject->trashed()->values()),
            'deleted' => $tracks->filter->trashed()->pluck('id')->values(),
        ]);
    }

    public function artists(Request $request): JsonResponse
    {
        return response()->json(['data' => self::artistsMatching($request->query('q'))]);
    }

    /** Artists with track counts, optionally filtered by a normalized name match. */
    public static function artistsMatching(?string $term, ?int $limit = null): Collection
    {
        $words = TextNormalizer::words($term);

        // One row per artist: a song by "Vinak, Chvrsi" counts for both.
        return DB::table('track_artists')
            ->join('tracks', 'tracks.id', '=', 'track_artists.track_id')
            ->whereNull('tracks.deleted_at')
            ->select('track_artists.artist', DB::raw('count(*) as tracks_count'), DB::raw('sum(tracks.play_count) as plays'))
            ->selectRaw('max(case when tracks.has_cover = 1 then tracks.id end) as cover_track_id')
            ->groupBy('track_artists.artist')
            ->orderByDesc('tracks_count')
            ->get()
            ->filter(function ($row) use ($words) {
                $name = TextNormalizer::normalize($row->artist);
                // "song title + artist" queries: the whole artist name appears in the query.
                if ($words && $name !== '' && str_contains(' '.implode(' ', $words).' ', ' '.$name.' ')) {
                    return true;
                }
                foreach ($words as $word) {
                    if (! str_contains($name, $word)) {
                        return false;
                    }
                }

                return true;
            })
            ->when($limit, fn ($c) => $c->take($limit))
            ->values();
    }

    public function artist(Request $request): JsonResponse
    {
        // Old links may still carry a name as posted ("Armin Zarei ~ UpMusic"): open the artist it is now.
        $asked = (string) $request->query('name');
        $name = DB::table('track_artists')->where('artist', $asked)->exists()
            ? $asked
            : (app(ArtistIndex::class)->resolve(MusicMetadata::splitArtists($asked))[0] ?? $asked);
        $tracks = Track::query()->byArtist($name)->orderByDesc('play_count')->orderByDesc('posted_at')->get();
        abort_if($tracks->isEmpty(), 404);

        return response()->json([
            'name' => $name,
            'following' => DB::table('artist_follows')->where('user_id', $request->user()->id)->where('artist', $name)->exists(),
            'followers' => DB::table('artist_follows')->where('artist', $name)->count(),
            'tracks_count' => $tracks->count(),
            'duration' => (int) $tracks->sum('duration'),
            'cover_track_id' => $tracks->firstWhere('has_cover', true)?->id,
            'tracks' => TrackResource::collection($tracks),
        ]);
    }

    /** Everything about one song: where it came from and who brought it, its quality and how it is doing. */
    public function details(Request $request, Track $track): JsonResponse
    {
        $track->load(['channel', 'addedBy']);
        $ext = strtolower(pathinfo((string) $track->file_name, PATHINFO_EXTENSION));

        return response()->json([
            'id' => $track->id,
            'source' => $track->source,
            'source_url' => $track->source_url,
            'channel' => $track->source === Track::SOURCE_TELEGRAM && $track->channel
                ? ['title' => $track->channel->title, 'username' => $track->channel->username ?? null]
                : null,
            // Discovery: the public channel it was found in.
            'found_in' => $track->source === Track::SOURCE_DISCOVERY && preg_match('#t\.me/([^/]+)/#', (string) $track->source_url, $m) ? $m[1] : null,
            'added_by' => $track->addedBy ? ['id' => $track->addedBy->id, 'name' => $track->addedBy->name, 'avatar_url' => $track->addedBy->avatarUrl()] : null,
            'added_at' => $track->created_at?->toIso8601String(),
            'posted_at' => $track->posted_at?->toIso8601String(),
            'format' => $ext ?: ($track->mime_type ? preg_replace('#^audio/(x-)?#', '', $track->mime_type) : null),
            'bitrate' => $track->bitrate(),
            'file_size' => (int) $track->file_size,
            'duration' => (int) $track->duration,
            'on_server' => $track->isCached(),
            'play_count' => (int) $track->play_count,
            'listeners' => DB::table('plays')->where('track_id', $track->id)->distinct()->count('user_id'),
            'likes' => DB::table('track_likes')->where('track_id', $track->id)->count(),
            'followers' => $track->mainArtist() ? DB::table('artist_follows')->where('artist', $track->mainArtist())->count() : 0,
        ]);
    }

    public function home(Request $request): JsonResponse
    {
        $user = $request->user();

        $recentIds = Play::query()
            ->where('user_id', $user->id)
            ->select('track_id', DB::raw('max(played_at) as last_played'))
            ->groupBy('track_id')
            ->orderByDesc('last_played')
            ->limit(20)
            ->pluck('track_id');

        $topIds = Play::query()
            ->where('user_id', $user->id)
            ->where('played_at', '>=', now()->subDays(30))
            ->select('track_id', DB::raw('count(*) as c'))
            ->groupBy('track_id')
            ->orderByDesc('c')
            ->limit(20)
            ->pluck('track_id');

        $byIds = fn ($ids) => TrackResource::collection(
            Track::query()->whereIn('id', $ids)->get()->sortBy(fn ($t) => $ids->search($t->id))->values()
        );

        $playlists = Playlist::query()
            ->with('user')
            ->withCount('tracks')
            ->where('is_public', true)
            ->where('user_id', '!=', $user->id)
            ->latest('updated_at')
            ->limit(12)
            ->get();
        PlaylistController::attachPreviews($playlists);

        return response()->json([
            'recently_added' => TrackResource::collection(Track::query()->latest('posted_at')->limit(20)->get()),
            'recently_played' => $byIds($recentIds),
            'your_top' => $byIds($topIds),
            'popular' => TrackResource::collection(Track::query()->where('play_count', '>', 0)->orderByDesc('play_count')->limit(20)->get()),
            'discover' => TrackResource::collection(Track::query()->whereNotIn('id', $recentIds)->inRandomOrder()->limit(20)->get()),
            'community_playlists' => PlaylistResource::collection($playlists),
            'total_tracks' => Track::query()->count(),
        ]);
    }
}
