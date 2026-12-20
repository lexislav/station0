# Public URLs and HTTP caching

Every public page has **one URL**. Any other form of the path that finds the
same page answers a single `301` to it, with the query string kept. *(0.15.4)*

## The canonical form

- no trailing slash, except the home page `/`;
- slugs as stored: folder names (or translated slugs) are lower-case, so
  `/GUIDE` → `/guide`;
- no empty segments: `//guide//intro` → `/guide/intro`;
- on a multilingual site, the language prefix in lower case and the page's
  translated slug: `/EN/O-Nas/` → `/en/about-us` in one hop. The home page
  of a prefixed language is `/en`, not `/en/`. The default language has no
  prefix (see [multilingual.md](multilingual.md)).

| Request | Answer |
|---|---|
| `/guide/` | `301` → `/guide` |
| `/Guide?ref=x` | `301` → `/guide?ref=x` |
| `//guide` | `301` → `/guide` |
| `/en/O-NAS/` (translation with `Slug: about-us`) | `301` → `/en/about-us` |
| `/` · `/guide` · `/en/about-us` | `200` |

`PageController` decides this after it has found the page, so:

- Only `GET` and `HEAD` are redirected. Forms posting to a page path are
  never redirected (a `301` would turn the `POST` into a `GET`).
- A path that finds no page is a normal `404` (or a redirect rule of the
  `redirects` plugin). A page that is not live is `404` / `410` for
  visitors, so a draft doesn't reveal its URL; editors previewing it are
  redirected like everybody else.
- Everything that is not a page is left alone: `/media/…` and `/thumb/…`
  (file names may be case-sensitive), the admin, site action paths
  (`site/actions/`), the member sign-in routes under `access.loginPath`, and
  the public routes of plugins (`/robots.txt`, `/sitemap.xml`, `/llms.txt`,
  `/feed.xml` and `<stream>/feed.xml` of the `feed` plugin *(0.58)*,
  `/about.md`, …). Their paths are exact: `/hello/` for an action at
  `/hello` is a `404`.

Upper-case lookups: a path with upper-case letters is tried lower-cased
first, so `/GUIDE` finds the `guide` folder on any filesystem. A hand-made
folder with capitals (`About/`) is still served at its exact name on a
case-sensitive filesystem; prefer lower-case folder names (the admin always
creates them).

## Suffixes are not aliases

`/guide.html`, `/index.php`, `/guide/index.php` and similar are **not**
redirected to the page: they answer `404`. Station0 has never served pages
under such names, so there are no old links to keep, and a redirect would
only invent more URLs for crawlers. If a site moves from a system that used
them, add rules to the `redirects` plugin ([redirects.md](redirects.md)), e.g.
`from: '^/(.+)\.html$'`, `type: regex`, `to: /$1`.

## Host and scheme

Station0 sees only the path. Choosing one host (`www.` or not) and HTTPS
belongs to the web server, before PHP runs. Examples for `example.com`
without `www`:

```nginx
# nginx
server {
    listen 80;
    listen [::]:80;
    server_name example.com www.example.com;
    return 301 https://example.com$request_uri;
}
server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name www.example.com;
    # ssl_certificate …
    return 301 https://example.com$request_uri;
}
server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name example.com;
    root /var/www/site/public;
    location / {
        try_files $uri /index.php$is_args$args;
    }
    # location ~ \.php$ { fastcgi_pass … }
}
```

```apache
# Apache — public/.htaccess
RewriteEngine On

# https + no www
RewriteCond %{HTTPS} off [OR]
RewriteCond %{HTTP_HOST} ^www\. [NC]
RewriteRule ^ https://example.com%{REQUEST_URI} [L,R=301]

# Everything that is not a file goes to the front controller
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^ index.php [QSA,L]
```

Behind a proxy or load balancer that terminates TLS, test `X-Forwarded-Proto`
instead of `HTTPS`. Keep `baseUrl` (and the SEO plugin's `canonicalBase`) on
the same host and scheme.

## Behind a proxy *(0.37)*

Many hosts (Forpsi, Wedos, a Cloudflare / CDN front, a load balancer) pass
requests through a proxy: PHP then sees the **proxy's** address in
`REMOTE_ADDR`, and the visitor's in a header such as `X-Forwarded-For`.
Without being told, Station0 never believes that header — any browser can
send one. Tell it which proxies are yours:

```php
// site/config.php
'proxy' => [
    'trusted'     => 'auto',              // see below
    'ipHeader'    => 'X-Forwarded-For',   // default; or X-Real-IP, CF-Connecting-IP, Forwarded
    'protoHeader' => 'X-Forwarded-Proto', // default; '' = ignore
],
```

| `trusted` | Means |
|---|---|
| *(absent)* / `[]` | nothing is trusted: the address is `REMOTE_ADDR` (the default) |
| `'auto'` | private and loopback ranges (`10/8`, `172.16/12`, `192.168/16`, `127/8`, `100.64/10`, `169.254/16`, `::1`, `fc00::/7`, `fe80::/10`) — a proxy on the same machine or network |
| `['203.0.113.0/24', '2001:db8::/32', 'auto']` | these addresses / CIDRs (may include `auto`) — e.g. Cloudflare's published ranges |
| `'*'` | whatever connects is a proxy, one hop — only when the site **cannot** be reached except through the proxy |

**A forwarding header alone does not mean `REMOTE_ADDR` is a proxy.** Some
hosts rewrite `REMOTE_ADDR` to the visitor themselves (`mod_remoteip`,
Forpsi) and still pass `X-Real-IP` / `X-Forwarded-For` on. Compare the
header's value with `REMOTE_ADDR` first: when they are equal, PHP already
sees the visitor — leave `proxy` unset. Never use `'*'` then: it would make
the site take the header from whoever connects, so a client could pick its
own address and slip past the sign-in and password-reset rate limits.

Only when the connecting address is a trusted proxy is the header read,
**from the right**: the first address that is not one of your proxies is
the visitor. A client can put anything at the left of `X-Forwarded-For`;
only what your proxies appended counts (`1.2.3.4, 198.51.100.7` from your
proxy ⇒ `198.51.100.7`). An entry that is not an IP stops the walk.

The client address is used by the rate limits of the sign-in and
password-reset forms, member sign-in links, `ActionContext::ip()` in site
actions (throttling), Delight Auth, guest / member passes and the
analytics plugin. Read it in your own code with
`Station0\Support\ClientIp::fromRequest($request)` (request attribute
`station0.clientIp`; the connecting address is `station0.peerIp`).

`protoHeader`: when a trusted proxy says `https`, the request URI becomes
`https://…` for the app (redirects, canonical URLs). The `.htaccess`
redirect to https above still needs its own `X-Forwarded-Proto` test — it
runs before PHP.

The analytics plugin warns on **Tools → Traffic** when most page views come
with a forwarding header from an address PHP was not told to trust, and
shows the line to add.

# HTTP caching *(0.15.5)*

Station0 no longer starts a PHP session on every request. An anonymous
visitor reading a page gets no cookie, and the page can be cached by the
browser, a reverse proxy or a CDN.

## When a session starts

- the request already carries the session cookie (or the admin's
  "remember me" cookie);
- the admin (`adminPath`) and the member sign-in routes (`access.loginPath`);
- any `POST` / `PUT` / `PATCH` / `DELETE` (CSRF check);
- a site action (`site/actions/`) — state and flash messages;
- a template prints a CSRF token: `{{ csrf.name }}` / `{{ csrf.value }}`.
  `csrf.nameKey` / `csrf.valueKey` alone don't.

So a page with a form starts the session when it is rendered, and the form
posts back with a valid token, as before. Templates need no change. If a
template prints the token on every page (a sign-out form in the layout, for
example), wrap it in `{% if visitor.authenticated %}`, or every page becomes
private.

## Headers of a page

| Response | `Cache-Control` | Validator |
|---|---|---|
| anonymous, no session used | `public, max-age=0, must-revalidate` + `Vary: Cookie` | `Last-Modified`; `304` on `If-Modified-Since` |
| session used (form, admin signed in), signed-in visitor (pass, member, staff), a pass cookie set | `private, no-store` | — |
| preview of a non-live page | `private, no-store` + `X-Robots-Tag: noindex, nofollow` | — |
| `httpCache: false` in `site/config.php` | `no-cache` (anonymous) | — |

`max-age=0, must-revalidate` means a cache must ask the site every time, but
an unchanged page costs only a `304` with no body. `Last-Modified` is the
newest of:

- the page's own file (and its translation);
- every page and collection item the render read — the nav, `child_pages()`,
  `page()`, `collection()` — plus the folder holding each and every folder
  `child_pages()` / `nav_pages()` listed (a page added or deleted next to
  them); the times come from the content index ([content-index.md](content-index.md));
- the files under `site/templates/` and `site/lang/`;
- the last flush of the content cache: every save in the admin, a task,
  `php vendor/bin/console cache:clear`, a `PublishAt` / `ExpireAt` that
  passed.

A template whose output changes for other reasons (the current time, random
picks, data from outside) should not rely on it: set `'httpCache' => false`,
or run `cache:clear` when that data changes.

Other responses (the admin, actions, sign-in routes, 404s that used a
session) get `private, no-store` when they used the session and set no
`Cache-Control` of their own. `/media`, `/thumb` and plugin routes (`robots.txt`,
`sitemap.xml`, `llms.txt`, Markdown versions) send their own headers as
before.
