=== KooraPress Plugin ===
Contributors: nidacademy
Tags: football, soccer, rss, ai, autoblog
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.29
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turns football RSS feeds into original, Rank Math-optimized news articles with AI, branded featured images and safe source linking.

== Description ==

KooraPress Plugin watches football RSS feeds, groups reports about the same story, and writes one original article per story with AI through OpenRouter, Anthropic, Google Gemini, OpenAI, DeepSeek or Cloudflare Workers AI.

Developed by [Nid Academy](https://www.nidacademy.org).

**Features**

* RSS feed manager with priorities, include/exclude filters and live-blog / non-football filtering
* Story grouping across sources, ranking by freshness, source count and boost keywords
* Articles written from the full source text, with fact-only rules and an anti-copying check
* Any OpenRouter model, with a model browser showing prices, or a direct key for Anthropic, Google Gemini, OpenAI, DeepSeek or Cloudflare Workers AI, tried in the order you choose
* Rank Math: SEO title, meta description, focus keyword, slug, primary category, keyword density, power words and an automatic repair pass; built-in Rank Math checklist on the dashboard
* Branded featured images generated on your server (no image API), from your own backgrounds
* Internal links to related posts and section pages; external links to the sources with nofollow, new-tab and blocked-domain controls
* Publish, draft or schedule modes, daily limits and active hours
* Activity log and a one-click reset

== Installation ==

1. Upload the `koora-autowriter` folder to `/wp-content/plugins/`, or upload the ZIP under Plugins → Add New.
2. Activate the plugin.
3. Go to KooraPress Plugin → Settings, add a key under Text AI (OpenRouter or another provider) and choose a model.
4. Review the feeds under KooraPress Plugin → Feeds, then turn automation on from the dashboard.

== Frequently Asked Questions ==

= Does it cost anything to run? =

The plugin is free. AI writing is billed by your AI provider per article, depending on the model you choose. Featured images are generated on your server at no cost.

= Does it copy images from the RSS feeds? =

No. News photos in feeds are usually licensed from agencies, so the plugin creates its own branded image from backgrounds you provide.

= Who develops this plugin? =

KooraPress Plugin is developed by Nid Academy: https://www.nidacademy.org

== Screenshots ==

1. Dashboard: articles today, AI spend, the ranked story queue and articles being written in the background.
2. Generate: write one article from a keyword in five steps, with facts from your feeds and a news search, your own notes, or none.
3. Automation: feeds and bulk keywords each run on their own switch, with their own models, article settings, links and publishing.
4. Settings: Text AI providers, default models and image providers with automatic failover.
5. Example featured image, generated on your server from your own backgrounds.

== External services ==

This plugin connects to these services:

* **OpenRouter** (https://openrouter.ai): article text and the model list. The source text of the selected news reports, your prompt settings and your API key are sent when an article is written. OpenRouter terms: https://openrouter.ai/terms, privacy: https://openrouter.ai/privacy
* **Anthropic** (https://www.anthropic.com), **Google Gemini** (https://ai.google.dev), **OpenAI** (https://openai.com), **DeepSeek** (https://www.deepseek.com), **Cloudflare Workers AI** (https://developers.cloudflare.com/workers-ai/) and **Groq** (https://groq.com): only when you switch one on under Text AI. The same data as for OpenRouter (the news reports, your prompt settings and that provider's key) is sent to that provider when it writes an article, tests its key or lists its models. Terms: https://www.anthropic.com/legal/commercial-terms, https://ai.google.dev/gemini-api/terms, https://openai.com/policies/terms-of-use, https://platform.deepseek.com/downloads/DeepSeek%20Open%20Platform%20Terms%20of%20Service.html, https://www.cloudflare.com/terms/, https://groq.com/terms-of-use/
* **The RSS feeds you add** (default: BBC Sport, The Guardian, ESPN, Sky Sports, 90min): feeds and the linked article pages are downloaded to read the story.
* **Image providers you turn on** (Pollinations.ai, Pexels, Cloudflare Workers AI, Google Gemini, fal.ai, Replicate, Runware, kie.ai, ModelScope): the image prompt or search words and your key for that provider are sent when an image is made. Only Pollinations.ai is on by default.
* **Bing News** (https://www.bing.com/news): the keyword is searched when you use Generate with "Latest news".
* **GitHub** (https://github.com/nidacademy/koorapress-plugin): checks for new releases for automatic updates. No site data is sent.

== Credits ==

The writing method in the default prompts is adapted from claude-blog by Daniel Agrici (MIT, https://github.com/AgriciDaniel/claude-blog) and the FLOW prompt library (CC BY 4.0, https://github.com/AgriciDaniel/flow), rewritten for football news.

== Changelog ==

= 1.1.29 =
* Up next shown under "Automation activated".

= 1.1.28 =
* Automation: only "Automation activated" shows while it is on.

= 1.1.27 =
* Automation: "Automation activated" header while it is on.

= 1.1.26 =
* Up next: layout fixes.

= 1.1.25 =
* Up next: a timeline of the coming articles, each with Keep, Swap, Edit and Skip.

= 1.1.24 =
* Up next: see and change the News feeds automation's next article before it is written.

= 1.1.23 =
* Fix: newly connected providers show their models without reloading the page.

= 1.1.22 =
* New text provider: Groq.

= 1.1.21 =
* Pollinations: uses gen.pollinations.ai with your API key, so images have no logo.

= 1.1.20 =
* Editable, story-specific AI image prompts (Prompts → Image prompts); the prompts used are logged and saved on the post.

= 1.1.19 =
* Generation: Stop button for articles being written.

= 1.1.18 =
* Generate → Review shows only the chosen feed title, and the text model.

= 1.1.17 =
* Generate → Feed: leaves out wrongly future-dated titles; lists up to 500.

= 1.1.16 =
* Generate: write from a Keyword or from a title picked from your RSS feeds.

= 1.1.15 =
* Settings → Text AI: Default model moved under the provider tiles.

= 1.1.14 =
* Settings → Text AI: choose a default model from any connected provider (replaces the writing provider and tile model boxes).
* Generate and Automation pick the text model by provider, then model.

= 1.1.13 =
* A model's last error (High demand, Rate limited, ...) is shown where you choose models.
* Busy models are retried twice before switching; a failed model is paused 5 minutes (was 60); a model you pick is always tried first.

= 1.1.12 =
* Settings: Default image provider moved under Model switcher.

= 1.1.11 =
* Settings: Link rules moved under Image failover.

= 1.1.10 =
* Simpler settings: no Models per article cap (the whole backup list is tried); model and image pauses and the image wait are fixed.

= 1.1.9 =
* New Model switcher: one ordered list of backup models, added by provider then model.
* Text AI: one provider writes ("Use for writing"); the writing-order chips are gone.

= 1.1.8 =
* Removed the Paid price limit setting: the switcher uses the paid models you list.

= 1.1.7 =
* Model switcher lists and uses the models of every connected Text AI provider, not only OpenRouter.

= 1.1.6 =
* Smaller cards, boxes and text on Settings, Generate and Automation.

= 1.1.5 =
* Generate and Automation use the same card look as Settings.

= 1.1.4 =
* New Settings look: each setting in its own rounded card, label on top, larger rounded boxes; provider logos beside the image provider choice and in the Image providers list.

= 1.1.3 =
* Generate and the automations can pick any connected Text AI provider (with its logo), the default writing order, or another OpenRouter model.

= 1.1.2 =
* New Text AI design: a tile per provider with its logo, one-click Connect (the key is checked for free first), and a drag-and-drop writing order.

= 1.1.1 =
* Simpler Text AI settings: one row per provider (key, model, Test), then "Write with" and "If it fails, try".
* Temperature, Max output tokens and the monthly budget were removed: models use their own defaults and maximum, and writing never pauses for a budget.

= 1.1.0 =
* More text AI providers in Settings → Text AI: OpenRouter, Anthropic (Claude), Google Gemini, OpenAI, DeepSeek and Cloudflare Workers AI, each with a switch, key, model list, key link and Test button.
* Providers are tried in the order you set; when one fails, the next one writes the article.
* Gemini and Cloudflare share their keys with the image providers of the same name.
* The monthly budget counts every provider (built-in prices, OpenRouter's price list, or a price you type).
* Your OpenRouter key and model carry over unchanged.

= 1.0.1 =
* Max output tokens now defaults to 24000 (was 10000). The model's thinking counts against this limit and Arabic needs more tokens per word, so at 10000 articles from reasoning models such as Claude Sonnet were cut off and the plugin fell back to slower models. Sites that already saved 10000 keep it: raise it in Settings.

= 1.0.0 =
* First public release.
* News feeds automation: reads your RSS feeds, picks the top story and writes an original Arabic or English article with AI (any OpenRouter model).
* Keyword list automation: one article for each keyword you upload, with facts from the latest news or from general knowledge.
* Generate: write one article on demand, step by step.
* Posting times: a weekly schedule; each article is written about 45 minutes before its time, and missed posts are published by the catch-up.
* Rank Math ready: focus keyword, headings, internal and source links, FAQ.
* Images: nine image providers with failover, plus a branded featured image made on your server.
* Model switcher: free models first, then paid, with a monthly budget.
* Clear status: an ON/OFF line on every screen, and a check that your server cron job is working.
