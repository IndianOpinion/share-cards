<?php

declare(strict_types=1);

namespace IndianOpinion\ShareCards;

/**
 * Text handling in plain PHP: normalisation, script classification, line
 * breaking and the size ladder. Measurement is delegated to the canvas, so
 * both renderers share one layout.
 */
final class TextLayout
{
    public const MAX_HEADLINE = 300;
    public const MAX_KICKER = 60;
    public const MAX_FOOTNOTE = 80;
    public const ELLIPSIS = "\u{2026}";
    public const LINE_HEIGHT = 1.2;

    /**
     * Scripts that need a shaping engine (PCRE script names).
     */
    public const SHAPING_SCRIPTS = [
        'Arabic', 'Syriac', 'Thaana', 'Nko', 'Hebrew', 'Devanagari', 'Bengali',
        'Gurmukhi', 'Gujarati', 'Oriya', 'Tamil', 'Telugu', 'Kannada',
        'Malayalam', 'Sinhala', 'Thai', 'Lao', 'Tibetan', 'Myanmar', 'Khmer',
        'Mongolian',
    ];

    /**
     * Right-to-left scripts among the shaping scripts.
     */
    public const RTL_SCRIPTS = ['Arabic', 'Syriac', 'Thaana', 'Nko', 'Hebrew'];

    /**
     * Scripts drawn with the regular and bold fonts without a map entry.
     */
    public const BASE_SCRIPTS = ['Latin', 'Greek', 'Cyrillic'];

    /**
     * Other scripts the classifier names. Anything else is reported as `Other`.
     */
    public const OTHER_SCRIPTS = [
        'Armenian', 'Georgian', 'Han', 'Hiragana', 'Katakana', 'Bopomofo',
        'Hangul', 'Ethiopic', 'Cherokee', 'Canadian_Aboriginal', 'Tifinagh',
        'Vai', 'Yi', 'Ol_Chiki', 'Coptic', 'Runic', 'Ogham', 'Gothic',
    ];

    /**
     * Scripts whose text may break between any two characters.
     */
    public const CJK_SCRIPTS = ['Han', 'Hiragana', 'Katakana', 'Bopomofo'];

    /** No line may start with one of these. */
    private const CLOSING = "、。，．）」』】〉》！？：；,.)!?:;";

    /** No line may end with one of these. */
    private const OPENING = "（「『【〈《(";

    public function __construct(private TextMeasurer $measurer)
    {
    }

    /**
     * Applies the normalisation steps of the spec in order.
     */
    public static function normalise(string $text, int $maxGraphemes): string
    {
        $text = mb_scrub($text, 'UTF-8');

        // 1. Strip HTML tags, dropping script and style bodies.
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\1>@si', '', $text);
        $text = strip_tags($text);

        // 2. Decode entities, at most twice, until stable.
        for ($i = 0; $i < 2; $i++) {
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }

        // 3. NFC when ext-intl is present.
        if (class_exists(\Normalizer::class)) {
            $nfc = \Normalizer::normalize($text, \Normalizer::FORM_C);
            if (is_string($nfc)) {
                $text = $nfc;
            }
        }

        // 4. Controls: whitespace controls become spaces, the rest go.
        //    ZWJ (U+200D) and ZWNJ (U+200C) are kept.
        $text = (string) preg_replace('/[\t\n\r\x{000B}\x{000C}\x{0085}\x{2028}\x{2029}]/u', ' ', $text);
        $text = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);

        // 5. Emoji, pictographs, their joiners, modifiers and selectors.
        $text = self::stripEmoji($text);

        // 6. Collapse whitespace.
        $text = trim((string) preg_replace('/[\s\p{Zs}]+/u', ' ', $text));

        // 7. Truncate by grapheme clusters.
        $graphemes = self::graphemes($text);
        if (count($graphemes) > $maxGraphemes) {
            $text = rtrim(implode('', array_slice($graphemes, 0, $maxGraphemes)));
        }

        return $text;
    }

    /**
     * Removes emoji and pictographs, with the joiners, skin tones, keycaps,
     * tags and variation selectors that belong to them.
     */
    public static function stripEmoji(string $text): string
    {
        $pictograph = '(?:\p{Extended_Pictographic}|[\x{1F1E6}-\x{1F1FF}])';
        $modifier = '[\x{FE0E}\x{FE0F}\x{1F3FB}-\x{1F3FF}\x{E0020}-\x{E007F}\x{20E3}]';
        $sequence = '/' . $pictograph . $modifier . '*(?:\x{200D}' . $pictograph . $modifier . '*)*/u';
        $text = (string) preg_replace($sequence, '', $text);
        // Keycap sequences such as "1", U+FE0F, U+20E3 keep the digit only.
        return (string) preg_replace('/' . $modifier . '/u', '', $text);
    }

    /**
     * Splits text into extended grapheme clusters.
     *
     * @return list<string>
     */
    public static function graphemes(string $text): array
    {
        if ($text === '') {
            return [];
        }
        preg_match_all('/\X/u', $text, $m);
        return $m[0];
    }

    /**
     * Unicode scripts of the letters and marks in the text. Common and
     * Inherited are ignored. Unnamed scripts are reported as `Other`.
     *
     * @return list<string>
     */
    public static function scripts(string $text): array
    {
        $found = [];
        $rest = $text;
        foreach (array_merge(self::BASE_SCRIPTS, self::SHAPING_SCRIPTS, self::OTHER_SCRIPTS) as $script) {
            $pattern = '/' . self::scriptClass($script) . '/u';
            if (preg_match($pattern, $rest) === 1) {
                $found[] = $script;
                $rest = (string) preg_replace($pattern, '', $rest);
            }
        }
        $rest = (string) preg_replace('/[' . self::scriptClass('Common') . self::scriptClass('Inherited') . ']/u', '', $rest);
        if (preg_match('/[\p{L}\p{M}]/u', $rest) === 1) {
            $found[] = 'Other';
        }
        return $found;
    }

    /**
     * A PCRE property that matches the Unicode Script property only.
     *
     * From PCRE2 10.40 a bare `\p{Han}` matches Script_Extensions, so shared
     * punctuation such as the danda or the ideographic full stop matches
     * every script that uses it (and, with newer Unicode data, scripts like
     * Mongolian that need shaping). `sc:` asks for the Script property, which
     * is what older PCRE2 gives for the bare form and what this class means.
     *
     * The same PCRE2 release added both, so whether `sc:` compiles tells
     * which form to use. That also covers pre-release builds such as
     * "10.40-RC1", which a version comparison would get wrong.
     */
    private static function scriptClass(string $script): string
    {
        static $strict = null;
        $strict ??= self::scriptPropertySupported();
        return $strict ? '\\p{sc:' . $script . '}' : '\\p{' . $script . '}';
    }

    private static function scriptPropertySupported(): bool
    {
        // An unknown property is a compile error: preg_match() warns and
        // returns false. The warning is expected here, so it is swallowed
        // for this one call only.
        set_error_handler(static fn (): bool => true);
        try {
            return preg_match('/\\p{sc:Latin}/u', 'a') === 1;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Whether any script in the text needs shaping. One shaping word makes
     * the whole field need shaping.
     */
    public static function needsShaping(string $text): bool
    {
        return array_intersect(self::scripts($text), self::SHAPING_SCRIPTS) !== [];
    }

    public static function isRtl(string $text): bool
    {
        return array_intersect(self::scripts($text), self::RTL_SCRIPTS) !== [];
    }

    public static function isCjk(string $text): bool
    {
        return array_intersect(self::scripts($text), self::CJK_SCRIPTS) !== [];
    }

    /**
     * Upper-cases with multibyte functions. Caseless scripts are unchanged.
     */
    public static function upper(string $text): string
    {
        return mb_strtoupper($text, 'UTF-8');
    }

    /**
     * Picks the largest size in the ladder at which the text fits in the box,
     * else ellipsises at the smallest size.
     *
     * @param list<int> $ladder Sizes in pixels.
     */
    public function fit(string $text, string $font, array $ladder, int $boxWidth, int $boxHeight, int $maxLines): FittedText
    {
        $ladder = array_values(array_filter($ladder, static fn (int $s): bool => $s > 0));
        rsort($ladder);
        if ($ladder === []) {
            $ladder = [48];
        }
        $maxLines = max(1, $maxLines);

        foreach ($ladder as $size) {
            $limit = $this->lineLimit($size, $boxHeight, $maxLines);
            $lines = $this->wrap($text, $font, $size, $boxWidth);
            if ($limit > 0 && count($lines) <= $limit) {
                return new FittedText($size, $lines, $size * self::LINE_HEIGHT, false);
            }
        }

        $size = $ladder[count($ladder) - 1];
        $limit = max(1, $this->lineLimit($size, $boxHeight, $maxLines));
        $lines = $this->wrap($text, $font, $size, $boxWidth);
        $kept = array_slice($lines, 0, $limit);
        if ($kept === []) {
            $kept = [''];
        }
        $last = (string) array_pop($kept);
        $kept[] = $this->ellipsise($last, $font, $size, $boxWidth);
        return new FittedText($size, $kept, $size * self::LINE_HEIGHT, true);
    }

    /**
     * Fits a single line: ellipsised when wider than the box.
     */
    public function fitLine(string $text, string $font, int $size, int $boxWidth): string
    {
        if ($this->measurer->width($text, $font, $size) <= $boxWidth) {
            return $text;
        }
        return $this->ellipsise($text, $font, $size, $boxWidth);
    }

    /**
     * Greedy line breaking.
     *
     * @return list<string>
     */
    public function wrap(string $text, string $font, int $size, int $width): array
    {
        $lines = [];
        $current = '';
        foreach ($this->tokens($text) as [$token, $spaceBefore]) {
            $candidate = $current === '' ? $token : $current . ($spaceBefore ? ' ' : '') . $token;
            if ($this->measurer->width($candidate, $font, $size) <= $width) {
                $current = $candidate;
                continue;
            }
            if ($current !== '') {
                $lines[] = $current;
                $current = '';
            }
            if ($this->measurer->width($token, $font, $size) <= $width) {
                $current = $token;
                continue;
            }
            $pieces = $this->breakToken($token, $font, $size, $width);
            $current = (string) array_pop($pieces);
            foreach ($pieces as $piece) {
                $lines[] = $piece;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        return $lines;
    }

    /**
     * Ends a line with an ellipsis, removing graphemes until it fits.
     */
    public function ellipsise(string $line, string $font, int $size, int $width): string
    {
        $graphemes = self::graphemes(rtrim($line));
        while (true) {
            $candidate = rtrim(implode('', $graphemes)) . self::ELLIPSIS;
            if ($graphemes === [] || $this->measurer->width($candidate, $font, $size) <= $width) {
                return $candidate;
            }
            array_pop($graphemes);
        }
    }

    private function lineLimit(int $size, int $boxHeight, int $maxLines): int
    {
        return min($maxLines, (int) floor($boxHeight / ($size * self::LINE_HEIGHT)));
    }

    /**
     * Breaks one over-wide token at grapheme cluster boundaries.
     *
     * @return non-empty-list<string>
     */
    private function breakToken(string $token, string $font, int $size, int $width): array
    {
        $pieces = [];
        $current = '';
        foreach (self::graphemes($token) as $g) {
            $candidate = $current . $g;
            if ($current !== '' && $this->measurer->width($candidate, $font, $size) > $width) {
                $pieces[] = $current;
                $current = $g;
                continue;
            }
            $current = $candidate;
        }
        $pieces[] = $current;
        return $pieces;
    }

    /**
     * Splits text into break units. Each unit carries whether a space came
     * before it. CJK text breaks between any two graphemes, with the
     * line-start and line-end punctuation rules applied by gluing.
     *
     * @return list<array{0: string, 1: bool}>
     */
    public function tokens(string $text): array
    {
        if (!self::isCjk($text)) {
            $out = [];
            foreach (preg_split('/ +/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $out[] = [$word, true];
            }
            return $out;
        }

        $units = [];
        $space = false;
        $word = '';
        foreach (self::graphemes($text) as $g) {
            $alone = self::isBreakAnywhere($g);
            if (($g === ' ' || $alone) && $word !== '') {
                $units[] = [$word, $space];
                $word = '';
                $space = false;
            }
            if ($g === ' ') {
                $space = true;
            } elseif ($alone) {
                $units[] = [$g, $space];
                $space = false;
            } else {
                $word .= $g;
            }
        }
        if ($word !== '') {
            $units[] = [$word, $space];
        }

        // Glue closing punctuation to the unit before it, and opening
        // punctuation to the unit after it.
        /** @var list<array{string, bool}> $glued */
        $glued = [];
        $carry = null;
        foreach ($units as [$unit, $sp]) {
            if ($carry !== null) {
                $unit = $carry[0] . ($sp ? ' ' : '') . $unit;
                $sp = $carry[1];
                $carry = null;
            }
            if ($glued !== [] && !$sp && self::startsWithClosing($unit)) {
                $previous = array_pop($glued);
                $glued[] = [$previous[0] . $unit, $previous[1]];
                continue;
            }
            if (self::isOpening($unit)) {
                $carry = [$unit, $sp];
                continue;
            }
            $glued[] = [$unit, $sp];
        }
        if ($carry !== null) {
            $glued[] = $carry;
        }
        return $glued;
    }

    /**
     * Han, kana and Bopomofo letters, CJK punctuation and full-width forms.
     *
     * The ranges after the script classes are the marks whose Script is
     * Common or Inherited but which belong with CJK text: kana voicing marks,
     * the katakana middle dot and prolonged sound mark, kanbun, CJK strokes,
     * enclosed and squared ideographs and kana, Han tone marks and sesame
     * dots. They are listed by code point because a bare `\p{Han}` matches
     * them only on PCRE2 10.40 and later (Script_Extensions), so line breaking
     * around them would otherwise depend on the host.
     */
    private static function isBreakAnywhere(string $g): bool
    {
        static $pattern = null;
        $pattern ??= '/^[' . self::scriptClass('Han') . self::scriptClass('Hiragana')
            . self::scriptClass('Katakana') . self::scriptClass('Bopomofo')
            . '\\x{3000}-\\x{303F}\\x{3099}-\\x{309C}\\x{30A0}\\x{30FB}\\x{30FC}\\x{3190}-\\x{319F}'
            . '\\x{31C0}-\\x{31E3}\\x{3220}-\\x{3247}\\x{3280}-\\x{32B0}\\x{32C0}-\\x{32CB}\\x{32FF}'
            . '\\x{3358}-\\x{3370}\\x{337B}-\\x{337F}\\x{33E0}-\\x{33FE}\\x{A700}-\\x{A707}'
            . '\\x{FE45}\\x{FE46}\\x{FF00}-\\x{FFEF}\\x{1D360}-\\x{1D371}\\x{1F250}\\x{1F251}]/u';
        return preg_match($pattern, $g) === 1;
    }

    private static function startsWithClosing(string $unit): bool
    {
        $first = self::graphemes($unit)[0] ?? '';
        return $first !== '' && mb_strpos(self::CLOSING, $first, 0, 'UTF-8') !== false;
    }

    private static function isOpening(string $unit): bool
    {
        $graphemes = self::graphemes($unit);
        return count($graphemes) === 1 && mb_strpos(self::OPENING, $graphemes[0], 0, 'UTF-8') !== false;
    }
}
