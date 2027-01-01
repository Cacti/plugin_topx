# Changelog

All notable changes to the TopX plugin are documented in this file.

## 1.3.2

* issue#45: Show the mean of the ranked sums as the average of the traffic and the errors and discards data sources, instead of the mean of the ratio between the two fields
* issue#45: Rank only the field that a single-field Metric Expression names, and accept a bare field name such as `traffic_in`; before, every field of the Data Template was ranked, and a bare name returned nothing
* issue#45: Leave data sources without a value out of the rankings, so a Bottom list shows the lowest measured data sources instead of empty rows
* issue#33: Restore the nine default data sources on new MySQL 8 installations

## 1.3.1

* issue#29: Read only the AVERAGE consolidation rows (`cf = 0`) from Cacti 1.3's dsstats tables (Cacti 1.2.x tables have no `cf` column and are queried as before). The daily, weekly, monthly and yearly tables also hold MAX rows, so the percentage and combined (errors/discards, traffic, `A+B`) rankings failed with "Subquery returns more than 1 row" and the other rankings counted every data source twice; the Intropage poller then crashed and Cacti disabled the plugin. A failed ranking query now yields an empty ranking instead of a fatal TypeError.
* feature#28: Make the Summary stat tiles open the list behind each number, on the Overview and in the Intropage panel: **Source Types**, **Supported** and **Unsupported** open **TopX Data Sources** (Has Data Sources, matching Supported filter and Site), **Data Sources** opens Cacti's **Data Sources** page (all filters cleared, Site carried), and, for All Sites, a data source's **Summary** card on the Overview opens its drilldown with the same Records/Order (the drilldown has no Site filter). Tiles link only for users holding the target page's realm. The **Unsupported** count no longer includes supported templates, and **TopX Data Sources** gains a **Site** filter so its counts match the Overview's Site selection.

## 1.3

* issue#23: Rename the **Plugin TopX - View** realm to **View TopX Charts** and list it under the **Normal User** role on the user/group Permissions tab; list **Manage TopX Data Sources** under **General Administration**. Existing grants are kept, and both realm names are now translatable.
* feature#24: Share the TopX Overview cards with Intropage: register them as Intropage panels (per user, checked against the **View TopX Charts** realm) when Intropage is installed: Catalogue Summary, Source Distribution, Uptime by Host, Data Sources, and a Rankings panel for each configured data source (`topx_fleet_src_<id>`). Panels register on install, re-sync from a new `poller_bottom` hook (hash-checked, and added on upgrade for existing installs) so added or removed data sources follow, and unregister on uninstall.
* feature#24: Add a multi-select **Site** filter to the Overview (All Sites when nothing is selected, **No Site**, or any combination of Cacti sites). It scopes the device-based figures (data source counts, uptime and the data source rankings) and is remembered for the session.
* dev#13: Sync css/card-widgets.css with the Cacti core Card API stylesheet (Cacti/cacti#9088, Cacti/cacti#9095): add the card_sparkline() trend line styles
* dev#19: Sync css/card-widgets.css with the Cacti core Card API stylesheet (Cacti/cacti#9322, Cacti/cacti#9323): add the donut, progress ring, box plot, column chart, multi-line and waffle widgets, a stat change indicator, severity colours for the distribution and mini bars, and a shared series palette

## 1.2

* feature: Upgrade in place from 0.7 without disabling and re-enabling the plugin. The upgrade now also runs from the TopX tab and pages (0.7 never registered `config_arrays`), back-registers the missing hooks, rewrites 0.7's legacy `topx.php,` view realm row, migrates the decimal places into `final_decimals`, and grants the new **Manage TopX Data Sources** realm once, to administrators (holders of Users/Groups) only.

* feature: Converge the TopX Overview and Data Source drilldown dashboards onto the shared Cacti dashboarding Card API (`js/cards.js` + `css/cards.css` + `css/card-widgets.css`, byte-identical to the other plugins so the bundle can be promoted into Cacti core). The dashboards now use the standardized `.cc*` card chrome and the shared `.cc*` chart-widget primitives (gauges, tiles, stacked bars, bullets) instead of the plugin's own `topxDash*`/`topxGauge*`/`topxFleetTile*` classes; the per-dashboard controller (`js/topx_dashboard.js`) becomes a thin adapter over the shared CactiCards controller while keeping TopX's extras — sortable card tables, the billboard charts, the data-source/timespan/record selectors and the in-place auto-refresh coordinated with Cacti's page-refresh timer. The bundled copies load only on cores that do not already ship them in `include/` (`file_exists` gate).

* feature: Add a **Console → Management → TopX Data Sources** interface to manage supported definitions (Search / Supported / Has-Data-Sources filters, add, edit, delete, and XML import/export keyed on the Data Template hash) with no PHP editing.
* feature: Show each template's support state as a **Supported / Not Supported** pill, and open the editor pre-pointed at a template when you click an unconfigured one.
* feature: Flag definitions whose stored hash matches no installed template as "(template not installed)" instead of showing a blank template.
* feature: Allow a single Data Template to carry multiple independent definitions, each its own grid row and dashboard entry.
* feature: Give the Data Source editor clickable token helpers for the Metric Expression fields and the Chart Label Pattern (host and `|query_<field>|` tokens).
* feature: Add an **Edit Rule / Add Rule** link on the drilldown toolbar and a live preview of the definition's cards in the editor.
* feature: Extend the `plugin_topx_source` schema with `range_type`, `range_normal`/`warning`/`alert` thresholds, a declarative `chart_label`, and an `id` primary key, all added idempotently on upgrade.
* feature: Name chart items with Cacti "suggested value" `|token|` substitution (e.g. `|host_description| - |query_ifName|`), falling back to a derived short label.
* feature: Apply a trailing `/N` divisor in the Metric Expression (e.g. `uptime=uptime/8640000`) to the average, ranking and chart axis.
* feature: Default the Metric Expression to `field=field` for single-field templates and validate range threshold ordering on save.
* feature: Clarify the editor's display formatting with **Display Format** (Static Unit / Division by Unit Ladder), a dedicated **Decimal Places** dropdown, and a **Display Unit Ladder** shown only for the Division format.
* feature: Compose the **Overview** tab from individual supported Data Source cards via the Add card dropdown, with a shared **TopX** record-limit selector that governs only the data-source cards.
* feature: Add a **Supported** toggle to the Overview toolbar (on by default) that filters the Data Sources card to list only supported sources; unchecking it reveals unsupported sources as well. The choice is remembered for the session.
* feature: Extend the **TopX** record-limit selector with **Bottom 5/10/20/50** options (ordered Top, then Bottom, then All) that rank the lowest values instead of the highest by flipping the ranking direction.
* feature: Rework the UI into draggable card dashboards (Overview + per-source Drilldown) on the shared Cacti card engine, with per-card tools, a timespan selector, auto-refresh and per-user layout persistence.
* feature: Show the Ranking Chart average and peak on each bar as a bullet-style bar with vivid, theme-appropriate health colours, a green band that runs up to the Warning threshold, and a Peak/Avg legend.
* feature: Render a plain, theme-legible Peak/Average bullet for sources with no health range instead of painting every bar as an alert.
* feature: Improve Ranking Chart readability with short axis labels (full name on hover), the source's own unit on the axis, locale-formatted values, and a height that grows with the record count.
* feature: Use an ordered red→green range for the Uptime-by-Host chart and theme-friendly categorical colours elsewhere.
* feature: Only list and count data sources that are actually in use, excluding unused templates.
* feature: Replace the fixed "age" filter with Cacti's standard timespan selector while keeping the data source, records, order and "what" filters.
* feature: Extract the ranking computation into `topx_compute_ranking()` with timespan-to-bucket and uptime-bucketing helpers and unit coverage.
* feature: Render the TopX tab pages with `general_header()` so they show as a tab without the Console left-hand menu.
* feature: Replace every string-concatenated SQL query with prepared statements and allowlisted dynamic identifiers.
* feature: Validate all request input through Cacti request helpers, escape all output, and CSRF-protect every save, bulk-action and import.
* feature: Restructure the plugin API into a strongly typed, PHPDoc-documented `includes/` directory.
* feature: Make `setup.php` register the `config_arrays` hook, provision its schema idempotently, seed defaults only when empty, and grant the management realm on upgrade so in-place upgrades avoid a 401.
* feature: Internationalize every user-facing string with the `topx` text domain and add the `locales/` gettext tree.
* feature: Consolidate per-theme CSS into a single theme-neutral `css/topx.css` and migrate charts from the bundled Chart.js to Cacti's billboard.js, rendered from CSP-nonced JSON data islands.
* feature: Add a `manifest.json` with upgrade-time file pruning, a Pest test suite, and the shared CI tooling, workflows and templates.

## 0.7

- Limit display graph for more than 50 records.
- Add sort by peak.

## 0.6

- Add arithmetical operation again.
- Bug fixes.
- Graph display optimization.

## 0.5

- Add theme support.
- Remove custom data source poller code, using native dsstats.
- Remove arithmetical operation (dsstats did not support this).

## 0.4

- Add Chart.js graphs.
- Add human readable values.
- Fix empty source.

## 0.3

- Rewrite for Cacti 1.x.

## 0.2

- Fixed error - logging too much.

## 0.1

- Beginning.
