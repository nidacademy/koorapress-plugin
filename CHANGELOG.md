# Changelog

## 1.4.5

- **Posting times decide.** When an automation's After writing is **Schedule** and it has posting times on the Schedule page, the times now decide everything: one article for each posting time, written about 45 minutes before it, so articles go out fresh and nothing piles up. Articles per day and Write between are not used then; the Automation screen shows the number of articles a day and the posting times from your schedule instead ("Every day: 12:10, 12:30"), with a link to change them. Each time gets one try: if its article can't be written, that time is skipped. An article that finishes a little after its time goes out right away. Draft and Publish, or Schedule without posting times, work as before.

## 1.4.4

- **Server cron job, explained.** Schedule → Publishing health now notices a server cron job by itself (a call to wp-cron.php that WordPress did not start) and shows **Working** with its last run, and the WP-Cron row turns green. Until then, it shows the steps: open your hosting panel's Cron Jobs page (Hostinger or cPanel), choose Custom, paste the command (with a **Copy** button), set Minute to every 5 minutes, Save. If the job stops, the row says **Stopped** with its last run.

## 1.4.3

- **Clear automation status.** Every screen now has a line under the header that says **Automatic writing is ON** (green) or **OFF**, and for each automation, in plain words: how many articles it has written today out of its daily number, its hours, whether its articles are saved as drafts, scheduled or published, and when the next one comes ("Next article today at 14:30"). When nothing is on, it says articles are only written from Generate.
- **Clearer names.** The two automations are now called **News feeds** and **Keyword list** (were Fetch feeds and Bulk keywords), in the header switches, notices and the schedule. Settings are unchanged.

## 1.4.2

- **The Arabic voice "beIN SPORTS news desk" is now called "Sport News"** on Generate, Automation and the Prompts screen. Only the name changed: articles that use it, and the prompt itself, are the same.
- **Automation switches in the header.** "Fetch feeds: Off" with a Turn on / Pause button is now one switch per automation that shows its state (green track and **On**, or grey and **Off**); clicking it turns the automation on or off. On phones they sit one per row.
- **Generate starts fresh after sending.** The wizard used to reopen on "Review & generate" with an empty form (the Keyword row showed its help text). It now goes back to step 1 and the new article is highlighted in the Generation panel. Empty answers show "—" in the review.
- **Generation panel: progress bar.** A job being written shows its stages (Sources, Writing, Polishing, Saving, Images) as a bar: finished stages filled, the current one moving, and what is happening now under it ("Writing with another model (2 of 4): …", "Continuing in a new request"), with the time since it was queued. A failed job shows the stage where it stopped, in red.
- **Short news is saved, not thrown away.** "Article too short" stopped every article under 90% of its size's minimum (585 words for Medium), even when the sources simply had no more facts and the prompt forbids padding, so the cost was spent and nothing was saved. Such an article is now saved, always as a draft, with a note in Logs. Only a reply under 200 words still fails.
- **Model switcher: model pickers.** "Free models to try first" and "Paid models" are no longer text boxes. Each shows the chosen models in order (move up, move down, remove) with their names and prices, and a **Load models** button opens a searchable list of OpenRouter's free or paid models where you tick the ones you want. Paid models above the price limit, and chosen models no longer on OpenRouter, are flagged.

## 1.4.1

- **No more repeated paragraphs.** The length pass asked the model to make a short article longer, and small models did it by pasting their own paragraphs again (one test article repeated 10 paragraphs under a new heading). Paragraphs that repeat earlier text are now removed from the reply before its length is counted, the length prompt forbids repeating or retelling, and every article is checked once more for repeats before it is saved. A heading left empty is removed too. An article that only reaches its minimum length by repeating itself now fails as too short instead of being saved padded.

## 1.4.0

- **Arabic voice: beIN SPORTS news desk**, picked per article (Generate → Article → Arabic voice) and per automation (Fetch feeds and Bulk keywords → Article → Arabic voice). An Arabic wire-service voice modelled on beIN SPORTS Arabic: a one-sentence lead with who, what, competition, score and day; short paragraphs that open with «و» and a past-tense verb; people introduced with nationality, position and full name, then varied descriptors; goals in order with minutes; the table line and the round's other results; long direct quotes with «قال / أضاف / تابع / ختم»; double month names (كانون الأول/ديسمبر). Edit it on the Prompts screen ("Arabic voice: beIN SPORTS news desk"). The facts, Rank Math, link and length rules still apply.

## 1.3.1

- **Articles continue over several background requests.** This host stops a background request after about 120 seconds, which lost whole articles written with slow free models. Each request now works for at most 100 seconds; the article saves its progress (sources found, text written, post saved) and the next request carries on from there. A request stopped by the server anyway continues from the last saved step, and the model it was waiting on is paused. At most 6 requests per article.
- The switcher remembers the models earlier requests of the same article tried, so it never repeats one and "Free models first, then paid" still reaches the paid models. When every model is paused, the one paused longest ago is tried first.
- One job per request; the worker starts the next request itself, without waiting for WP-Cron's one-minute lock.
- **Free models:** 90 seconds per reply at most. When a model runs out of time, the next request starts with the next model.
- With a free model, an article that is already long enough is not rewritten a second time to make it longer; only the SEO title is fixed, with a short request. An article too short to pass is still lengthened.
- The copied-paragraph rewrite is skipped when there is no time left, with a log entry to check the article.
- A job whose worker stopped without a trace is reported as failed after 4 minutes of silence (was 20 minutes), and the queue moves on.

## 1.3.0

- **Model switcher** (Settings → Model switcher). Text: Off, Free models, Paid models, or Free models first, then paid. The chosen model is tried first; when it fails (an error, an empty or cut-off reply, or unreadable JSON after its retry), the next model is tried, up to "Models per article". Free models are OpenRouter's current free list (models that can answer in JSON first), after any you pin; paid models come from your own ordered list, skipping any above the price limit (per 1M output tokens) or no longer on OpenRouter. A failed model is paused for a while. Free models are asked to think less so they leave room for the answer. Routers (`openrouter/free`, `openrouter/auto`) are replaced by real model IDs while switching. The length and rewrite passes use the model that wrote the article.
- Images: the same four modes. Only free (Pollinations, Pexels, Cloudflare, ModelScope) or only paid providers are used, and every model of a provider is tried before the next provider.
- Fix: an empty reply that was cut off (a reasoning model that spent its whole budget thinking) was reported as an error at once; it is now retried with twice the room and less thinking.

## 1.2.3

- The admin menu, screen titles and messages say KooraPress Plugin instead of AutoWriter.

## 1.2.2

- The GitHub repository is now `nidacademy/koorapress-plugin`; updates come from there. The README recommends the KooraPress Theme.

## 1.2.1

- The plugin is now named **KooraPress Plugin** (formerly Koora AutoWriter). Folder, slug, settings and updates are unchanged.

## 1.2.0

- A reply that is cut off or unreadable is retried once with more room (and less thinking for reasoning models); if it still fails, the message says what to change. Failed articles show their cost.
- Takeaways and FAQ labels follow the article language.
- **My links** (Settings → Link rules): your own external links with topic words in Arabic and English, an optional anchor and a link type (followed, nofollow, sponsored). When a story mentions a topic, its link is offered to the AI and placed once on a natural mention.
- New **Prompts** screen: every instruction the AI receives (writing style, English and Arabic avoid lists, Arabic rules, outline, repair, and one structure per article type) can be edited and reset to the default.
- Better writing prompts, adapted from claude-blog (MIT) and the FLOW prompts (CC BY 4.0): claim fidelity (no "in talks" becoming "agreed"), purpose-first sections, one idea per paragraph, no em dashes, and avoid lists for generic wording and repetitive patterns in English and Arabic.
- New article types: Comparison (X vs Y), Guide / how-to, FAQ page and Opinion. Preview, analysis, profile, explainer, comparison, guide and opinion get a key takeaways box; several get an FAQ when readers would ask more.
- Outline first: Long and Very long articles are planned (angle, sections, facts per section) before they are written.
- Step-by-step setup: Generate, Fetch feeds and Bulk keywords now go one step at a time (source, AI models, article, links, publishing) with Back / Next and a review page before saving or generating.

- Copied-text safety net: when an article reuses too much source wording, the copied paragraphs are rewritten automatically instead of the article being rejected. Stronger rule when sources are in the article language.
- Clear message when a model returns an empty reply.
- New **Schedule** screen: one card per automation with day columns (each day can be switched on or off), posting times added with an hour/minute/AM-PM picker and removed with one click, Clear all, and Turn on/off. Saving moves already scheduled posts to the new times. Also lists upcoming posts (Publish now / Move / Unschedule) and publishing health with automatic catch-up of missed posts.
- Two independent automations, **Fetch feeds** and **Bulk keywords**, each with its own on/off, articles per day, active hours, publishing, article, model, image and link settings. Bulk keywords: upload a list by pasting or a .txt/.csv file; each keyword becomes one article.
- Simpler "Add a feed" form (name, URL, priority).
- Delete button on each Generation entry and a "Clear finished" button (posts are kept).

- New **Generate** screen: write one article from a keyword, with language, article type (news, match report, preview, analysis, transfer, profile, list, explainer), size, category, facts source (latest news, your notes or none), images, internal and external links, text model and image provider.
- New **Automation** screen: schedule, publishing, article length and images, model overrides, links and story selection. RSS feeds keep their own screen, listed before Settings.
- **Settings** now holds only global settings: OpenRouter, default text and image models, writing defaults, link rules, and image providers.
- Image providers: Pollinations.ai, Pexels, Cloudflare Workers AI, Google Gemini, fal.ai, Replicate, Runware, kie.ai and ModelScope, each with a key, a default model and a Test button.
- Image failover: providers are tried in your order; a failed one is paused for a while and the next one is used. Retries, wait time, pause time and the final fallback are configurable.
- Featured image modes (branded, AI or stock photo, photo behind the branded headline, none) and AI images inside the article.
- Reset keeps the image provider keys when "Keep my API keys" is ticked.

## 1.1.0

- Arabic articles: new "Article language" setting (follows the site language by default). The AI writes in Modern Standard Arabic from English feeds, with Western digits and the site's own spelling of names (glossary).
- Arabic SEO: word counts, keyword checks and slugs work with Arabic text; Arabic power words added to Rank Math's list.
- Arabic featured images: IBM Plex Sans Arabic font, joined letters and a right-to-left layout.
- Internal links to league and team pages (Koora Dash / Kora Arabs themes) and to the standings, fixtures, leagues and news pages, in English or Arabic slugs.

## 1.0.0

- First public release on GitHub.
- Updates from GitHub releases (Dashboard → Updates).

## 0.8.1

- Developer information, plugin details popup with screenshots.
- Live-blog filter now catches "live updates" style titles.

## 0.8.0

- Reset button to restore the plugin to a fresh install.

## 0.7.0

- Rank Math power words from Rank Math's own list, automatic SEO repair pass, "Fix with AI" button.

## 0.6.0

- Rank Math optimization: keyword rules, slug length, image alt, primary category, dashboard checklist.

## 0.5.0

- Redesigned admin screens.

## 0.4.0

- Branded featured images and external link controls.

## 0.1.0

- First release.
