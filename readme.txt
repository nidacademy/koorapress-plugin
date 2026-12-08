=== KooraPress Plugin ===
Contributors: nidacademy
Tags: football, soccer, rss, ai, autoblog
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turns football RSS feeds into original, Rank Math-optimized news articles with AI, branded featured images and safe source linking.

== Description ==

KooraPress Plugin watches football RSS feeds, groups reports about the same story, and writes one original article per story with AI through OpenRouter.

Developed by [Nid Academy](https://www.nidacademy.org).

**Features**

* RSS feed manager with priorities, include/exclude filters and live-blog / non-football filtering
* Story grouping across sources, ranking by freshness, source count and boost keywords
* Articles written from the full source text, with fact-only rules and an anti-copying check
* Any OpenRouter model, with a model browser showing prices
* Rank Math: SEO title, meta description, focus keyword, slug, primary category, keyword density, power words and an automatic repair pass; built-in Rank Math checklist on the dashboard
* Branded featured images generated on your server (no image API), from your own backgrounds
* Internal links to related posts and section pages; external links to the sources with nofollow, new-tab and blocked-domain controls
* Publish, draft or schedule modes, daily limits, active hours and a monthly AI budget cap
* Activity log and a one-click reset

== Installation ==

1. Upload the `koora-autowriter` folder to `/wp-content/plugins/`, or upload the ZIP under Plugins → Add New.
2. Activate the plugin.
3. Go to KooraPress Plugin → Settings, add your OpenRouter API key and choose a model.
4. Review the feeds under KooraPress Plugin → Feeds, then turn automation on from the dashboard.

== Frequently Asked Questions ==

= Does it cost anything to run? =

The plugin is free. AI writing is billed by OpenRouter per article, depending on the model you choose. Featured images are generated on your server at no cost.

= Does it copy images from the RSS feeds? =

No. News photos in feeds are usually licensed from agencies, so the plugin creates its own branded image from backgrounds you provide.

= Who develops this plugin? =

KooraPress Plugin is developed by Nid Academy: https://www.nidacademy.org

== Screenshots ==

1. Dashboard: articles today, AI spend, the ranked story queue and articles being written in the background.
2. Generate: write one article from a keyword in five steps, with facts from your feeds and a news search, your own notes, or none.
3. Automation: feeds and bulk keywords each run on their own switch, with their own models, article settings, links and publishing.
4. Settings: OpenRouter key, monthly budget, default models and image providers with automatic failover.
5. Example featured image, generated on your server from your own backgrounds.

== External services ==

This plugin connects to these services:

* **OpenRouter** (https://openrouter.ai): article text and the model list. The source text of the selected news reports, your prompt settings and your API key are sent when an article is written. OpenRouter terms: https://openrouter.ai/terms, privacy: https://openrouter.ai/privacy
* **The RSS feeds you add** (default: BBC Sport, The Guardian, ESPN, Sky Sports, 90min): feeds and the linked article pages are downloaded to read the story.
* **Image providers you turn on** (Pollinations.ai, Pexels, Cloudflare Workers AI, Google Gemini, fal.ai, Replicate, Runware, kie.ai, ModelScope): the image prompt or search words and your key for that provider are sent when an image is made. Only Pollinations.ai is on by default.
* **Bing News** (https://www.bing.com/news): the keyword is searched when you use Generate with "Latest news".
* **GitHub** (https://github.com/nidacademy/koorapress-plugin): checks for new releases for automatic updates. No site data is sent.

== Credits ==

The writing method in the default prompts is adapted from claude-blog by Daniel Agrici (MIT, https://github.com/AgriciDaniel/claude-blog) and the FLOW prompt library (CC BY 4.0, https://github.com/AgriciDaniel/flow), rewritten for football news.

== Changelog ==

= 1.4.5 =
* With After writing set to Schedule and posting times on the Schedule page, each posting time gets one article, written about 45 minutes before it. The Automation screen shows articles per day and the times from the schedule.

= 1.4.4 =
* Schedule → Publishing health notices a server cron job by itself: it shows "Working" with the last run, or step-by-step setup (Hostinger and cPanel) with the command and a Copy button.

= 1.4.3 =
* A plain status line under the header on every screen: "Automatic writing is ON" (or OFF), and for each automation how many articles are written today, its hours, what happens to the articles and when the next one comes.
* The automations are now called News feeds and Keyword list (were Fetch feeds and Bulk keywords).

= 1.4.2 =
* The Arabic voice "beIN SPORTS news desk" is renamed "Sport News" (same prompt).
* Header: each automation is an on/off switch that shows its state, instead of a status pill and a Turn on / Pause button.
* Generation panel: a progress bar with the article's stages and what is happening now.
* Articles shorter than their size's minimum (thin sources) are saved as drafts instead of failing.
* Model switcher: free and paid models are picked from a "Load models" list instead of typed.

= 1.4.1 =
* Repeated paragraphs are removed: the length pass no longer pads articles by pasting their own text again.

= 1.4.0 =
* New Arabic voice: beIN SPORTS news desk, picked per article on Generate and per automation; editable on the Prompts screen.

= 1.3.1 =
* Articles continue over several background requests (the host stops a request after about two minutes), so slow free models no longer lose the whole article.
* Free models: 90 seconds per reply; no second full rewrite just to add length.
* A stopped job is reported within minutes instead of 20.

= 1.3.0 =
* Model switcher (Settings): when a text or image model fails, the next one is tried by itself. Free models, paid models from your list (with a price limit), or free first then paid.
* Fix: an empty reply that was cut off (a model that spent its budget thinking) is now retried with more room instead of failing at once.

= 1.2.3 =
* Menu and screens are named KooraPress Plugin.

= 1.2.2 =
* Updates now come from the renamed GitHub repository nidacademy/koorapress-plugin.

= 1.2.1 =
* Renamed to KooraPress Plugin (formerly Koora AutoWriter). Folder, settings and updates are unchanged.

= 1.2.0 =
* Generate screen (one article from a keyword), Automation screen (schedule and feeds), global Settings, nine image providers with automatic failover, AI images in articles.

= 1.1.0 =
* Arabic articles, Arabic SEO checks and power words, Arabic featured images, and links to league, team and section pages.

= 1.0.0 =
* First public release on GitHub, with automatic updates from GitHub releases.

= 0.8.1 =
* Developer information, plugin details popup with screenshots.
* Live-blog filter now catches "live updates" style titles.

= 0.8.0 =
* Reset button to restore the plugin to a fresh install.

= 0.7.0 =
* Rank Math power words from Rank Math's own list, automatic SEO repair pass, "Fix with AI" button.

= 0.6.0 =
* Rank Math optimization: keyword rules, slug length, image alt, primary category, dashboard checklist.

= 0.5.0 =
* Redesigned admin screens.

= 0.4.0 =
* Branded featured images and external link controls.

= 0.1.0 =
* First release.
