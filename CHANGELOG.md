# Changelog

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
