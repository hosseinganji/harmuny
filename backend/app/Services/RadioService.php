<?php

namespace App\Services;

use App\Models\Play;
use App\Models\Track;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Radio and daily mixes, built from what members actually listen to.
 *
 * Two artists are "related" when the same people play both. A candidate song scores for being by the
 * seed artist, by a related artist, in the seed's genre, and for being popular, plus some randomness;
 * the result is ordered so one artist never plays three times in a row.
 */
class RadioService
{
    /** How far back listening habits count. */
    private const HISTORY_DAYS = 180;

    /**
     * Artists played by the same people as $artist, with a 0–1 strength.
     *
     * @return Collection<string, float>
     */
    public function relatedArtists(string $artist, int $limit = 25): Collection
    {
        $since = now()->subDays(self::HISTORY_DAYS);
        $listeners = Play::query()
            ->join('track_artists', 'track_artists.track_id', '=', 'plays.track_id')
            ->where('track_artists.artist', $artist)
            ->where('plays.played_at', '>=', $since)
            ->distinct()
            ->pluck('plays.user_id');
        if ($listeners->isEmpty()) {
            return collect();
        }

        $counts = Play::query()
            ->join('track_artists', 'track_artists.track_id', '=', 'plays.track_id')
            ->whereIn('plays.user_id', $listeners)
            ->where('plays.played_at', '>=', $since)
            ->where('track_artists.artist', '!=', $artist)
            ->groupBy('track_artists.artist')
            ->orderByDesc(DB::raw('COUNT(DISTINCT plays.user_id) * 10 + COUNT(*)'))
            ->limit($limit)
            ->selectRaw('track_artists.artist as artist, COUNT(DISTINCT plays.user_id) * 10 + COUNT(*) as weight')
            ->pluck('weight', 'artist');

        $max = max(1, (int) $counts->max());

        return $counts->map(fn ($w) => round($w / $max, 3));
    }

    /**
     * A radio queue from a song or an artist.
     *
     * @param  int[]  $exclude  songs already in the queue
     * @return Collection<int, Track>
     */
    public function radio(?Track $seed, ?string $artist, array $exclude = [], int $limit = 30): Collection
    {
        $artist ??= $seed?->mainArtist();
        $genre = $seed?->genre ?? ($artist ? Track::query()->byArtist($artist)->whereNotNull('genre')->value('genre') : null);
        $related = $artist ? $this->relatedArtists($artist) : collect();

        $candidates = Track::query()
            ->whereNotIn('id', array_merge($exclude, $seed ? [$seed->id] : []))
            ->where(fn ($q) => $q
                ->when($artist || $related->isNotEmpty(), fn ($q) => $q->orWhereIn('id', fn ($s) => $s->select('track_id')->from('track_artists')->whereIn('artist', $related->keys()->push($artist)->filter()->all())))
                ->when($genre, fn ($q) => $q->orWhere('genre', $genre))
                ->orWhere('play_count', '>', 0))
            ->get();

        // Too little listening data yet: top up with the rest of the library.
        if ($candidates->count() < $limit) {
            $candidates = $candidates->merge(
                Track::query()->whereNotIn('id', array_merge($exclude, $candidates->pluck('id')->all(), $seed ? [$seed->id] : []))
                    ->inRandomOrder()->limit($limit * 2)->get()
            );
        }

        $maxPlays = max(1, (int) $candidates->max('play_count'));
        $scored = $candidates->map(function (Track $t) use ($artist, $related, $genre, $maxPlays) {
            $score = 0.0;
            if ($artist && in_array($artist, $t->artistNames(), true)) {
                $score += 2.5;
            }
            $score += 3.0 * collect($t->artistNames())->map(fn ($a) => $related[$a] ?? 0)->max();
            if ($genre && $t->genre === $genre) {
                $score += 1.2;
            }
            $score += 1.0 * log(1 + $t->play_count) / log(1 + $maxPlays);
            $score += mt_rand() / mt_getrandmax() * 1.6; // variety

            return ['track' => $t, 'score' => $score];
        })->sortByDesc('score')->take($limit * 2)->pluck('track');

        // The seed leads, and takes part in the spreading so it cannot start a run of three.
        return $this->spreadArtists($seed ? $scored->prepend($seed) : $scored)->take($limit + ($seed ? 1 : 0))->values();
    }

    /**
     * Today's mix for a member: their favourite artists, artists like them, and a few discoveries.
     * The same all day (seeded by the date), different tomorrow.
     *
     * @return Collection<int, Track>
     */
    public function dailyMix(User $user, int $limit = 30): Collection
    {
        // Every random step has its own seed from member + date, so the mix holds all day.
        $day = crc32($user->id.'|'.now()->toDateString());
        $seed = fn (int $step) => ($day + $step * 7919) % 2147483647;

        $top = Play::query()
            ->join('track_artists', 'track_artists.track_id', '=', 'plays.track_id')
            ->where('plays.user_id', $user->id)
            ->where('plays.played_at', '>=', now()->subDays(30))
            ->groupBy('track_artists.artist')
            ->selectRaw('track_artists.artist as artist, COUNT(*) as c')
            ->orderByDesc('c')
            ->orderBy('artist')
            ->limit(6)
            ->pluck('c', 'artist');

        if ($top->isEmpty()) {
            // Nothing played yet: what everyone likes, plus recent additions.
            $popular = Track::query()->where('play_count', '>', 0)->orderByDesc('play_count')->orderBy('id')->limit($limit)->get();
            $recent = Track::query()->latest('posted_at')->orderBy('id')->limit($limit)->get();

            return $this->spreadArtists($this->shuffled($popular->merge($recent)->unique('id'), $seed(1)))->take($limit)->values();
        }

        $playedRecently = Play::query()->where('user_id', $user->id)->where('played_at', '>=', now()->subDays(3))->pluck('track_id')->unique();
        $related = collect();
        foreach ($top->keys()->take(3) as $artist) {
            $related = $related->union($this->relatedArtists($artist, 8));
        }
        $related = $related->except($top->keys()->all());
        $everPlayed = Play::query()->where('user_id', $user->id)->distinct()->pluck('track_id');

        $pick = fn ($query, int $step, float $share) => $this->shuffled($query->orderBy('id')->get(), $seed($step))->take((int) round($limit * $share));
        $favourites = $pick(Track::query()->byArtist($top->keys()->all())->whereNotIn('id', $playedRecently), 2, 0.5);
        $similar = $pick(Track::query()->byArtist($related->keys()->all())->whereNotIn('id', $playedRecently), 3, 0.3);
        $discover = $pick(Track::query()->whereNotIn('id', $everPlayed)->orderByDesc('play_count')->limit($limit), 4, 0.2);

        $mix = $favourites->merge($similar)->merge($discover)->unique('id');
        if ($mix->count() < $limit) {
            $rest = Track::query()->whereNotIn('id', $mix->pluck('id'))->orderBy('id')->get();
            $mix = $mix->merge($this->shuffled($rest, $seed(5))->take($limit - $mix->count()));
        }

        return $this->spreadArtists($this->shuffled($mix, $seed(6)))->take($limit)->values();
    }

    /**
     * Songs this member will probably like, for Smart Shuffle: by the artists of the songs they liked and the
     * artists they play most (90 days), plus artists related to those, never ones already in the queue or
     * played in the last few days.
     *
     * @param  int[]  $exclude  songs already in the queue
     * @return Collection<int, Track>
     */
    public function forYou(User $user, array $exclude = [], int $limit = 20): Collection
    {
        $taste = $this->taste($user);
        if ($taste->isEmpty()) {
            // Nothing to go on yet: what is popular (any song, on a library nobody has played yet).
            return Track::query()->whereNotIn('id', $exclude)->orderByDesc('play_count')->limit($limit * 3)->get()->shuffle()->take($limit)->values();
        }

        $recent = Play::query()->where('user_id', $user->id)->where('played_at', '>=', now()->subDays(3))->pluck('track_id')->all();
        $scored = Track::query()
            ->byArtist($taste->keys()->all())
            ->whereNotIn('id', array_merge($exclude, $recent))
            ->get()
            ->map(fn (Track $t) => ['track' => $t, 'score' => 2 * $this->tasteOf($t, $taste) + mt_rand() / mt_getrandmax()])
            ->sortByDesc('score')
            ->pluck('track');

        return $this->spreadArtists($scored)->take($limit)->values();
    }

    /**
     * Discover Mix: songs this member has never played (or only once) that fit their taste: by the artists
     * they like and play, and by artists the same listeners play, plus some of what others love. The same all
     * day, new tomorrow.
     *
     * @return Collection<int, Track>
     */
    public function discoverMix(User $user, int $limit = 30): Collection
    {
        $day = crc32('discover|'.$user->id.'|'.now()->toDateString());
        $random = new Randomizer(new Mt19937($day % 2147483647));

        $plays = Play::query()->where('user_id', $user->id)->groupBy('track_id')->selectRaw('track_id, COUNT(*) as c')->pluck('c', 'track_id');
        $liked = DB::table('track_likes')->where('user_id', $user->id)->pluck('track_id')->flip();
        $heard = $plays->filter(fn ($c) => $c > 1)->keys()->merge($liked->keys())->unique()->all();

        $taste = $this->taste($user);
        $candidates = Track::query()
            ->whereNotIn('id', $heard)
            ->when($taste->isNotEmpty(), fn ($q) => $q->where(fn ($q) => $q
                ->whereIn('id', fn ($s) => $s->select('track_id')->from('track_artists')->whereIn('artist', $taste->keys()->all()))
                ->orWhere('play_count', '>', 0)))
            ->orderBy('id')
            ->get();
        if ($candidates->count() < $limit) {
            $candidates = $candidates->merge(Track::query()->whereNotIn('id', array_merge($heard, $candidates->pluck('id')->all()))->orderBy('id')->get());
        }

        $maxPlays = max(1, (int) $candidates->max('play_count'));
        $scored = $candidates->map(function (Track $t) use ($taste, $plays, $maxPlays, $random) {
            $score = 3.0 * $this->tasteOf($t, $taste)
                + 0.8 * log(1 + $t->play_count) / log(1 + $maxPlays)
                // Never heard beats heard once.
                + (isset($plays[$t->id]) ? 0 : 0.6)
                + $random->getInt(0, 14000) / 10000;

            return ['track' => $t, 'score' => $score];
        })->sortByDesc('score')->pluck('track');

        // At most three songs per artist, so the mix travels.
        $perArtist = [];
        $picked = $scored->filter(function (Track $t) use (&$perArtist) {
            $a = $t->mainArtist() ?? '';

            return ($perArtist[$a] = ($perArtist[$a] ?? 0) + 1) <= 3;
        });

        return $this->spreadArtists($picked->take($limit))->values();
    }

    /**
     * What this member likes, by artist, 0–1: artists of their liked songs count double, artists they played
     * in the last 90 days count once, and artists related to the top three come in at 60%.
     *
     * @return Collection<string, float>
     */
    public function taste(User $user): Collection
    {
        $likedArtists = DB::table('track_likes')
            ->join('track_artists', 'track_artists.track_id', '=', 'track_likes.track_id')
            ->where('track_likes.user_id', $user->id)
            ->groupBy('track_artists.artist')
            ->selectRaw('track_artists.artist as artist, COUNT(*) as c')
            ->pluck('c', 'artist');
        $playedArtists = Play::query()
            ->join('track_artists', 'track_artists.track_id', '=', 'plays.track_id')
            ->where('plays.user_id', $user->id)
            ->where('plays.played_at', '>=', now()->subDays(90))
            ->groupBy('track_artists.artist')
            ->selectRaw('track_artists.artist as artist, COUNT(*) as c')
            ->orderByDesc('c')
            ->limit(15)
            ->pluck('c', 'artist');

        $taste = collect();
        foreach ($likedArtists as $artist => $n) {
            $taste[$artist] = ($taste[$artist] ?? 0) + 2 * $n;
        }
        foreach ($playedArtists as $artist => $n) {
            $taste[$artist] = ($taste[$artist] ?? 0) + $n;
        }
        if ($taste->isEmpty()) {
            return $taste;
        }
        $max = max(1, (float) $taste->max());
        $taste = $taste->map(fn ($w) => $w / $max)->sortDesc();
        foreach ($taste->keys()->take(3) as $artist) {
            foreach ($this->relatedArtists($artist, 8) as $related => $w) {
                $taste[$related] = max($taste[$related] ?? 0, 0.6 * $w);
            }
        }

        return $taste;
    }

    /** How well a song fits a taste: its best-liked artist. */
    private function tasteOf(Track $track, Collection $taste): float
    {
        return (float) collect($track->artistNames())->map(fn ($a) => $taste[$a] ?? 0)->max();
    }

    /**
     * A mix for several people (a Jam): each member's Smart Shuffle picks, taking turns, so the music
     * belongs to everyone in the room.
     *
     * @param  iterable<User>  $users
     * @param  int[]  $exclude  songs already in the queue
     * @return Collection<int, Track>
     */
    public function blend(iterable $users, array $exclude = [], int $limit = 6): Collection
    {
        $lists = collect($users)->map(fn (User $user) => $this->forYou($user, $exclude, $limit)->values());
        $seen = [];
        $mix = collect();
        for ($i = 0; $i < $limit && $mix->count() < $limit; $i++) {
            foreach ($lists as $list) {
                $track = $list[$i] ?? null;
                if ($track && ! isset($seen[$track->id])) {
                    $seen[$track->id] = true;
                    $mix->push($track);
                }
            }
        }

        return $this->spreadArtists($mix)->take($limit)->values();
    }

    /** A repeatable shuffle: the same seed always gives the same order. */
    private function shuffled(Collection $items, int $seed): Collection
    {
        return collect((new Randomizer(new Mt19937($seed)))->shuffleArray($items->values()->all()));
    }

    /** Reorder so the same artist never plays more than twice in a row. */
    private function spreadArtists(Collection $tracks): Collection
    {
        $pending = $tracks->values()->all();
        $out = [];
        while ($pending) {
            $streak = count($out) >= 2 && $out[count($out) - 1]->mainArtist() === $out[count($out) - 2]->mainArtist() ? $out[count($out) - 1]->mainArtist() : null;
            $pick = 0;
            if ($streak !== null) {
                foreach ($pending as $i => $t) {
                    if ($t->mainArtist() !== $streak) {
                        $pick = $i;
                        break;
                    }
                }
            }
            $out[] = $pending[$pick];
            array_splice($pending, $pick, 1);
        }

        return collect($out);
    }
}
