=== InfoSecNexus ===
Contributors: infosecnexus
Requires at least: 6.5
Tested up to: 7.0
Requires PHP: 8.1
Stable tag: 0.3.19
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Original cybersecurity newsroom theme with Elementor-compatible theme locations and native WordPress fallbacks.

== Description ==

InfoSecNexus provides a responsive editorial design, Customizer design tokens, original header and footer builders, content blocks, newsletter capture, live search, native blog templates, Elementor theme locations, WooCommerce presentation support, and accessibility-focused frontend behavior.

== Installation ==

1. Upload and activate the theme.
2. Assign menus and review Appearance > Customize > InfoSecNexus Design.
3. Use Appearance > InfoSecNexus Features for built-in content blocks, search, newsletter, sidebars, Elementor widgets, and optional modules.

== Copyright ==

InfoSecNexus WordPress Theme, Copyright 2026 InfoSecNexus.
InfoSecNexus is distributed under the terms of the GNU GPL.

== Changelog ==

= 0.3.19 =
* Keeps metadata-only notices in the archive and trims repeated bulletin headers, change logs and incomplete sentences from the Live Brief.

= 0.3.18 =
* Preserves command flags when WordPress applies smart punctuation to an article.
* Adds device and instance update steps for Apple and ServiceNow with matching vendor release notes.

= 0.3.17 =
* Adds dated official updates to category archives and source-specific update instructions to the Live Brief and matching articles.
* Includes AWS, Chrome, Microsoft and Google Threat Intelligence feeds. Filters expired notices, grouped catalog headlines and promotional stories.
* Keeps existing article URLs when a publisher revises a headline and separates reported affected ranges from confirmed fixed releases.

= 0.3.16 =
* Refreshes the local CloudPanel page cache after scheduled and manual publishing, including the Live Brief, homepage, blog and archives behind a CDN.
* Limits cached WordPress responses to five minutes on supported local CloudPanel installations and retries a failed purge once.

= 0.3.15 =
* Restyles the Daily Cyber Brief email with InfoSecNexus branding, ivory article cards, an orange Live Brief button and a clear unsubscribe link.
* Sends only the digest as HTML through the configured mail transport, preserving the schedule and subscriber checks.

= 0.3.14 =
* Integrates the search icon and OS-specific shortcut inside one rounded header button, with a single hover, focus and click target.
* Retains compact mobile search controls and the existing shortcut and article behavior.

= 0.3.13 =
* Makes the OS-specific search shortcut visible beside the desktop/tablet icon and inside the search dialog, retaining compact mobile header controls.
* Removes the redundant Executive security snapshot heading and paragraph from the rolling Live Brief and its future refreshes.

= 0.3.12 =
* Opens the existing search with Ctrl+K on Windows/Linux and Command+K on Apple keyboards, including the Safari/iPad platform fallback.
* Preserves search text, restores visible focus after dismissal and safely reopens during the close animation without conflicting with editing or composition.

= 0.3.11 =
* Restores saved-source fallback handling when a provider fails, correcting a failure-path regression in 0.3.10.
* Keeps vendor headlines, product context and explicit severity assessments together when correlating advisories.
* Makes the rolling brief easier to scan with exploitation-first priorities, one summary per item, source availability and current remediation guide links.
* Supports reviewed article search titles and preserves reviewed descriptions across scheduled newsroom refreshes.

= 0.3.10 =
* Accepts the measured larger official CISA feed within a bounded 12 MiB reader, with validated HTTP/XML transport and no redirect fallback.
* Adds NVD timeout, request pacing, provider retry pauses and scheduled backoff while preserving complete last-good data and accurate stale status.
* Deduplicates unresolved source incidents, retries rejected notification delivery and distinguishes verified recovery from cached or failed checks.

= 0.3.9 =
* Requires the exact product family as well as the CVE before applying reviewed vendor remediation, preserving the first SEO batch and existing article content.

= 0.3.8 =
* Promotes populated security categories and keeps empty archives crawlable while excluding them from indexing and the category sitemap until useful content exists.
* Brings latest standalone stories higher on mobile/tablet blog pages with accessible topic disclosure and preserved no-JavaScript navigation.
* Links real author bylines to public profiles and adds the existing double-opt-in newsletter form at the end of current articles.
* Adds dated, source-attributed vendor fixes and validation guidance for two reviewed CVEs without changing unrelated articles or their URLs.

= 0.3.7 =
* Shows cookie preferences in the first viewport on every device, with safe-area spacing and accessible actions.
* Reserves footer space and keeps back-to-top clear of consent and the sticky header, including short landscape screens.
* Keeps keyboard focus inside search and navigation dialogs in Safari as well as Chromium.
* Preserves consent choices, site content, menus, appearance and mail settings.

= 0.3.6 =
* Removes the article guide from static legal pages and centers their readable content column while preserving existing heading links.
* Centers footer legal links and copyright on every screen, with categories on the left and site pages on the right on mobile and tablet.
* Preserves article navigation, existing content, configured menus and appearance preferences.

= 0.3.5 =
* Aligns the article hero and reader, widens the desktop guide and keeps its share controls within the viewport.
* Fixes conflicting tablet grids and adds a compact accessible article guide on smaller screens, retaining no-JavaScript access.
* Uses one measured header offset for guide links and deep links, preserving article content, sources and gated reading behavior.
* Avoids late font swaps moving the reader on slow first visits while retaining the self-hosted typeface when available promptly.

= 0.3.4 =
* Moves the appearance control into the visible header on every device and simplifies footer navigation without duplicate controls.
* Refines raised paper cards, rounded orange buttons and consistent hover, focus and pressed feedback across shared pages.
* Improves narrow mobile cards and calls to action, and gives optional dark mode coherent charcoal surfaces, forms, imagery and accessible contrast.

= 0.3.3 =
* Keeps the homepage hero aligned and its heading readable on wide desktop screens.
* Centers search, menu and dialog icons consistently, including the sticky header.
* Removes the empty mobile and tablet search column and keeps the search field within the dialog.
* Gives fallback footer navigation consistent spacing and wrapping on every screen.

= 0.3.2 =
* Keeps mobile header controls inside the viewport while scrolling and makes mobile topic navigation collapsible and keyboard accessible.
* Sharpens and shortens the mobile hero, improves small story text, fixes saved dark-mode hero styling, and chooses more relevant article artwork without changing editorial images or content.
* Moves cookie preferences into the footer flow and provides a session-only dismissal that does not grant advertising consent.

= 0.3.1 =
* Keeps share badge text readable against the warm orange background in the optional dark appearance.

= 0.3.0 =
* Rebuilds the homepage and shared page design around the supplied ivory-and-coral reference, with a sculptural oval-window hero, compact image-led cards, self-hosted rounded typography, and original warm 3D artwork.
* Introduces an original IN monogram, matching wordmark and native WordPress Site Icon, while retaining real content, existing routes, forms, severity evidence and accessible search controls.
* Restores the light default, keeps an optional warm dark appearance, adds compact footer appearance controls, and respects reduced motion.

= 0.2.0 =
* Cinematic glass redesign with rounded editorial sections, original blue 3D artwork, source-backed homepage content, real topic/priority search, and a shared design across every page type.
* Adds restrained motion, reduced-motion fallbacks, responsive controls, and isolated WordPress preview tools.

= 0.1.64 =
* Keeps repeated evidence refreshes stable and preserves readable focused article-guide links in dark mode.

= 0.1.63 =
* Adds source-backed article facts, affected-version details, exploitation evidence, remediation and validation, and an editorial upgrade command for existing managed briefings.
* Improves article guides, publication/update dates, responsive tables, copyable code, source citations, and actual revision history.

= 0.1.62 =
* Refines shared editorial surfaces with softer centered depth, quieter borders, clean critical accents, underline-only primary navigation states, and an unframed footer brand in both color modes.

= 0.1.61 =
* Restores an explicit high-contrast keyboard focus outline on linked editorial cards while retaining the Neumorphic focus glow.

= 0.1.60 =
* Adds the reversible Neumorphic Editorial presentation layer across newsroom, archive, article, search, special, legal, and error views while preserving existing WordPress content and behavior.
* Keeps light and dark modes visually coherent with responsive raised and inset surfaces, accessible interaction states, reduced-motion support, and a circular reading-progress control.

= 0.1.59 =
* Exposes the rolling brief's real modification date on the homepage and connects configured social profiles to publisher schema.

= 0.1.58 =
* Detects the slug-based Blog hub reliably for unique metadata and paginated canonical URLs.

= 0.1.57 =
* Tightens homepage search-title length, guarantees Blog hub metadata, and suppresses public generator-version disclosure.

= 0.1.56 =
* Keeps static blog pagination, database queries, and canonical URLs aligned on pretty page-number routes.

= 0.1.55 =
* Adds a crawlable cybersecurity blog hub, deterministic primary search-phrase ownership, richer publisher/article schema, descriptive homepage metadata, paginated canonicals, and a standard security contact endpoint.

= 0.1.54 =
* Assigns unattended newsroom posts to the configured editorial author, adds focused native and SEO-plugin keywords, repairs existing active newsroom metadata, and keeps tag archives out of the index and XML sitemap.

= 0.1.53 =
* Pins the permanent rolling cybersecurity brief to the first category page and curated sidebar while preventing duplicate appearances in date-based pagination.

= 0.1.52 =
* Preserve the critical severity border and glow in dark mode as well as light mode.

= 0.1.51 =
* Adds a circular reading-progress back-to-top control that avoids footer navigation, improves the light-mode contact warning, and preserves critical-card emphasis across color modes and hover states.

= 0.1.50 =
* Raised critical-label contrast to WCAG AA in the anime editorial palette.

= 0.1.49 =
Routes bundled-toolkit related briefings through the redesigned accessible whole-card component so article recommendations retain balanced image, title, metadata, and action proportions.

= 0.1.48 =
Introduces the anime cyber editorial redesign across newsroom, archive, article, search, special-page, legal, and error templates. Adds responsive production artwork, deferred hero motion, accessible whole-card interactions, persistent light and dark modes, modal focus management, expanded SEO metadata, and responsive performance refinements.

= 0.1.47 =
Keeps bundled multi-CVE advisory text from leaking unrelated product categories or guidance into breaking posts, repairs active post taxonomy and copy, and preserves product-aware artwork.

= 0.1.46 =
Assigns product-aware Windows and Cisco artwork, replaces the rolling brief's generic laptop image with real cyber-operations photography, migrates active generated images, and prevents duplicate breaking cards on the homepage.

= 0.1.45 =
Uses the permanent rolling brief's modified date consistently in archive cards, curated sidebars, homepage data, related briefings, and Elementor query cards.

= 0.1.44 =
Shows the permanent rolling brief's modified date as an explicit update and reclaims its preferred topic-matched artwork from staged or superseded legacy posts.

= 0.1.43 =
Keeps staged legacy briefs out of custom homepage queries that use OR-based metadata filters, while preserving their exact noindex URLs for the existing Search Console retirement workflow.

= 0.1.42 =
Prevents long live-advisory text from widening mobile articles, removes retired daily-edition navigation from the permanent hub, and documents reliable server-cron execution for traffic-independent updates.

= 0.1.41 =
Consolidates rolling cybersecurity coverage at one permanent live-brief URL, redirects superseded daily editions, removes repetitive rolling cards from archives and sitemaps, and groups near-identical advisory records.

= 0.1.40 =
Prevents featured rolling and breaking posts from repeating in the Latest Intelligence grid, filling short initial history with honest live coverage-desk cards instead of retired legacy stories.

= 0.1.39 =
Matches confirmed breaking-news artwork from the article's vendor and product context before generic categories, including dedicated TeamCity, JetBrains, CI/CD, and build-server photography.

= 0.1.38 =
Keeps staged legacy posts visible to administrative WP-CLI inventory and guarded finalization commands while continuing to exclude them from public archives, search, and sitemaps.

= 0.1.37 =
Replaces repetitive category batches with one continuously updated daily cybersecurity brief and conservative confirmed-exploitation alerts. Adds independent official-source caches, SonicWall and other direct vendor advisories, cross-source deduplication, source-health monitoring, server-cron support, topic-aware real WebP photography, a two-day news sitemap, and a reversible noindex-first retirement workflow for legacy generated URLs.

= 0.1.36 =
Stops automated contact spam before storage or email delivery with a cache-safe browser challenge, human timing validation, one-time tokens, tighter IP and email throttling, duplicate suppression, rotating honeypots, and high-confidence campaign filtering.

= 0.1.35 =
Moves contact notifications, outbound mail, and published contact details to yashpatel@infosecnexus.com, including an automatic migration from the former mailbox.

= 0.1.34 =
Keeps the secure contact form in its intended desktop column by removing invalid paragraph markup introduced by WordPress automatic formatting.

= 0.1.33 =
Records successful delivery for API-based mail transports and sends a fresh confirmation request when a legacy newsletter subscriber submits again.

= 0.1.32 =
Replaces the insecure mailto contact form with validated same-site submission and a private WordPress inbox, adds visitor and administrator mail acknowledgments, introduces encrypted built-in SMTP settings and delivery diagnostics, and upgrades the Daily Cyber Brief to double opt-in confirmation, unsubscribe links, and scheduled digests.

= 0.1.31 =
Repairs legacy featured-photo collisions by reserving sources across every published generated attachment and verifies that homepage artwork bytes are distinct.

= 0.1.30 =
Individualizes older daily editions by date and newsroom desk so adjacent publication days no longer retain duplicate article bodies.

= 0.1.29 =
Removes internal generator notes from published briefings, adds desk-specific source ranking and product-aware editorial analysis, and assigns every post a distinct real topic-matched WebP photograph.

= 0.1.28 =
Generates distinct, original WebP featured artwork for every published post, backfills existing posts in small background batches, and defers toolkit JavaScript without changing manually selected featured images.

= 0.1.27 =
Targets perfect Lighthouse results with interaction-deferred AdSense, optimized responsive WebP images, stronger contrast and accessible names, complete public-page SEO metadata, a root llms.txt endpoint, and leaner homepage assets.

= 0.1.26 =
Purges stale anonymous page caches immediately after each installed theme version changes.

= 0.1.25 =
Purges host-level public caches after live briefings change, includes scheduled WordPress update checks, and compacts long live-news titles and cards on the homepage.

= 0.1.24 =
Replaces template-based daily posts with twice-daily, duplicate-safe live briefings sourced from CISA KEV, NIST NVD, GitHub, Ubuntu, Microsoft, OpenAI, and verified current reports. Adds long-form operational analysis, source status, and native SEO metadata.

= 0.1.23 =
Adds duplicate-safe daily blog publishing across all categories and makes the homepage pull latest posts dynamically.

= 0.1.22 =
Adds the permanent Google AdSense Auto ads loader for publisher ca-pub-6550916382964760 on every frontend page.

= 0.1.21 =
Adds responsive WebP image variants, critical image preloads, deferred theme JavaScript, and stronger HTTPS/security-header handling.

= 0.1.20 =
Moves the Read More gate earlier in posts and lazy-loads the in-post AdSense slot only after the reader clicks Read More.

= 0.1.19 =
Moves the post Read More gate to an automatic mid-article split and makes the unlock control more compact.

= 0.1.18 =
Adds configurable AdSense slots, desktop sticky side ad rails, and a compliant post-only Read More gate with an in-article ad position.

= 0.1.17 =
Restores visible WordPress theme updates with a newer release version, moves the updater to GitHub latest releases, fixes mobile submenu hover behavior, and renames Topics to Blogs.

= 0.1.16 =
Expands seeded blog posts into longer SEO-friendly briefings, adds Read More links to post cards, and replaces post comments with a contact CTA.

= 0.1.15 =
Refreshes demo posts and pages, restricts search to blog posts, adds security headers, improves dropdown navigation, and tightens page, 404, mobile, and footer presentation.

= 0.1.14 =
Moves toolkit features into the theme so Content Blocks, newsletter, search, sidebars, Elementor widgets, and setup tools work without the separate plugin.

= 0.1.13 =
Simplifies the comment form and restores image-led related briefing cards.

= 0.1.12 =
Improves mobile scroll-to-top timing, post rail styling, archive sidebars, and the comment form layout.

= 0.1.11 =
Adds clearer WordPress update metadata and keeps the refreshed theme preview image.

= 0.1.10 =
Points the private updater to GitHub Releases by default, adds native Update URI metadata, supports auto-update toggles, and refreshes the theme preview image.

= 0.1.9 =
Adds private update-channel support so future theme releases can appear in the WordPress Updates screen.

= 0.1.8 =
Adds a consistent dark mode toggle, smoother in-page scrolling, and a stronger reading progress line.

= 0.1.7 =
Improved mobile footer spacing, adjusted progress bar thickness, and restored a standard copyright notice.

= 0.1.6 =
Cleaned archive titles and breadcrumbs so category pages show plain category names.

= 0.1.5 =
Replaced the alert bar with a thin global reading progress line and refined header/footer logo sizing.

= 0.1.4 =
Moved About and Contact into the main header navigation and simplified the footer.

= 0.1.3 =
Improved footer navigation, removed RSS/back-to-top text clutter, and added richer page layout styles.

= 0.1.2 =
Added configurable newsroom homepage controls and companion demo content setup.

= 0.1.0 =
Initial development release.
