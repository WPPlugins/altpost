=== AltPost – Free AI Alt Text, No API Keys ===
Contributors: a63digital
Tags: alt, alt-text, alt-text-generator, accessibility, image-seo
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 7.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fix missing image alt text in bulk — AI vision, no API keys, free tier included.

== Description ==

https://www.youtube.com/watch?v=8pUS9OqTwV8

**Fix missing alt text in minutes — no OpenAI account, no API keys.**

AltPost uses vision AI to describe your images, then writes SEO-friendly alt text across new uploads and your existing media library. Start free (**60 images in your first month**, then **15/month**). Watch a 45s demo: https://www.youtube.com/watch?v=8pUS9OqTwV8

Built and used by A63 Digital on client WooCommerce and content sites.

**Why install AltPost**

* **No API keys** — AltPost Managed runs the AI for you
* **Alt Text Health Score** — 0–100 site score with issue filters
* **WordPress Site Health** — missing-alt coverage appears under Tools → Site Health
* **Bulk runner** — Start / Pause / Stop with live results and a post-batch win summary
* **Filename cleanup** — turn `IMG_1234.jpg` into descriptive, SEO-ready names (with 301 redirects)
* **Decorative images** — mark WCAG empty-alt images so they are skipped
* **Compliance export** — Print/PDF + CSV for accessibility documentation
* **Rollback** — undo one image or an entire batch
* **WPML & Polylang** — alt text in every language of your site

**Also included**

Inline editable results, filename-as-alt detection, optional sync into post content (Gutenberg / classic editor / Elementor), WP-CLI (`wp altpost scan|generate|rollback`), and cache-plugin compatibility.

Meaningful alt text supports WCAG 2.1 and European Accessibility Act requirements. AltPost helps you find gaps and remediate at scale.

**AltPost Pro** (separate plugin — not in this zip) adds higher limits and advanced automation at [a63.ai/altpost](https://a63.ai/altpost/).

== Installation ==

1. Install from Plugins → Add New, or upload the plugin folder to `/wp-content/plugins/altpost/`
2. Activate AltPost
3. Open the setup wizard and register your email for the free tier (no credit card)
4. Go to **AltPost → Dashboard**, select images, and click **Run selected**

== Screenshots ==

1. Health Score shows coverage and jumps you into the images that still need alt text
2. Batch runner writes vision-based alt text with live results you can edit inline
3. Missing and filename-based alts are filtered so you fix the worst gaps first
4. Optional AI renaming turns image-1.jpg into clear, SEO-friendly filenames
5. Compliance Report exports Print/PDF + CSV documentation for accessibility reviews
6. Settings stay simple — language, formatting, rename, and content sync without API keys

== External services ==

This plugin connects to **AltPost Managed** at `https://api.a63.ai`.

When you generate alt text, the plugin sends a request to `https://api.a63.ai/api/altpost/v1/vision`. Each request includes:

* the public URL of the image being described
* the requested quality tier, language, and maximum length
* your site URL and the plugin version (sent as request headers)

The service calls an AI vision provider on your behalf, tracks your monthly credit usage, and returns the generated text plus your remaining credits. Images are not retained after processing.

Free-tier users also submit a registration request to `https://api.a63.ai/api/altpost/v1/register-free` during setup. This sends your email address, site URL, plugin version, and optional marketing consent preference (opt-in only — not required to use the free tier).

* Terms of Service: https://a63.ai/terms-of-service/
* Privacy Policy: https://a63.ai/privacy-policy/

== Frequently Asked Questions ==

= Do I need an OpenAI or Google AI account? =

No. AltPost Managed runs the AI for you. Register your email for the free tier — no API keys.

= Is this trialware? =

No. Everything in this WordPress.org zip is fully usable. The free tier is a remote API credit quota (60 images in the first month, then 15/month). Pro features ship as a separate plugin.

= Will it rename my image files? =

Optionally. Enable **Rename Generic Filenames** in Settings to replace names like `image-1.jpg` or `IMG_1234.png` with descriptive filenames when alt text is generated (same AI credit).

= Can it help with EAA / WCAG alt text requirements? =

Yes. AltPost finds missing or filename-based alt text, generates human-readable replacements, and can export a Compliance Report. That report is an operational record — not a legal certification.

= Does it work with WPML or Polylang? =

Yes. Generate alt text per selected site language (1 credit per language per image).

= Do I have to opt in to marketing emails? =

No. Marketing updates are optional. Email registration is only used to identify your free-tier site for credit tracking.

= Can I sync alt text into post content? =

Yes, optionally. Enable **Sync Alt Into Post Content** in Settings (off by default). Gutenberg, classic markup, and Elementor image widgets are supported; undo restores meta and content.

= Does AltPost support WP-CLI? =

Yes: `wp altpost scan`, `wp altpost generate`, and `wp altpost rollback`.

= What image formats are supported? =

JPEG, PNG, GIF, WebP, AVIF, BMP, SVG, and HEIC (WordPress image attachments). AVIF files are converted locally when the server can decode them.

= How do I get more than the free monthly allowance? =

Install **AltPost Pro** from [a63.ai/altpost](https://a63.ai/altpost/) — a separate plugin with higher limits and advanced automation.

== Changelog ==

= 7.8.0 =
* New: Media Library list shows alt status (Missing / Filename / OK / Decorative) with Generate
* New: Media Library bulk action to generate alt text for selected images
* New: Auto-generate on upload is available on the free WordPress.org build and respects monthly credits

= 7.7.10 =
* Fix: WP-CLI (and cron) content sync still updates posts when no user is logged in
* Fix: content-sync preview only counts posts the current user can edit
* New: AVIF attachments are accepted; converted to JPEG when the server can decode them

= 7.7.9 =
* Fix: ignore stale queue responses so oneshot overwrite is not bound/cleared out of order
* Fix: Start only proceeds after a successful overwrite clear (retry on failure)

= 7.7.8 =
* Security: content sync only updates posts the current user can edit (edit_post)

= 7.7.7 =
* Fix: switching overwrite health filters clears oneshot first so the confirmation modal reappears
* Fix: quota resume drops already-completed IDs from the selection (no credit re-spend)

= 7.7.6 =
* Fix: oneshot scope binds only after health-modal queue seed (no rebind on refresh/sort/other issues)
* Fix: selection-change server clear is awaited before Start can open a fresh batch
* Fix: quota-stopped runs keep the current selection so overwrite can resume for the same IDs

= 7.7.5 =
* Fix: overwrite oneshot is scoped to the armed selection (no silent overwrite on later queues)
* Fix: failed overwrite re-arm awaits server clear before unlocking Start

= 7.7.4 =
* Fix: failed overwrite re-arm clears leftover server oneshot (no leak into later runs)
* Fix: failed/quota batches keep client oneshot so Start can re-arm and finish overwrite work
* Fix: content sync also matches data-src/data-srcset and unquoted URL attributes

= 7.7.3 =
* Fix: Start locks before overwrite re-arm (no double-start race)
* Fix: failed overwrite re-arm aborts the run instead of starting without overwrite
* Fix: failed batches clear the client oneshot overwrite flag
* Fix: content sync basename matching only inspects src/srcset (and allows srcset commas)

= 7.7.2 =
* Fix: free-tier Refresh credits no longer resets usage to zero
* Fix: Start re-arms batch overwrite oneshot after pause/restart
* Fix: decorative images dropped from selected ID queues server-side
* Fix: content sync basename matching is path-token safe
* Fix: image redirects keep percent-encoded REQUEST_URI paths
* Fix: decorative toggle keeps row + modal buttons in sync

= 7.7.1 =
* Fix: batch overwrite one-shot is consumed into the current run only (no leak into later queues)
* Fix: decorative images are excluded from Batch Runner and WP-CLI queues
* Fix: results table can unmark decorative; previous alt is restored on unmark
* Fix: Site Health labels missing-alt vs quality-only score issues correctly
* Fix: post-batch win moment refreshes Health Score ring, tone, and issue counts

= 7.7.0 =
* New: WordPress Site Health test for missing alt text coverage
* New: post-batch win moment with Health Score delta + soft review CTA
* New: mark images as decorative (skipped by Batch Runner; empty alt)
* New: Settings → Refresh credits; Generate Title/Caption/Description available on .org builds (AI when enabled)
* Fix: renaming files now registers 301 redirects and rolls back on partial size-move failure
* Fix: Re-run / media regenerate bypasses the 7-day vision cache
* Fix: Managed HTTP no longer sleeps inside AJAX ticks (avoids tick timeouts)
* Fix: Health “overwrite” enables overwrite for the current batch only (Settings unchanged)
* Fix: setup Activate no longer double-binds; summary modal a11y; results ID click uses a stable class
* Perf: health scan caps cached issue IDs while keeping accurate counts

= 7.6.10 =
* Fix: setup welcome notice dismiss now persists (reads the same per-user meta the AJAX handler writes)

= 7.6.9 =
* Fix: review nudge uses a boolean has-generated flag (no fragile success counter races)

= 7.6.8 =
* Fix: Plugins list row actions stay on one line; add Check for updates
* Fix: one-shot review success-count repair (no per-load COUNT; avoid clobbering concurrent increments)

= 7.6.7 =
* Fix: repair sticky zero review success counts so prior generation history is counted after upgrading from 7.6.5

= 7.6.6 =
* Fix: reactivation backfills review success count from existing generation history

= 7.6.5 =
* New: soft WordPress.org review ask on AltPost screens after 1 successful generation or 5 days of use (dismissible)

= 7.6.4 =
* Docs/assets: refreshed WordPress.org banner, outcome screenshots, and sales-focused description/FAQ

= 7.6.3 =
* Fix: reset network retry budget after successful lock waits during batch start

= 7.6.2 =
* Fix: keep selected IDs through lock waits and safe network retries without rebuilding a started queue

= 7.6.1 =
* Fix: keep selected images on first-batch network retry (freshRun)
* Fix: setup wizard done-step shows checkmark instead of digit+check
* Fix: honor prefers-reduced-motion on modal dialogs

= 7.6.0 =
* UI: refreshed AltPost admin screens — brand header, health panel, cards, nav, and primary actions
* UI: clearer hierarchy, softer surfaces, and light motion while keeping the AltPost blue/green brand
* Compatibility: tested with WordPress 7.2

= 7.5.9 =
* Compatibility: tested with WordPress 7.2
* Changed: "Tested up to" header updated for the WordPress 7.2 release


= 7.5.8 =
* Compatibility: tested with WordPress 7.1; runtime requirement aligned to WordPress 6.2+
* Changed: refreshed WordPress.org directory screenshots for the current free UI

= 7.5.7 =
* Fix: history prune SQL placeholder count (Plugin Check)
* Title, Caption, and Description are filled from alt text with no extra AI cost

= 7.5.6 =
* Fix: fill empty Caption and Description, and replace filename-like Titles, when generating alt text
* Fix: Plugin Check prepared SQL for the history table

= 7.5.5 =
* Fix: reject stock-style titles with underscores and fall back to a short phrase from alt text

= 7.5.4 =
* Compliance Report moved to its own admin tab/submenu
* Health Score → Batch Runner feedback and overwrite confirm when Settings overwrite is off
* Generated titles sanitized to short human phrases

= 7.5.3 =
* Changed: Standard plan quota 500 images/month; Max plan 5,000 images/month (pricing page alignment)
* New: Settings help tips for Rename Generic Filenames and Sync Alt Into Post Content
* New: Inline Dashboard free registration with admin email prefilled
* Changed: Language setting is a major-language dropdown that defaults to the site locale

= 7.5.2 =
* Fix: free-tier monthly quota always remaps legacy API limit 10 to 60/15 (including cached reads)
* Fix: get_plan() no longer misclassifies free users as Standard when plan slug is "free"

= 7.5.1 =
* Fix: free-tier first-month quota (60) when Managed API still reported legacy limit 10
* Upgrade page: full feature pricing table with monthly/yearly toggle

= 7.5.0 =
* WPML and Polylang multilingual alt text generation with per-language history and Health Score breakdown

= 7.4.0 =
* Compliance Report export (Print / Save as PDF + CSV) with date range and report history
* `altpost_report_branding` filter for white-label via separate Pro plugin

= 7.3.1 =
* Fix: Free-tier credits show 60 first month, then 15/month (clears legacy “10” cache)

= 7.3.0 =
* Optional post-content alt sync (off by default) with dry-run preview; Gutenberg, classic, and Elementor support
* Content sync changes logged for batch undo and per-image rollback
* WP-CLI: scan, generate, rollback
* Optional AI renaming of generic filenames (e.g. image-1.jpg)
* Updated plugin description for alt text + filename renaming

= 7.2.0 =
* Alt Text Health Score dashboard (donut, issue counts, filtered batch queue) plus WP admin widget
* Batch history with undo-entire-batch; per-image rollback now uses `wp_altpost_history`
* Free tier: 60 images in the first month, then 15 images per month (Managed API quota)

= 7.1.0 =
* Free tier: 60 images in the first month, then 15 images per month (Managed API quota)

= 7.0.9 =
* Improved readme description and tags

= 7.0.8 =
* Clearer WordPress.org plugin title: AltPost – Free AI Alt Text, No API Keys
* Add “Upgrade to Pro” link on the Plugins screen
* Plugin directory icons and banners
* Fix “View plans” links to use Upgrade page on the free edition
* Hide other plugins’ admin notices on AltPost screens
* Default image queue order: newest uploads first

= 7.0.7 =
* WordPress.org Guideline 5: no local plan/license locks on features shipped in the free build (API credit quotas remain).
* Moved admin inline CSS/JS to wp_enqueue_* / wp_add_inline_* APIs.

= 7.0.6 =
* Initial WordPress.org free edition
* Fully usable batch alt-text generation (10 images/month via AltPost Managed)
* Inline edit, rollback, page-builder compatibility, dark mode
* Soft upgrade CTA to AltPost Pro on a63.ai (separate plugin — Pro modules not included)
* Optional (not required) marketing consent on free registration
* External service disclosure for api.a63.ai

== Upgrade Notice ==

= 7.8.0 =
Media Library alt column, bulk Generate, and free auto-generate on upload.

= 7.7.10 =
WP-CLI content sync works without --user; preview matches edit permission; AVIF images are supported.

= 7.7.9 =
Stale queue responses ignored; failed overwrite clears block Start until retry succeeds.

= 7.7.8 =
Content sync requires edit permission on each target post.

= 7.7.7 =
Overwrite filter switches re-prompt; quota resume skips images already completed in the run.

= 7.7.6 =
Oneshot overwrite no longer rebinds on queue refresh; Start waits for selection-change clears.

= 7.7.5 =
Selection-scoped overwrite oneshot and awaited server clear on failed Start re-arm.

= 7.7.4 =
Clearer overwrite oneshot lifecycle on failed Start re-arm, plus broader lazy-load URL matching in content sync.

= 7.7.3 =
Safer overwrite Start re-arm and stricter content-sync src/srcset matching.

= 7.7.2 =
Fixes free-tier credit refresh, overwrite restart, decorative selection, content sync matching, and encoded redirects.

= 7.7.1 =
Reliability fixes for batch overwrite, decorative images, Site Health labels, and Health Score UI after batches.

= 7.7.0 =
Site Health integration, safer renames with redirects, fresher re-runs, batch overwrite one-shot, and post-batch Health Score win moment.

= 7.6.10 =
Setup notice dismiss sticks per user.

= 7.6.9 =
More reliable review reminder tracking after successful alt generation.

= 7.6.8 =
Plugins row formatting fix, Check for updates link, and safer review-count repair.

= 7.6.7 =
Repairs review-nudge success counting for sites that activated 7.6.5.

= 7.6.6 =
Fixes review-nudge success counting after plugin reactivation.

= 7.6.5 =
Optional review reminder on AltPost admin screens after you have used the plugin.

= 7.6.4 =
WordPress.org listing refresh: new banner, screenshots, and clearer plugin description.

= 7.6.3 =
Batch start retry budget no longer shared across successful lock waits.

= 7.6.2 =
Safer batch-start retries when the first request is locked or the response is lost.

= 7.6.1 =
Batch runner retry and small admin UI polish fixes.

= 7.6.0 =
Admin UI refresh for a clearer, more sales-ready AltPost experience on WordPress 7.2.

= 7.5.9 =
Tested with WordPress 7.2.


= 7.5.8 =
Tested with WordPress 7.1. Directory screenshots refreshed for the current free UI.

= 7.0.6 =
Initial WordPress.org release. Register your email during setup to unlock the free tier (10 images/month).
