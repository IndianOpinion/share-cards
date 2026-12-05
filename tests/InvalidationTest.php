<?php

declare(strict_types=1);

namespace IndianOpinion\ShareCards\Tests;

use IndianOpinion\ShareCards\FileRevisions;
use IndianOpinion\ShareCards\Fingerprint;
use IndianOpinion\ShareCards\Invalidator;
use IndianOpinion\ShareCards\Key;
use IndianOpinion\ShareCards\Subject;
use WpStub;

/**
 * T34 to T41, plus files replaced in place: fingerprints and deleting what must not be seen.
 */
final class InvalidationTest extends TestCase
{
    /** @var list<array{0: list<string>, 1: string}> */
    private array $purged = [];

    protected function setUp(): void
    {
        parent::setUp();
        add_action('share_cards_purged', function (array $urls, string $reason): void {
            $this->purged[] = [$urls, $reason];
        }, 10, 2);
        mkdir($this->cacheDir(), 0755, true);
    }

    private function place(Key $key): string
    {
        $path = $this->cacheDir() . '/' . $key->filename();
        file_put_contents($path, 'jpeg');
        return $path;
    }

    private function invalidator(): Invalidator
    {
        return new Invalidator($this->plugin);
    }

    public function testT34TitleEditRemovesOldVariants(): void
    {
        $post = $this->addPost(10, 'Original title');
        $old = $this->keyForPost(10);
        $oldPath = $this->place($old);
        $other = $this->place(Key::fromParts('post', '10', 'ffffffffff'));
        $neighbour = $this->place(Key::fromParts('post', '100', 'ffffffffff'));

        $post->post_title = 'Corrected title';
        $new = $this->keyForPost(10);
        self::assertNotSame($old->hash(), $new->hash());
        $current = $this->place($new);

        $this->invalidator()->onSavePost(10, $post);
        self::assertFileDoesNotExist($oldPath);
        self::assertFileDoesNotExist($other);
        self::assertFileExists($current);
        self::assertFileExists($neighbour);
        self::assertCount(1, $this->purged);
        self::assertSame('edit', $this->purged[0][1]);
        self::assertEqualsCanonicalizing([
            'https://example.test/share-card/post-10-' . $old->hash() . '.jpg',
            'https://example.test/share-card/post-10-ffffffffff.jpg',
        ], $this->purged[0][0]);
    }

    public function testT35FeaturedImageSwappedAndRemoved(): void
    {
        $this->addPost(10);
        $this->addAttachment(20, 800, 450);
        $this->addAttachment(21, 800, 450);
        $this->setFeatured(10, 20);
        $first = $this->keyForPost(10);
        $firstPath = $this->place($first);

        $this->setFeatured(10, 21);
        $second = $this->keyForPost(10);
        self::assertNotSame($first->hash(), $second->hash());
        $this->invalidator()->onPostMeta(1, 10, '_thumbnail_id');
        self::assertFileDoesNotExist($firstPath);
        $secondPath = $this->place($second);

        unset(WpStub::$meta[10]['_thumbnail_id']);
        $third = $this->keyForPost(10);
        self::assertNotSame($second->hash(), $third->hash());
        $this->invalidator()->onPostMeta(1, 10, '_thumbnail_id');
        self::assertFileDoesNotExist($secondPath);
        self::assertCount(2, $this->purged);
        // Other meta keys are ignored.
        $this->invalidator()->onPostMeta(1, 10, '_edit_lock');
        self::assertCount(2, $this->purged);
    }

    public function testT36TermRenamed(): void
    {
        $term = $this->addTerm(7, 'Politics');
        $post = $this->addPost(10);
        WpStub::$postTerms[10]['category'] = [$term];
        $termOld = $this->plugin->cards()->keyFor($this->plugin->resolver()->resolveTerm($term));
        $termPath = $this->place($termOld);
        $postOld = $this->keyForPost(10);
        $postPath = $this->place($postOld);

        $term->name = 'Government';
        $this->invalidator()->onEditedTerm(7, 7, 'category');
        self::assertFileDoesNotExist($termPath);
        self::assertSame('edit', $this->purged[0][1]);
        // The post that uses the term as kicker re-keys, its file waits for gc.
        self::assertNotSame($postOld->hash(), $this->keyForPost(10)->hash());
        self::assertFileExists($postPath);
        self::assertSame('Government', $this->plugin->resolver()->resolvePost($post)->kicker);
    }

    public function testT37UnpublishTrashDeletePrivatePassword(): void
    {
        $cases = [
            'unpublish' => ['post_status', 'draft', 'unpublish'],
            'trash' => ['post_status', 'trash', 'unpublish'],
            'private' => ['post_status', 'private', 'unpublish'],
            'password' => ['post_password', 'secret', 'unpublish'],
        ];
        foreach ($cases as $name => [$field, $value, $reason]) {
            $this->purged = [];
            $post = $this->addPost(10, 'T ' . $name);
            $a = $this->place($this->keyForPost(10));
            $b = $this->place(Key::fromParts('post', '10', 'aaaaaaaaaa'));
            $post->$field = $value;
            $this->invalidator()->onSavePost(10, $post);
            self::assertFileDoesNotExist($a, $name);
            self::assertFileDoesNotExist($b, $name);
            self::assertSame($reason, $this->purged[0][1] ?? null, $name);
            self::assertCount(2, $this->purged[0][0]);
        }

        $this->purged = [];
        $this->addPost(10);
        $c = $this->place($this->keyForPost(10));
        $this->invalidator()->onDeletePost(10);
        self::assertFileDoesNotExist($c);
        self::assertSame('delete', $this->purged[0][1]);
    }

    public function testT38TermDeleted(): void
    {
        $term = $this->addTerm(7, 'Politics');
        $path = $this->place($this->plugin->cards()->keyFor($this->plugin->resolver()->resolveTerm($term)));
        $this->invalidator()->onDeleteTerm(7, 7, 'category');
        self::assertFileDoesNotExist($path);
        self::assertSame('delete', $this->purged[0][1]);
    }

    public function testT39SettingsChangeRekeysAndDeletesNothing(): void
    {
        $this->addPost(10);
        $this->addTerm(7, 'Politics');
        $postKey = $this->keyForPost(10);
        $termKey = $this->plugin->cards()->keyFor($this->plugin->resolver()->resolveTerm(WpStub::$terms[7]));
        $a = $this->place($postKey);
        $b = $this->place($termKey);

        $page = new \IndianOpinion\ShareCards\SettingsPage($this->plugin);
        $result = $page->processSave(['_wpnonce' => wp_create_nonce('share_cards_save'), 'share_cards' => ['colour_text' => '#ff0000']]);
        self::assertTrue($result['ok']);
        $this->newPlugin();
        self::assertNotSame($postKey->hash(), $this->keyForPost(10)->hash());
        self::assertNotSame($termKey->hash(), $this->plugin->cards()->keyFor($this->plugin->resolver()->resolveTerm(WpStub::$terms[7]))->hash());
        self::assertFileExists($a);
        self::assertFileExists($b);
        self::assertSame([], $this->purged);
    }

    public function testT40SiteNameInFingerprintOnlyWhenShown(): void
    {
        $this->addPost(10);
        $before = $this->keyForPost(10);
        WpStub::$bloginfo['name'] = 'Renamed News';
        $this->newPlugin();
        self::assertNotSame($before->hash(), $this->keyForPost(10)->hash());

        $this->settings(['footer' => 'none']);
        $none = $this->keyForPost(10);
        WpStub::$bloginfo['name'] = 'Another Name';
        $this->newPlugin();
        self::assertSame($none->hash(), $this->keyForPost(10)->hash());
    }

    public function testT41AttachedFileChangeRekeys(): void
    {
        $this->addPost(10);
        $this->addAttachment(20, 800, 450);
        $this->setFeatured(10, 20);
        $before = $this->keyForPost(10);
        WpStub::$meta[20]['_wp_attached_file'] = 'img-20-e1234567890.jpg';
        self::assertNotSame($before->hash(), $this->keyForPost(10)->hash());
    }

    public function testBackdropReplacedInPlaceRekeys(): void
    {
        $this->addPost(10);
        $path = $this->addAttachment(20, 800, 450, true);
        $this->setFeatured(10, 20);
        $before = $this->keyForPost(10);
        self::assertSame($before->hash(), $this->keyForPost(10)->hash(), 'stable while the file is untouched');

        // Same attachment, same path, different bytes.
        Images::write($path, 900, 500);
        touch($path, time() + 60);
        $after = $this->keyForPost(10);
        self::assertNotSame($before->hash(), $after->hash());
        self::assertSame($after->hash(), $this->keyForPost(10)->hash(), 'stable after the change is seen');
        self::assertSame(1, WpStub::$meta[20][FileRevisions::META_KEY]['revision']);

        // A second replacement re-keys again.
        touch($path, time() + 120);
        self::assertNotSame($after->hash(), $this->keyForPost(10)->hash());
    }

    public function testExistingCardsKeepTheirKeysOnUpgrade(): void
    {
        // A card made before file revisions existed: no stored revision, and
        // the file has not changed since. Its key must be what 0.1.0 computed.
        $this->addPost(10);
        $path = $this->addAttachment(20, 800, 450, true);
        $this->setFeatured(10, 20);
        $subject = $this->plugin->resolver()->resolvePost(WpStub::$posts[10]);
        $legacy = $this->plugin->fingerprint()->hash($subject, $path);
        self::assertSame($legacy, $this->keyForPost(10)->hash());

        // The hash of a fixed input at template version 2, pinned: revisions of 0
        // add nothing.
        $fingerprint = new Fingerprint('abcdef0123456789', 'gd', 'Example News', 'rt');
        $fixed = new Subject('post', '42', 'A headline', 'Politics', '', 7, '', true);
        self::assertSame('957a9a9c85', $fingerprint->hash($fixed, '/srv/uploads/backdrop.jpg'));
        self::assertSame('957a9a9c85', $fingerprint->hash($fixed, '/srv/uploads/backdrop.jpg', ['backdrop' => 0, 'logo' => 0]));
        self::assertNotSame('957a9a9c85', $fingerprint->hash($fixed, '/srv/uploads/backdrop.jpg', ['backdrop' => 1]));
        // A backdrop revision means nothing for a subject without a backdrop.
        $bare = new Subject('post', '42', 'A headline', 'Politics', '', 0, '', true);
        self::assertSame($fingerprint->hash($bare, ''), $fingerprint->hash($bare, '', ['backdrop' => 3]));
    }

    public function testNewPathRecordsABaselineWithoutARevision(): void
    {
        $this->addPost(10);
        $this->addAttachment(20, 800, 450, true);
        $this->setFeatured(10, 20);
        $this->keyForPost(10);
        // The image editor writes a new name: the path re-keys the card (T41),
        // and the revision is not bumped on top of it.
        Images::write($this->uploads . '/img-20-e1234567890.jpg', 800, 450);
        WpStub::$meta[20]['_wp_attached_file'] = 'img-20-e1234567890.jpg';
        $this->keyForPost(10);
        self::assertSame(0, WpStub::$meta[20][FileRevisions::META_KEY]['revision']);
    }

    public function testMissingFileLeavesTheKeyAlone(): void
    {
        $this->addPost(10);
        $this->addAttachment(20, 800, 450);
        $this->setFeatured(10, 20);
        $before = $this->keyForPost(10);
        self::assertArrayNotHasKey(FileRevisions::META_KEY, WpStub::$meta[20]);
        self::assertSame($before->hash(), $this->keyForPost(10)->hash());
    }

    public function testLogoReplacedInPlaceRekeysOnlyWhenTheLogoIsDrawn(): void
    {
        $this->addPost(10);
        $logo = $this->addAttachment(31, 200, 60, true, 'image/png');
        $this->settings(['logo_id' => 31, 'footer' => 'logo']);
        $before = $this->keyForPost(10);
        Images::write($logo, 220, 60, 'image/png');
        touch($logo, time() + 60);
        $after = $this->keyForPost(10);
        self::assertNotSame($before->hash(), $after->hash());

        $this->settings(['logo_id' => 31, 'footer' => 'name']);
        $nameOnly = $this->keyForPost(10);
        touch($logo, time() + 120);
        self::assertSame($nameOnly->hash(), $this->keyForPost(10)->hash());
    }

    public function testFingerprintPartsFilter(): void
    {
        $this->addPost(10);
        $before = $this->keyForPost(10);
        add_filter('share_cards_fingerprint_parts', static fn (array $parts): array => ['count' => 5]);
        self::assertNotSame($before->hash(), $this->keyForPost(10)->hash());
    }

    public function testSettingsLogoFileChangeRekeys(): void
    {
        $this->addPost(10);
        $this->addAttachment(30, 300, 60);
        $this->settings(['footer' => 'logo', 'logo_id' => 30]);
        $before = $this->keyForPost(10);
        WpStub::$meta[30]['_wp_attached_file'] = 'img-30-e1234567890.jpg';
        $this->settings(['footer' => 'logo', 'logo_id' => 30]);
        self::assertNotSame($before->hash(), $this->keyForPost(10)->hash());
    }

    public function testLogoFromTemplateFilterIsInTheFingerprint(): void
    {
        $this->addPost(10);
        $this->addAttachment(30, 300, 60);
        $this->addAttachment(31, 300, 60);
        $logo = 30;
        // A filter that shows a logo when the footer asks for one, as the
        // real template values arrive.
        add_filter('share_cards_template', static function (array $t) use (&$logo): array {
            if (($t['footer'] ?? '') === 'name') {
                $t['footer'] = 'logo';
                $t['logo_id'] = $logo;
            }
            return $t;
        });
        $this->newPlugin();
        $first = $this->keyForPost(10);

        // Another logo from the filter: a new card.
        $logo = 31;
        $this->newPlugin();
        $second = $this->keyForPost(10);
        self::assertNotSame($first->hash(), $second->hash());

        // The same logo edited in the image editor (new file name): a new card.
        WpStub::$meta[31]['_wp_attached_file'] = 'img-31-e1234567890.jpg';
        $this->newPlugin();
        self::assertNotSame($second->hash(), $this->keyForPost(10)->hash());
    }

    public function testTemplateFilterWithoutLogoKeepsExistingKeys(): void
    {
        $this->addPost(10);
        $this->addAttachment(30, 300, 60);
        $this->settings(['footer' => 'both', 'logo_id' => 30]);
        $filters = [
            'colours only' => static fn (array $t): array => array_merge($t, ['colour_accent' => '#123456']),
            'same logo as settings' => static fn (array $t): array => array_merge($t, ['logo_id' => 30]),
            'logo not shown' => static fn (array $t): array => array_merge($t, ['footer' => 'name', 'logo_id' => 31]),
        ];
        foreach ($filters as $label => $filter) {
            remove_all_filters('share_cards_template');
            add_filter('share_cards_template', $filter);
            $this->newPlugin();
            $subject = $this->plugin->resolver()->resolvePost(WpStub::$posts[10]);
            // The 0.1.0 runtime fingerprint: the filtered empty template and the fonts.
            $s = $this->plugin->settings();
            $fonts = array_merge($s->stringMap('font_scripts'), ['regular' => $s->string('font_regular'), 'bold' => $s->string('font_bold')]);
            $legacy = substr(hash('sha256', \IndianOpinion\ShareCards\Fingerprint::canonicalJson([apply_filters('share_cards_template', []), $fonts])), 0, 16);
            self::assertSame($legacy, $this->plugin->fingerprint()->input($subject, '')['runtime'], $label);
        }
        remove_all_filters('share_cards_template');
        $this->newPlugin();
        $subject = $this->plugin->resolver()->resolvePost(WpStub::$posts[10]);
        self::assertSame('', $this->plugin->fingerprint()->input($subject, '')['runtime'], 'no filter');
    }
}
