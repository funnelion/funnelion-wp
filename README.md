# Funnelion Call Tracking — WordPress plugin

Official WordPress adapter for [Funnelion](https://funnelion.ai) **server-side call tracking**. It wraps the [`funnelion/sdk`](https://github.com/funnelion/funnelion-php) and does the WordPress-specific wiring for you:

- **Server-side DNI** — resolves each visitor's tracking numbers/emails and swaps them into the rendered page (bypasses ad blockers, ITP, CSP).
- **Session cookie** — set automatically, continues the visitor's session across page views.
- **GA4 attribution** — reads the first-party `_ga` cookies server-side so Funnelion's call/email events stitch to the right GA4 session.
- **Conversions** — reports Contact Form 7 and WooCommerce checkouts; a generic hook covers any other form.
- **Fail-open** — if Funnelion is unreachable/slow (500 ms default timeout), the page renders its hardcoded fallbacks. The site never breaks.

The `funnelion/sdk` is **bundled in `vendor/`**, so this installs like any normal plugin — no Composer step on the target host.

## Install

1. Copy this folder to `wp-content/plugins/funnelion-wp/` (or upload the zip).
2. Activate **Funnelion Call Tracking** in *Plugins*.
3. Go to **Settings → Funnelion** and paste the Site's **server-side token** (from the Funnelion dashboard). Optionally set the GA4 Measurement ID.

Prefer config-as-code? Define the token in `wp-config.php` instead — it overrides the settings field:

```php
define('FUNNELION_SERVER_SIDE_TOKEN', 'srv_xxx');
// define('FUNNELION_BASE_URI', 'https://dash.funnelion.ai'); // only to target another env
```

## Updates

The plugin updates itself from this repo's [GitHub Releases](https://github.com/funnelion/funnelion-wp/releases) via [plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker), starting with **v0.7.1**. New versions appear in *Plugins* like any wordpress.org plugin. WordPress checks about every 12 hours; *Dashboard → Updates → Check again* forces it.

**Once per site:**

1. If the site runs a version older than 0.7.1, upload the latest release's `funnelion-wp.zip` by hand one last time (*Plugins → Add New → Upload Plugin → Replace current with uploaded*). Older versions have no updater.
2. Click **Enable auto-updates** on the plugin row. Without it, updates still show up in wp-admin but someone has to click *Update now*.

Always take the zip from the [latest release](https://github.com/funnelion/funnelion-wp/releases/latest). Don't zip a working copy: the release zip is built from a clean checkout and is verified to contain `vendor/`.

## Releasing

1. Bump both `Version:` and `FUNNELION_WP_VERSION` in `funnelion-wp.php`, commit, and push `main`.
2. Tag and push the tag **in its own push**:
   ```sh
   git tag vX.Y.Z
   git push origin vX.Y.Z
   ```
3. The Release workflow (`.github/workflows/release.yml`) fails unless the tag matches both version strings and `vendor/` is complete. It then builds `funnelion-wp.zip` (top-level folder `funnelion-wp/`, without `.git*`, `.github` or `composer.lock`) and publishes the release that sites update from. Check the *Actions* tab: if no run appeared, no site gets the update.

Notes:

- Push the tag separately from any commit that changes the workflow. When the workflow file and the tag arrive in one push, GitHub may not run it. That is why `v0.7.0` exists as a tag with no release.
- Keep `vendor/` committed. After changing dependencies, run `composer update --no-dev`. `funnelion/sdk` comes from a `../funnelion-php` path repository, so run Composer with both repos checked out side by side. Composer's `platform-check` is disabled on purpose, so a host with the wrong PHP version can't take down the whole site from the autoloader.
- The `Update URI` header stops WordPress from offering an unrelated wordpress.org plugin with the same `funnelion-wp` slug as an update.

## Marking up your theme

Add `data-funnelion="<Zone name>"` to the phone/email elements. The hardcoded value inside is the fallback. Zone names must match the swap zones configured in Funnelion.

```html
<a href="tel:+37062633611" data-funnelion="Header phone">+370 626 33611</a>
<span data-funnelion="Footer phone">+370 626 33611</span>
<a href="mailto:hi@example.com" data-funnelion="Sales email">hi@example.com</a>
```

The element must be a **leaf** (text only, no nested tags). `tel:`/`mailto:` hrefs are rewritten too.

### Selector-based zones (no markup)

Zones whose selectors look like `a[href="tel:…"]` / `a[href^="mailto:…"]` (`=`, `^=`, `$=`, `*=`) are swapped with no theme changes. The href is rewritten, and so is the visible address: a text-only link has its text replaced; a link with markup inside (an icon `<span>`/`<img>`, the number in a `<p>`) keeps that markup and only the text and `title`/`alt`/`aria-label` values that spell the link's original address are replaced. Phones match on the last 8 digits, so `+370 678 39400`, `+37067839400` and `8 678 39400` are all recognised.

## Server or browser swapping

**Settings → Funnelion → Number swapping** picks where the numbers are placed. The default is the server, which is how every version before 0.10.0 worked.

| | On the server (default) | In the browser |
|---|---|---|
| Where numbers are placed | In the HTML while the page renders | By a deferred script after load (`assets/browser-swap.js`) |
| Page cache | Pages are kept out of it (see below) | Pages stay cacheable |
| A new visitor's first page | Waits for the Funnelion API (fail-open after the timeout) | Never waits for Funnelion |
| What the visitor sees | The tracking number from the first byte | The printed number for a moment, then the tracking number |
| Ad blockers, Safari ITP | Not affected | Not affected: the script calls this site, not Funnelion |
| Visitors without JavaScript, most bots | Get a tracking number | Keep the printed number and claim none |

In browser mode the script posts the page URL, referrer and language to `POST /wp-json/funnelion/v1/session`. That endpoint runs the same resolve as the server mode, with the visitor's IP, user agent and HttpOnly `funnelion_session` cookie, and answers with each zone's href, display text and selectors. The selectors run through `document.querySelectorAll`, so the attribute values must match the DOM: write `[WWW]` where the page source has `&#091;WWW&#093;`. A repeat page view within the session cache TTL shows the numbers from `sessionStorage` at once. The call still goes out, so Funnelion records the page view.

Purge the page cache after switching modes in either direction.

## Page caching

In server mode a page with swapped numbers belongs to one visitor, so the plugin keeps it out of page caches: it defines `DONOTCACHEPAGE` (honoured by WP Rocket, W3 Total Cache, WP Super Cache, WP-Optimize, LiteSpeed Cache) and sends no-store headers for proxies/CDNs. Purge the page cache once after activating, or pages cached before the plugin was installed keep being served with the original numbers. Browser mode does neither.

## Conversions

Contact Form 7 and WooCommerce work out of the box (toggle in settings). For any other form, call the generic hook from your handler after it succeeds:

```php
do_action('funnelion_form_event', [
    'email' => $email,
    'name'  => $name,
    'phone' => $phone,
], 'quote', 'Quote request');
```

The second argument names the form — any stable key of yours (`'quote'`), or a WordPress post id — and the third is its title. Funnelion lists each form on its **Forms** screen after the first submission; without a key, all of them land on one *Website form*. Contact Form 7 forms are named after their CF7 title, and WooCommerce orders go to one *WooCommerce checkout* form.

**Uploaded files.** Files a visitor attaches to a Contact Form 7 form (any number of `[file]` fields) are sent to Funnelion as well and can be downloaded from the lead event. CF7 still mails them exactly as before; Funnelion is an extra copy. The upload runs after the visitor already has the form's answer, so it never slows the form down. A file over 10 MB, or past 15 MB in one submission, is recorded by name and size only.

## Analytics events (GA4 / Meta)

The plugin fires **client-side** conversion events when a visitor interacts with a tracked contact point — language-agnostic names, all configurable in **Settings → Funnelion** (with a master on/off):

| Event | Fires when |
|---|---|
| `phone_click` | a `tel:` link is clicked |
| `email_click` | a `mailto:` link is clicked |
| `lead_form_submit` | a Contact Form 7 form is submitted (`wpcf7mailsent`) |

Each fires via `gtag()` (GA4) and `fbq()` (Meta Pixel) when those exist on the page (e.g. loaded by Google Site Kit); it safely no-ops otherwise.

### GA4 server-side call attribution (GA-ids ping)

Funnelion fires GA4 events for **actual received calls/emails** from its own servers (configured in the Funnelion dashboard → Integrations → GA4, e.g. a `call` trigger → `phone_call_received`). For those to land in the visitor's real GA4 session, Funnelion needs the visitor's GA `client_id` / `session_id`.

`gtag` writes its `_ga` cookies only *after* the page renders, so the server-side resolve can't read them on first load. Set the **GA4 Measurement ID** in Settings → Funnelion and the plugin closes that gap: once `gtag` is live it reads the ids and beacons them to a same-origin AJAX endpoint (`?action=funnelion_ga`), which forwards them to Funnelion together with the HttpOnly session cookie — no secret ever reaches the browser. Without it, Funnelion still attributes the event from the session's UTMs; the ids just make it join the visitor's existing GA4 session instead of opening a new one.

These client-side events are separate from that server-side dispatch: the plugin covers click/submit **intent**, Funnelion covers the **actual** received call/email. Keep form conversions in one place (the plugin's `lead_form_submit`) to avoid double-counting with a server-side `form` trigger.

## Hooks & filters

| Filter | Purpose |
|---|---|
| `funnelion_should_run` (bool) | Return false to skip DNI for the current request. |
| `funnelion_client_ip` (string) | Override the detected visitor IP. |
| `funnelion_language` (?string) | Override the language sent for attribution. |
| `funnelion_form_fields` (array, $posted) | Reshape the `{email,name,phone}` map sent on a conversion. |

Language is auto-detected from Polylang → WPML → `get_locale()`.

## Requirements

PHP 8.1+ with `ext-curl`, `ext-dom`, `ext-json` (standard). WordPress 6.0+.

## License

MIT © Funnelion. Built on [`funnelion/sdk`](https://github.com/funnelion/funnelion-php).
