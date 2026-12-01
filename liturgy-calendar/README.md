# 典礼暦 — standalone liturgical calendar

A month calendar of the Catholic liturgical year (祭日・主日・祝日・記念日…) with a day detail
pop-up and keyword search. Plain PHP — no WordPress, database or build step.

Data: カトリック中央協議会「こよみ」 public Google Calendar (ICS).

## Files

| File | |
|---|---|
| `index.php` | **Settings at the top** (ICS link, title, diocese filter, cache) + the page |
| `lib.php` | Fetching, caching, classification, rendering |
| `liturgy-calendar.css` | Styles — colours are CSS variables at the top |
| `liturgy-calendar.js` | In-place navigation, pop-up, live search (works without JS too) |
| `cache/` | Created automatically for the cached feed |

## Setup

1. Upload the folder to a PHP server (PHP 7.4+ with `mbstring`; cURL or `allow_url_fopen` to fetch the feed).
2. Open `https://your-site/liturgy-calendar/`.
3. Optional: edit the settings at the top of `index.php` — e.g. `$LIT_ICS_URL` to use another calendar,
   `$LIT_DIOCESE` to show your own diocese's commemorations (`''` shows all).

The feed is cached for 12 hours. If it can't be fetched, the last cached copy keeps being shown.
If `cache/` isn't writable, the system temp folder is used.

## Embedding in another site

```html
<iframe src="https://your-site/liturgy-calendar/" style="width:100%;height:1400px;border:0" title="典礼暦"></iframe>
```

## Links

The page state is in the URL, so links can be shared:

- `?lit_month=2026-12` — a month
- `?lit_date=2026-12-25` — a day (opens its details)
- `?lit_q=マリア` — a keyword search (`&lit_all=1` includes past dates)
