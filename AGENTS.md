# AI Coding Agent Instructions

These instructions are specific to the Cacti **TopX** plugin. General PHP rules for Cacti
repositories live in [`.github/instructions/php.instructions.md`](.github/instructions/php.instructions.md); this
file takes precedence where it is more specific.

## Priority guidelines

1. **Compatibility**: plugin `topx` version 1.2 (see `INFO`), requiring Cacti **1.2.32+**. CI runs
   against Cacti's `1.2.x` branch on PHP 8.2, 8.3, 8.4, 8.5 and 8.6. Write syntax for **PHP 8.2**
   (the lowest version CI tests) and do not rely on Cacti `develop`-only APIs.
2. **Codebase patterns first**: when this file is silent, follow the nearest existing code in the
   same file or directory rather than introducing a new style or abstraction.
3. **Security, then maintainability**: prepared SQL, allowlisted identifiers, validated input,
   context-correct escaping, realm checks and CSRF on every state change.
4. **Small, surgical changes**: no unrelated reformatting, renames or refactors.

## What the plugin does

TopX ranks data sources by average or peak values from Cacti's native **DS Stats** rollup tables
(e.g. busiest interfaces, highest CPU). It provides:

- `topx.php` — the TopX page: a composable **Overview** dashboard and a per-source **Data Source**
  drilldown, both built from draggable cards with AJAX refresh and per-user layout persistence.
- `topx_sources.php` — **Console → Management → TopX Data Sources**: add/edit/delete and XML
  import/export of source definitions (`plugin_topx_source`), keyed on the Data Template hash.

## Project structure

```
topx/                        # Repository root; installs to <cacti>/plugins/topx (not plugin_topx)
├── setup.php                # install/uninstall/upgrade, hooks, realms, schema, manifest pruning
├── topx.php                 # Web entry point (auth.php) for the dashboards; keep thin
├── topx_sources.php         # Web entry point (auth.php) for source management; keep thin
├── includes/
│   ├── functions.php        # Ranking/query/format helpers and identifier allowlists
│   ├── sources.php          # Source-definition CRUD, validation, import/export, label tokens
│   ├── dashboard.php        # Card rendering, AJAX card handlers, layout/refresh persistence
│   └── arrays.php           # Translated filter option arrays
├── js/
│   ├── cards.js             # Shared Cacti Card API controller (vendored copy, see below)
│   └── topx_dashboard.js    # TopX adapter over CactiCards + billboard.js charts
├── css/
│   ├── cards.css, card-widgets.css   # Shared Card API styles (vendored copies)
│   └── topx.css, topx_dashboard.css  # Plugin styles (theme-neutral)
├── locales/                 # gettext: build_gettext.sh, po/cacti.pot, po/*.po, LC_MESSAGES/*.mo
├── tests/                   # Pest suite: bootstrap-unit.php (stubs), Unit/, bin/ CI tooling
├── manifest.json            # Shipped-file manifest + tombstones for upgrade pruning
├── INFO, README.md, CHANGELOG.md, HOW_TO_ADD_YOUR_DATA.md
└── phpunit.xml
```

Every directory carries an `index.php` guard that only redirects; copy an existing one
(e.g. `css/index.php`) when adding a directory.

## Naming conventions

- Lifecycle functions use `plugin_topx_` (`plugin_topx_install()`, `plugin_topx_upgrade()`,
  `plugin_topx_uninstall()`, `plugin_topx_version()`, `plugin_topx_check_config()`).
- Everything else uses `topx_` (`topx_compute_ranking()`, `topx_source_save()`,
  `topx_overview_card_ajax()`, ...). Dashboard helpers use `topx_dashboard_*`, `topx_overview_*`
  and `topx_drilldown_*`.
- snake_case variables; reach Cacti paths through `$config['base_path']` / `$config['url_path']`.
- Functions that register realms must keep `install`, `upgrade` or `setup` in their name: Cacti
  only allows `api_plugin_register_realm()` from such callers.

## Code style

- PHP: tabs for indentation, braces on the same line, a space after control keywords, single
  quotes, short arrays, strict comparisons, scalar type declarations and PHPDoc on `includes/`
  functions (match the surrounding docblocks).
- JavaScript: ES5-compatible; no build step, no modules. `js/topx_dashboard.js` predates the jQuery
  rule below and still uses native DOM; apply the rule to new or edited code rather than rewriting
  that file just to comply.
  Read PHP-provided data from JSON data islands, never by inlining PHP into executable JS.
  - In new or edited code, use jQuery for DOM selection and manipulation, and always reference it through the `$` alias, for example `$('#id')`, `$('.class').addClass('active')`, and `$(document).on('click', '.selector', handler)`.
  - In new or edited code, do not use native DOM APIs to select or manipulate elements (`document.getElementById()`, `document.querySelector()`/`querySelectorAll()`, `getElementsByClassName()`, `innerHTML`, `classList`, `element.style`, `addEventListener()`, and similar), and do not write the long-form `jQuery(...)` in place of `$`.
  - Vendored and third-party libraries are exempt and must not be modified. This includes the libraries bundled with Cacti core (jQuery, jQuery UI, and the other third-party files under `include/js/`). `js/cards.js` is a copy of Cacti core's shared card library (`include/js/cards.js`); keep it identical to core and make changes there.
  - **Untrusted data:** Insert untrusted or user-supplied plain text with `.text()`, and set form control values with `.val()`. Pass untrusted values to `.attr()` only for fixed, inert attributes such as `title`, `alt`, or `aria-label`, with one exception: an untrusted URL may be assigned to `href` on an `<a>` element or `src` on an `<img>` element, but only after it is validated against an allowed scheme (for example `https:` or `http:`, never `javascript:` or `data:`) and, where appropriate, an allowed origin. Never put untrusted values in event-handler attributes (`onclick`, `onerror`, and the other `on*` attributes), `style`, or `srcdoc`, because the browser interprets those values as code. Keep the URLs of scripts, stylesheets, iframes, objects, and form `action` targets under application control. Never build them from untrusted input, because an allowed `https:` scheme does not make the fetched content safe. Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
  - **jQuery version:** Use the jQuery bundled with Cacti core. Do not add, vendor, or load from a CDN another copy of jQuery or jQuery UI. Cacti `develop` ships jQuery 4.x and Cacti 1.2.x ships jQuery 3.x, so write code that runs on both. Avoid the APIs removed in jQuery 4, such as `$.trim()`, `$.isArray()`, `$.isFunction()`, `$.isNumeric()`, `$.type()`, `$.parseJSON()`, and `$.now()`. Use native equivalents instead, such as `String.prototype.trim()`, `Array.isArray()`, `typeof`, `JSON.parse()`, and `Date.now()`.
- CSS: theme-neutral, using CSS custom properties and `currentColor`; no per-theme stylesheets.
- Line endings are LF (`.gitattributes` enforces `eol=lf`).
- Every PHP/JS/CSS file starts with the repository's GPL v2 header (see `setup.php`) crediting
  Petr Macek and The Cacti Group. Never copy headers from other projects.

## Shared Card API (vendored files)

`js/cards.js`, `css/cards.css` and `css/card-widgets.css` are **byte-identical copies** of Cacti's
`include/js/cards.js`, `include/css/cards.css` and `include/css/card-widgets.css` from the
`1.2.x` branch. `topx.php` loads them only when the running Cacti core does not ship its own
(`file_exists` gate).

- Do not edit these copies to change behavior. Fix the Card API in Cacti core first, then re-sync
  the file verbatim from `Cacti/cacti` `1.2.x` and mention the core PR in the commit message.
- Put TopX-specific behavior in `js/topx_dashboard.js` (the adapter passed to `CactiCards`) or in
  `css/topx_dashboard.css`, using the `.cc*` classes the Card API provides.

## Security standards

- **SQL**: always use `db_*_prepared()`. Identifiers cannot be bound, so route every dynamic
  table, column, direction or limit through the allowlists in `includes/functions.php`
  (`topx_age_table()`, `topx_order_column()`, `topx_sort_direction()`, `topx_record_limit()`).
  The edit form validates metric expressions with `topx_operation_is_executable()`; apply the same
  check on any new save path. Expression parts are bound as parameters, never interpolated.
- **Input**: use `get_filter_request_var()` / `get_request_var()` / `get_nfilter_request_var()`;
  never `$_GET`/`$_POST`/`$_REQUEST`. Validate against the arrays in `includes/arrays.php`.
- **Authorization**: `topx.php` requires the **Plugin TopX - View** realm; `topx_sources.php`
  requires **Manage TopX Data Sources**. Check realms server-side for every action, including AJAX.
- **CSRF**: state-changing requests (layout save, refresh save, source save/delete/import) go
  through Cacti's CSRF protection; AJAX posts include `__csrf_magic: csrfMagicToken`.
- **Output**: `html_escape()` / `__esc()` for HTML text, attribute-safe escaping for attributes,
  `json_encode()` with `JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP` for JSON.
  Inline `<script>` blocks carry the nonce from `plugin_topx_csp_nonce()`.
- **Files**: `topx_prune_files()` must keep refusing tombstones that traverse or resolve outside
  the plugin directory.
- **Logging**: `cacti_log(..., false, 'TOPX')`; never log credentials or full request payloads.

## Database and upgrades

- Tables: `plugin_topx_source` (source definitions) and `plugin_topx_average`. Data comes from
  Cacti's `data_source_stats_*` DS Stats tables.
- Provision schema with the idempotent `api_plugin_db_table_create()` /
  `api_plugin_db_add_column()` from **both** install and upgrade paths; no raw `CREATE`/`ALTER`.
- Upgrades must preserve existing source definitions. Uninstall drops both tables, so never
  document uninstall/reinstall as an upgrade path.
- New hooks or realms added in a release must also be registered from `plugin_topx_upgrade()`
  (`topx_upgrade_hooks()`, `topx_upgrade_management_realm()`) so in-place upgrades pick them up.
  Core only calls `plugin_topx_check_config()` on install/enable, so the upgrade also runs from
  `topx_show_tab()` and the entry points; it is guarded to run once per request.
- Grant new realms to administrators only, and only when the realm is created; never re-grant on
  later page loads. `db_column_exists()` caches per request, so re-check a column you just added
  with a direct query.

## Internationalization

Wrap every user-visible string in `__()`, `__esc()` or `__n()` with the `'topx'` text domain.
When a change adds or alters a translatable string, regenerate `locales/po/cacti.pot` with
`locales/build_gettext.sh` and commit it; CI (`tests/bin/check-i18n-pot.php`) fails otherwise.

## File manifest and upgrade pruning

`manifest.json` lists `expected` top-level entries (directories end in `/`), `tombstones` (paths
older versions shipped and upgrades must delete) and `whitelist` (user data never touched).
`tests/bin/validate-manifest.php` fails CI on drift. When you add, move or remove a top-level
file or directory, update `expected` and, for removals, add the old path to `tombstones` in the
same change. Do not leave local artifacts such as `.phpunit.cache/` or `coverage/` in the tree.

## Testing and coverage

- Tests are Pest (`tests/Unit/*Test.php`) and run standalone against the stubs in
  `tests/bootstrap-unit.php` (`db_*`, request, config, realm and HTML helpers backed by
  `$GLOBALS['__test_*']`). Extend those stubs rather than declaring Cacti functions in test files.
- `phpunit.xml` is strict (`beStrictAboutOutputDuringTests`, `failOnRisky`, `failOnWarning`):
  capture rendered output with `ob_start()` / `ob_get_clean()` and assert on it.
- **CI enforces 100% coverage of changed lines** in `includes/` and `setup.php`
  (`tests/bin/patch-coverage.php`). Every new or modified statement needs a test that executes it
  and asserts its behavior. Keep testable logic in `includes/`; only true web entry points and
  redirect-only `index.php` guards belong in the script's `$unmeasured_allowlist`, each with a
  one-line justification.
- Run locally from the plugin directory (inside a Cacti tree or standalone):

  ```sh
  XDEBUG_MODE=coverage <cacti>/include/vendor/bin/pest --configuration=phpunit.xml \
    --coverage-clover=/tmp/topx-clover.xml
  php tests/bin/patch-coverage.php /tmp/topx-clover.xml origin/main 100
  php tests/bin/validate-manifest.php
  ```

## CI

`.github/workflows/plugin-ci-workflow.yml` installs Cacti `1.2.x` with MariaDB on `ubuntu-22.04`
(pinned until Cacti 1.2.x's `cacti.sql` works with Ubuntu 26's MySQL client), then runs manifest
validation, PHP lint, the `.pot` check, Pest with xdebug coverage, the patch-coverage gate and a
real poller run whose log must be error-free. A separate `upgrade-test` job installs TopX 0.7,
swaps in the branch and runs `tests/bin/check-upgrade.php`, which verifies the in-place upgrade
(schema, data migration, realms, grants, hooks) against the database; extend it whenever an
upgrade step changes. CodeQL scans JavaScript.

- Pin every third-party action to a full commit SHA with a version comment, and keep them current.
- Do not add a plugin-local `composer.json`/`composer.lock`, `.phpstan.neon` or
  `.php-cs-fixer.php`; CI uses Cacti's toolchain and a shared Pest harness.
- Prefer Cacti's `cacti_count()` / `cacti_sizeof()` over raw `count()` / `sizeof()`.

## Changelog

Add a line under the current version in `CHANGELOG.md` for user-visible changes, following the
existing entry style (e.g. `* feature: ...`).

## References

- [Cacti 1.2.x](https://github.com/Cacti/cacti/tree/1.2.x) (Card API source: `include/js/cards.js`)
- `README.md`, `CHANGELOG.md`, `HOW_TO_ADD_YOUR_DATA.md`
