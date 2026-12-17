<?php

namespace App\Support;

/**
 * Cleans the song titles and artist names channels post: uploader tags ("~ UpMusic", "[ GisoMusic.com ]",
 * "(@TehranMusic)", "| موزیکدل"), quality and video labels ("(320)", "(Official Visualizer)"), and splits
 * collaborations ("Vinak, Chvrsi", "Arta Ft PDC & Raha", "Arown X Samilone") into separate artists.
 *
 * Pure text rules. What needs the rest of the library (which names are known artists, admin merges) comes in
 * through a resolver: see App\Services\ArtistIndex.
 */
class MusicMetadata
{
    /** A web address: "GisoMusic.com", "www.Ganja2Music.Com", "Music-Fa.Com", "Musico.IR". */
    private const SITE = '(?:https?:\/\/)?(?:www\.)?[\p{L}\p{N}][\p{L}\p{N}-]*(?:\.[\p{L}\p{N}-]+)*\.(?:com|ir|net|org|info|xyz|top|biz|online|fm)\b(?:\/\S*)?';

    /** Between two artists: "," "،" "&" "+" " x " " ft " " feat. " " featuring " " vs " " and " " و ". */
    private const SEPARATOR = '/\s*(?:[,،&+]|\s[xX×]\s|\s(?i:feat\.?|ft\.?|featuring|vs\.?)\s|\sand\s|\sو\s)\s*/u';

    /** Uploader tags, links and handles; leaves everything else as it was. */
    public static function stripTags(?string $text): string
    {
        $s = (string) $text;
        $s = str_replace(["\u{FFFD}", '…', "\u{200E}", "\u{200F}", "\u{2068}", "\u{2069}"], ' ', $s);
        // A bracket holding a site, a handle or a channel: [ GisoMusic.com ], (@TehranMusic), [T.me/BehMelody].
        $s = preg_replace('/\s*[(\[{【][^)\]}】]*(?:'.self::SITE.'|@|t\.me\/|telegram|www\.)[^)\]}】]*[)\]}】]/iu', ' ', $s);
        // A tilde only ever introduces the uploader: "Armin Zarei ~ UpMusic", "Inja Irane~GuitarMusics.com".
        $s = preg_replace('/\s*~.*$/u', '', $s);
        // "Bomrani | موزیکدل", "Chris Grey | ComixMusic.iR".
        $s = preg_replace('/\s+\|\s?.*$/u', '', $s);
        $s = preg_replace('/(?:https?:\/\/)?t\.me\/\S+/iu', ' ', $s);
        $s = preg_replace('/\btelegram\s*:|تلگرام|کانال/iu', ' ', $s);
        $s = preg_replace('/@[\p{L}\p{N}_.]+/u', ' ', $s);
        $s = preg_replace('/'.self::SITE.'/iu', ' ', $s);
        // Brackets left empty, or holding only punctuation: "(: :)", "[ ]".
        $s = preg_replace('/[(\[{]\s*[:\-_|~.]*\s*[)\]}]/u', ' ', $s);

        return self::tidy($s);
    }

    /** A clean title: no uploader tags, quality or video labels, a doubled title said once. */
    public static function cleanTitle(?string $title, array $artists = []): ?string
    {
        $s = self::stripTags($title);
        // A file name for a title: "Adele-To-Be-Loved-320.mp3".
        $fromFile = (bool) preg_match('/\.(?:mp3|m4a|ogg|oga|opus|flac|wav|aac)$/iu', $s);
        if ($fromFile) {
            $s = preg_replace('/\.[^.]+$/u', '', $s);
        }
        if (! str_contains($s, ' ') && preg_match('/_|-.*-/u', $s)) {
            $s = str_replace(['_', '-'], ' ', $s);
            $fromFile = true;
        }
        if ($fromFile) {
            $s = preg_replace('/\s(?:320|256|192|128)k?$/iu', '', $s);
        }
        // "(320)", "[128 kbps]".
        $s = preg_replace('/\s*[(\[]\s*(?:320|256|192|128|64)\s*(?:k|kbps)?\s*[)\]]/iu', ' ', $s);
        // "(Official Music Video)", "[ Visualizer ]", "(Lyric Video)", "OFFICIAL MUSIC VIDEO".
        $s = preg_replace('/\s*[(\[]\s*(?:official\s+)?(?:music\s+)?(?:video|visuali[sz]er|audio|lyrics?\s+video|mv|clip)\s*[)\]]/iu', ' ', $s);
        $s = preg_replace('/\s*\bofficial\s+(?:music\s+)?(?:video|audio|visuali[sz]er)\b/iu', ' ', $s);
        $s = self::tidy($s);
        $s = self::undouble($s);
        // "Mahyar - Cheme 2": the artist is already its own field (in a file name, a space may be all there is).
        foreach ($artists as $artist) {
            $prefix = '/^'.preg_quote($artist, '/').($fromFile ? '\s*[-–—:]?\s+' : '\s*[-–—:]\s*').'/iu';
            if (preg_match($prefix, $s) && preg_replace($prefix, '', $s) !== '') {
                $s = preg_replace($prefix, '', $s);
            }
        }

        return $s === '' ? null : mb_substr($s, 0, 250);
    }

    /**
     * The artists an artist field names, in order, each once: "Amir Tataloo, Amir Tataloo, Hasan Baba" gives
     * two. Uploader tags go first; an artist field never needs " - …" ("Billie Eilish - BEHMELODY").
     *
     * @return list<string>
     */
    public static function splitArtists(?string $artist): array
    {
        $s = self::stripTags($artist);
        $s = preg_replace('/\s+[-–—]\s.*$/u', '', $s);
        // "The Don (feat. Billie Eilish & Khalid)": the featured ones come after the rest.
        $featured = self::featured($s);
        $s = preg_replace('/\s*[(\[]\s*(?:feat\.?|ft\.?|featuring|with)\s+[^)\]]+[)\]]/iu', ' ', $s);
        // A separator left hanging once a handle went: "Leito X @Godpoori".
        $s = preg_replace('/\s(?:[xX&,]|(?i:ft\.?|feat\.?|and))$/u', '', self::tidy($s));
        $names = [];
        foreach ([...(preg_split(self::SEPARATOR, $s) ?: []), ...$featured] as $part) {
            $part = self::tidy($part);
            $part = self::undouble($part);
            if ($part !== '' && preg_match('/[\p{L}\p{N}]/u', $part) && ! preg_match('/^(?:and|و|x|ft|feat|with)$/iu', $part)) {
                $names[self::key($part)] ??= $part;
            }
        }

        return array_values($names);
    }

    /**
     * Artists a title credits: "Day One (feat. Arown)", "Extasy (Ft Sami Low, Sijal, & Raha)", "Separ - feat. X".
     *
     * @return list<string>
     */
    public static function featured(?string $title): array
    {
        $title = (string) $title;
        $found = [];
        if (preg_match_all('/[(\[]\s*(?:feat\.?|ft\.?|featuring|with)\s+([^)\]]+)[)\]]/iu', $title, $m)) {
            $found = $m[1];
        } elseif (preg_match('/\s(?:feat\.?|ft\.?|featuring)\s+(.+)$/iu', $title, $m)) {
            $found = [$m[1]];
        }
        $names = [];
        foreach ($found as $list) {
            foreach (self::splitArtists($list) as $name) {
                $names[self::key($name)] ??= $name;
            }
        }

        return array_values($names);
    }

    /**
     * Same name, ignoring case, spaces, dots, dashes and Persian letter forms: "HesamTiem" = "Hesam Tiem",
     * "Dj.Alizo" = "DJ Alizo".
     */
    public static function key(?string $name): string
    {
        return mb_substr(str_replace(' ', '', TextNormalizer::normalize($name)), 0, 191);
    }

    /**
     * Read "Mahyar Samilone Khojaste" or "Arown Isam" as several known artists written with only spaces
     * between them. Null unless every word belongs to a known artist and there are at least two.
     *
     * @param  callable(string): bool  $isKnown
     * @return list<string>|null
     */
    public static function splitBySpaces(string $name, callable $isKnown): ?array
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $n = count($words);
        if ($n < 2 || $n > 8) {
            return null;
        }
        // best[i]: the fewest known names covering words[i..]; longest names first.
        $best = [$n => []];
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($len = min(4, $n - $i, $n - 1); $len >= 1; $len--) {
                $candidate = implode(' ', array_slice($words, $i, $len));
                if (isset($best[$i + $len]) && $isKnown($candidate)
                    && (! isset($best[$i]) || count($best[$i + $len]) + 1 < count($best[$i]))) {
                    $best[$i] = [$candidate, ...$best[$i + $len]];
                }
            }
        }

        return isset($best[0]) && count($best[0]) >= 2 ? $best[0] : null;
    }

    /**
     * Text said twice: "Dead Rose 9 ( by TikRap ) Dead Rose 9 ( by TikRap )". Only for several words, so
     * "Vroom Vroom" and "Duran Duran" stay as they are.
     */
    private static function undouble(string $s): string
    {
        return preg_match('/^(\S+\s.*?)\s+\1$/u', $s, $m) ? $m[1] : $s;
    }

    /** Single spaces, no separators or dashes left hanging at either end (multibyte-safe, unlike trim()). */
    private static function tidy(string $s): string
    {
        $s = preg_replace('/\s+/u', ' ', $s);

        return preg_replace('/^[\s\-–—_|~:,،;\/\\\\]+|[\s\-–—_|~:,،;\/\\\\]+$/u', '', $s);
    }
}
