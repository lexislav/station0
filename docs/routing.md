# Public URLs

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
