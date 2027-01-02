# Static Push

WordPress plugin that publishes a static copy of the site to **Cloudflare** or **GitHub**, or saves it as a
**zip**. One admin page, one button per destination. Needs WordPress 6.5 and PHP 8.1. GPL-2.0-or-later.

Made because EtchwpKits Companion does far more than needed and Static Publisher is hard to use.

## Install

Download `static-push-<version>.zip` from the [latest release](https://github.com/endresol/static-push/releases/latest)
and upload it under Plugins, Add New. (`./build-zip.sh` makes the same zip.)

New versions then show up under Dashboard, Updates, like any other plugin. **Check for updates** on the Plugins page
looks right away; otherwise WordPress looks twice a day. Versions before 0.4.0 can't do this: upload 0.4.0 by hand once.

## Use

1. Fill in the **site address** (where the copy lives).
2. Connect Cloudflare (API token + Worker name) or GitHub (token + repository + branch). A zip needs neither.
3. Click the button and keep the page open. If it is closed, the publish goes on when the page is opened again.

From the command line: `wp static-push publish cloudflare|github|zip [--yes]`.

Tokens are stored encrypted, or can be set in `wp-config.php` as `STATIC_PUSH_CLOUDFLARE_TOKEN` and
`STATIC_PUSH_GITHUB_TOKEN`.

## The button in the admin bar and in Etch

Once Cloudflare or GitHub is connected, administrators get a **Publish changes** button in the admin bar and, in the
Etch builder, beside Save. It publishes to the place used last. When nothing has changed since then it is dimmed in
Etch, and says "Published" in the admin bar, where it leads to the plugin's page.

- Only saved work is published. With unsaved work in Etch it asks first: save and publish, or publish without it.
- Questions and errors show in a small panel by the button. Keep the page open until it is done; if it is closed, the
  publish goes on at the next page with the button.
- What counts as a change: published content with its fields, terms and menus, media, the main WordPress settings, Etch
  styles and loops, Automatic.css settings, theme and must-use plugin files, updated plugins, and this plugin's settings.
  Drafts don't. Undoing a change makes the button clean again.
- **Not noticed:** data a plugin keeps in its own tables (such as WS Form), other plugins' settings, a file replaced
  under the same name, and pages that change with the date. Publish from the plugin's page then. The filter
  `static_push_watched_options` adds option names.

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
`static_push_request_options` (for a site behind a password),
`static_push_watched_options` (array of option names that count as changes).

## Code

`static-push/` is the plugin. `class-job.php` runs the steps (crawl, check, ask, publish), `class-crawler.php` and
`class-urls.php` build the copy, and there is one class per destination. `class-changes.php` decides
whether anything changed (a fingerprint taken when a publish starts, compared with now), `class-button.php` and
`assets/button.js` are the button, and `assets/client.js` talks to the job for both the button and the page. In Etch the button
is put into `.action-bar__section.right`, which is not an official Etch hook: look there first if it goes missing after an
Etch update. `class-forms.php` prepares the forms and
`assets/form-worker.js` answers them. Tests: `wp eval-file tests/publishers.php` (full builds against stand-ins for both
APIs) and `node --test tests/form-worker.test.mjs`. `./build-zip.sh` makes the upload zip.

## Releasing a version

1. Set the version in `static-push/static-push.php` (the header and `VERSION`) and describe it in `CHANGELOG.md`.
2. Commit, then `git tag v0.4.0` and `git push origin main v0.4.0`.

`.github/workflows/release.yml` then checks that the numbers match, builds the zip and makes the release with the zip
attached and the notes from `CHANGELOG.md`. Sites only look at releases that have that zip. `class-updates.php` does it
with [plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker) 5.6 (MIT), a copy that is not to be
edited.

## Status

0.4.0, 2027-01-02: updates from GitHub. In use on mittpiemonte.no, form included. Publishing to GitHub was tested on a real, empty private repository on 2027-01-02; GitHub Pages was not.
