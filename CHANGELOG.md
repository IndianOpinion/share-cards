# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project
uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- The card headline is now the stored post title with core's own display
  formatting, not `get_the_title()`. A `the_title` filter that changes the
  title per request, such as a translation plugin's on its language pages,
  put a hash in the page's `og:image` that the card endpoint, which has no
  page context, never matched: the printed URL always redirected to the
  original card, and the alt text named the translated headline. Every
  page of a post now prints the URL that serves, with matching alt text.
  New filter `share_cards_post_headline`. Cards on sites without other
  `the_title` filters keep their URLs; where another plugin changes titles
  for every request, the affected cards get a new URL once and old URLs
  redirect as usual. (#19)
- A backdrop or logo file replaced in place (same attachment, same path, new
  bytes) now gives the card a new URL. The plugin records each file's
  modification time and size in post meta `_share_cards_file_revision` and
  counts changes; only a count above 0 enters the fingerprint, so existing
  card URLs do not change on upgrade. Uninstall removes the meta. (#8)
- Script detection uses the Unicode Script property, not Script_Extensions.
  On PCRE2 10.40 and later, shared punctuation such as the danda or the
  ideographic full stop counted as extra scripts, so a Bengali headline
  ending in a danda was left off unless Devanagari had the same font, and on
  newer Unicode data a Japanese headline was sent to shaping and left off by
  GD. Whether to use the Script property is now decided by testing that
  PCRE2 accepts it, not by its version string, so pre-release builds such as
  10.40-RC1 are handled too.
- CJK line breaking no longer depends on the PCRE2 version: marks such as
  the prolonged sound mark and the katakana middle dot break like the text
  around them on every host, as they already did on PCRE2 10.40 and later.
- A logo shown through the `share_cards_template` filter in place of the settings logo is now part of the card hash, with its attached file path. Before, changing that logo, or editing it in the image editor, left the old cards cached under the same URL. Cards on sites whose filter shows no logo of its own keep their URLs; cards on sites whose filter does get a new URL once.

### Changed

- The template version is now 2, so every card URL changes once after the
  upgrade. Cards cached with a missing headline are not served again; old
  URLs get the usual 302 to the current card, each card is drawn again on
  its first request, and the daily clean-up removes the old files.
- PRD section 1 no longer gives a daily figure for renders avoided; it uses
  the same wording as the README. (#4)
- README: the Composer install now works while the Packagist listing is
  pending. It adds the GitHub repository as a `vcs` source with
  `"no-api": true`, so no GitHub token is needed, and gives the steps that
  put the plugin in the site's plugins folder rather than `vendor/`:
  allowing and requiring `composer/installers`, and `installer-paths` when
  `composer.json` is not in the WordPress root. (#6)

## [0.1.0] - 2026-11-14

### Added

- Card choice per request: featured images at least 1200 px wide and between
  1.5 and 2.1 wide to high are used as they are; small, misshapen, generic and
  missing images get a 1200 by 630 card. Category and tag archives get term
  cards; other views get the default image.
- Card URLs with a content hash, `/{prefix}/{type}-{id}-{hash}.jpg`, and the
  `?share_card=` form for plain permalinks. Previous prefix redirects for 30
  days after a change.
- Endpoint on `parse_request`: immutable caching, ETag and 304, HEAD, stale
  redirects, identical 404s for unknown and non-public subjects.
- Cold-cache protection: per-key file lock, `max_concurrent` render slots, a
  per-minute render budget, failure markers, fallback redirects to a real
  image, atomic writes.
- GD and Imagick renderers sharing one layout, and a Pango text layer for
  complex scripts. Scripts that cannot be shaped or have no font are left off,
  never drawn broken. Text reaches Pango literally: markup, ImageMagick `%`
  escapes and backslash escapes are neutralised.
- Backdrops from the featured image: intermediate size choice, byte, pixel and
  memory caps, CMYK, SVG and truncated JPEG refusal, transparency over the
  background, focal point, darkening and scrim.
- Invalidation on title, featured image, status, term and deletion changes,
  with the `share_cards_purged` action for CDN purges.
- Daily garbage collection in resumable batches with a disk cap.
- Yoast SEO and Rank Math adapters through their public filters; own tags
  otherwise.
- Settings page with validation and preview, Site Health tests, WP-CLI
  commands `warm`, `status`, `render`, `url`, `gc`, `flush`.
- Custom card types (`share_cards_types`) and an opt-in front page card.

[Unreleased]: https://github.com/IndianOpinion/share-cards/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/IndianOpinion/share-cards/releases/tag/v0.1.0
