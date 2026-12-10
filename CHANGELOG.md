# Changelog

## 1.1.29

- Automation → News feeds: Up next moved under "Automation activated".

## 1.1.28

- Automation: while an automation is on, its step tabs, its first step's fields and the Back / Save / Next bar are hidden; only "Automation activated" shows. A "Change settings" button on it shows the steps again.

## 1.1.27

- Automation: while an automation is on, the header of its first step (Feeds or Keywords) only says "Automation activated". The step tab keeps its name.

## 1.1.26

- Up next: tidier Dashboard version (time, dot and story no longer overlap) and drawer fields.

## 1.1.25

- **Up next is a timeline**: one row per coming posting time (write time, publish time), each with its story and its own **Keep**, **Swap**, **Edit** and **Skip**; **Write now** on the next one. Swap (any feed title) and Edit (type, model, images, category for that article only) open in a side drawer. Chips show what is kept and what was changed.
- Choices are kept per article, in order: when an article is written, the next one's choices move up. A story kept for a later article is not taken by an earlier one; keeping a story again moves it.

## 1.1.24

- **Up next** (Automation → News feeds, and on the Dashboard while the automation is on): the article the automation writes next, when it is written and when it is published, and the stories after it. Before it is written you can:
  - **Keep this story** (otherwise the top story at writing time is used) or **Skip** it;
  - **Pick another story** from the feed titles of the last 7 days (reports about the same news are added to it);
  - **Change this article**: article type, text model, featured image, images inside and category for this one article only;
  - **Write now**: it takes the next posting time, so the automation does not write another one for it.
- The choices are used once and then cleared. A kept story that was written or queued meanwhile is dropped (logged) and the top story is used.

## 1.1.23

- Fix: a provider connected in Settings → Text AI (for example Groq) showed "No models found" in the Default model and Model switcher pickers until the page was reloaded. The pickers kept the model list loaded before the key was added; connecting or removing a key now makes them load it again.

## 1.1.22

- **Groq** is a new text provider (Settings → Text AI): an API key from console.groq.com/keys, models from its list (default openai/gpt-oss-120b; also llama-3.3-70b-versatile, qwen/qwen3.8-27b, openai/gpt-oss-20b). It uses Groq's OpenAI-compatible endpoint `api.groq.com/openai/v1` with JSON mode and reasoning effort. Counted as $0 (free tier) unless a price is typed in its row.
- When the free tier's tokens-per-minute limit refuses a request ("Limit 8000, Requested …"), the request is sent again asking for fewer output tokens.

## 1.1.21

- **Pollinations without the logo**: with an API key (sk_…, from enter.pollinations.ai) images now come from the current API, `gen.pollinations.ai/image/…`, with the key as a Bearer header. The old address (`image.pollinations.ai/prompt/…`) did not know these keys, so every image was anonymous and carried the pollinations.ai logo. Without a key the old free address is still used. Models: flux (default), zimage, klein, flux.1.1-pro; the old turbo and kontext names fall back to flux. The help text no longer points to the closed auth.pollinations.ai.

## 1.1.20

- **Better AI image prompts**: a new "Image prompts" entry on the Prompts screen (editable) tells the AI to picture what the story is about (a draw ceremony for a draw, women players for women's football, a signing table for a transfer…) with subject, setting, light and camera, and no generic empty-stadium shots. It was a one-line hidden instruction listing stadium, pitch, fans and ball.
- **The prompts used are kept**: saved on each post (`_kaw_image_prompts`) and written to Logs, marked when a general backup prompt had to be used.

## 1.1.19

- **Stop an article while it is being written**: the Generation list has a Stop button on queued and running articles. A running one stops at its next step or when the AI reply already on its way comes back (it is not saved), and is never put back in the queue. Stopped articles show "Stopped".

## 1.1.18

- Generate → Review: "Feed title" shows only the chosen title and its source (it listed every loaded title), and "Text model" shows the chosen model or "Default model: …" instead of "—" (Generate and Automation).

## 1.1.17

- Generate → Feed: titles dated in the future (a feed's wrong date) are left out, and up to 500 titles from the last 7 days are listed.

## 1.1.16

- **Generate → Topic has two options**: **Keyword** (keyword and language only; facts always come from your feeds + a news search) and **Feed** ("Get titles from feeds" lists the reports fetched in the last 7 days, newest first, with a search box; the article is written from the chosen report and the AI picks the focus keyword). "My notes" and "No sources" are no longer offered on Generate.

## 1.1.15

- Settings → Text AI: the Default model box is under the provider tiles.

## 1.1.14

- **Default model instead of a writing provider**: Settings → Text AI has a "Default model" field at the top: pick any connected provider, then one of its models (setting `text_default`). The "Writes" pill, "Use for writing" buttons and the model boxes on the provider tiles are gone; tiles only connect, test and manage the key. Until a default is chosen, the provider that wrote before keeps writing.
- **Generate and Automation pick a model the same way**: provider first, then any of its models; empty = the default model.

## 1.1.13

- **A model's last error is shown where you choose models**: on its Text AI tile, in the Generate / Automation Text model list ("— ⚠ High demand, 12 mins ago") and on Model switcher rows and lists. Kinds: High demand, Rate limited, Timed out, Key refused, Model not found, Bad reply. Shown for 6 hours; cleared as soon as the model works again (option `kaw_model_status`).
- **Busy and rate-limit errors are retried**: the same model is asked again twice, 5 seconds apart, before the next model is tried.
- **A failed model is paused for 5 minutes** (was 60), and a model you pick yourself in Generate or an automation is always tried first, even while paused.

## 1.1.12

- Settings: Default image provider moved under Model switcher; nothing else moved.

## 1.1.11

- Settings: Link rules moved under Image failover (right column); nothing else moved.

## 1.1.10

- Removed four settings; they work with fixed values now. **Models per article** is gone: the whole backup list is tried, top to bottom. **Pause a failed model** is fixed at 60 minutes, **Wait for an image** at 90 seconds and **Pause a failed provider** at 15 minutes.

## 1.1.9

- **New Model switcher.** One ordered list, "If the default model fails, try": Add models → pick a provider (only connected ones) → tick one or more of its models (free or paid, as that provider offers them). Each row shows the provider and price; move up / down / remove. Empty list = only the default model is tried. The free / paid modes and the automatic "every free OpenRouter model" are gone.
- **Text AI: one writer.** The writing-order chips are gone: one provider writes (the "Writes" tile); click "Use for writing" on another connected tile to switch. Its model is the default model.
- Order for every article: the model picked in Generate or the automation (if any), the default model, then the backup list. Models per article caps the total (the default model counts as one); models of a provider without a key are skipped; a model that failed recently goes last.
- Old settings are moved over: the switcher's free and paid lists become the backup list (empty when the switcher was off).

## 1.1.8

- Removed the model switcher's **Paid price limit**: paid models are used as you list them (each one's price shows when you pick it).

## 1.1.7

- **Model switcher loads connected providers.** "Load models" now lists OpenRouter's models and every connected Text AI provider's models (with a provider filter). The free list adds Gemini and Cloudflare (their free allowance); the paid list adds all of them, with their prices.
- The switcher uses those models too: a provider without its key is skipped, and they still take over when OpenRouter is not connected.

## 1.1.6

- **Smaller cards and text** on Settings, Generate and Automation: tighter cards and spacing, 38px boxes and buttons, 13.5px labels, smaller Text AI tiles and chips.

## 1.1.5

- **Generate and Automation get the card look** of Settings: every field in its own rounded card with the label on top, larger rounded boxes, and story filters in a card of their own.

## 1.1.4

- **New Settings look.** Every setting is its own rounded card with the label on top and larger, rounded boxes, on a soft grey panel. Image provider rows are cards too.
- **Provider logos** beside the image provider choice (Settings, Generate, Automation) and in the Image providers list. Pexels, Replicate and ModelScope logos come from Simple Icons (CC0); providers without one show their first letter.

## 1.1.3

- **Text model in Generate and the automations lists every connected provider.** Pick "Default" (your writing order from Settings → Text AI, shown by name), one provider with its model and logo, or "Other OpenRouter model…" to type or browse one.
- A provider picked there writes first, even when it is not in the writing order (it only needs a key). Backups from the writing order still take over when it fails.

## 1.1.2

- **New Text AI design.** Each provider is a tile with its real logo. Connect checks the key with a free request and saves it straight away. Connected tiles show a model list loaded from the provider, Test and Manage key.
- **Writing order.** A row of chips above the tiles shows who writes and who takes over when it fails. Drag the chips, or use the arrows, to change the order; "Add backup" adds a connected provider.
- Logos from Simple Icons (CC0). They are trademarks of their owners and only name each provider.

## 1.1.1

- **Simpler Text AI settings.** One plain row per provider: its key, its model and a Test button. Below them, "Write with" picks the provider that writes, and "If it fails, try" picks up to two backups. The folding cards, arrows and price boxes are gone.
- **No more limits on writing.** Temperature, Max output tokens and the monthly budget were removed. Each model uses its own defaults and its own maximum reply length, so articles are never cut off by a setting, and writing never pauses for a budget. Spending is still recorded and shown.

## 1.1.0

- **More text AI providers.** Settings → Text AI (was "Text AI · OpenRouter") now has six providers: OpenRouter, Anthropic (Claude), Google Gemini, OpenAI, DeepSeek and Cloudflare Workers AI. Each has an on/off switch, its key, a model (with a Load button that lists the provider's models), a "Get a key" link and a Test button.
- **Fallback order.** Providers are tried from top to bottom: when one fails, the next one writes the article. Use the arrows to change the order. OpenRouter's model switcher still works inside the OpenRouter slot.
- **Shared keys.** Gemini and Cloudflare use the key (and account ID) already saved under Image providers when their own boxes are empty, and the other way round.
- **Budget counts every provider.** OpenRouter reports its cost; for the others the plugin uses Anthropic's published prices or the same model's price on OpenRouter, or the price you type in the provider's row. Cloudflare counts as free unless you type a price.
- **Claude thinking level.** The Anthropic row has a Thinking setting (low, medium, high).
- Your current OpenRouter key and model carry over unchanged; the new providers start switched off.

## 1.0.1

- **Max output tokens now defaults to 24000** (was 10000). The model's thinking counts against this limit and Arabic needs more tokens per word, so at 10000 articles from reasoning models such as Claude Sonnet were cut off and the plugin fell back to slower models. Sites that already saved 10000 keep it: raise it in Settings.

## 1.0.0

First public release.

- **News feeds automation:** reads your RSS feeds, picks the top story and writes an original Arabic or English article with AI (any OpenRouter model).
- **Keyword list automation:** one article for each keyword you upload, with facts from the latest news or from general knowledge.
- **Generate:** write one article on demand, step by step.
- **Posting times:** a weekly schedule; each article is written about 45 minutes before its time, and missed posts are published by the catch-up.
- **Rank Math ready:** focus keyword, headings, internal and source links, FAQ.
- **Images:** nine image providers with failover, plus a branded featured image made on your server.
- **Model switcher:** free models first, then paid, with a monthly budget.
- **Clear status:** an ON/OFF line on every screen, and a check that your server cron job is working.
