# Pico CMS for Nextcloud

Modernized fork for Nextcloud 30+ and PHP 8.2+.

## About

[Pico CMS for Nextcloud](https://apps.nextcloud.com/apps/cms_pico) combines the power of [**Pico**](http://picocms.org/) and [**Nextcloud**](https://nextcloud.com/) to create simple, secure, shareable and amazingly powerful websites with just a few clicks. Pico is a stupidly simple, blazing fast, flat file CMS - making the web easy!

* :notebook: Start a blog
* :rocket: Share your resume with the world
* :smiling_imp: Create a plan for world domination and only share with the right friends
* :neckbeard: Build a knowledge base and let the smart ones among your colleagues help out

Installing Pico CMS for Nextcloud allows your users to create and manage their own websites. Creating a new page with Pico is no more than creating a simple text file in a users' Nextcloud files. No config is required, no utterly complex management interfaces - just files. It's the perfect match with Nextcloud. Secure Sharing, Collaboration, Access Control - not just for your files, but also your websites, all made possible by Pico CMS for Nextcloud! Breaking the boundaries between your Mobile & Desktop devices and your Server.

Websites will be accessible through URLs like https://cloud.example.com/sites/my_site/ and consist of just a bunch of `.md` text files in a user's Nextcloud files. `.md` stands for [**Markdown**](https://www.markdownguide.org/) - a super simple and intuitive markup to create headings, paragraphs, text formatting, lists, images and links. But don't despair - you don't have to learn yet another language if you don't want to. Consider enabling Nextcloud's [Markdown Editor](https://apps.nextcloud.com/apps/files_markdown) app to make easy things stupidly simple. Please note that Nextcloud's built-in Text editor is incompatible with Pico CMS for Nextcloud. But what about meta data like a page's title or release date? Guess right, it's all in one place. At the top of your Markdown files you can place a block with such meta data - called the [**YAML**](https://en.wikipedia.org/wiki/YAML) Front Matter. Creating websites can't be easier…

But that wasn't everything… Pico CMS for Nextcloud is highly customizable. You can change Pico’s appearance by using custom themes and add new functionality by using custom plugins. For security reasons users can neither add custom themes nor plugins on their own - but as an admin you can. Plugins and themes aren’t just new "skins" or "widgets", the underlying technologies are powerful frameworks you can leverage to make your users' websites truly unique. However, with great power comes great responsibility. Pico CMS for Nextcloud does its best to prevent users from including scripts into websites, since this might bear security risks (so called "Cross Scripting"). Since this risk doesn't apply to Pico itself, 3rd-party developers of plugins and themes might not be aware of this issue - so be careful when installing custom plugins and themes.

You want to learn more about Pico CMS for Nextcloud? Easy! Just download and enable the app from [Nextcloud's App Store](https://apps.nextcloud.com/apps/cms_pico) and navigate to Nextcloud's settings page. As an admin you'll find two "Pico CMS" sections in your Nextcloud settings - one below "Personal", another below "Administration". The latter allows you to add custom themes, plugins and templates to Pico, as well as tweaking some advanced settings. The "Pico CMS" section below "Personal" exists for all Nextcloud users and allows one to create personal websites. Simply create your first personal website and choose "sample_pico" as website template. Pico's sample contents will explain all you need to know…

## Requirements

- **Nextcloud 30 - 33**
- **PHP 8.2+**

## Installation

### App Store

Pico CMS for Nextcloud can be found in [Nextcloud's App Store](https://apps.nextcloud.com/apps/cms_pico). Installing the app using the app store is super easy: Simply navigate to the Apps management page of your Nextcloud and either search for "Pico CMS" or check the "Tools" section to find Pico CMS for Nextcloud. Hit the "Download and enable" button and you're ready to go!

### Manually

1. Clone the repository to your Nextcloud apps directory:
   ```bash
   cd /var/www/nextcloud/apps
   git clone https://github.com/saywebsolutions/cms_pico.git cms_pico
   cd cms_pico
   ```

2. Install PHP dependencies:
   ```bash
   composer install --no-dev
   ```

3. Set proper ownership:
   ```bash
   sudo chown -R www-data:www-data /var/www/nextcloud/apps/cms_pico
   ```

4. Enable the app:
   ```bash
   cd /var/www/nextcloud
   sudo -u www-data php occ app:enable cms_pico
   ```

5. Access **Settings → Personal → Pico CMS** to create your first website.

## Languages

The default theme can offer pages in French and Spanish next to English. Put a translated page in `content/fr/` or `content/es/` under the same path as the English page: `content/about.md` becomes `content/fr/about.md` and `content/es/about.md`, and `content/index.md` becomes `content/fr/index.md`. Pages that have a translation get their language's menu texts, `<html lang>`, `hreflang` links and a language switcher in the header; all other pages stay English.

## Known limitations

### HTML in Markdown files

One of Markdown's key features is that users can use arbitrary HTML in their Markdown files to enable more advanced contents. However, since all websites of Pico CMS for Nextcloud run under the same domain as Nextcloud, this bears a huge security risk: Users with some knowledge could attack other users of your Nextcloud, including you, the Nextcloud admin (so called "Cross Scripting"). Pico CMS for Nextcloud follows a "Better safe than sorry" mentality, thus we let [HTMLPurifier](http://htmlpurifier.org/) remove any potentially active content from Markdown files.

For this reason you cannot use HTML features like `<iframe>`, `<audio>`, `<video>` and `<script>` in your Markdown files - on purpose! These limitations don't apply to themes, so if you know what you're doing, you can create a custom theme to include any advanced features you need (for example a video player). However, please be careful not to introduce security risks!

### Nextcloud's Text App

Nextcloud's official [Text](https://apps.nextcloud.com/apps/text) app is incompatible with Pico CMS for Nextcloud, as is destroys otherwise valid Markdown files (it e.g. removes YAML Front Matters). Unfortunately we cannot do anything about this, it's a rather complex issue in the realm of the Text app. Please see [#116](https://github.com/saywebsolutions/cms_pico/issues/116) for more info.

In the meantime we recommend using Nextcloud's [Markdown editor](https://apps.nextcloud.com/apps/files_markdown) app or the [Plain text editor](https://apps.nextcloud.com/apps/files_texteditor) app. Please note that Nextcloud's Text app will still interfere with your Nextcloud install (also see [App behaviors](https://github.com/icewind1991/files_markdown#behaviors)), thus we recommend you to disable the Text app altogether.

### App incompatibilities

Due to how Nextcloud and most other PHP applications handle dependencies, there's a huge potential of dependency conflicts. Due to this some Nextcloud apps have known incompatibilities with Pico CMS for Nextcloud. This is no-one's fault, neither are Nextcloud nor the conflicting apps to blame, this is just some technical limitation of Nextcloud's app infrastructure we cannot solve in the short term. Please see [#97](https://github.com/saywebsolutions/cms_pico/issues/97) for more info.

In the meantime you must remove all conflicting apps. Known conflicting apps are [Issue Template](https://apps.nextcloud.com/apps/issuetemplate) and [Terms of service](https://apps.nextcloud.com/apps/terms_of_service). If you see the error `"Call to undefined method ParsedownExtra::textElements()"` in Nextcloud's log even though you\'ve removed all conflicting apps, please don't hesitate to [open a new Issue on GitHub](https://github.com/saywebsolutions/cms_pico/issues/new) with a copy of the error including its stack trace and a complete list of all apps installed.

## Roadmap

This fork serves two goals: a polished personal blogging platform on Nextcloud first, and a maintained public fork second. Items are roughly ordered; nothing here is a promise.

### Phase 1 — Blogging essentials

- [x] **Page caching** — rendered pages of public websites are cached for anonymous visitors (distributed cache, e.g. Redis). Keys embed the website folder etag and all render-relevant settings, so entries self-invalidate on content/theme/config changes; a hit returns the stored page unchanged (pages carry no per-request CSP nonce, see HTTP cache headers below). Disable with `occ config:app:set cms_pico page_cache --value=0`; flush everything at once by setting `page_cache_salt` to any new value (it is part of every cache key), e.g. `occ config:app:set cms_pico page_cache_salt --value="$(date +%s)"`. Cold-cache render is still slow (~seconds) — warm the cache after big content changes by sweeping your URLs
- [x] **HTTP cache headers** — a cache in front of Nextcloud (the web server's own cache, a browser) can keep a public page like a static file. An anonymous `GET` of a public website's page, `feed`, `sitemap.xml`, `robots.txt` or `search.json` is answered with `Cache-Control: public, max-age=N, must-revalidate` and an `ETag` of the page's bytes (on page cache hits and misses, with or without the page cache); a request with a matching `If-None-Match` gets `304`. `N` is the `http_cache_max_age` app setting (default `60` seconds; `0` keeps `no-cache, no-store` for every page), and never beyond the moment the next scheduled page is due. Never cacheable: logged-in viewers, non-public websites, pages with an `access` rule, draft and scheduled previews, `404`s, errors, redirects and every other answer of the app. To make this possible the default theme has no inline code anymore: its scripts and styles are theme files (`theme-init.js`, `theme-toggle.js`, `comments.js`, `comment-counts.js`, `code-highlight.js`, `highlight.css`), page data reaches them through `data-*` attributes, and the CSP has no nonce and no inline scripts (`script-src 'self'` plus the comments origin). Themes that still print `config.csp_nonce` get an empty value and their inline scripts are blocked. E.g. `occ config:app:set cms_pico http_cache_max_age --value=300`
- [x] **Content file cache** — a page that isn't in the page cache no longer reads every content file through Nextcloud and purifies its front matter on every render: the raw content and the cleaned (HTMLPurifier) front matter of each content file are kept in the distributed cache. The content folder is listed once per request (straight from the disk on local storage, else through Nextcloud's file layer); only new or changed files are read through Nextcloud. An entry is keyed by the website's id and folder, the file's path and its version (a hash of the file's bytes on local storage, so a file written on the server is noticed even before `occ files:scan`; else its etag, mtime and size), and holds meta only for the same meta headers, timezone, date format and plugins; an app update invalidates every entry. Drafts, scheduled posts, access rules, the owner's preview and hidden pages are still decided on every request. Without a memory cache every file is read like before. Expected cost of an uncached request with about 480 files: one directory scan with a hash of each file (~10 ms) and one cache read per file (tens of ms with Redis) instead of 3–4 s, plus rendering the page (Markdown of the requested page, Twig)
- [x] **First-class custom domain mapping** — `custom_domains` app setting maps domains to websites; requests through the `pico_proxy` routes get domain-root URLs, the reverse proxy is a dumb pass-through (no body rewriting, gzip intact). Follow-up: admin settings UI

- [x] **RSS/Atom feed** — every website serves an Atom feed at `/feed`, linked from each page's head (`<link rel="alternate" type="application/atom+xml">` in the default theme; other themes can use the `feed_url` twig variable). It lists the 20 newest posts (pages with a date), newest first, with canonical (custom-domain) URLs and the description as summary, leaving out what the sitemap leaves out; rendered with the app's own template under any theme and cached like pages. A `feed.md` in the content replaces it
- [x] **SEO meta** — OpenGraph/Twitter card tags, canonical URLs, meta descriptions from front matter. No `og:image` yet: pages have no image field
- [x] **Structured data** — `BlogPosting` JSON-LD and a `<time>` element on posts
- [x] **Sitemap.xml and robots.txt** — sitemap auto-generated from published pages, robots.txt pointing to it. Every website answers `/sitemap.xml` and `/robots.txt` from Pico's page list with the app's own templates (any theme), with canonical (custom-domain) URLs, leaving out `_`-prefixed, `Robots: noindex`, 404 and access-restricted pages (`Hidden: true` only keeps a page out of the menu); a `sitemap.xml.md` or `robots.txt.md` in the content replaces the built-in one
- [x] **Tags/categories** — front matter tags, tag archive pages (`blog-tag`/`blog-tags` templates), tag links on posts
- [x] **No stale "not found" in the page cache** — a page requested just before it was published stayed a cached 404 until the cache was flushed (seen 2026-12-03 with `/fr`; the cache key was computed again after rendering, so a page rendered from the old content was stored under the new content's etag)
- [x] **No 500 when a content file is locked** — under many parallel renders Nextcloud sometimes refuses the short read lock on a content file (`LockedException`; seen 2026-12-03 while a crawler requested many pages at once). The render is now tried again a few times (about a second in all); if the file is still locked, the answer is `503` with `Retry-After` instead of `500`, and nothing goes into the page cache
- [x] **Pagination** — the default theme's blog index (`blog`, template `blog-index`) shows 20 dated posts per page, newest first; page 2 and on are at `blog/page/2`, … (also behind a custom domain), each with its own canonical URL, and link each other with "Newer posts", "Page X of Y" and "Older posts". With 20 posts or fewer nothing changes. Page numbers that don't exist (`0`, `1`, beyond the last, `02`, text) answer `404`; a real `blog/page/N.md` wins; the sitemap lists the blog index once
- [x] **Drafts & scheduling** — put `Draft: true` in a page's front matter to keep it unpublished, or give it a future `Date` (website's timezone; a date alone means 00:00) to publish it then. Unpublished pages are left out of the blog index, tags, search, sitemap and feed and answer `404` to visitors; the website's owner, logged in, sees them with a "Draft" or "Scheduled for …" note. Cached pages expire when the next scheduled page is due

### Phase 2 — Theme & content polish

- [x] **Dark mode** — `prefers-color-scheme` support in the default theme (the device's setting decides until the visitor uses the toggle in the header; the choice is kept in the browser).
- [x] **Languages** — pages under `content/fr/` and `content/es/` get their language's menu texts, `<html lang>`, `hreflang` links and a language switcher; a page without a translation is left alone. For the business pages of saywebsolutions.com; blog posts stay English
- [x] **Favicon** — put `favicon.png` or `favicon.ico` in the website's `assets/` folder; the default theme links it (png before ico) and `/favicon.ico` answers with the `.ico` or `.png` (without one: an empty `404`, no page). No icon is bundled
- [x] **Logo** — put `logo.png` in the website's `assets/` folder (next to `favicon.png`); the default theme shows it at the start of the header, linked to the home page in place of the site title (which becomes its `alt` text), at most 48px high (so a 96px-high file is sharp on dense screens). One PNG for light and dark schemes; no SVG, and other names or subfolders don't count
- [x] **Post navigation** — previous/next links and related posts by shared tag
- [ ] **Responsive images** — sensible defaults for image sizing, lazy loading
- [ ] **AI search audit (AEO)** — check how saywebsolutions.com is read and cited by AI answer engines, with the [openaeo](https://github.com/wespreadjam/openaeo) audit (reviewed at `c2ceed6`: its scripts only fetch the audited site; skip the optional hand-off to its maker's paid service), then fix what it finds in the theme (crawler access in `robots.txt`, structured data, `llms.txt`)
- [x] **Comment counts** — with `comments_url` set, the default theme's blog index (all pages) and tag pages show "1 comment" / "5 comments" in the date line of a post that has comments, linked to its `#comments`. The visitor's browser asks Remark42 once for the whole list (same thread URL as the post page); the server makes no request, so the page cache is unaffected. Posts with `comments: false` or no comments show nothing
- [x] **Search improvements** — the blog's search (`blog/search`) finds posts by the words in their text, tags, title and description, and searches in the visitor's browser: no request carries the query. Every website serves `search.json` (a content page named `search.json` replaces it), one document with every post the sitemap and feed list (title, URL, date, description, tags and the text of the post as plain text, newest first); it takes no query, so like `feed` it comes from the page cache. The search page loads it once, when the visitor first types or arrives with `?q=`, then matches each query in the browser. Case is ignored and a word also finds longer words that start with it (`cert` finds `certbot`). Posts that contain every word come first, then those with fewer of them, by how many they contain; among equals a match in the title ranks above one in the tags or description, which ranks above one in the text, then newer posts first. Up to 50 results show title, date and a snippet of about 160 characters around the first match in the text (the description when only the title, tags or description match), with the words marked. Only the search page loads the search script (`search.js`, about 3.5 KB gzipped); for a site of 150 posts `search.json` is about 385 KB, 136 KB gzipped, loaded once per visit of the search page. Without JavaScript the page says that search needs it
- [x] **Code highlighting** — syntax highlighting for code blocks in the default theme, light and dark, served by the website itself (highlight.js 11.11.1 with shell, PHP, SQL, JavaScript, YAML, Apache, nginx, ini, Dockerfile and HTML/XML, in `appdata/themes/default/highlight.min.js`). A block is highlighted when its fence names the language: ` ```bash ` (or `sh`, `shell`), `php`, `sql`, `javascript` (or `js`), `yaml` (or `yml`), `apache`, `nginx`, `ini`, `dockerfile`, `html` or `xml`. Every other block, unlabelled or labelled `text`, `plaintext` or `console`, stays as it is; the language is never guessed. Only pages with a code block load it (about 20.5 KB gzipped); without JavaScript code blocks look as before

### Phase 3 — Maintenance & workflow

- [x] **Automated deploy** — `scripts/deploy.sh <ssh-host> [site-url]` backs the installed app up on the server, copies the last commit's files and `vendor/` over it, runs the repair step and flushes the page cache. With a site URL it compares the sitemap's and the feed's entry counts before and after and fails when they differ. It never deletes files on the server
- [ ] **Dependency refresh** — keep HTMLPurifier, Parsedown/ParsedownExtra, and Twig current; evaluate maintained Parsedown alternatives
- [x] **CI** — GitHub Actions runs on every push to `master` and every pull request what the factory runs: the dependency check, PHP lint and the unit tests, in the same image (`.factory/Dockerfile`: PHP 8.2 with the Nextcloud 33 classes). Not yet: static analysis and a matrix of PHP and Nextcloud versions
- [ ] **Test coverage** — integration tests for the theme, blog index, search, and CSP/purifier hardening

### Phase 4 — Public release

- [ ] **Docs** — theme development guide, upgrade guide from upstream 1.x
- [ ] **2.0.0 stable** — finalize the `2.0.0-beta.1` line with a proper changelog
- [ ] **Distribution** — publish releases (GitHub releases with prebuilt tarball; evaluate App Store listing vs. coordinating with upstream)
- [ ] **Nextcloud version tracking** — keep pace with new major Nextcloud releases

## Changelog

What changed on this fork since `2.0.0-beta.1`, newest first. Release notes are in [`CHANGELOG.md`](CHANGELOG.md).

- **2026-12-04** — saywebsolutions.com (server config, not app code): Apache keeps public pages in its disk cache (`CacheEnable disk /`, `CacheIgnoreHeaders Set-Cookie`, `CacheLock on`, cookies dropped both ways, `apache-htcacheclean` limits it to 300 MB). A cached page is served in about 2 ms without starting Nextcloud; an edit shows after at most 60 seconds (`http_cache_max_age`). The in-memory cache (`socache`) does not work here: it cannot store responses sent without a length
- **2026-12-04** — Public pages can be kept by a cache in front of Nextcloud: anonymous requests of a public website's pages, feed, sitemap, robots.txt and search.json get `Cache-Control: public, max-age=60, must-revalidate` (new `http_cache_max_age` setting, `0` turns it off) and an `ETag`, and a matching `If-None-Match` is answered `304`; the default theme moves its inline scripts and styles into theme files, so pages carry no CSP nonce, the page cache no longer swaps one in, and the same page is byte for byte the same on every request
- **2026-12-04** — Uncached renders no longer pay per content file: each file's raw content and cleaned front matter are cached in the distributed cache, keyed by website, file path and file version (a hash of its bytes on local storage, else its etag, mtime and size), the meta headers and the app version; any edit, new or removed file shows up on the next request, and what visitors may see is still decided on every request
- **2026-12-04** — Search finds posts by the words in their text: the website's new `search.json` holds every listed post with its plain text and comes from the page cache; the search page loads it once (when the visitor first types or arrives with `?q=`) instead of loading lunr and every post's title and description with the page, and searches it in the browser, so no request carries the query; posts with all the words come first, results show a marked snippet of the text, drafts, scheduled and restricted posts are never in it, and without JavaScript the page says that search needs it
- **2026-12-04** — Code highlighting in the default theme: code blocks of posts whose fence names one of the blog's languages (shell, PHP, SQL, JavaScript, YAML, Apache, nginx, ini, Dockerfile, HTML/XML) get token colours (4.5:1 contrast or more on the code background, light and dark) from a checked-in highlight.js limited to those languages; other blocks stay plain, the language is never guessed. Only pages with a code block load the script (19.2 KB gzipped) and the colours (about 1.2 KB); the HTML cleaner now keeps `language-…` classes from a fixed list on `<code>` and nothing else
- **2026-12-04** — saywebsolutions.com: 37 code blocks in 23 posts name their language now (php, sql, dockerfile, bash scripts, ini, yaml, xml, apache), so they are highlighted; shell sessions and program output stay unlabelled
- **2026-12-04** — saywebsolutions.com: the web server compresses `search.json` and the feed (Apache `AddOutputFilterByType DEFLATE application/json application/atom+xml` in the site's virtual host); a search downloads 140 KB instead of 408 KB
- **2026-12-04** — The stale-issue workflow inherited from upstream is removed; it closed quiet issues and pull requests on this fork
- **2026-12-04** — CI: GitHub Actions runs the dependency check, lint and unit tests on every push to `master` and every pull request (`.github/workflows/checks.yml`), replacing the upstream workflow for Nextcloud 26 and 27 that no longer applied
- **2026-12-04** — Staging script fixes: `down` also removes the container's data volume (each run left about 1 GB behind), and `up` stops with the container's last log lines when Nextcloud fails to start instead of waiting forever
- **2026-12-04** — Staging script: `scripts/stage.sh up [ssh-host:content-dir]` tries the working tree on a throwaway Nextcloud in Docker at `http://localhost:8099`, optionally with a website's content copied in; `scripts/stage.sh down` removes it
- **2026-12-04** — The deploy script ships the last commit, not the working tree, so uncommitted changes never go live
- **2026-12-04** — Deploy script: `scripts/deploy.sh <ssh-host> [site-url]` replaces the manual rsync steps (backup, copy, repair, cache flush, and a before/after count of sitemap and feed entries)
- **2026-12-04** — A repair (`occ maintenance:repair`) while pages are requested no longer leaves websites answering `500`: themes and plugins are published into a new folder that `themes_etag`/`plugins_etag` name only once it is complete, the previously published folder is kept for requests still using it and removed when the next publish starts (so at most the current and the previous folder exist), and page requests never create a published folder or write those settings
- **2026-12-04** — Dates and the footer are easier to read in the light scheme: their grey is now `#707070` (contrast 4.95:1 on white; was 3.54:1 and 2.85:1, under the 4.5:1 that WCAG AA asks for)
- **2026-12-04** — Comment counts in lists of posts: the blog index and tag pages show how many comments a post has, linked to them, asked from Remark42 by the visitor's browser in one request; without `comments_url` the lists are unchanged
- **2026-12-03** — saywebsolutions.com: the "Comments Are Live" page moved from `/comments` to the blog post `/blog/comments-are-live`. Its old address could never be opened, because the comment engine answers at `/comments`; the sitemap no longer lists that dead address
- **2026-12-03** — Blog index in pages of 20 posts: `blog` shows the newest, `blog/page/2` and on the older ones, linked with "Newer posts" and "Older posts"; a page that doesn't exist answers `404`
- **2026-12-03** — Dates are shown without the time (`2021-02-05`, was `2021-02-05 00:00 PST`): `date_format` in `appdata/config/config.yml` is now `%Y-%m-%d`
- **2026-12-03** — Logo: a website's `assets/logo.png` is shown in the default theme's header, linked to the home page with the site title as `alt` text and the file's own `width` and `height`; the header may then be wider than the text column. Without the file the header is unchanged
- **2026-12-03** — Post navigation: at the end of a post the default theme links the next newer and next older post by title and up to three related posts that share the most tags (newer first among equals), only published posts a visitor may see, in the post's own language
- **2026-12-03** — Drafts and scheduled posts: a page with `Draft: true` or a future `Date` is hidden from visitors everywhere (blog index, tags, search, sitemap, feed; its address answers `404`) until it is published, while the logged-in owner can preview it with a note
- **2026-12-03** — Favicon: a website's `assets/favicon.png` or `favicon.ico` is linked in the head of the default theme's pages, and `/favicon.ico` answers with the `.ico` or `.png` file, or an empty `404` instead of a rendered page
- **2026-12-03** — Atom feed of the 20 newest posts at `/feed` for every website, announced in the head of every page
- **2026-12-03** — A post dated without a time of day (`Date: 2021-02-05`) shows that day in the website's timezone, also west of UTC, instead of the previous day or an invented time of day
- **2026-12-03** — Blog posts in the default theme carry `BlogPosting` structured data (JSON-LD) and show their date as a `<time datetime>` element, also in the blog list
- **2026-12-03** — Sitemap: pages with `Hidden: true` (such as the home page) are listed; pages with `Robots: noindex` are not
- **2026-12-03** — `sitemap.xml` and `robots.txt` for every website, built from the published pages
- **2026-12-03** — A page whose render meets a locked content file is tried again; if it stays locked the answer is `503` with `Retry-After` instead of `500`
- **2026-12-03** — Page cache: a page rendered while the content changed is no longer served as a cache hit afterwards
- **2026-12-03** — saywebsolutions.com: home page in French (`/fr`) and Spanish (`/es`)
- **2026-12-03** — French and Spanish pages in the default theme
- **2026-12-03** — Colour scheme toggle in the header
- **2026-12-03** — Dark mode in the default theme
- **2026-12-02** — saywebsolutions.com: search engines may index the site again (the proxy in front of it no longer sends Nextcloud's `X-Robots-Tag: none`; server configuration, not app code)
- **2026-12-02** — Open Graph and Twitter card tags on every page
- **2026-12-02** — A page can switch its comments off with `comments: false`
- **2026-12-02** — `page_cache_salt` setting to flush the whole page cache
- **2026-12-02** — Canonical link tag on every page
- **2026-07-14** — Page cache for anonymous visitors; one layout for all templates of the default theme
- **2026-07-02** — Custom domain mapping (`custom_domains`); tag archive pages and tag links

## saywebsolutions.com home page (landing page plan)

Status: planning, September 2026. Market research, a desktop mockup, and the fuller later version live in [`nimbalyst-local/plans/business-landing-page.md`](nimbalyst-local/plans/business-landing-page.md).

**What the research said** (dev shops, MSPs, AI consultancies, e-commerce/email/SMS agencies, B2B landing-page benchmarks, Sept 2026): small shops convert on reliability, plain outcomes, visible pricing and direct access to the person doing the work; ownership and lock-in are a top-three buyer pain in every service line; the call to action should name the deliverable ("book a free call", "get my free audit") rather than "contact us"; keep the page near 500 words at a grade-8 reading level; the technical blog is the main trust asset.

**Version 1 (current direction)**

- Replace the two-paragraph `content/index.md` with a first-person page in plain language: short intro, one bulleted list of what Kyle takes on, one free-consultation call to action, one paid urgent option. No marketing voice.
- Service list order: custom software projects, email deliverability, e-commerce sites, IT help and servers, email and SMS marketing, automation and AI, consulting. The order after the first two is a draft.
- **Free consultation:** link to a Nextcloud Calendar appointment on the same server ("Free consultation", 30 min, daily maximum about 3, minimum notice 24 h). Plain link, no embed, no CSP change. The Calendar app (6.5.2) rate-limits booking attempts to 10 per IP per 20 minutes (Redis-backed), requires the visitor to confirm by email, and unconfirmed bookings do not hold slots and expire after 24 hours. No CAPTCHA; residual risk is confirmation-mail backscatter, bounded by the rate limit.
- **Urgent help, $100, immediate:** a Zoho Checkout payment page with Zoho Payments as the gateway (fixed $100 one-time; name, email and phone required; a "What's going on?" textarea; built-in CAPTCHA on). The thank-you message shows the cell number and links to a second "Urgent (paid)" appointment (30 min, minimum notice 1 h, max 3–4 per day). Plain link from the page, no embedded button. Payment is checked in Zoho before the call; refund if the promised window is missed; deactivate the page when unavailable. Zoho Payments' own payment links are per-customer and single-use, so they are not used for this. Fees: 2.9% + 30¢ on domestic cards, no monthly fee.
- **Needed before publishing:** both appointment links, the Checkout page URL, the start year, the cell number and hours window for the urgent offer, and the final list order. `content/index.md` is published by Nextcloud sync the moment it is saved; the page cache invalidates on the folder etag.

**Draft `content/index.md` (v1)**

```markdown
---
title: Say Web Solutions
description: Custom software, email deliverability, e-commerce, IT help and marketing for small businesses. Book a free consultation.
hidden: true
comments: false
---

Hi, I'm Kyle. I build software and fix computer problems for small businesses. I've been doing this since [YEAR], and most of what I learn ends up on the blog.

Here's the kind of work I take on:

- **Custom software projects.** Web apps, internal tools, and integrations between systems that don't talk to each other. I also take on older PHP and Laravel apps that nobody wants to touch.
- **Email deliverability.** If your mail is landing in spam, I'll fix SPF, DKIM and DMARC, clean up your sending setup, and get you past the Gmail and Yahoo bulk-sender rules.
- **E-commerce sites.** Shopify and WooCommerce setup, fixes, and migrations. Hooking your store up to inventory, shipping and accounting so you stop retyping orders.
- **IT help and servers.** Linux servers, backups, Nextcloud, hosting, TLS, and the everyday "why is this broken" questions. Nothing is too small.
- **Email and SMS marketing.** Campaigns, automated flows, and doing SMS the legal way: 10DLC registration, consent, opt-outs.
- **Automation and AI.** Taking repetitive work off your plate with scripts and integrations, and AI where it actually helps. I'll tell you when it doesn't.
- **Consulting.** A second opinion on a quote, a plan for a project, or someone to ask before you buy something expensive.

I'm happy to help with anything from the simplest IT question to a full custom software project. If you're not sure which of these your problem is, that's fine. Book a call and we'll figure it out together.

**[Book a free 30-minute call](BOOKING_URL)**

Or email me: kyle@saywebsolutions.com

**Need help right now?** Pay $100 and I'll call you within an hour, 8am to 8pm Central. That gets you 30 minutes of hands-on help with whatever is broken, and the $100 is credited toward any bigger job that comes out of it. If I can't reach you inside the hour, full refund.

[Get urgent help now](ZOHO_CHECKOUT_URL)
```

**Version 2 (later, optional):** the fuller page in the plan doc: Build / Run / Grow service cards with spoke pages, case studies and a testimonial, founder block, featured posts, `Organization` JSON-LD, canonical link, proof posts (site migration write-up, page cache, an agentic workflow, 10DLC setup, refreshed Postfix/DKIM/SPF guide).

## Getting help

Something went wrong? You need help? No worries, we will help!

If you want to get started using Pico, please refer to [Pico's user docs](http://picocms.org/docs/). You can find officially supported [plugins](http://picocms.org/plugins/) and [themes](http://picocms.org/themes/) on Pico's website. A greater choice of third-party plugins and themes can be found in [Pico's wiki](https://github.com/picocms/Pico/wiki) on the [plugins](https://github.com/picocms/Pico/wiki/Pico-Plugins) or [themes](https://github.com/picocms/Pico/wiki/Pico-Themes) pages respectively. If you want to create your own plugin or theme, please refer to the [“Getting Help as a developer” section of Pico's docs](http://picocms.org/docs/#getting-help-as-a-developer).

When the docs cannot answer your question, you can get help by either joining us on [#picocms on Libera.Chat](https://web.libera.chat/#picocms) ([logs](http://picocms.org/irc-logs)), or by creating a new thread on [Nextcloud Help](https://help.nextcloud.com/c/apps/cms-pico). When you’re experiencing problems with Pico CMS for Nextcloud, please don’t hesitate to create a new [Issue](https://github.com/saywebsolutions/cms_pico/issues) on GitHub. Concerning problems with Pico, open a new [Issue](https://github.com/picocms/Pico/issues) on Pico's GitHub repository. If you have problems with plugins or themes, please refer to the website of the developer of this plugin or theme.

**Before creating a new Issue,** please make sure the problem wasn't reported yet using GitHubs search engine on both the [`nextcloud/cms_pico`](https://github.com/saywebsolutions/cms_pico/search?type=Issues) and [`picocms/Pico`](https://github.com/picocms/Pico/search?type=Issues) repos, as well as the [search of Nextcloud Help](https://help.nextcloud.com/search). Please describe your issue as clear as possible and always include the *exact error message* (if any) as well as all related messages in Nextcloud's logs. Also include the exact *Nextcloud version* and the *version of Pico CMS for Nextcloud* you're using. Provided that you're using custom *plugins* and/or *themes*, include a list of them too. We need information about the *actual and expected behavior* , the *steps to reproduce* the problem, and what steps you have taken to resolve the problem by yourself (i.e. *your own troubleshooting*).

## Custom Domains (Advanced)

A website can be served from the root of its own domain (`https://myblog.com/`). Two pieces work together:

1. **The `custom_domains` app setting** tells the app which domain belongs to which website. For all requests arriving through the app's `pico_proxy` routes, the app then generates every URL (pages, assets) relative to the domain root — no HTML rewriting needed anywhere:

   ```bash
   occ config:app:set cms_pico custom_domains --value='{"myblog.com": "my_site"}'
   ```

2. **A reverse proxy vhost** for the domain that passes all requests to the `pico_proxy` routes.

When migrating an existing site, keep the old URL structure working: add transparent proxy mappings that serve any old paths directly (no redirect, no lost link equity). Fall back to **301 redirects** only for URLs that genuinely no longer have an equivalent.

### Apache

1. **DNS**: Point your custom domain's A record to your server's IP address.

2. **Create a virtual host** (e.g., `/etc/apache2/sites-available/myblog.com.conf`):

   ```apache
   <VirtualHost *:80>
       ServerName myblog.com

       SSLProxyEngine On
       ProxyPreserveHost Off

       # transparent mappings keep old URL paths serving directly
       # (place specific mappings before the generic ones below)
       ProxyPass /old-path/ https://your-nextcloud.com/apps/cms_pico/pico_proxy/my_site/new-path/

       # static app assets (theme CSS, plugins) keep their app path
       ProxyPass /apps/cms_pico/ https://your-nextcloud.com/apps/cms_pico/
       ProxyPassReverse /apps/cms_pico/ https://your-nextcloud.com/apps/cms_pico/

       # everything else: the website is served from the domain root
       ProxyPass / https://your-nextcloud.com/apps/cms_pico/pico_proxy/my_site/
       ProxyPassReverse / https://your-nextcloud.com/apps/cms_pico/pico_proxy/my_site/
   </VirtualHost>
   ```

3. **Enable the site and required modules**:
   ```bash
   sudo a2enmod proxy proxy_http ssl
   sudo a2ensite myblog.com.conf
   sudo systemctl reload apache2
   ```

4. **Add SSL with Let's Encrypt**:
   ```bash
   sudo certbot --apache -d myblog.com
   ```

**Notes:**
- If you use Remark42 comments on another origin, the app automatically extends the CSP (`script-src`/`connect-src`/`frame-src`) with the configured `comments_url` origin.
- Verify the migration before switching DNS: `curl --resolve myblog.com:80:<server-ip> http://myblog.com/some/page` exercises the vhost while DNS still points at the old site.
- The website stays reachable under its Nextcloud URL as well; consider adding a canonical `<link>` to your theme.

### Nginx

1. **DNS**: Point your custom domain's A record to your server's IP address.

2. **Create a server block** (e.g., `/etc/nginx/sites-available/myblog.com`):

   ```nginx
   server {
       listen 80;
       server_name myblog.com;

       # transparent mappings keep old URL paths serving directly
       location /old-path/ {
           proxy_pass https://your-nextcloud.com/apps/cms_pico/pico_proxy/my_site/new-path/;
       }

       # static app assets (theme CSS, plugins) keep their app path
       location /apps/cms_pico/ {
           proxy_pass https://your-nextcloud.com/apps/cms_pico/;
       }

       # everything else: the website is served from the domain root
       location / {
           proxy_pass https://your-nextcloud.com/apps/cms_pico/pico_proxy/my_site/;
           proxy_set_header X-Real-IP $remote_addr;
       }
   }
   ```

3. **Enable the site**:
   ```bash
   sudo ln -s /etc/nginx/sites-available/myblog.com /etc/nginx/sites-enabled/
   sudo nginx -t
   sudo systemctl reload nginx
   ```

4. **Add SSL with Let's Encrypt**:
   ```bash
   sudo certbot --nginx -d myblog.com
   ```

## Comments with Remark42 (Advanced)

Add self-hosted comments to your Pico sites using [Remark42](https://remark42.com/).

### Server Setup

1. **Download Remark42**:
   ```bash
   wget https://github.com/umputun/remark42/releases/latest/download/remark42.linux-amd64.tar.gz
   tar xzf remark42.linux-amd64.tar.gz
   sudo mv remark42.linux-amd64 /usr/local/bin/remark42
   ```

2. **Create systemd service** (`/etc/systemd/system/remark42.service`):
   ```ini
   [Unit]
   Description=Remark42 Comment Engine
   After=network.target

   [Service]
   Type=simple
   User=www-data
   Environment="REMARK_URL=https://your-nextcloud.com/comments"
   Environment="SECRET=CHANGE_THIS_RANDOM_STRING"
   Environment="SITE=pico"
   Environment="STORE_BOLT_PATH=/var/www/nextcloud/data/remark42"
   Environment="AUTH_ANON=true"
   ExecStart=/usr/local/bin/remark42 server
   Restart=always

   [Install]
   WantedBy=multi-user.target
   ```

3. **Create data directory** (backed up with Nextcloud data):
   ```bash
   sudo mkdir -p /var/www/nextcloud/data/remark42
   sudo chown www-data:www-data /var/www/nextcloud/data/remark42
   ```

4. **Add Apache proxy** (in your Nextcloud vhost):
   ```apache
   ProxyPass /comments http://127.0.0.1:8080
   ProxyPassReverse /comments http://127.0.0.1:8080
   ```

5. **Start service**:
   ```bash
   sudo systemctl daemon-reload
   sudo systemctl enable --now remark42
   ```

### Enable in Pico

Set the comments URL via OCC:
```bash
sudo -u www-data php occ config:app:set cms_pico comments_url --value="https://your-nextcloud.com/comments"
```

Comments will appear on all pages using the default theme.

### Import from Disqus

1. Export from Disqus: Admin > Community > Export
2. Import to Remark42:
   ```bash
   remark42 import --provider=disqus --file=disqus_export.xml --site=pico
   ```
