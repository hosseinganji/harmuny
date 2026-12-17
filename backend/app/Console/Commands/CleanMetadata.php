<?php

namespace App\Console\Commands;

use App\Models\Track;
use App\Services\ArtistIndex;
use App\Support\MusicMetadata;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Clean every song's title and artists from what its post said (see ArtistIndex): uploader tags out,
 * collaborations split, spellings of one artist merged. Safe to run again; new songs are cleaned as they come.
 */
class CleanMetadata extends Command
{
    protected $signature = 'music:clean-metadata {--dry-run : Show what would change, change nothing}';

    protected $description = 'Clean song titles and artist names, and split songs by several artists';

    public function handle(ArtistIndex $index): int
    {
        $tracks = Track::withTrashed()->orderBy('id')->get();
        // Songs from before raw_* was kept: what they show now is the best record of the post. (Once raw_title
        // is set, an empty raw_artist means the post had no artist.)
        foreach ($tracks as $track) {
            if ($track->raw_title === null) {
                $track->raw_title = $track->title;
                $track->raw_artist = $track->artist;
            }
        }

        // 1. Which artists the library has and how many songs each, from the text alone.
        $index->forget();
        $index->setKnown([]);
        $counts = [];
        foreach ($tracks as $track) {
            [, $main, $featured] = $track->metadata_locked
                ? [null, MusicMetadata::splitArtists($track->artist), MusicMetadata::featured($track->title)]
                // Not from file names: a guess there is no evidence that someone is an artist.
                : $index->clean($track->raw_artist, (string) $track->raw_title);
            foreach ([...$main, ...$featured] as $name) {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }
        $index->setKnown($counts);

        // 2. Every song again, now that spellings and short names can be matched.
        $changes = [];
        $before = DB::table('tracks')->whereNotNull('artist')->distinct()->count('artist');
        foreach ($tracks as $track) {
            $was = [$track->title, $track->artist, $track->album];
            $index->apply($track);
            if ([$track->title, $track->artist, $track->album] !== $was) {
                $changes[] = [$track->id, $was[0].'  ·  '.$was[1], $track->title.'  ·  '.$track->artist.(count($track->artistNames()) > 1 ? '  ['.implode(' | ', $track->artistNames()).']' : '')];
            }
        }
        $artists = collect($tracks)->flatMap(fn (Track $t) => $t->artistNames())->unique();

        if ($this->option('dry-run')) {
            foreach ($changes as [$id, $old, $new]) {
                $this->line("#$id  $old\n       → $new");
            }
            $this->info(count($changes)." of {$tracks->count()} songs would change; artists: $before artist lines → {$artists->count()} artists.");

            return self::SUCCESS;
        }

        Track::$keepMetadata = true;
        try {
            foreach ($tracks as $track) {
                if ($track->isDirty()) {
                    $track->save();
                }
                $index->sync($track);
            }
        } finally {
            Track::$keepMetadata = false;
        }

        // Followed artists move to their clean names too ("Armin Zarei ~ UpMusic" → "Armin Zarei").
        $renames = [];
        foreach (DB::table('artist_follows')->distinct()->pluck('artist') as $name) {
            $clean = $index->resolve(MusicMetadata::splitArtists($name))[0] ?? null;
            if ($clean && $clean !== $name) {
                $renames[$name] = $clean;
            }
        }
        $index->renameFollows($renames);
        $index->forget();

        $this->info(count($changes)." of {$tracks->count()} songs changed; $before artist lines → {$artists->count()} artists; ".count($renames).' follows renamed.');

        return self::SUCCESS;
    }
}
