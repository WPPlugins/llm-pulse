=== LLM Pulse ===
Contributors: llmpulse
Tags: ai visibility, geo, seo, llms.txt, schema
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See how ChatGPT, Perplexity, Gemini and AI Overviews talk about your brand and which pages they cite. Improve your SEO and GEO in one plugin.

== Description ==

People now ask AI assistants which product to buy, which agency to hire and which guide to trust. LLM Pulse tracks your brand in those answers: ChatGPT, Perplexity, Gemini, Google AI Overviews and AI Mode, Claude, Copilot and more. This plugin brings LLM Pulse into WordPress and connects it to your content, so you see which of your pages AI assistants cite and fix the ones they ignore without leaving wp-admin.

It also includes a complete SEO and GEO toolkit (generative engine optimization) that works with or without an LLM Pulse account. Every SEO feature is off until you turn it on, and it never fights your current SEO plugin.

**AI visibility, inside WordPress**

* Mention Rate, AI Visibility Score, Share of Voice, Mentions, Citations and Citation Rate, with the change against the previous period.
* Your trend against competitors, position in answers and results by AI model, following your account's tracking cadence.
* Filters by period, AI model, country, language, tag and prompt focus.
* AI answers explorer with full-text search, prompts and their performance, competitors, cited domains and URLs, recommendations, sentiment and custom reports.

**Your content in AI answers**

* An "AI citations" column in Posts, Pages and Products, synced daily and sortable.
* A block editor sidebar for every post: how many AI answers cite it, from which AI assistants and prompts, whether the page names your brand or your competitors, AI crawler visits and visits from AI assistants.
* "Optimize for AI": GEO Writer audits the page against what AI assistants answer and proposes content you insert in one click.

**GEO Writer**

* Articles, briefs, content updates, PR opportunities and custom analyses for the prompts where you are missing.
* Import any result as a WordPress draft (blocks, excerpt and meta description, also for Yoast SEO, Rank Math, SEOPress and All in One SEO), review and revert content updates.

**SEO and GEO toolkit, only what you turn on**

With Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework, Slim SEO, Squirrly or SmartCrawl active, the features they cover stay off and LLM Pulse adds what it knows to their output instead. Nothing is ever printed twice.

* SEO and GEO traffic light for every page, in the editor and the posts list. SEO: titles, descriptions, length, links, alt text and focus keyphrase. GEO: a direct answer first, question headings, FAQ, lists and tables, data, cited sources, freshness, author, structured data, AI crawler access, and (with an account) AI citations of the page and coverage of the prompt it should win.
* Titles and meta descriptions with templates, noindex, nofollow and canonical per page, noindex rules for thin archives, attachment page redirects.
* Open Graph and X cards. Verification for Google Search Console, Bing Webmaster Tools, Yandex, Baidu, Naver, Pinterest and Facebook, with meta tags or verification files.
* Structured data: Organization, Person or LocalBusiness (address, opening hours, location), WebSite, WebPage, Article types per content type, breadcrumbs and FAQ, plus your own JSON-LD site-wide or per page with ready templates and links to the validators.
* llms.txt and llms-full.txt, a robots.txt editor with a linter and a crawler tester, rules for AI crawlers (GPTBot, ClaudeBot, PerplexityBot and more), sitemap improvements and IndexNow.
* Redirects (exact, prefix and patterns, 301 to 451), automatic redirects when a permalink changes, and a 404 monitor that shows which missing pages AI crawlers ask for.
* Bulk editor for titles and descriptions (it writes to your SEO plugin's fields when you use one), image alt text audit, a head inspector that finds duplicate tags, and an SEO health check.
* ads.txt and app-ads.txt served by WordPress.
* Importer from Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework and Redirection. It only reads their data and never changes it.

**Made for WordPress**

* AI crawler log and AI referral log stored on your site without IP addresses (the referral log is off until you turn it on), with optional forwarding to LLM Pulse Agent Analytics. Both work without an LLM Pulse account.
* WooCommerce: your products in AI shopping results, "Optimize product for AI" with review and revert, and orders attributed to AI assistants.
* Signed LLM Pulse webhooks: activity feed, email alerts and automatic drafts.
* Automatic timeline annotations when you publish or change your theme and plugins.
* Blocks and shortcodes to show your AI visibility on the site, a Dashboard widget, an admin bar item, a weekly email digest, Site Health checks, WP-CLI (`wp llmpulse`) and a multisite network overview.
* Polylang and WPML aware: GEO Writer writes in the language of the post.
* Translated into Spanish, Portuguese (Portugal and Brazil), German and French.

== Installation ==

1. Install and activate the plugin from Plugins > Add New.
2. Open LLM Pulse in the admin menu and connect: use "Sign in with LLM Pulse" (every plan) or paste an API key (Scale tier or higher, from Settings > API keys in LLM Pulse).
3. The plugin picks the project that tracks your domain, or lets you choose or create one.
4. Optional: open LLM Pulse > SEO and turn on the SEO features you want, and LLM Pulse > Settings > Tracking for the AI crawler and referral logs. These also work without connecting.

You can also define the key in wp-config.php: `define( 'LLMPULSE_API_KEY', 'llmpulse_...' );`

== Frequently Asked Questions ==

= Do I need an LLM Pulse account? =

For the AI visibility reports, GEO Writer and AI citations, yes: LLM Pulse is a paid service with a free trial at https://llmpulse.ai. Everything the plugin does with your site's own data works without an account: the SEO and GEO toolkit with llms.txt and AI crawler rules (LLM Pulse > SEO), and the AI crawler and referral logs (LLM Pulse > AI Traffic, set up in Settings > Tracking).

= Does it work with Yoast SEO, Rank Math or another SEO plugin? =

Yes. LLM Pulse detects them and keeps every feature they already cover switched off, so nothing is printed twice. Next to Yoast SEO or Rank Math it can add your LLM Pulse profiles and FAQ structured data to their output. Its GEO features, like llms.txt, AI crawler rules, the GEO checks and the 404 monitor for AI crawlers, work alongside any of them.

= Can I move from my SEO plugin to LLM Pulse? =

LLM Pulse > SEO > Import copies titles, descriptions, robots settings, canonicals, social fields, site settings and redirects from Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework and Redirection. Their data stays as it was, so you can switch back at any time.

= Which AI assistants does LLM Pulse track? =

ChatGPT, Perplexity, Gemini, Google AI Overviews, Google AI Mode, Claude, Copilot and more, depending on your plan. The plugin shows the ones your project tracks.

= Does it slow down my site? =

No. Reports load only in wp-admin and are cached. Crawler logging is one database write per AI crawler request. If you turn on the count of visits from AI assistants, a small script (about 1 KB) loads on the front end and sends a request only when the visitor came from an AI assistant. SEO features you leave off load nothing.

= Where is my API key stored? =

Encrypted in the database with your site's security keys, or in wp-config.php if you prefer. It never reaches the browser.

= Does it collect personal data? =

The crawler and referral logs keep no IP addresses. The count of visits from AI assistants is off until you turn it on in Settings > Tracking; with WooCommerce it then sets a first-party cookie that stores only the name of the AI assistant a visitor came from, to attribute orders. The plugin suggests a paragraph for your privacy policy.

= Does it work on multisite? =

Yes. Each site connects its own project, and the network admin gets an overview of all of them.

= What happens when I uninstall it? =

The plugin removes its settings, caches, logs and scheduled tasks. Your SEO titles, descriptions and redirects are kept by default so your search appearance does not change; turn off "Keep SEO titles, descriptions and redirects if LLM Pulse is deleted" in LLM Pulse > SEO to remove them too.

== Screenshots ==

1. AI visibility overview: KPIs, the trend against your competitors, Share of Voice and results by AI model.
2. AI citations of every post and the SEO and GEO traffic light in the Posts list.
3. The LLM Pulse sidebar in the block editor: AI answers that cite this post, by AI assistant and prompt.
4. The SEO and GEO traffic light in the editor, with the checks to fix.
5. The SEO hub: turn on only the features you want, next to a site health check.
6. Every page scored for SEO and GEO, worst first.
7. GEO Writer tasks and a new task for the prompts where you are missing.
8. AI answers with the mentions and citations of each AI assistant.
9. The domains AI assistants cite and the brands they mention with them.
10. AI crawler visits logged by WordPress.
11. Redirects and the 404 monitor, with the missing pages AI crawlers ask for.
12. The robots.txt editor with a crawler tester.

== External services ==

This plugin connects to LLM Pulse, the AI visibility service the plugin is for, operated by LLM Pulse (https://llmpulse.ai). Nothing is sent to LLM Pulse before you connect.

* **LLM Pulse API** (`https://api.llmpulse.ai/api/v1`): every report and action of the plugin. The plugin sends your API key or sign-in token, the project id, the filters you choose and, when you ask for it, content you choose to send: the text and URL of a post you optimize, product details you optimize, prompts, competitor names, annotations (including titles and URLs of posts you publish when automatic annotations are on), llms.txt edits, team invitation emails, feedback and support questions.
* **LLM Pulse sign-in** (`https://llmpulse.ai/oauth/*`): only when you choose "Sign in with LLM Pulse". It registers this site as an application (site name and its admin URL as redirect address) and exchanges the authorization code.
* **LLM Pulse Agent Analytics log drain** (an ingest URL you paste): only when you set one. It sends AI crawler hits (time, user agent, path, host and status code).

Terms: https://llmpulse.ai/terms · Privacy: https://llmpulse.ai/privacy

Only if you turn on the matching SEO feature and fill in its settings:

* **IndexNow** (`https://api.indexnow.org/indexnow`, shared with Bing, Yandex, Naver, Seznam and others): when a page is published, updated or deleted, its URL, your site host and the IndexNow key. Terms: https://www.indexnow.org/terms
* The links to Google's Rich Results Test and the Schema.org validator in the SEO screens open those sites only when you click them.

Visitors' data is never sent to LLM Pulse.

== Third-party libraries ==

* Chart.js 4.6.2 (MIT License), bundled in `assets/vendor/chart.umd.min.js`. Source: https://github.com/chartjs/Chart.js/tree/v4.6.2

== Changelog ==

= 1.0.1 =
* GEO Writer: importing a result as a draft creates a page only when your role can create pages; otherwise it creates a post.
* SEO toolkit: the page inspector follows redirects one step at a time and stops when one leads off your site.

= 1.0.0 =
* First release: AI visibility reports, AI citations per post, the block editor sidebar, GEO Writer, recommendations, technical GEO and GEO audits, AI crawler and referral tracking, WooCommerce, webhooks, the SEO and GEO toolkit with its traffic light and importers, blocks, WP-CLI and five translations.

== Upgrade Notice ==

= 1.0.1 =
Security hardening for GEO Writer imports and the SEO page inspector.

= 1.0.0 =
First release.
