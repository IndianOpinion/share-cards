<?php

declare(strict_types=1);

namespace IndianOpinion\ShareCards;

/**
 * Current keys and URLs for subjects.
 */
final class Cards
{
    public const QUERY_VAR = 'share_card';
    public const PREVIOUS_QUERY_VAR = 'share_card_prev';

    public function __construct(
        private Settings $settings,
        private SubjectResolver $resolver,
        private Fingerprint $fingerprint
    ) {
    }

    /**
     * The current key of a subject. Computing it reads no image file; it
     * checks the modification time and size of the backdrop and logo files
     * so a file replaced in place re-keys the card (FileRevisions).
     */
    public function keyFor(Subject $subject): Key
    {
        $file = $subject->backdropId > 0 ? (string) get_attached_file($subject->backdropId, true) : '';
        $revisions = [];
        if ($subject->backdropId > 0) {
            $revisions['backdrop'] = FileRevisions::of($subject->backdropId, $file);
        }
        $logo = in_array($this->settings->string('footer'), ['logo', 'both'], true) ? $this->settings->int('logo_id') : 0;
        if ($logo > 0) {
            $revisions['logo'] = FileRevisions::of($logo, (string) get_attached_file($logo, true));
        }
        return Key::fromParts($subject->type, $subject->id, $this->fingerprint->hash($subject, $file, $revisions));
    }

    public static function prettyPermalinks(): bool
    {
        return (string) get_option('permalink_structure') !== '';
    }

    public function url(Key $key, ?string $prefix = null): string
    {
        $prefix ??= $this->settings->string('url_prefix');
        if (self::prettyPermalinks()) {
            return home_url('/' . $prefix . '/' . $key->filename());
        }
        return add_query_arg(self::QUERY_VAR, $key->toString(), home_url('/'));
    }

    public function urlForSubject(Subject $subject): string
    {
        return $this->url($this->keyFor($subject));
    }

    public function resolver(): SubjectResolver
    {
        return $this->resolver;
    }
}
