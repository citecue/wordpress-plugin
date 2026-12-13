=== CiteCue AI Auto-Fix ===
Contributors: citecue
Tags: ai, ai-crawlers, gptbot, ai-seo, woocommerce
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.10.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AEO for WordPress: answers AI crawlers with a CiteCue-optimized version of the page they asked for, and fills your SEO plugin's metadata gaps.

== Description ==

CiteCue AI Auto-Fix is the WordPress end of [CiteCue](https://citecue.com), an answer engine optimization (AEO) platform. It decides, per request, which version of a page WordPress returns — the optimized one to a recognised AI crawler, your normal page to everyone else — and it can do that only from inside WordPress, before the theme renders.

* **Per-request delivery to AI crawlers** — when GPTBot, ClaudeBot, PerplexityBot, ChatGPT-User or any other agent in the crawler registry requests a page, the plugin returns the CiteCue-optimized version of that URL. Human visitors always see your normal site, and optimized responses are never cached for regular traffic. Any miss, timeout or outage passes straight through to the normal page.
* **Gap-filling page metadata** — adds CiteCue's title, meta description, OpenGraph, canonical and structured-data tags to your live pages, so search engines and AI answer engines see them on the page a human sees. It fills gaps only: it reads what your theme, WordPress and your SEO plugin actually printed into `<head>` and adds only what none of them emitted, so there is never a second title or canonical.
* **Page enhancements** — where you have approved one in CiteCue, adds a short facts-and-FAQ section to the end of a page you already have, built from your own answered facts and grounded FAQ entries rather than generated. It is placed only if the page does not already carry one, and it is the only thing this plugin adds that your visitors can see.
* **Recognises 18 AI crawlers, and learns new ones on its own** — GPTBot, ChatGPT-User, ClaudeBot, PerplexityBot, GoogleOther, Amazonbot, Bytespider, CCBot, meta-externalagent, MistralAI-User, DuckAssistBot and more. The registry refreshes daily from CiteCue, so an agent that launched last week is recognised without updating the plugin.
* **Never makes a visitor wait** — the path that renders a page for a person reads cache only; nothing on it calls out to the network. A URL with nothing cached yet renders untouched and the fetch is queued for afterwards, so the first visitor to a cold page pays one un-enriched view rather than one slow one. Requests from AI crawlers are the deliberate exception — only a bot is waiting there — and even those are bounded by a three-second timeout, a per-minute lookup budget and a circuit breaker that stops the plugin trying at all while CiteCue is unreachable.
* **Content from CiteCue** — a signed endpoint through which CiteCue can push new brand-building content (content briefs, FAQ packs, gap-filling pages) into WordPress. What you publish in CiteCue goes live; set Maximum status to Draft to review it here first.
* **WooCommerce-aware** — cart, checkout, account pages and cart-modifying links are never intercepted, while product and shop pages are served optimized. Pushed content can also create or enrich WooCommerce products (matched by SKU with explicit consent).

This plugin requires a CiteCue account — [citecue.com](https://citecue.com) — and does nothing until you connect one. See "External services" below for exactly what is sent where.

= What the plugin actually does =

Everything above happens on a live request, and that is where the design decisions are:

* **It serves a different representation per requester, safely.** Crawler matching runs against a registry that refreshes daily, so an agent launched last week is recognised without a plugin update. A logged-in user, a cart URL, a WooCommerce endpoint or a cart-modifying link is never intercepted. A circuit breaker, a per-minute lookup budget, negative caching and a stale-while-revalidate cache mean an outage at CiteCue costs a passthrough, never a broken page or a slow one.
* **It composes with your SEO plugin rather than replacing it.** The metadata layer detects what was actually printed into `<head>` rather than looking for particular plugins, so it behaves correctly beside Yoast, Rank Math, a plugin nobody has heard of, or none at all. Every tag it adds carries a `data-citecue` attribute, so View Source tells you exactly which ones came from CiteCue.
* **Nothing from the API is trusted as markup.** Every returned tag is parsed, matched against an allowlist of shapes and rebuilt from escaped values, with structured data re-encoded so it cannot escape its own script element.
* **It never makes a visitor wait on a third party.** The render path reads cache only; a URL with nothing cached yet renders untouched and the fetch is queued to WP-Cron.
* **Content flows back in.** The signed `citecue/v1` endpoint is how CiteCue delivers new content into WordPress, with replayed signatures rejected, so the loop from "this page is missing" to "this page exists" closes without anyone copying and pasting.

The service behind all of it is at [citecue.com](https://citecue.com).

== Installation ==

You need a CiteCue account before step 2 — sign up at [citecue.com](https://citecue.com).

1. Install and activate the plugin from Plugins → Add New, or upload it under Plugins → Add New → Upload Plugin.
2. Go to Settings → CiteCue and click "Connect to CiteCue".
3. Confirm the project for this site in CiteCue. You are redirected back and the plugin checks itself.
4. Add and generate optimized pages on CiteCue's Auto-Fix page.

There is nothing to copy or paste: the connection brings the API key back to WordPress and hands CiteCue this site's address and content-push secret. Sites that cannot complete a browser round-trip to CiteCue can still connect with an organization API key — "Connect with an API key instead" on the settings screen.

Until you complete step 2, the plugin makes no outbound requests at all.

== External services ==

This plugin is the WordPress end of CiteCue, a hosted service at [citecue.com](https://citecue.com) that generates AI-optimized versions of your pages. The optimized pages, your llms.txt and the pushed content are all produced by that service, so the plugin cannot work without it. Nothing below happens until an administrator connects the site.

Terms of Service: [citecue.com/terms](https://citecue.com/terms)
Privacy Policy: [citecue.com/privacy](https://citecue.com/privacy)

The service is reached at `https://app.citecue.com` (or the origin you pin with the `CITECUE_API_BASE` constant, for self-hosted CiteCue deployments).

**Connecting the site** — once, when an administrator clicks "Connect to CiteCue". Your browser is sent to `app.citecue.com/connect/wordpress` with this site's address so CiteCue can show you which project you are pairing. WordPress then posts to `/api/delivery/v2/connect/claim`: the one-time code from that redirect, this site's address, its REST API address, this site's content-push secret, the plugin version, whether WooCommerce is active, and whether enriched page metadata is switched on. CiteCue returns the API key it issued for this site. The API-key fallback instead sends the key you paste to `/api/delivery/v2/config`, which returns your organization's projects.

**Serving a page to an AI crawler** — on each request from a matched AI crawler, and never for a human visitor or a logged-in user. The plugin sends the requested URL, the matched crawler's User-Agent token and the site's project key to `/api/delivery/v2/page`. No visitor data — no IP address, no cookies, no personal data — is sent. CiteCue records the crawler hit so it can report it back to you. Responses are cached, misses are remembered for a minute, and a per-minute budget caps the total.

**Enriching a page's metadata** — in the background, on WP-Cron, for a URL a visitor has requested while enriched metadata is switched on. The requested URL and the site's project key are sent to `/api/delivery/v2/seo-head`. No visitor data — no IP address, no cookies, no personal data — is sent, and this never happens while a visitor is waiting: a page with no cached block yet is rendered untouched and the fetch is queued for afterwards.

Before a URL is cached, queued or sent, every query argument WordPress does not recognise as a query variable is removed from it, so tokens, order keys and nonces that happen to be in the address are never included. WooCommerce cart, checkout, account and order pages are skipped entirely. Responses are cached, empty answers are remembered for a minute, the same per-minute budget caps outbound calls, and a second per-minute cap limits how many refreshes a burst of traffic can queue.

**Serving llms.txt** — when `/llms.txt` is requested and the feature is on. The site's project key is sent to `/api/delivery/v2/llms.txt`. The response is cached.

**Refreshing the AI-crawler list** — once a day, on WP-Cron, for a connected site only. An unauthenticated request to `/api/delivery/v1/crawlers` fetches the current list of AI crawler User-Agent tokens, so newly launched crawlers are recognised without a plugin update.

**Reporting status changes** — in the background, on WP-Cron, after you publish, unpublish, trash, restore, permanently delete or re-address a post or page that CiteCue pushed, or edit the text of a live one, on a connected site that accepts content pushes and has an https address. The plugin posts to `/api/delivery/v2/content-status`: the post's CiteCue content id and source label, its WordPress post id, its status (published, draft, trash or deleted), its public address when it is published, whether its text was edited since CiteCue sent it, a per-post counter, a timestamp and this site's address. For a page CiteCue Autopilot published, it also sends the operation, command and revision ids CiteCue gave it, and whether the page is still as CiteCue left it. It never sends the post's text, title or author, or any visitor data. Reports are sent one at a time, at most 20 per run, and a failed report is retried up to four times, over about an hour or over several hours when CiteCue asks the plugin to wait longer, and then dropped. Posts CiteCue did not push are never reported.

**Verifying the installation** — when you connect, and whenever you click "Verify installation". The plugin requests your own site's `/llms.txt` over HTTP, identifying itself as an AI crawler, to confirm the plugin answers rather than a cache or CDN. This request goes to your site, not to CiteCue.

Every outbound request identifies itself with a `CiteCue-WordPress/<version> (+<your site URL>)` User-Agent.

In the other direction: when content pushes are enabled, CiteCue sends new content to this site's `citecue/v1` REST route. Each request is signed with the shared secret exchanged during connection, replayed signatures are rejected, and the content is never made more visible than your Maximum status setting, which is Published unless you lower it.

== Frequently Asked Questions ==

= Do I need to create an API key by hand? =

No. Clicking "Connect to CiteCue" issues a key for this site and stores it for you. The manual route stays available for installs that cannot redirect through CiteCue.

= How do I check it is working? =

Settings → CiteCue → "Verify installation" requests your own llms.txt as an AI crawler and confirms the plugin answered. It runs automatically right after you connect. The usual cause of a failure is a full-page cache or CDN answering before WordPress loads.

To check a page by hand, request one you have optimized on CiteCue's Auto-Fix page and look for the "x-citecue: served" header:

`curl -si -A GPTBot https://your-site.com/a-page-you-optimized/ | grep -i x-citecue`

Use curl or a logged-out browser — logged-in users always get the normal site.

= My llms.txt works, but pages are not being served. Why? =

Almost always because CiteCue has no optimized version of that URL yet. Connecting sets up delivery; it does not generate pages. Add and generate them on CiteCue's Auto-Fix page, then re-test — waiting a minute first, because a miss is remembered for 60 seconds and an immediate retry will not call CiteCue at all.

Settings → CiteCue → "Recent AI crawler activity" tells you which it is. A "passthrough" row for the URL means the plugin ran and CiteCue reported no optimized page. An "error" row means the call to CiteCue failed. No row at all can mean either that the plugin declined before calling CiteCue (a recent miss, a backed-off connection, serving switched off) or that a full-page cache or CDN answered before WordPress ran.

= Is this cloaking? =

No, and the distinction is the one search engines draw: cloaking is showing a crawler different *content* than a person in order to manipulate ranking.

The optimized page goes only to AI assistants that identify themselves in their User-Agent, never to a person, and it carries the same facts as the page it stands for. Google appears on both sides of that line and the difference matters: `GoogleOther`, which Google uses for its AI products, is in the crawler registry and is served the optimized page; `Googlebot`, which crawls for Search, is not in the registry and gets your ordinary page.

What a person and Googlebot both receive is your page, plus CiteCue's metadata in the head, plus a page enhancement on the pages where you approved one. All three are identical for both — nothing is shown to a crawler and withheld from a reader, which is the test that actually matters.

= Will it slow my site down? =

Not for your visitors. On a page CiteCue has something for, the plugin reads a cached block and adds it to the response; nothing on that path calls out to the network. On a page it has nothing cached for, it injects nothing and queues the fetch for WP-Cron, so the first visitor to a cold URL pays one un-enriched view rather than one slow one.

Requests from recognised AI crawlers are handled differently on purpose: that path may make a live lookup, because only a bot is waiting for it. It is bounded by a three-second timeout and a per-minute lookup budget, and a circuit breaker stops the plugin trying at all while CiteCue is unreachable, so a slow or failing CiteCue costs those requests a passthrough rather than an open-ended wait.

= Will human visitors ever see the optimized version? =

No. Only requests whose User-Agent matches the AI-crawler registry are served the optimized *page*, and those responses are never cached for regular traffic.

Two things are added for everyone, deliberately. Enriched metadata is head-only tags describing the page a visitor is already looking at. A page enhancement, where you have approved one, is a short facts-and-FAQ section at the end of that page. Both are additions to your page; neither rewrites it, and neither is shown to crawlers and withheld from people.

= Will this conflict with Yoast SEO, Rank Math, All in One SEO or SEOPress? =

No. CiteCue reads what your theme, WordPress and your SEO plugin actually printed into `<head>`, and adds only the tags none of them emitted — checking the output rather than looking for a particular plugin, so it is equally correct with an SEO plugin nobody has heard of. A site where Yoast already handles the title, description, canonical, OpenGraph and schema gets nothing added, which is the right answer. A site where it handles the basics but emits no OpenGraph gets the OpenGraph tags.

CiteCue's tags carry a `data-citecue` attribute, so View Source tells you exactly which ones it added.

To hand a slot back to CiteCue, remove your SEO plugin's copy of that tag and re-add CiteCue's through the `citecue_seo_head_tags` filter. To switch the whole thing off, untick "Enrich page metadata" under Settings → CiteCue.

= What happens if CiteCue is down? =

Nothing visible: a circuit breaker stops API calls for a minute and every crawler request falls through to your normal page (or a cached optimized copy).

= Does pushed content go live automatically? =

Yes, when you publish it in CiteCue. To review it in WordPress first, set Maximum status to "Draft" or "Pending review" in Settings → CiteCue. Before 1.5.1 the setting started at Draft; updating moves a site on Draft to Published once, says so on the Plugins and settings screens, and never changes your choice again.

= Is WooCommerce supported? =

Yes. Store pages (cart, checkout, account, all WooCommerce endpoints) are never intercepted, and product/shop pages are served optimized like any other page. With WooCommerce active, pushed content may also create products or enrich existing ones (matched by SKU, only with an explicit force flag).

== Upgrade Notice ==

= 1.10.0 =
Your CiteCue folder now lists its published pages once there is something to list. Nothing to reconfigure.

= 1.9.0 =
CiteCue can now verify Page placement and redirects, and automatically move eligible draft, pending or private Pages with your permission. Pages with conflicts or local edits stay in place.

= 1.8.0 =
You can now move existing answer pages into your chosen folder from CiteCue. Updating the plugin does not move any pages or require you to reconnect.

= 1.7.0 =
CiteCue can publish answer pages inside a folder you choose in CiteCue, such as /answers/. Nothing to reconfigure.

= 1.6.1 =
Makes CiteCue Autopilot publishing safer when the database connection drops while a page is being saved. Nothing to reconfigure.

= 1.6.0 =
Lets CiteCue Autopilot publish a page here, check that it is live and undo it. Maximum status still decides how visible it can be, and a page you edit is yours: Autopilot stops changing it. Nothing to reconfigure.

= 1.5.1 =
Pages you publish in CiteCue now go live on your site instead of waiting as drafts. If Maximum status is Draft, updating moves it to Published once. To keep drafts, set it back to Draft in Settings → CiteCue.

= 1.5.0 =
Tells CiteCue when you publish, unpublish, trash, delete or edit a post it pushed, so CiteCue shows what is really on your site. Needs your site address to start with https. Nothing to reconfigure.

= 1.3.0 =
Tells CiteCue when Maximum status is Published, so posts you schedule in CiteCue's Calendar are published live rather than sent as drafts. Sites already set to Published need one reconnect. Settings → CiteCue will ask.

= 1.2.1 =
Adds links to citecue.com from the settings screen, the Plugins list and this page. No change to what the plugin does on a request; nothing to reconfigure.

= 1.2.0 =
Adds page enhancements: a facts-and-FAQ section CiteCue composes for pages you already have, placed on the live page. Existing connections need one reconnect before CiteCue will send them — Settings → CiteCue will ask.

= 1.1.2 =
Changes how page metadata is added to the response: no output buffer is left open, and WordPress 6.9's own template output buffer is used where there is one. Nothing to reconfigure.

= 1.1.1 =
Fixes a fatal error on sites that still have the old citecue/ folder installed alongside this plugin. Admin notices now appear only on the Plugins and CiteCue screens.

= 1.1.0 =
Adds enriched page metadata for live pages. Existing connections need one reconnect before CiteCue knows this site can do it — Settings → CiteCue will ask.

= 1.0.1 =
The plugin folder is now citecue-ai-auto-fix. If you installed 1.0.0 by uploading the zip from GitHub, delete the old citecue folder after updating — your settings and connection are stored in the database and carry over untouched.

== Changelog ==

= 1.10.0 =
* Your CiteCue folder (for example /articles/) now shows an index of its published pages once there is something to list. To turn it off, switch that page to Draft in WordPress. Don't trash or delete it: that moves the pages under it to new addresses.

= 1.9.0 =
* CiteCue can now place eligible WordPress Pages in your chosen folder and verify that the Page and its old-address redirects were saved correctly.
* Draft, pending and private Pages can move automatically when your connected CiteCue operation is authorized. Their status is preserved; local edits, permission failures and address conflicts leave the Page in place.
* Safe retries recover the result of a completed move, and redirects are not assigned to an address now owned by another Page.

= 1.8.0 =
* Move existing answer pages into a folder from CiteCue while keeping their WordPress IDs and publication status.
* Old addresses redirect directly to the current published page on HTTPS sites. If you reuse an old address for other content, WordPress serves that content.
* CiteCue leaves locally edited pages in place and refuses moves that would change the requested slug or move child pages.
* Connected sites report move support automatically after the update.

= 1.7.0 =
* New: CiteCue can publish answer pages inside a folder you choose in CiteCue, such as /answers/. A folder page that already exists is used as it is; a missing one is created as a draft, so it never shows on your site or in your menus.
* If a page with the same name already sits in the folder, the new page gets a numbered address instead of replacing it.
* A folder that WordPress already uses for posts, categories or another content type is refused, so CiteCue never takes over one of your addresses.
* Works when WordPress is installed under a path, such as example.com/blog.
* CiteCue learns about the new folder support as soon as the plugin is updated; you do not need to reconnect.
* Works with WordPress 7.2: on sites with a persistent object cache, a page CiteCue Autopilot is still saving is never served from the cache before it is saved.

= 1.6.1 =
* If the database connection drops while CiteCue Autopilot is publishing a page, the plugin no longer reports a page the database did not keep. It answers with an error that CiteCue can safely retry.
* If another plugin saves a second Autopilot page while one is being published, that second page now counts as edited by you, as with any other save.

= 1.6.0 =
* New: CiteCue Autopilot can publish a page here, confirm that it is live, publish one that was held as a draft, and undo its own change, which returns the page to Draft. It works through the same signed content endpoint, only while content pushes are accepted, and Maximum status still has the final say.
* A page you save in WordPress is yours, even if you changed nothing: Autopilot no longer updates or undoes it. A page you trashed or deleted is not created again.
* A request that is repeated after a lost reply returns the first answer instead of creating a second page. Autopilot publishing needs InnoDB tables and a database that supports advisory locks; without them it is refused, and ordinary pushes keep working.
* Pages Autopilot published carry an HTML comment with their CiteCue operation and revision ids, so CiteCue can check what visitors really get. Logged-in users and previews do not see it. Status reports for these pages carry the same ids.
* Uninstalling also removes the records kept for this. The pages themselves are left alone.

= 1.5.1 =
* Publishing a page in CiteCue now publishes it here. Maximum status starts at Published; it used to start at Draft, which kept every page CiteCue published as a draft until someone changed the setting.
* Updating moves a site whose Maximum status is Draft to Published, once, and says so on the Plugins and settings screens. Set it back to Draft and it stays there. Pending review is left alone.
* Pages already waiting as drafts are not published by the update.
* A push that names no status no longer takes Maximum status as its own: a new post is a draft, and an existing post keeps the status it has. CiteCue always names one. This matters only if another tool uses the content endpoint and relied on Maximum status being Published.

= 1.5.0 =
* New: status reports. When you publish, unpublish, trash, restore or permanently delete a post or page that CiteCue pushed, change its address, or edit the text of a live one, the plugin tells CiteCue, so what CiteCue shows follows what is on your site. It is sent in the background on WP-Cron, never while you are saving, and a slow or unreachable CiteCue cannot hold up the editor.
* Reports are sent one at a time, at most 20 per run, and a failed one is retried up to four times, over about an hour or over several hours when CiteCue sends a Retry-After, before it is given up. Settings → CiteCue shows next to the connection status how many reports were given up, if any.
* Only posts and pages CiteCue pushed are reported, only on a connected site that accepts content pushes, and only while the site address is https. CiteCue's own pushes are never reported back to it.
* The content endpoint's reply now includes `seq`, the post's report counter, so CiteCue can tell a report built before a push from one built after it.
* Disconnecting now forgets reports that were waiting, and uninstalling removes the plugin's bookkeeping from posts and options. The posts themselves are left alone.

= 1.3.0 =
* Connecting now tells CiteCue whether this site publishes pushed posts live. When Maximum status is Published, CiteCue's Calendar defaults its posts to published instead of draft. Draft and Pending keep them as drafts, as before. There is no new setting: the flag follows Maximum status, so it can never promise more than the site allows, and the cap still has the final say on every post.
* Raising or lowering Maximum status after connecting now asks for a reconnect while content pushes are accepted, because CiteCue learns the setting only when the site connects. The prompt and the "Content pushes" status line say it is about publishing, not about page enhancements.
* The "Content pushes" status line now says what Maximum status does to a push: saved as drafts, held for review, or published live. It used to say "as drafts" whatever the setting.

= 1.2.1 =
* The settings screen now says where a CiteCue account comes from. Before connecting it links to citecue.com; once connected it names CiteCue as the source of what the site serves. The Plugins list gets a CiteCue.com link in the plugin's row.
* This page now links to citecue.com in its own text. The directory does not turn a bare URL into a link, so the URLs in "External services" — including the terms and privacy policy — have been rendered as links rather than left as plain text.
* The `Author URI` header points at citecue.com rather than at `app.citecue.com`, the login app. That is the link behind "By CiteCue" on the Plugins screen in wp-admin.
* Documentation only otherwise: the description no longer leads with llms.txt, and several claims about coverage and speed were narrowed to what the code actually guarantees.

= 1.2.0 =
* New: page enhancements. CiteCue composes a collapsed facts-and-FAQ section for a page you already have — built from your answered facts and grounded FAQ entries, never generated by a model — and this release places it on that page, immediately before `</body>`.
* The block is placed exactly as CiteCue composed it. It is sanitized before it is sent and capped at 32 KB on the wire, and this plugin checks the cap again before placing it; nothing is re-escaped or run through the content filters, either of which would break the markup or run a shortcode quoted inside an answer.
* Never placed twice. A page that already carries the `data-citecue="page-enhancement"` marker — because CiteCue's Worker fronts the site, or because the section is already in the post — is left exactly as it is.
* The block rides the `/seo-head` response the plugin already fetches for metadata, so an enhanced page costs no extra request, and the same rules apply: cache-only on the render path, so a visitor never waits on CiteCue, and nothing at all is fetched on a site with metadata injection switched off.
* Existing connections need one reconnect. CiteCue records what a plugin can do when it connects and withholds anything it never announced, so a site connected before this release is sent no blocks until it reconnects — Settings → CiteCue now says so, where before it only noticed a changed metadata setting.
* "Accept pushed content" now corrects itself. If CiteCue no longer holds a signing secret for this site — because you reconnected without allowing content pushes — the switch here turns off and says so, instead of reporting a channel that cannot deliver anything. It is never switched back on remotely: that stays your decision, on this screen.
* The plugin also now asks for CiteCue's site-wide identity metadata on pages that have none of their own. It is gap-filling like everything else in the head: if your theme or SEO plugin already prints structured data, CiteCue's is dropped rather than added beside it.

= 1.1.2 =
* The metadata layer no longer holds an output buffer of its own open across a request. On WordPress 6.9 and later it uses core's template enhancement output buffer, so the plugin opens no buffer at all; below that it opens one in the form PHP finalizes by itself, and closes nothing. The previous shape opened a buffer on one hook and closed it on another, which left one open on any page whose `wp_head` did not run to the end — and a buffer left open is one the next plugin's `ob_get_clean()` can take by mistake.
* The tags now go immediately before `</head>` rather than at the end of `wp_head`, and the check for what is already there reads the head only. Markup in the body — a `<title>` inside an inline SVG, a `<meta>` quoted in page content — no longer counts as a slot somebody else has filled, so pages carrying either get their metadata again.
* The capture is arranged after every other `template_redirect` callback, so a request another plugin redirects or answers itself is never buffered.

= 1.1.1 =
* Admin notices are confined to the Plugins screen and the CiteCue settings screen. The rejected-key warning and the duplicate-install warning used to print on every screen in the dashboard; neither asks for anything that can be done anywhere else, and the settings screen states both a second time in its status card.
* The reconnect prompt can now be dismissed permanently, per user and per site. It is advice rather than an error, and an administrator who has read it and decided against it should not keep being told. On multisite the dismissal is scoped to the site it was made on, since the condition it reports on is per-site while WordPress stores user metadata network-wide.
* Fixed a fatal error on a site that still has the pre-WordPress.org copy in a citecue/ folder alongside this one. That copy is 1.0.0, which predates the duplicate-install guard and loads its classes unconditionally — and WordPress always includes citecue-ai-auto-fix/ first, so 1.0.0 was always the copy that redeclared them and took the site down. This copy now stands aside for it and says which folder to delete, so the site keeps running either way.
* Both duplicate-install warnings now also appear in Network Admin → Plugins. A network-activated copy can only be removed from there, and the hook they were on does not fire anywhere in Network Admin — so on multisite the warning was missing from the one screen where a super admin could act on it.
* Uninstalling from a network now clears dismissal records for every site, not just the one running the uninstall. WordPress stores user metadata in a single table shared by the whole network, so anything left there is left for good.
* Uninstall removes the dismissal records along with everything else.
* readme: shorter summary, and the description now says plainly what this plugin does that a static llms.txt generator does not.

= 1.1.0 =
* New: enriched page metadata. CiteCue's title, meta description, OpenGraph, canonical and structured-data tags are added to your live pages, so search engines and AI answer engines see them, not just AI crawlers. Uses CiteCue's `/api/delivery/v2/seo-head` endpoint.
* Fills gaps only: anything WordPress, your theme or your SEO plugin already prints is left untouched, so the plugin never emits a second title or canonical. Detection reads the real `<head>` output rather than looking for particular plugins.
* Never delays a page: the render path reads cache only. A URL with nothing cached yet renders untouched and the fetch is queued for afterwards. Cached blocks survive a CiteCue outage and are served while a refresh runs.
* The connection now tells CiteCue whether this site injects metadata, so CiteCue stops reporting fixes as reaching human visitors when nothing puts them on the page. Sites connected before this release are asked to reconnect once.
* Nothing from the response is printed as it arrived: every tag is parsed, checked against an allowlist of shapes and rebuilt from escaped values, with structured data re-encoded so it cannot escape its own script element.
* Query arguments WordPress does not recognise are stripped from the URL before it is cached, queued or sent, and store pages are skipped — so order keys, reset tokens and nonces are never included, and a visitor cannot fill the scheduler with unique addresses for one page.
* Changing the selected CiteCue project now clears the delivery cache, instead of serving the previous project's pages, llms.txt and metadata under the new one for up to a day.
* New filters: `citecue_should_inject_seo_head` (skip a page), `citecue_seo_head_tags` (change what is printed), `citecue_seo_head_query_vars` and `citecue_seo_head_schedule_budget`.

= 1.0.3 =
* No functional change. Annotates the DONOTCACHEPAGE definitions so code-quality tooling stops reporting a naming-convention violation the constant cannot avoid — page caches look for that exact name.

= 1.0.2 =
* Translations no longer depend on the plugin loading them by hand; WordPress.org supplies them for the plugin slug.
* The requested URL is sanitized on the way to CiteCue in a way that preserves percent-encoding, so pages with accented or non-Latin characters in the address are served and cached under the address they actually have.

= 1.0.1 =
* First release in the WordPress.org plugin directory.
* An install that has not been connected to CiteCue now makes no outbound requests of any kind: the daily crawler-registry refresh waits for a connection.
* The plugin folder and text domain are now citecue-ai-auto-fix, matching the WordPress.org slug, so translations from translate.wordpress.org load. Settings and the connection are unaffected.
* A second copy of the plugin installed in another folder stands down with an admin notice instead of taking the site down.
* readme.txt now documents every request exchanged with CiteCue, and links the terms and privacy policy.

= 1.0.0 =
* Initial release: AI-crawler delivery middleware (CiteCue delivery API v2), llms.txt serving, signed content-ingest endpoint, daily crawler-registry refresh, admin settings screen.
* WooCommerce support: store-page exclusions for the middleware; product create/enrich through the ingest endpoint.
* Hardening: single-use ingest signatures (replay rejection), per-minute delivery lookup budget, CiteCue-compatible cache-key URL normalization, cache eviction on delivery misses, and crawler-registry downgrade rejection with the bundled token floor.
* One-click connect: a pairing handshake sets up the site without copying an API key in or a signing secret out, with a built-in "Verify installation" check. Connecting with an API key remains available as a fallback.
