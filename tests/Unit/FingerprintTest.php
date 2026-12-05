<?php

declare(strict_types=1);

namespace IndianOpinion\ShareCards\Tests\Unit;

use IndianOpinion\ShareCards\Fingerprint;
use IndianOpinion\ShareCards\Subject;
use PHPUnit\Framework\TestCase;

final class FingerprintTest extends TestCase
{
    /**
     * Template version 1 (0.1.0) left the headline off some Bengali and
     * Japanese cards on PCRE2 10.40 and later, because script detection
     * counted shared punctuation as extra scripts. Those cards are cached
     * for a year under URLs that only a new template version changes, so
     * the fix had to bump it. Bump it again whenever drawing output changes.
     */
    public function testTemplateVersionMovedPastTheCardsWithMissingHeadlines(): void
    {
        $fingerprint = new Fingerprint('settings', 'gd', 'Site');
        $subject = new Subject('post', '42', 'আজ বৃষ্টি হয়েছে।');

        self::assertSame('2', $fingerprint->input($subject, '')['template']);

        $input = $fingerprint->input($subject, '');
        $input['template'] = '1';
        $before = substr(hash('sha256', Fingerprint::canonicalJson($input)), 0, 10);
        self::assertNotSame($before, $fingerprint->hash($subject, ''), 'the card URL changes once');
    }
}
