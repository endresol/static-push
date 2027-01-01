# Static Push

WordPress plugin that publishes a static copy of the site to **Cloudflare** or **GitHub**, or saves it as a
**zip**. One admin page, one button per destination. Needs WordPress 6.5 and PHP 8.1. GPL-2.0-or-later.

Made because EtchwpKits Companion does far more than needed and Static Publisher is hard to use.

## Use

1. Fill in the **site address** (where the copy lives).
2. Connect Cloudflare (API token + Worker name) or GitHub (token + repository + branch). A zip needs neither.
3. Click the button and keep the page open. If it is closed, the publish goes on when the page is opened again.

From the command line: `wp static-push publish cloudflare|github|zip [--yes]`.

Tokens are stored encrypted, or can be set in `wp-config.php` as `STATIC_PUSH_CLOUDFLARE_TOKEN` and
`STATIC_PUSH_GITHUB_TOKEN`.

## What it does

- Visits the site as a logged-out visitor: all published content, archives, terms, the sitemap, and every
  internal link it finds. Drafts and password pages never end up in the copy.
- Collects the CSS, scripts, fonts, images and documents the pages use, and swaps the WordPress address for the
  published one. Adds the 404 page, robots.txt, sitemap, main feed and redirects (`_redirects`, `_headers`).
- **Stops and publishes nothing** when a page gives a server error.
- **Asks first** (once) when it would replace a Worker it didn't make, write into a branch with other files, or publish
  a page whose form won't work. Refuses a Worker that has databases or other bindings.
- "Discourage search engines" in WordPress is ignored for the copy, which has its own checkbox.
- Cloudflare: only new files are sent. Going back to an older version is done in Cloudflare (Worker, Deployments).
- GitHub: one commit per publish. Removes only files it published itself (listed in `.static-push.json`).

## Forms (Cloudflare only)

Mark a form with `data-static-form="Contact"` (the value names it in the email) and fill in Send to and Send from on
the page. Publishing then adds a small handler to the site's own Worker, at `/static-push/form`.

- **Send to** must be a verified destination address in Cloudflare; **Send from** must be on a domain with email set
  up there. The API token needs nothing extra.
- Own texts, as attributes on the form: `data-sending`, `data-success`, `data-error`, `data-rate`, `data-check`.
  Otherwise Norwegian or English, after the page's language.
- The answer goes in the element with `data-form-status`, or under the form. Style it with
  `[data-form-state="success"]` and `[data-form-state="error"]` on the form.
- The handler knows the form's fields from the page: it checks required, length, email and choices, and uses the
  labels in the email. An `email` field becomes the reply address. Works without JavaScript too.
- Spam: a hidden field, only accepts posts from the site itself, 5 messages a minute per visitor address. No Turnstile.
- **Nothing is stored.** If the email can't be sent, the visitor is told, and the reason is in the Worker's logs.
- No file uploads. In WordPress itself a marked form does nothing; test it on a published copy.

## Limits

- **Search and comments don't work on a static copy.** Forms do on Cloudflare (see Forms), otherwise only when they
  send to another service.
- The domain is connected to the Worker in Cloudflare, not here.
- GitHub Pages ignores `_redirects` and `_headers`: no redirects, and the feed is served as HTML.
- Redirects come from WordPress itself and changed slugs, not from redirect plugins' rule lists.
- Files over 25 MB (Cloudflare) or 50 MB (GitHub) are left out and listed. No multisite.
- Pages nothing links to (such as `/page/2/` of a list without page numbers) are not in the copy. Add them with
  the filter `static_push_extra_urls`.

Filters: `static_push_extra_urls` (array of addresses), `static_push_html` ($html, $path),
`static_push_request_options` (for a site behind a password).

## Code

`static-push/` is the plugin. `class-job.php` runs the steps (crawl, check, ask, publish), `class-crawler.php` and
`class-urls.php` build the copy, and there is one class per destination. `class-forms.php` prepares the forms and
`assets/form-worker.js` answers them. Tests: `wp eval-file tests/publishers.php` (full builds against stand-ins for both
APIs) and `node --test tests/form-worker.test.mjs`. `./build-zip.sh` makes the upload zip.

## Status

0.2.0, 2027-01-01. In use on mittpiemonte.no, form included. GitHub is tested against a stand-in only.
