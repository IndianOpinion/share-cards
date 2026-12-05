<?php

declare(strict_types=1);

namespace IndianOpinion\ShareCards;

/**
 * Builds the fingerprint input for a subject and hashes it.
 *
 * Everything drawn on a card is in the input, so the hash, and with it the
 * URL, changes whenever the card would change. Computing a hash never
 * reads an image file. File revisions (see FileRevisions) cover a backdrop
 * or logo replaced in place; they join the input only when above 0, so a
 * card whose files never changed keeps the URL it had before they existed.
 */
final class Fingerprint
{
    /**
     * Bump whenever drawing code changes output. 2: script detection stopped
     * counting shared punctuation as extra scripts, which had left the
     * headline off some cards.
     */
    public const TEMPLATE_VERSION = '2';

    public function __construct(
        private string $settingsFingerprint,
        private string $rendererKind,
        private string $siteName,
        private string $runtimeFingerprint = ''
    ) {
    }

    /**
     * The canonical input: keys sorted, UTF-8, slashes unescaped.
     *
     * @param array<string, int> $fileRevisions Revisions by role (`backdrop`, `logo`).
     * @return array<string, mixed>
     */
    public function input(Subject $subject, string $backdropPath, array $fileRevisions = []): array
    {
        $extra = apply_filters('share_cards_fingerprint_parts', [], $subject);
        $input = [
            'template' => self::TEMPLATE_VERSION,
            'settings' => $this->settingsFingerprint,
            'runtime' => $this->runtimeFingerprint,
            'renderer' => $this->rendererKind,
            'site' => $this->siteName,
            'type' => $subject->type,
            'id' => $subject->id,
            'headline' => $subject->headline,
            'kicker' => $subject->kicker,
            'footnote' => $subject->footnote,
            'backdrop' => $subject->backdropId > 0 ? $subject->backdropId : 0,
            'backdrop_file' => $subject->backdropId > 0 ? $backdropPath : '',
            'extra' => is_array($extra) ? $extra : [],
        ];
        if ($subject->backdropId <= 0) {
            unset($fileRevisions['backdrop']);
        }
        $fileRevisions = array_filter($fileRevisions, static fn (int $revision): bool => $revision > 0);
        if ($fileRevisions !== []) {
            // Absent, not empty, when nothing was replaced: existing keys stay.
            $input['file_revisions'] = $fileRevisions;
        }
        return $input;
    }

    /**
     * First 10 hex characters of the SHA-256 of the canonical input.
     *
     * @param array<string, int> $fileRevisions Revisions by role (`backdrop`, `logo`).
     */
    public function hash(Subject $subject, string $backdropPath, array $fileRevisions = []): string
    {
        return substr(hash('sha256', self::canonicalJson($this->input($subject, $backdropPath, $fileRevisions))), 0, 10);
    }

    public static function canonicalJson(mixed $value): string
    {
        $json = json_encode(self::sortKeys($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        return $json === false ? '' : $json;
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return is_object($value) ? get_class($value) : $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $k => $v) {
            $value[$k] = self::sortKeys($v);
        }
        return $value;
    }
}
