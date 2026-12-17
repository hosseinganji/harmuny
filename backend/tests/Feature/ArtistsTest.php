<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Play;
use App\Models\Track;
use App\Models\User;
use App\Services\AndroidRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ArtistsTest extends TestCase
{
    use RefreshDatabase;

    private function track(?string $artist, string $title, ?string $fileName = null): Track
    {
        $channel = Channel::query()->firstOrCreate(['peer' => '@music'], ['telegram_id' => -1001, 'title' => 'Music']);
        static $msg = 1;

        return Track::query()->create([
            'channel_id' => $channel->id, 'message_id' => $msg++, 'title' => $title, 'artist' => $artist, 'file_name' => $fileName,
            'duration' => 200, 'file_size' => 1000, 'mime_type' => 'audio/mpeg', 'posted_at' => now(),
        ]);
    }

    public function test_new_songs_are_cleaned_and_filed_under_each_artist(): void
    {
        $this->track('Vinak', 'Solo');
        $a = $this->track('Vinak, Chvrsi', 'Ba Ham (320)');
        $b = $this->track('Vinak & Sinazza ~ UpMusic', 'Shab (feat. Raha)');

        $this->assertSame(['Vinak, Chvrsi', 'Ba Ham'], [$a->artist, $a->title]);
        $this->assertSame(['Vinak', 'Sinazza', 'Raha'], $b->fresh()->artists);
        $this->assertSame(3, Track::query()->byArtist('Vinak')->count());
        $this->assertSame(1, Track::query()->byArtist('Raha')->count());

        $res = $this->actingAs(User::factory()->create())->getJson('/api/tracks?'.http_build_query(['artist' => 'Chvrsi']))->assertOk();
        $this->assertSame([$a->id], array_column($res->json('data'), 'id'));
        $this->assertSame(['Vinak', 'Chvrsi'], $res->json('data.0.artists'));
    }

    public function test_an_uploader_tag_does_not_make_a_new_artist(): void
    {
        $this->track('Armin Zarei', 'One');
        $this->track('Armin Zarei ~ UpMusic', 'Two');

        $this->assertSame(['Armin Zarei'], DB::table('track_artists')->distinct()->pluck('artist')->all());
    }

    public function test_a_known_name_said_twice_is_that_artist(): void
    {
        $this->track('Bomrani', 'One');
        $this->track('Bomrani', 'Two');
        $this->track('Duran Duran', 'Ordinary World');

        app(\App\Services\ArtistIndex::class)->forget();
        $this->assertSame('Bomrani', $this->track('Bomrani Bomrani | موزیکدل', 'Az Pisham Naro')->artist);
        $this->assertSame('Duran Duran', $this->track('Duran Duran', 'Rio')->artist);
    }

    public function test_admins_merge_artists_and_later_songs_follow(): void
    {
        [$admin, $fan] = [User::factory()->create(['role' => User::ROLE_ADMIN]), User::factory()->create()];
        $this->track('Tiem', 'One');
        $this->track('Tiem Official', 'Two');
        DB::table('artist_follows')->insert(['user_id' => $fan->id, 'artist' => 'Tiem Official', 'created_at' => now()]);

        $this->actingAs($fan)->postJson('/api/admin/artists/merge', ['from' => 'Tiem Official', 'into' => 'Tiem'])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/admin/artists/merge', ['from' => 'Tiem Official', 'into' => 'Tiem'])
            ->assertOk()->assertJsonPath('changed', 1);

        $this->assertSame(2, Track::query()->byArtist('Tiem')->count());
        $this->assertSame(['Tiem'], DB::table('artist_follows')->where('user_id', $fan->id)->pluck('artist')->all());
        $this->assertSame('Tiem', $this->track('Tiem Official', 'Three')->artist);
    }

    public function test_the_clean_up_command_fixes_old_songs(): void
    {
        $this->track('Vinak', 'Solo');
        $old = $this->track('Vinak', 'Placeholder');
        // As an older version stored it.
        DB::table('tracks')->where('id', $old->id)->update(['artist' => 'Vinak, Chvrsi ~ UpMusic', 'title' => 'Ba Ham (320)', 'album' => 'Concert Type (Vol. 1) @HipHopiFreeArchive', 'artists' => null, 'raw_artist' => null, 'raw_title' => null]);
        DB::table('track_artists')->where('track_id', $old->id)->update(['artist' => 'Vinak, Chvrsi ~ UpMusic', 'artist_key' => 'x']);

        $this->artisan('music:clean-metadata', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('Ba Ham (320)', $old->fresh()->title);

        $this->artisan('music:clean-metadata')->assertSuccessful();
        $old->refresh();
        $this->assertSame(['Vinak, Chvrsi', 'Ba Ham', 'Vinak, Chvrsi ~ UpMusic', 'Concert Type (Vol. 1)'], [$old->artist, $old->title, $old->raw_artist, $old->album]);
        $this->assertSame(['Chvrsi', 'Vinak'], DB::table('track_artists')->where('track_id', $old->id)->orderBy('artist')->pluck('artist')->all());
    }

    public function test_discover_mix_brings_unheard_songs_by_artists_the_member_likes(): void
    {
        $user = User::factory()->create();
        $heard = $this->track('Shayea', 'Kerm');
        for ($i = 0; $i < 3; $i++) {
            Play::query()->create(['user_id' => $user->id, 'track_id' => $heard->id, 'seconds' => 120, 'played_at' => now()->subDay()]);
        }
        $new = collect(range(1, 3))->map(fn ($i) => $this->track('Shayea', "New $i"));
        // More songs than the mix holds: the ones closer to the member's taste make it.
        foreach (range(1, 40) as $i) {
            $this->track("Stranger $i", "Other $i");
        }

        $ids = array_column($this->actingAs($user)->getJson('/api/mixes/discover')->assertOk()->json('data'), 'id');

        $this->assertNotContains($heard->id, $ids);
        $this->assertCount(30, $ids);
        $this->assertEmpty($new->pluck('id')->diff($ids)->all());
    }

    public function test_the_android_app_learns_of_a_new_version_and_downloads_it_here(): void
    {
        Http::fake([
            'api.github.com/*' => Http::response(['tag_name' => 'v9.1.0', 'body' => 'Notes', 'published_at' => '2026-12-17T10:00:00Z',
                'assets' => [['name' => 'harmony.apk', 'size' => 7, 'browser_download_url' => 'https://github.com/dl/harmony.apk']]]),
            'github.com/dl/*' => Http::response('apkdata'),
        ]);
        Cache::forget('android-release');
        $this->getJson('/api/app/android')->assertOk()->assertExactJson([]);

        $this->artisan('app:fetch-android-release')->assertSuccessful();

        $this->getJson('/api/app/android')->assertOk()->assertJsonPath('version', '9.1.0')->assertJsonPath('notes', 'Notes');
        $res = $this->get('/api/app/android/apk')->assertOk();
        $this->assertSame('application/vnd.android.package-archive', $res->headers->get('Content-Type'));
        @unlink(app(AndroidRelease::class)->apkPath());
    }
}
