# Plugins

> **Experimental** (station0 ≥ 0.10). The API may still change while the
> first two or three plugins are built on it.

A plugin is an optional feature that a site turns on in `site/config.php`.
A plugin that is not listed is never loaded: none of its classes, routes,
middleware or services exist. With an empty list the app does what it
always did.

Plugins are trusted PHP, like site tasks. They are not sandboxed, and there
is no marketplace, auto-discovery or on/off switch in the admin. Admins see
the enabled plugins under **Site Settings → Plugins**, with a link to each
plugin's settings page where it has one ([Settings](#settings)).

## Enabling

```php
// site/config.php
'plugins' => [
    'redirects' => ['log404' => true],          // bundled: src/Plugin/Redirects
    \Acme\Station0Sitemap\Plugin::class => [],  // from a Composer package
    'forms' => false,                           // listed but off
],
```

- **Short name** (`[a-z][a-z0-9_-]*`): a plugin bundled with station0,
  `Station0\Plugin\<StudlyName>\Plugin` (`seo-meta` →
  `Station0\Plugin\SeoMeta\Plugin`).
- **Anything else** is a fully qualified class name, usually from a Composer
  package.
- **Order** in the array is the registration order. It decides the order of
  middleware, 404 resolvers, admin tabs, panels and badges.
- **Options** are the plugin's own config. A `BasePlugin` merges them over
  its `defaults()` and checks them in `configure()`.

A plugin that cannot load is written to `writable/logs/app.log`
(`Plugin '…' skipped: …`) and left out. This happens for an unknown name, a
missing class, a class that is not a `Plugin`, a station0 version mismatch,
or a constructor or `register()` that throws. The rest of the site keeps
running. A plugin whose `register()` throws halfway leaves nothing behind.

`php vendor/bin/console plugins:list` shows the enabled plugins, their
console commands and their migrations.

Bundled plugins:

| Name | What |
|---|---|
| `redirects` | Redirect manager: automatic redirects on slug change / move, rules, 404 log ([redirects.md](redirects.md)) |
| `seo` | Head tags, sitemap, robots.txt with an AI policy, llms.txt, Markdown versions, IndexNow ([seo.md](seo.md)) |
| `analytics` | Cookieless visitor statistics: Traffic page, dashboard widget, page panel ([analytics.md](analytics.md)) |
| `feed` | RSS / Atom feeds of streams, autodiscovery, `feeds()` ([feed.md](feed.md)) |

## Writing a plugin

`src/Plugin/Redirects/` is a complete example that uses most of the API.

```php
<?php // src/Plugin.php in acme/station0-hello

namespace Acme\Hello;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;
use Station0\Service\Page;

final class Plugin extends BasePlugin
{
    public function name(): string
    {
        return 'hello';                       // admin routes: /admin/hello/…
    }

    protected function defaults(): array
    {
        return ['greeting' => 'Hello'];
    }

    protected function configure(array $config): array
    {
        if (!is_string($config['greeting'])) {
            throw new \InvalidArgumentException('greeting must be a string');
        }
        return $config;
    }

    public function register(Registrar $r): void
    {
        $greeting = $this->config('greeting');

        $r->service(Greeter::class, fn ($c) => new Greeter($c->get(\PDO::class), $greeting));

        $r->publicRoutes(function ($app) use ($r) {
            $app->get('/hello', function (Request $request, Response $response) use ($r) {
                $response->getBody()->write($r->get(Greeter::class)->greet());
                return $response;
            });
        });

        $r->templates('hello', __DIR__ . '/../templates');
        $r->adminRoutes(function ($group) use ($r) {
            $group->get('', fn ($request, $response) => $r->get(\Slim\Views\Twig::class)
                ->render($response, '@hello/admin.twig', ['activeNav' => 'plugin-hello']));
        }, 'editor');
        $r->adminNav('hello_tab', null, 'editor', '👋');
        $r->translations(['en' => ['hello_tab' => 'Hello'], 'cs' => ['hello_tab' => 'Ahoj']]);

        $r->on('page.saved', fn (array $event) => $r->get(Greeter::class)->remember($event['path']));
        $r->migration('001-greetings', 'CREATE TABLE hello_greetings (path TEXT PRIMARY KEY, at TEXT)');
        $r->command('hello:stats', function (array $args) use ($r): int {
            echo $r->get(Greeter::class)->count() . "\n";
            return 0;
        }, 'Counts the greeted pages');

        $r->contentBadge('page', fn (Page $page) => $r->get(Greeter::class)->seen($page->urlPath)
            ? ['label' => '👋', 'title' => 'Greeted'] : null);
    }
}
```

### The contract

```php
interface Station0\Plugin\Plugin
{
    public function name(): string;                 // [a-z][a-z0-9-]*, unique, not a core admin path (pages, users …)
    public function register(Registrar $r): void;   // declare everything; no I/O
}
```

The class is constructed with its options array: `new $class($options)`.
Extend `Station0\Plugin\BasePlugin` for `defaults()`, `configure()` and
`config($key)`.

### Rules for `register()`

- **Declare only.** `register()` runs on every request for every enabled
  plugin, the same rule as the top level of a task file. Do not read files,
  open the database or call services there. Build heavy things in services.
  They are lazy and built only when something asks for them.
- **Reach services at runtime through `$r->get($id)`.** It works in every
  callback that runs after boot: routes, listeners, resolvers, Twig
  functions, panel data, badges, commands and `when`. It does not work
  inside `register()` itself.
- **Slim binds route and middleware closures to the container.** Inside
  them, `$this` is the container, not your plugin. Capture what you need
  with `use`.
- **Plugin services cannot replace core ones.** A `service()` id that the
  core already defines is logged and ignored.

## Registrar

| Method | Effect |
|---|---|
| `service(id, factory)` | PHP-DI definition. `factory` gets the container, as in `Bootstrap` |
| `publicRoutes(fn ($app))` | public routes, registered before site actions and the page catch-all |
| `adminRoutes(fn ($group), role = 'admin')` | routes under `{adminPath}/{name}`, behind the admin sign-in and `RoleMiddleware` (admin always passes) |
| `middleware(mw, when = null)` | global middleware (see below) |
| `on(pattern, fn (array $payload, string $event))` | content event listener (see [Events](#events)) |
| `notFound(fn ($request, $response, string $path, int $status): ?Response)` | runs before a page 404/410 or a `/media` 404 is rendered. The first non-null response wins |
| `twigFunction(name, callable, options)`, `twigFilter(…)`, `twigGlobal(name, value)` | for site and admin templates |
| `templates(namespace, dir)` | `@namespace/…` templates |
| `adminNav(label, url = null, role = 'admin', icon = null)` | admin menu tab. `url` is relative to the admin path (`null` = `/{name}`). `label` may be a translation key. Its `data-nav` id is `plugin-{name}` (`-2`, `-3` … for more), so pass `activeNav: 'plugin-{name}'` from your pages |
| `contentPanel(target, id, label, template, data, role = null)` | panel on the page or collection-item edit form (see below) |
| `contentBadge(target, provider, role = null)` | small label on a list row (see below) |
| `dashboardWidget(id, label, template, data, role = null, size = 'half', lazy = false, settings = [], optional = false)` | a box on the admin dashboard (see [Dashboard widgets](#dashboard-widgets)) |
| `command(name, fn (array $args): ?int, help)` | `php vendor/bin/console {name} …`. It gets the arguments after the name and returns the exit code (`null` = 0) |
| `migration(id, sql)` | SQLite schema change, applied once (see below) |
| `translations(['en' => […], 'cs' => […]])` | merged into the admin's `t`. Core keys win, so prefix yours (`hello_…`) |
| `head(fn (array $context): ?string)` | markup for the public `<head>`, printed by `{{ head_tags() }}` (see below) |
| `pageFields(target, id, label, schema, role = null, placement = 'seo')` | a section of fields in the page edit form, saved with the page (see below) |
| `fieldDefault(target, field, fn (array $user): mixed)` | what a template's own page field starts with on the new-page form (see [Field defaults](#field-defaults)) |
| `settings(schema, role = 'admin', label = null)` | options an admin may change in the admin, at `{adminPath}/{name}/settings` (see [Settings](#settings)) |
| `reservePaths('/robots.txt', '*.md', …)` | public paths (or `*.ext` suffixes) the plugin answers. The redirect manager refuses rules from them. A closure stands for paths known only at runtime (`fn () => '/' . $key . '.txt'`; it returns a path, a list or null) |

`$r->adminUrl('/x')` returns `{adminPath}/{name}/x`.

Role checks follow the ladder `admin` ⊃ `chief-editor` ⊃ `editor` ⊃
`contributor`: `'editor'` admits chief editors and admins but not
contributors (≥ 0.52); pass `'contributor'` to reach every admin account
(`null` on panels, badges, widgets and page fields does the same).

### Middleware

The middleware can be a container id or class name (resolved lazily), a PSR-15
instance, or a Slim closure `fn ($request, $handler)`. Plugin middleware
wraps routing. It sits inside the CSRF guard and the visitor middleware, so
error pages, sessions and `visitor` are already set up. The first declared
middleware runs first.

`when` is called **once at boot**. When it returns false, the middleware is
not added at all, so it costs nothing on that request. The redirect manager
uses this to add its middleware only when force rules exist:

```php
$r->middleware(ForceRedirects::class, fn () => $r->get(RuleSet::class)->hasForce());
```

### Head tags

`head_tags()` is a core Twig function, so a site layout can always call it,
whether or not a plugin contributes anything:

```twig
<head>
    <meta charset="utf-8">
    <title>{% block title %}{{ app.name }}{% endblock %}</title>
    {{ head_tags() }}
</head>
```

Without contributors it prints nothing. Each `head()` contributor returns
HTML, and the outputs are joined one per line in plugin order:

```php
$r->head(function (array $c): ?string {
    if ($c['page'] === null || $c['status'] !== 200) {
        return null;                                   // error pages: nothing
    }
    $url = 'https://example.com' . $c['page']->publicPath;
    return '<link rel="canonical" href="' . htmlspecialchars($url, ENT_QUOTES) . '">';
});
```

`$context` holds `page` (`?Page`; null on 404/410 pages), `fields` (the
template's page fields), `status` (200, or the error page's 404 / 410),
`preview` (a non-live page shown to an editor), `path` (the request path),
`lang`, `request` (the PSR-7 request, as the plugin middleware passed it on;
null in the console) and `vars` (the calling template's whole context).
**Escape every value** — the output is printed as is. A contributor that
throws is logged and left out; the page still renders.

### Page fields

Values that belong to the page itself (an SEO description, a share image, a
`noindex` switch) are declared as a section of the page edit form. They are
saved with the page, get the page's media upload, and are edited per
language like template page fields:

```php
$r->pageFields('page', 'meta', 'seo_section_label', [
    'description' => ['type' => 'textarea', 'label' => 'Description'],
    'image'       => ['type' => 'image', 'label' => 'Share image'],
    'noindex'     => ['type' => 'boolean', 'label' => 'Hide from search engines'],
    'canonical'   => ['type' => 'text', 'label' => 'Canonical URL', 'translate' => false],
], 'editor');
```

- **Schema.** Dict form with the same types as a template's `fields:`
  (`text`, `textarea`, `image`, `file`, `number`, `select` incl.
  `options_from`, `boolean`, `color`, `list`). Field names are
  `[A-Za-z][A-Za-z0-9_]*`, unique within the plugin (case-insensitive).
- **Storage.** Front matter under the plugin's prefix: field `description` of
  plugin `seo` is stored as `Seo_description` (`seo_description` in
  `Page::$extra`; `PluginFields::prefix()`), so it cannot clash with page
  metadata. One key has one owner: a plugin whose stored key an earlier
  plugin already uses (`my-plugin` + `x` and `my` + `plugin_x` are both
  `my_plugin_x`) is logged and skipped, and a template page field with the
  key of an enabled plugin's field is logged and dropped from the form and
  from `fields`. Don't start template field names with a plugin's prefix at
  all: a later version of the plugin may add that field. A `boolean` that is off (and has no true `default`)
  is not written, except in a translation, where `false` overrides the
  default language.
- **Options from a function** *(≥ 0.68.6)*. A `select` can offer the plugin's
  own data: see "Options from a function" below.
- **Reading.** `$r->get(PluginFields::class)->values('seo', $page)` returns
  the typed values keyed by your own field names (`description`, …);
  `resolved()` also turns `image` / `file` references into `/media` URLs.
  Template page fields (`fields`, `page_fields()`) stay template-only.
- **Targets** as for panels, pages only: `page`, `page:/blog`,
  `page@article`. The new-page form has no path yet, so it shows only
  `page` and `page@template` sections; on save, only the fields of
  sections that target the page are written.
- **Languages.** Fields are translatable unless they say `translate:
  false`; those are edited in the default language only and shared by every
  translation, like template page fields.
- **Placement** *(≥ 0.68.4)*. Where the form shows the section, as the last
  argument: `'seo'` (default) = the *SEO & sharing* tab, `'meta'` = a card of
  its own in the right column, `'content'` = the first content tab, under the
  template's own fields and above the content blocks. It holds for every
  template, also one without `tabs:`, without fields of its own or with
  `blocks: false`, and changes nothing about storage, roles or languages:

  ```php
  $r->pageFields('page@author', 'account', 'account_section', [
      'login' => ['type' => 'text', 'label' => 'User name', 'translate' => false],
  ], 'chief-editor', placement: 'meta');
  ```

  Another value is an error: the plugin is logged and skipped. Station0 before
  0.68.4 doesn't know the argument and skips the plugin too, so a package that
  uses it says so in `extra.station0.requires`.
- **Roles.** `role` hides the section from users without that role, and
  their saves leave its values alone. Admin always passes.
- **Search** *(≥ 0.68.7)*. Texts of plugin fields can be found with the site's
  public search, except in sections for a role above `editor`. `search: false`
  on a field leaves it out, `search: true` puts it in ([search.md](search.md)).
  Before 0.68.7 the values were indexed whatever the role.
- **Labels.** The section label, field labels and a select's `placeholder`
  *(≥ 0.68.6)* (list item fields too) may be keys of your `translations()`;
  unknown keys are shown as written.
- Collection items are not supported yet.

#### Options from a function

*(≥ 0.68.6)* `options` of a `select` may be a closure that returns them, for
example the site's user accounts:

```php
$r->pageFields('page@author', 'account', 'account_section', [
    'login' => [
        'type' => 'select', 'label' => 'account_login', 'translate' => false,
        'placeholder' => 'account_none',
        'options' => fn (): array => $r->get(AuthorAccounts::class)->options(),
    ],
], 'chief-editor', placement: 'meta');
```

- **What it returns.** The same as written options: a list (`['jana', 'petr']`),
  a map (`['jana' => 'Jana Nováková']`) or `[['value' => 'jana', 'label' =>
  'Jana Nováková', 'group' => 'Active'], …]`; groups come in the order of their
  first option. Labels and groups are shown as returned, never translated.
  Use the third form when values may be numbers: PHP turns numeric keys of a map
  into integers, and keys 0, 1, 2… make it a list.
- **When it runs.** When a page form opens and when versions of the page are
  compared (history, review, edit conflict), at most once per request. Not on
  the public site, not in `register()`, not on a plain save, and never for a
  user without the section's role: the options are not in that user's page.
- **What is stored** is the value alone. A save does not check it against the
  options, so check it where you use it.
- **Empty choice.** There always is one: `placeholder`, else `—`.
- **A value no longer offered** is shown as "(not found)" and stays until the
  editor picks something else.
- **Errors.** When the function throws or returns something else than an array,
  the form opens with the stored value and a note, and `app.log` says why.
- **Many options.** From 15 on, the select is searched by typing (case and
  diacritics ignored).
- It also works with `multiple: true` and in the `item` fields of a `list`; not
  together with `options_from`, and not in plugin or widget settings.
- An older Station0 ignores the function and offers nothing, so say what you
  need in `extra.station0.requires`.

### Field defaults

*(≥ 0.67)* A `default` in a template's manifest is the same for everybody.
`fieldDefault()` gives a template's own page field a start value that depends
on who is signed in, for example the editor's author page:

```php
$r->fieldDefault('page@article', 'author',
    fn (array $user): ?string => $r->get(AuthorAccounts::class)->profileOf($user['id']));
```

- **When.** Only on the form of a new page, wherever the manifest's `default`
  would apply: when the form opens, and after a template switch for the fields
  the previous template didn't have. A field the editor cleared stays empty
  when the form comes back with an error. Stored pages, translations, the save
  itself and content written by tasks or by hand are never touched.
- **Target.** `page` or `page@template`. A new page has no path yet, so
  `page:/blog` is refused. The field name is case-insensitive; templates
  without the field are skipped.
- **Callback.** It gets the signed-in user (`id`, `email`, `roles`, `role`,
  `isAdmin`, `isChief`) and runs each time the form opens, so keep it cheap.
  `null` means no opinion: the next plugin is asked, then the manifest's
  `default` applies. `''` starts the field empty.
- **Value.** Whatever the field stores: an option value for a `select` (the
  item's slug for `options_from: collection:…`), a list for `multiple: true`.
  A value the field can't hold (an option it doesn't offer, such as a draft
  item, or a word in a `number`) is logged and counts as `null`; a multiple
  select keeps the options it offers. Selects inside `list` rows are not
  checked.
- **Required fields.** A prefilled value satisfies `required: true`. Without
  one a draft saves and publishing is refused, as usual.
- **Errors.** A callback that throws is logged and skipped; the form opens.
- Fields of `pageFields()` sections, block fields and collection items are not
  covered.

### Settings

Options that a site's admins should change without editing
`site/config.php` (an analytics ID, a banner text, the `seo` plugin's AI
crawler policy) are declared with `settings()`:

```php
$r->settings([
    'ai.training' => ['type' => 'boolean', 'label' => 'seo_setting_ai_training',
                      'help' => 'seo_setting_ai_training_help', 'default' => true],
    'trackingId'  => ['type' => 'text', 'label' => 'Tracking ID'],
    'mode'        => ['type' => 'select', 'label' => 'Mode', 'options' => ['light' => 'Light', 'full' => 'Full']],
], 'admin', 'hello_settings');
```

- **Keys are option paths.** `ai.training` sets `$options['ai']['training']`;
  `trackingId` a top-level option. Paths may not overlap (`ai` and
  `ai.training`).
- **Types:** `text`, `textarea`, `number` (`min`, `max`, `step`), `boolean`,
  `color`, `select` (static `options`: `[a, b]`, `{a: A}` or
  `[{value, label}]`). `default` is the value shown when the plugin has no
  such option (a `BasePlugin` shows its `config()` value); `help` is a line
  under the input. `label`, `help` and option labels may be keys of your
  `translations()`.
- **The page.** `{adminPath}/{name}/settings`, behind the admin sign-in and
  `role` (admin always passes), with CSRF. It is linked from
  **Site Settings → Plugins**, which only admins see; for an `editor` role
  add a tab yourself: `adminNav('hello_settings', '/hello/settings', 'editor')`.
  Don't declare your own `/settings` admin route next to it.
- **Storage.** `site/content/_plugins/{name}.yaml`, a flat map of the paths
  that differ from the plugin without saved settings (written under a lock,
  replaced as a whole; nothing left ⇒ the file is removed). It travels with the
  content, like `_redirects.yaml`.
- **Precedence.** `defaults()` ← saved settings ← the plugin's entry in
  `site/config.php`. A key set in the config wins: its input is read-only,
  with a note to change it there. A saved value for such a key is ignored.
- **Effect.** Saved values are merged into the options **before** the plugin
  is constructed, so `config()` and `register()` see them on the next
  request — there is nothing to reload. Saving flushes the content cache.
- **Validation.** On save a changed value must fit its field: a `select`
  value must be one of its options (`''` only when it is an option or the
  plugin's default), a `number` within `min` / `max` and on `step` (counted
  from `min`), a `color` `#rrggbb` or empty. Anything else is a 422 with the
  field's label. Then the plugin is built with the new options; an
  exception from its constructor (`BasePlugin::configure()`) refuses the
  save with a 422 and its message, and the form keeps the input. A saved file the plugin refuses
  later (hand-edited, or the plugin's rules changed) is logged
  (`Plugin '…': saved settings ignored: …`) and the plugin runs on its config.
- Uploads, lists and `options_from` selects are not supported in settings yet.

### Reserved paths

A plugin that answers root files (`/robots.txt`, `/sitemap.xml`,
`/llms.txt`) declares them with `reservePaths()`. The redirect manager then
refuses rules from these paths (and below), so a force rule cannot hide
them. A suffix form reserves every path with that file extension:
`reservePaths('*.md')` (the `seo` plugin's Markdown versions). A **physical file wins** over a plugin route: the web server (and the
skeleton's `php -S` router) serves `public/robots.txt` (or the web root you use, e.g. `www/`) before PHP runs, so
remove the static file when a plugin should generate it.

### Content panels

Plugins often keep data *about* a page or a collection item outside its
front matter, such as redirects that point to it, form submissions or SEO
checks. A panel shows that data on the item's own edit form.

```php
$r->contentPanel('page', 'redirects', 'redirects_panel', '@redirects/panel.twig',
    fn (?Page $page, array $user): ?array => $page === null
        ? ['new' => true]                                   // unsaved page
        : $r->get(RedirectIndex::class)->incoming($page->urlPath));
```

- **Targets.** `page` matches every page, `page:/blog` matches /blog and its
  subtree, `page:=/blog` matches /blog only (`page:=/` = the home page), and
  `page@article` matches pages with that template. These can be
  combined: `page:/blog@article`. For collection items, `collectionItem`
  matches every item and `collectionItem:products` matches one collection
  (wildcards allowed).
- **`data(?entity, array $user): ?array`** is called each time the edit form
  renders, so keep it cheap: read a precomputed index, don't scan
  everything. Returning `null` hides the panel. On a new, unsaved page or
  item, `entity` is `null`. Narrowed targets then never match, and plain
  ones can show "available after the first save". `$user` holds `id`,
  `email`, `roles` (names), `role` (the highest admin role), `isAdmin` and
  `isChief` (admin or chief editor).
- **The template** gets `entity`, `data`, `csrf`, `panel` (`plugin`, `id`,
  `label`) and `pluginUrl` (`{adminPath}/{name}`).
- **Placement.** Panels render as collapsible sections below the edit form,
  in registration order.
- **Panels are self-contained.** A panel does not take part in the form's
  save. It acts through the plugin's own admin routes, so a plugin cannot
  break saving a page. Values that must be saved with the page belong in
  page fields. The page includes a small helper that POSTs with the admin's
  CSRF fields:

  ```js
  station0.post(pluginUrl + '/rules', { from: '/old', to: '/new' })
      .then(r => r.json()).then(…);
  ```

- **Errors.** A panel whose `data()` or template throws shows "Panel failed
  to load", and the error goes to the log. The rest of the form still works.
- **Roles.** `role` hides the panel from users without that role. Admin
  always passes.

### Scripts in admin templates (CSP nonce)

Since 0.27 the admin sends `Content-Security-Policy: … script-src 'self'
'nonce-…'` — no `'unsafe-inline'`. The browser runs an admin page's
scripts only when they are

- **files from the site's own origin** — `<script src="…">` (the
  plugin serves them through an admin route or `public/`; never a CDN), or
- **inline `<script>` blocks with this request's nonce**:

  ```twig
  <script nonce="{{ csp_nonce() }}">
      document.querySelector('#hello-panel button').addEventListener('click', …);
  </script>
  ```

  `csp_nonce()` is a Twig function (a new value on every request; it works
  in any template — `@hello/…` included). PHP code that writes a script
  tag itself gets the same value from the container:
  `$r->get(\Station0\Support\CspNonce::class)->attribute()` (=
  `nonce="…"`) or `->value()`.

What never runs in the admin, nonce or not: inline event-handler
attributes (`onclick="…"`, `onsubmit="…"`, `onerror="…"` …) and
`javascript:` URLs. Attach listeners from a nonce'd block instead, or use
the declarative attributes the admin's own `admin.js` handles on every
admin page:

| Attribute | Effect |
|---|---|
| `<form data-confirm="Delete it?">` | `confirm()` before the submit; Cancel stops it |
| `<button type="submit" data-confirm="Discard it?">` | `confirm()` before that one submit (≥ 0.57) |
| `<img data-hide-broken>` | hidden when the image fails to load |
| `<input data-mirror="other-id">` | copies its value into `#other-id` on input |

A plugin template from before 0.27 whose inline `<script>` lacks the nonce
**stops working silently**: the browser blocks the script and logs
"Executing inline script violates the following Content Security Policy
directive" in the console — buttons do nothing, panels never load their
data. Add `nonce="{{ csp_nonce() }}"` to each block and replace `on…=`
attributes. JSON data blocks (`<script type="application/json">`) are not
executed and need no nonce. The CSP applies to admin paths only; public
pages (`head()` contributions) are not affected.

### Dates, numbers and sizes in admin templates

The admin prints dates, numbers and file sizes in its own language
(`admin_locale`). Use the same filters in a plugin's admin templates
instead of `|date('…')` or `|number_format(…)`:

| Filter | English | Czech |
|---|---|---|
| `{{ row.at\|admin_date }}` | Dec 23, 2026 | 23. 12. 2026 |
| `{{ row.at\|admin_datetime }}` | Dec 23, 2026 19:42 | 23. 12. 2026 19:42 |
| `{{ row.hits\|admin_number }}` | 1,234 | 1 234 |
| `{{ row.rate\|admin_number(1) }}` | 2.5 | 2,5 |
| `{{ file.size\|admin_size }}` | 2.5 MB | 2,5 MB |

- A date value is a timestamp, a date text or a `DateTime`, shown in the
  site's timezone; `null`, `''` and text that is no date print nothing.
- `admin_number` without an argument keeps the value's own decimals (at
  most three), with one it prints exactly that many.
- The spaces are non-breaking, so a value never breaks across two lines —
  compare with `\u{A0}` in tests.
- An admin language without its own formats gets the English ones.
- Keep `<time datetime="{{ row.at|date('c') }}">`, input values, `style`
  numbers and CSV in their machine formats.

In PHP the same methods are on the service
`$r->get(\Station0\Support\LocalFormat::class)`: `date()`, `dateTime()`,
`number()`, `size()`. In scripts on the page and collection-item forms,
`Station0Upload.formatSize(bytes)`. The filters are for the admin: public
templates format dates with Twig's `|date`.

### Content badges

```php
$r->contentBadge('page', fn (Page $page): ?array =>
    ($n = $r->get(RedirectIndex::class)->count($page->urlPath)) > 0
        ? ['label' => "↪ {$n}", 'title' => "{$n} redirects", 'tone' => 'info']
        : null);
```

Badges appear on rows in the Structure tree, in group views, in stream
record lists and in a collection's item list. The provider runs **once per
row**, so it must be O(1) against a cached index. `tone` is `info`
(default), `warn` or `danger`.

### Dashboard widgets

```php
$r->dashboardWidget('visits', 'hello_widget_title', '@hello/widget.twig',
    fn (array $user): ?array => ['today' => $r->get(Greeter::class)->today()],
    'editor',   // role; null = everyone who may enter the admin
    'half',     // third | half (default) | full
    lazy: true); // load after the page (≥ 0.65), default false
```

```twig
{# @hello/widget.twig — gets data, widget {plugin, id, label, size, settings} and pluginUrl #}
<p><strong>{{ data.today }}</strong> greetings today</p>
<p><a href="{{ pluginUrl }}">All greetings →</a></p>
```

Widgets sit below the dashboard's own boxes, in plugin order (config order,
then declaration order), unless the site orders, resizes or hides them as
`{plugin}:{id}` in `_dashboard.yaml` or with *Adjust* *(≥ 0.65,
[dashboard.md](dashboard.md))*; where boxes are set, a new widget waits in *Add box*
marked *new*. The grid is made of thirds and halves; `full` takes the
whole row. Below 761 px every widget is one column. The core draws the box
and its title (`label`, a translation key or plain text); the template only
fills the body. Use the admin's design tokens (`var(--surface)`,
`var(--text-muted)`, `var(--accent)` …), never hex colors, so the widget
follows light and dark mode. A `<style>` block in the template is fine.

- **`lazy: true`** *(≥ 0.65)* gives the box a request of its own after the page
  (`GET {adminPath}/dashboard/box/{plugin}/{id}`): the dashboard shows at once and
  the box fills in. Use it for data from a database or a service. The role is
  checked again there, `data()` null removes the box, a failure shows *Try
  again*. A `<style>` works in such a template, a `<script>` does not run.
- **`settings`** *(≥ 0.65)* gives each placed box its own settings, and lets the
  widget be placed more than once. They are set in the dashboard's edit mode:

  ```php
  $r->dashboardWidget('latest', 'hello_latest', '@hello/latest.twig',
      fn (array $user, array $set): array => $r->get(Greeter::class)->latest($set['section'], $set['count']),
      settings: [
          'section' => ['type' => 'select', 'label' => 'hello_section', 'options_from' => 'streams', 'placeholder' => 'hello_all'],
          'count'   => ['type' => 'number', 'label' => 'hello_count', 'default' => 5, 'min' => 1, 'max' => 20, 'step' => 1],
      ]);
  ```

  Types: `text`, `number`, `boolean`, `select` with static `options`, or with
  `options_from: streams`. That one lists the streams the user may open; the value
  is the page path, `''` = none chosen. Labels, option labels and `placeholder` may be
  translation keys. `data` gets every value as its second argument, typed and
  checked, and the template has them in `widget.settings`. The chosen stream is
  added to the box's title. A stream that is gone or closed to the user hides the
  box before `data` runs; what `data` returns from inside a stream is yours to check.
  Give every `number` a `default`. A widget without `settings` is called with the
  user only.
- **`optional: true`** *(≥ 0.65)*: the widget is offered in *Add box* but does not show
  on a dashboard nobody arranged.
- **`data(array $user)`** runs on every dashboard view, so keep it cheap
  (aggregates, a cached index) or make the widget lazy. `null` hides the widget (nothing to show,
  feature switched off).
- **Errors.** A `data()` or template that throws is logged
  (`Plugin '…' dashboard widget '…' failed`) and the widget is left out —
  the dashboard always renders.
- **Roles.** `role` hides the widget from users without that role. Admin
  always passes.
- `widget.size` is the width in use, which the site may have changed.
- `id` is `[a-z0-9][a-z0-9_-]*`, unique per plugin; the box gets
  `id="widget-{plugin}-{id}"`, further copies `-2`, `-3` ….
  Style by class, not by that id.

The bundled `redirects` plugin shows the 404 misses of the last 14 days
(while `log404` is on); `analytics` shows visitors today / in 7 days.

For charts, `Station0\Support\Charts` renders inline SVG (`spark()`,
`bars()` with a comparison line) styled by classes, so a template colours
it with tokens. Pass the `LocalFormat` service as `bars(…, format: $format)`
and the scale and default tooltips follow the admin's language.

### Migrations

```php
$r->migration('001-log', 'CREATE TABLE hello_log (path TEXT PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 0)');
```

Pending migrations are applied when the SQLite connection is first opened in
a request or console run. This happens only if some enabled plugin declares
migrations. Each one runs in a transaction under SQLite's write lock (so
no `BEGIN` / `COMMIT` in the SQL) and is recorded in `station0_migrations` as
`{plugin}.{id}`; of two simultaneous first requests one applies it and the
other skips it. A migration that fails is logged
and retried on the next connection. Never edit a shipped migration; add a
new id.

**Main database or a file of its own?** Migrations put a plugin's tables into
the main database, next to the accounts. That is the right place for data
that must not be lost and is written now and then. Give data its own SQLite
file only when all three hold: ordinary visitors (or bots) cause the writes,
there are many of them, and losing the data does no harm — counters, logs,
statistics. SQLite locks a whole file for a write, so such writes would hold
up sign-ins, and on network storage every write is a chance of damage. Then
open the file on first use with `Support\Sqlite::open()`, write through
`Support\AfterResponse`, catch every failure, and replace a damaged file
(`Sqlite::isCorrupt()`, `Sqlite::replace()`). `Redirects\Log`,
`Analytics\Store` and the core's `SearchLog` work this way. Not one file per
plugin by default: each file is one more to open, lock and back up.

## Events

The admin dispatches content events into `Station0\Support\Events` after a
change is stored. Plugin listeners run first. Site tasks subscribed with
`on` run after them, through `TaskHooks`, which is one listener for
everything. The event names and payloads are the ones task hooks use:

| Event | Payload |
|---|---|
| `page.saved` | `path`, `title`, `template`, `status`, `created`, `previous_path` (renamed); from a translation tab also `lang`, `translation_created`, `public_path`, `previous_public_path` (translated slug changed); `revision: true` when a pending revision was published (≥ 0.57) |
| `page.moved` | `path`, `previous_path`, `redirect` (bool, the answer to the move question; true when not asked) |
| `page.submitted`, `page.approved`, `page.returned` (≥ 0.52) | the `page.saved` payload (`path`, `title`, `template`, `status`, a translation's `lang`) + `by` (acting user id), `created_by`, `note` (the return note); `revision: true` for a pending revision (≥ 0.57) |
| `page.deleted` | `path`, `title`, `template`, `status`, `subpages` (folder paths of the sub-pages deleted with it, ≥ 0.56), `live`, `public_paths`, `on_delete` (≥ 0.53) |
| `page.translation.deleted` | `path`, `title`, `template`, `status`, `lang` |
| `user.deleted` (≥ 0.68) | `user_id`, `email`, `username`, `roles` (names), `by` (`admin`, or `self` for a member on the site) — after the account is gone, so a task or plugin can erase its own data about the person; the run record of a task does not keep the address and the name |
| `visibility.changed` | `pages` (list of `path`, `lang`, `transition` = `publish` / `expire`, `at`), `items` (`collection`, `slug`, `lang`, `transition`, `at`) — scheduled `PublishAt` / `ExpireAt` that passed; fired by `VisibilityHorizon` in the first request after the moment, public requests included |
| `collection.item.saved` | `collection`, `slug`, `title`, `created`, `previous_slug` (renamed); `revision: true` when a pending revision was published (≥ 0.57) |
| `collection.item.deleted` | `collection`, `slug`, `title` |
| `collection.item.translation.deleted` | `collection`, `slug`, `title`, `lang` |
| `collection.item.submitted`, `.approved`, `.returned` (≥ 0.52) | `collection`, `slug`, `title`, `status`, `by`, `created_by`, `note`; `revision: true` for a pending revision (≥ 0.57) |

`lang` is there only when the event is about a translation; the default
language never has one. `collection.item.*` events follow the same rule.

Patterns: `page.*`, `*`, `page.saved:/blog` (path prefix, `previous_path`
counts too) and `collection.item.saved:prod*`. A listener that throws is
logged, and the admin action still succeeds. Changes made by tasks or
plugins through the repositories fire no events.

## Composer packages

```json
{
    "name": "acme/station0-hello",
    "type": "station0-plugin",
    "autoload": { "psr-4": { "Acme\\Hello\\": "src/" } },
    "extra": { "station0": { "requires": "^0.10" } }
}
```

When the installed station0 is a tagged release that does not satisfy
`extra.station0.requires`, the plugin is skipped with a log line. Supported
constraints are `^`, `~`, comparisons, `x.y.*`, spaces or commas for AND,
and `||`. Dev installs (`dev-main`) skip the check.

## Not in this version

- Moving existing features (tasks, actions, members-only access,
  thumbnails) into plugins.
- Plugin-provided block types. Blocks stay site templates.
- Panels that join the page form's save (use page fields).
- Plugin fields on collection items.
- Admin menu sections for plugin tabs, plugin kinds (system / feature),
  site-local plugins in `site/plugins/` and a form-helper API for custom
  plugin screens (`TODO/plugin-admin-layer.md`).
