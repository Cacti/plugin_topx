# plugin_topx for Cacti

## TopX

Displays the highest and lowest values across your data sources (for example the
most-utilized CPUs or the busiest interfaces), driven entirely by Cacti's native
dsstats rollup tables. Supported data source definitions can combine or scale
metrics (for example errors + discards, or traffic in + out converted to bits).

This release modernizes the plugin to current Cacti 1.2.32 standards: prepared
statements with allowlisted identifiers, request validation and output escaping,
a strongly typed, PHPDoc-documented `includes/` API, theme-neutral CSS, organized
JavaScript, full `gettext` internationalization, a shipped-file `manifest.json`
with upgrade-time pruning, and a Pest test suite. See [CHANGELOG.md](CHANGELOG.md)
for details.

## Versions and compatibility

This README describes the current source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| Source branch | 1.3.2 | 1.2.32 |
| [Published 1.3.2](https://github.com/Cacti/plugin_topx/releases/tag/v1.3.2) | 1.3.2 | 1.2.32 |
| [Published 1.3.1](https://github.com/Cacti/plugin_topx/releases/tag/v1.3.1) | 1.3.1 | 1.2.32 |
| [Published 1.3](https://github.com/Cacti/plugin_topx/releases/tag/v1.3) | 1.3 | 1.2.32 |
| [Published 1.2](https://github.com/Cacti/plugin_topx/releases/tag/v1.2) | 1.2 | 1.2.32 |
| [Published 0.7](https://github.com/Cacti/plugin_topx/releases/tag/0.7) | 0.6 | 1.0.0 |

Use the published release's assets and tagged documentation when installing that
package. Branch code can include later changes. Cacti's own PHP and database
requirements also apply.

Install this plugin in **`<cacti-root>/plugins/topx`**, using the directory
name `topx` rather than `plugin_topx`.

## Requirements

- Cacti 1.2.32 or later
- DS Stats enabled and configured (Console → Settings → Data)

## Screenshots

The all-source **Overview** tab — a composable dashboard of catalogue stats,
an Uptime-by-Host chart and per-Data-Source ranking cards:

![TopX Overview dashboard](screenshots/topx_overview.png)

The per-source **Data Source** drilldown — rankings, a health-coloured ranking
chart, summary tiles, average/peak gauges and a value distribution:

![TopX Data Source drilldown](screenshots/topx_data_source.png)

## Installation

1. Copy the `topx` directory into Cacti's `plugins/` directory.
2. Ensure the files are readable by the web server user.
3. Enable the plugin (Console → Plugin Management).
4. Enable DS Stats if it is not already active.

Users who are not administrators need the **View TopX Charts** realm to open
the TopX page, and the **Manage TopX Data Sources** realm to manage source
definitions.

## Upgrade

Back up the Cacti database and the plugin directory before replacing files, and
test the update on a copy of the installation first.

1. Copy the new files over the existing `plugins/topx` directory.
2. Ensure the files are readable by the web server user.
3. Load any Cacti console page; the plugin's upgrade hook refreshes its
   registration, re-applies its (idempotent) schema, and prunes files that are
   no longer shipped (recorded in `manifest.json`).

Do not disable and uninstall the plugin as part of an upgrade: the uninstall
hook drops `plugin_topx_source` and `plugin_topx_average`, including customized
source definitions and stored averages.

## Site filter

The **Overview** toolbar has a multi-select **Site** filter. **All Sites** (the
default) is exclusive: choosing it clears every other choice, choosing a site
clears it, and clearing everything brings it back. Otherwise pick **No Site**
(devices without a site, or whose site no longer exists) and any Cacti sites.
On Cacti cores that ship select2 it uses core's "N Selected" multi-select,
otherwise a jQuery multiselect. It scopes the device-based figures: data source
counts, Uptime by Host and the per-data-source cards. The choice is remembered
for the session.

## Intropage integration

When the Intropage plugin is installed, TopX registers its Overview cards as
Intropage panels (class `topx`, `PANEL_USER`, refreshed every 5 minutes):

| Panel id | Title | Width (of Intropage's 3 columns) |
| --- | --- | --- |
| `topx_fleet_summary` | Catalogue Summary | 1 column |
| `topx_fleet_distribution` | Source Distribution | 1 column |
| `topx_fleet_uptime` | Uptime by Host | 1 column |
| `topx_fleet_types` | Data Sources | 1 column |
| `topx_fleet_src_<id>` | the data source name | 2 columns |

Every panel starts at Intropage's normal height and sizes its content the way
the core panels do: the user's "Number of lines" setting, doubled or tripled
when the panel is grown. Tables that do not fit end with a "+N more" line
linking to the TopX Overview.

There is one `topx_fleet_src_<id>` Rankings panel (top rows over the last day)
per configured TopX data source. Its alarm reflects the worst
Normal/Warning/Alert band among the ranked rows; the other panels stay grey.
Each panel links `css/intropage.css`, whose rules are all scoped to the panel's
`.topxIntropage` wrapper, because Intropage loads only the Card API stylesheet.

Panels register on install, re-sync on every poller run through the
`poller_bottom` hook (skipped while nothing changed, so adding or removing a data
source adds or removes its panel), and unregister on uninstall. A re-sync keeps
the enabled state an administrator set.

The panels are per-user (`PANEL_USER`): Intropage keeps one render per user,
and each render checks the **View TopX Charts** realm (`topx.php`) for that
user. A user without the realm sees a grey "You do not have permission to view
TopX." notice and no data, even if granted the panel in Intropage. If an
earlier build registered the panels as `PANEL_SYSTEM`, the sync re-registers
them as `PANEL_USER` and gives every user who placed one a result row of their
own, moving their dashboard placements onto it with the same position and
height. It then deletes the shared (user 0) render and its cached renders. The
next poller run fills the per-user rows through the realm check.

Every panel declares a `site` request variable (type `numeric_list` when the
installed Intropage supports it, otherwise `string`; default `-1`):
`-1` or empty is All Sites, `0` is No Site, a positive value is a site id, and
values may be combined as a comma list or an array of ints (e.g. `3,7,0`). When
Intropage passes it as `$panel['vars']['site']`, the panel is scoped like the
Overview's Site filter; poller runs render all sites.

## Adding your own data sources

Use **Console → Management → TopX Data Sources**. From there you can see every
Data Template (configured or not), filter by **Supported: All / Yes / No**, and
add, edit, delete, import or export the definitions — no PHP editing required.
Each definition points at a Data Template by its portable hash, describes how its
RRD fields combine (the metric expression) and how values are scaled and named
on the charts. See [HOW_TO_ADD_YOUR_DATA.md](HOW_TO_ADD_YOUR_DATA.md) for a
field-by-field description of the `plugin_topx_source` definition.

## Possible bugs or ideas?

Please open an issue on GitHub, or post to
https://forums.cacti.net/viewtopic.php?f=5&t=56129

## Author

Originally written by Petr Macek (petr.macek@kostax.cz). Maintained by the
Cacti Group.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).
