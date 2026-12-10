# Changelog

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
