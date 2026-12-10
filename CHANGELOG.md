# Changelog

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
