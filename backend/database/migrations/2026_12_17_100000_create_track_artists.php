<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per artist of a song, so "Vinak, Chvrsi" counts for Vinak and for Chvrsi. tracks.artist stays as the
 * display line; tracks.artists holds the same names for the API. raw_title / raw_artist keep what the post said,
 * so the clean-up can run again with better rules. artist_aliases are admin merges (Khalse → Sepehr Khalse).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->json('artists')->nullable()->after('artist');
            $table->string('raw_title')->nullable()->after('artists');
            $table->string('raw_artist')->nullable()->after('raw_title');
        });

        Schema::create('track_artists', function (Blueprint $table) {
            $table->foreignId('track_id')->constrained()->cascadeOnDelete();
            $table->string('artist', 191);
            // Same letters ignoring case, spaces and dots: how variants of one name are found.
            $table->string('artist_key', 191);
            $table->unsignedTinyInteger('position')->default(0);
            $table->primary(['track_id', 'artist']);
            $table->index('artist');
            $table->index('artist_key');
        });

        Schema::create('artist_aliases', function (Blueprint $table) {
            $table->string('alias_key', 191)->primary();
            $table->string('alias', 191);
            $table->string('artist', 191);
            $table->timestamps();
        });

        // Spellings the library had that only a person can tell are one artist.
        $now = now();
        foreach (['Amir Tatalo' => 'Amir Tataloo', 'Mohsen Yegane' => 'Mohsen Yeganeh', 'Bag Shaggy' => 'Big Shaggy'] as $alias => $artist) {
            DB::table('artist_aliases')->insert([
                'alias_key' => \App\Support\MusicMetadata::key($alias), 'alias' => $alias, 'artist' => $artist,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('artist_aliases');
        Schema::dropIfExists('track_artists');
        Schema::table('tracks', function (Blueprint $table) {
            $table->dropColumn(['artists', 'raw_title', 'raw_artist']);
        });
    }
};
