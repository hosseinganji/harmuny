<?php

namespace App\Services;

use App\Models\Track;
use App\Services\Telegram\MessageParser;
use App\Support\MusicMetadata;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Who sings a song, one name per artist. Builds on MusicMetadata's text rules with what the library knows:
 *
 * - spellings of one name ("HesamTiem", "Hesam Tiem") become the most used one;
 * - a one-word name that ends exactly one better-known full name becomes it ("Khalse" → "Sepehr Khalse");
 * - names run together with spaces are split when every part is a known artist ("Arown Isam");
 * - admin merges (artist_aliases) win over everything.
 *
 * Tracks keep the display line in `artist` ("Vinak, Chvrsi"), the names in `artists`, and one track_artists
 * row per name for queries.
 */
class ArtistIndex
{
    /** @var array<string, array{name: string, count: int}>|null key => most used spelling and how many songs */
    private ?array $known = null;

    /** @var array<string, string>|null alias key => artist */
    private ?array $aliases = null;

    /** @var array<string, list<string>>|null last word key => known names of several words ending with it */
    private ?array $byLastWord = null;

    /** When known/aliases were read from the cache (queue workers live for hours; re-read every 10 minutes). */
    private int $loadedAt = 0;

    /** Set by setKnown(): a full clean-up pass gives its own counts, which must not expire. */
    private bool $pinned = false;

    /** @return array<string, array{name: string, count: int}> */
    public function known(): array
    {
        if (! $this->pinned && $this->loadedAt < time() - 600) {
            $this->known = $this->aliases = $this->byLastWord = null;
            $this->loadedAt = time();
        }

        return $this->known ??= Cache::remember('artist-index:known', 600, fn () => self::rank(
            DB::table('track_artists')->select('artist', DB::raw('COUNT(*) as c'))->groupBy('artist')->pluck('c', 'artist')->all()
        ));
    }

    /** @param  array<string, int>  $counts  name => songs */
    public function setKnown(array $counts): void
    {
        $this->known = self::rank($counts);
        $this->byLastWord = null;
        $this->pinned = true;
        $this->loadedAt = time();
    }

    /** @return array<string, string> */
    public function aliases(): array
    {
        $this->known();

        return $this->aliases ??= Cache::remember('artist-index:aliases', 600, fn () => DB::table('artist_aliases')->pluck('artist', 'alias_key')->all());
    }

    public function forget(): void
    {
        Cache::forget('artist-index:known');
        Cache::forget('artist-index:aliases');
        $this->known = $this->aliases = $this->byLastWord = null;
        $this->pinned = false;
    }

    public function isKnown(string $name): bool
    {
        return isset($this->known()[MusicMetadata::key($name)]);
    }

    /** The one name to file a song under. */
    public function canonical(string $name): string
    {
        $key = MusicMetadata::key($name);
        if (isset($this->aliases()[$key])) {
            return $this->aliases()[$key];
        }
        $known = $this->known();
        // "Bomrani Bomrani": a known one-word name said twice. ("Duran Duran" stays: no "Duran" alone.)
        if (preg_match('/^(\S+)\s+(\S+)$/u', trim($name), $m) && MusicMetadata::key($m[1]) === MusicMetadata::key($m[2])
            && ($known[MusicMetadata::key($m[1])]['count'] ?? 0) > ($known[$key]['count'] ?? 0)) {
            return $this->canonical($m[1]);
        }
        // "Khalse" → "Sepehr Khalse", when that is the only better-known name ending in it.
        if (! str_contains(trim($name), ' ') && mb_strlen($key) >= 4) {
            $full = $this->byLastWord()[$key] ?? [];
            if (count($full) === 1 && $known[MusicMetadata::key($full[0])]['count'] > ($known[$key]['count'] ?? 0)) {
                return $this->canonical($full[0]);
            }
        }

        return $known[$key]['name'] ?? $name;
    }

    /**
     * Canonical names for an artist field's parts, each once, in order.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function resolve(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            // Only a name seen once can be several run together; one used on several songs is a name.
            $parts = ($this->known()[MusicMetadata::key($name)]['count'] ?? 0) <= 1 && ! isset($this->aliases()[MusicMetadata::key($name)])
                ? (MusicMetadata::splitBySpaces($name, fn ($n) => $this->isKnown($n)) ?? [$name])
                : [$name];
            foreach ($parts as $part) {
                $canonical = $this->canonical($part);
                $out[MusicMetadata::key($canonical)] ??= $canonical;
            }
        }

        return array_values($out);
    }

    /**
     * Clean a track's title and artists, from what its post said (raw_title / raw_artist). An admin's own
     * title and artist line (metadata_locked) stay; their artists are still split out.
     */
    public function apply(Track $track): void
    {
        if ($track->metadata_locked) {
            $main = $this->resolve(MusicMetadata::splitArtists($track->artist));
            $featured = $this->resolve(MusicMetadata::featured($track->title));
        } else {
            // raw_title and raw_artist are recorded together; an empty raw_artist is a post without one.
            [$rawTitle, $rawArtist] = $track->raw_title !== null
                ? [(string) $track->raw_title, $track->raw_artist]
                : [(string) $track->title, $track->artist];
            [$title, $main, $featured] = $this->clean($rawArtist, $rawTitle, $track->file_name);
            $track->title = $title;
            // Albums carry the same uploader tags: "Concert Type (Vol. 1) @HipHopiFreeArchive".
            if ($track->album !== null) {
                $track->album = mb_substr(MusicMetadata::stripTags($track->album), 0, 250) ?: null;
            }
        }
        $main = array_values(array_filter($main, fn ($n) => mb_strlen($n) <= 191));
        $all = $main;
        foreach ($featured as $name) {
            if (mb_strlen($name) <= 191 && ! in_array(MusicMetadata::key($name), array_map([MusicMetadata::class, 'key'], $all), true)) {
                $all[] = $name;
            }
        }
        if (! $track->metadata_locked) {
            $track->artist = $main ? mb_substr(implode(', ', $main), 0, 250) : null;
        }
        $track->artists = $all ?: null;
    }

    /**
     * The clean title, main artists and featured artists for a post's title and artist field.
     *
     * @return array{0: string, 1: list<string>, 2: list<string>}
     */
    public function clean(?string $rawArtist, string $rawTitle, ?string $fileName = null): array
    {
        $names = MusicMetadata::splitArtists($rawArtist);
        // No artist: "Ali Yasini - Nesfe Shab" or "Negat Konam-Mehraad Jam" as the title; the side naming known
        // artists is the artist. Else the file name, read as "Artist - Title".
        $plainTitle = preg_replace('/\.(?:mp3|m4a|ogg|oga|opus|flac|wav|aac)$/iu', '', MusicMetadata::stripTags($rawTitle));
        if (! $names && substr_count($plainTitle, '-') === 1 && preg_match('/^(.+?)\s*(?:\s[-–—]\s|(?<=\S)-(?=\S))\s*(.+)$/u', $plainTitle, $m)) {
            $allKnown = fn (string $side) => ($parts = MusicMetadata::splitArtists($side)) && count(array_filter($parts, fn ($p) => $this->isKnown($p))) === count($parts);
            if ($allKnown($m[1]) && ! $allKnown($m[2])) {
                [$names, $rawTitle] = [MusicMetadata::splitArtists($m[1]), $m[2]];
            } elseif ($allKnown($m[2]) && ! $allKnown($m[1])) {
                [$names, $rawTitle] = [MusicMetadata::splitArtists($m[2]), $m[1]];
            }
        }
        if (! $names && $fileName) {
            $names = MusicMetadata::splitArtists(MessageParser::guessFromFileName($fileName)[1]);
        }
        // The title posted as the artist too ("Begoo Hanoozam Dari ~ UpMusic" by itself): not an artist.
        if (count($names) === 1 && MusicMetadata::key($names[0]) === MusicMetadata::key(MusicMetadata::cleanTitle($rawTitle))) {
            $names = $fileName ? MusicMetadata::splitArtists(MessageParser::guessFromFileName($fileName)[1]) : [];
        }
        $featured = MusicMetadata::featured($rawTitle);
        // "Flex Ashkan Kagan" on "Akharin Bar (feat. Ashkan Kagan)": the featured name was glued on.
        foreach ($names as $i => $name) {
            foreach ($featured as $f) {
                if (mb_strlen($name) > mb_strlen($f) + 1 && preg_match('/\s'.preg_quote($f, '/').'$/iu', $name)) {
                    $names[$i] = trim(mb_substr($name, 0, mb_strlen($name) - mb_strlen($f)));
                }
            }
        }
        $title = MusicMetadata::cleanTitle($rawTitle, $names)
            ?? ($fileName ? MusicMetadata::cleanTitle(MessageParser::guessFromFileName($fileName)[0], $names) : null)
            ?? (trim($rawTitle) !== '' ? mb_substr(trim($rawTitle), 0, 250) : 'Untitled');

        // Title and artist swapped: "Sometimes" by "Reamonn" posted as "Reamonn" by "Sometimes".
        if (count($names) === 1 && ! $this->isKnown($names[0]) && ($this->known()[MusicMetadata::key($title)]['count'] ?? 0) >= 2) {
            [$title, $names] = [$names[0], [$title]];
        }

        $main = $this->resolve($names);
        $mainKeys = array_map([MusicMetadata::class, 'key'], $main);
        $featured = array_values(array_filter($this->resolve($featured), fn ($n) => ! in_array(MusicMetadata::key($n), $mainKeys, true)));

        return [$title, $main, $featured];
    }

    /** The display artist and title a post would get here, for finding a song the library already has. */
    public function displayPair(?string $rawArtist, string $rawTitle): array
    {
        [$title, $main] = $this->clean($rawArtist, $rawTitle);

        return [$main ? implode(', ', $main) : null, $title];
    }

    /** One track_artists row per artist of the track. */
    public function sync(Track $track): void
    {
        DB::table('track_artists')->where('track_id', $track->id)->delete();
        $rows = [];
        foreach (array_values($track->artistNames()) as $i => $name) {
            $rows[MusicMetadata::key($name)] ??= [
                'track_id' => $track->id,
                'artist' => mb_substr($name, 0, 191),
                'artist_key' => MusicMetadata::key($name),
                'position' => min($i, 255),
            ];
        }
        DB::table('track_artists')->insertOrIgnore(array_values($rows));
    }

    /**
     * File every song of $from under $into from now on (and remember it for songs still to come).
     *
     * @return int songs changed
     */
    public function merge(string $from, string $into): int
    {
        $into = trim($into);
        DB::table('artist_aliases')->upsert(
            [['alias_key' => MusicMetadata::key($from), 'alias' => $from, 'artist' => $into, 'created_at' => now(), 'updated_at' => now()]],
            ['alias_key'],
            ['alias', 'artist', 'updated_at'],
        );
        // Earlier merges into $from now go straight to $into.
        DB::table('artist_aliases')->where('artist', $from)->update(['artist' => $into, 'updated_at' => now()]);
        $this->forget();

        $changed = 0;
        Track::withTrashed()->byArtist($from)->get()->each(function (Track $track) use (&$changed) {
            $this->apply($track);
            if ($track->isDirty()) {
                // Cleaned already; saving must not take the clean names for what the post said.
                Track::$keepMetadata = true;
                try {
                    $track->save();
                } finally {
                    Track::$keepMetadata = false;
                }
                $changed++;
            }
            $this->sync($track);
        });
        $this->renameFollows([$from => $into]);
        $this->forget();

        return $changed;
    }

    /** @param  array<string, string>  $renames  old name => new name */
    public function renameFollows(array $renames): void
    {
        foreach ($renames as $old => $new) {
            if ($old === $new) {
                continue;
            }
            $users = DB::table('artist_follows')->where('artist', $old)->pluck('user_id');
            foreach ($users as $userId) {
                DB::table('artist_follows')->insertOrIgnore(['user_id' => $userId, 'artist' => $new, 'created_at' => now()]);
            }
            DB::table('artist_follows')->where('artist', $old)->delete();
        }
    }

    /** @return array<string, list<string>> */
    private function byLastWord(): array
    {
        if ($this->byLastWord === null) {
            $this->byLastWord = [];
            foreach ($this->known() as $entry) {
                $words = preg_split('/\s+/u', trim($entry['name'])) ?: [];
                // "Mr Kiarash", "DJ Alizo": the last word alone may well be someone else.
                if (count($words) >= 2 && $entry['count'] >= 2 && ! preg_match('/^(?:mr|mrs|ms|dj|mc|lil|young|big|little|the|king|sir)\.?$/iu', $words[0])) {
                    $this->byLastWord[MusicMetadata::key(end($words))][] = $entry['name'];
                }
            }
        }

        return $this->byLastWord;
    }

    /**
     * @param  array<string, int>  $counts  name => songs
     * @return array<string, array{name: string, count: int}>
     */
    private static function rank(array $counts): array
    {
        $ranked = [];
        foreach ($counts as $name => $count) {
            $name = (string) $name;
            $key = MusicMetadata::key($name);
            if ($key === '') {
                continue;
            }
            $entry = $ranked[$key] ?? ['name' => $name, 'count' => 0, 'best' => -1];
            // The spelling most songs use; on a tie, the one with spaces and capitals ("Hesam Tiem").
            $score = $count * 1000 + substr_count($name, ' ') * 10 + preg_match_all('/\p{Lu}/u', $name);
            if ($score > $entry['best']) {
                $entry['name'] = $name;
                $entry['best'] = $score;
            }
            $entry['count'] += $count;
            $ranked[$key] = $entry;
        }

        return array_map(fn ($e) => ['name' => $e['name'], 'count' => $e['count']], $ranked);
    }
}
