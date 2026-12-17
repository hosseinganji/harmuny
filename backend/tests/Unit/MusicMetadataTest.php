<?php

namespace Tests\Unit;

use App\Support\MusicMetadata;
use Tests\TestCase;

class MusicMetadataTest extends TestCase
{
    public function test_uploader_tags_links_and_handles_are_removed(): void
    {
        $this->assertSame('Armin Zarei', MusicMetadata::stripTags('Armin Zarei ~ UpMusic'));
        $this->assertSame('Bomrani', MusicMetadata::stripTags('Bomrani | موزیکدل'));
        $this->assertSame('Ghabil', MusicMetadata::stripTags('Ghabil [ GisoMusic.com ]'));
        $this->assertSame('Ghabil', MusicMetadata::stripTags('Ghabil (@TehranMusic)'));
        $this->assertSame('Hip-Hop', MusicMetadata::stripTags('Hip-Hop'));
        $this->assertSame('عاشقتم', MusicMetadata::stripTags('عاشقتم'));
    }

    public function test_collaborations_split_into_artists(): void
    {
        $this->assertSame(['Vinak', 'Chvrsi'], MusicMetadata::splitArtists('Vinak, Chvrsi'));
        $this->assertSame(['Arta', 'PDC', 'Raha'], MusicMetadata::splitArtists('Arta Ft PDC & Raha'));
        $this->assertSame(['Arown', 'Samilone'], MusicMetadata::splitArtists('Arown X Samilone'));
        $this->assertSame(['Armin Zarei'], MusicMetadata::splitArtists('Armin Zarei ~ UpMusic'));
        $this->assertSame(['Duran Duran'], MusicMetadata::splitArtists('Duran Duran'));
        $this->assertSame([], MusicMetadata::splitArtists(null));
    }

    public function test_titles_lose_labels_and_featured_artists_are_found(): void
    {
        $this->assertSame('Kerm', MusicMetadata::cleanTitle('Kerm (320)'));
        $this->assertSame('Kerm', MusicMetadata::cleanTitle('Kerm (Official Visualizer)'));
        $this->assertSame('To Be Loved', MusicMetadata::cleanTitle('Adele-To-Be-Loved-320.mp3', ['Adele']));
        $this->assertSame('Vroom Vroom', MusicMetadata::cleanTitle('Vroom Vroom'));
        $this->assertSame(['Ashkan Kagan'], MusicMetadata::featured('Akharin Bar (feat. Ashkan Kagan)'));
    }

    public function test_names_without_separators_split_only_into_known_artists(): void
    {
        $known = fn (string $n) => in_array($n, ['Mahyar', 'SamiLone', 'Khojaste'], true);

        $this->assertSame(['Mahyar', 'SamiLone', 'Khojaste'], MusicMetadata::splitBySpaces('Mahyar SamiLone Khojaste', $known));
        $this->assertNull(MusicMetadata::splitBySpaces('Sepehr Khalse', $known));
        $this->assertSame(MusicMetadata::key('Amir Tataloo'), MusicMetadata::key('amir  tataloo'));
    }
}
