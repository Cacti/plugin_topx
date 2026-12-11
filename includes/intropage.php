<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group, Inc.                           |
 | Copyright (C) 2015-2026 Petr Macek                                      |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Intropage integration: publishes the TopX Overview cards as Intropage
 * panels through Intropage's panel registration API. Every call into that API
 * is guarded so TopX keeps working when Intropage is absent or disabled.
 */

include_once(__DIR__ . '/dashboard.php');
include_once(__DIR__ . '/sources.php');


/**
 * Cuts a string to a byte length without splitting a multibyte character,
 * marking a cut with an ellipsis. Panel names and descriptions are capped in
 * bytes by Intropage.
 *
 * @param string $text  The text to shorten.
 * @param int    $bytes The maximum length in bytes.
 *
 * @return string The text, shortened when longer than $bytes.
 */
function topx_intropage_truncate(string $text, int $bytes): string {
	if (strlen($text) <= $bytes) {
		return $text;
	}

	return rtrim(mb_strcut($text, 0, $bytes - 3, 'UTF-8')) . '...';
}

/**
 * The Intropage panel definitions: one per fixed Overview card (summary,
 * distribution, uptime, types), each one dashboard column wide, plus one
 * two-column Rankings panel per configured TopX data source, keyed
 * topx_fleet_src_<source id>.
 *
 * @return array A list of intropage_register_panel() definitions.
 */
function topx_intropage_panels(): array {
	$meta = topx_overview_card_meta();

	$descriptions = [
		'summary'      => __('Counts of TopX data source types and data sources.', 'topx'),
		'distribution' => __('Supported versus unsupported TopX data source types.', 'topx'),
		'uptime'       => __('Devices grouped by their current uptime.', 'topx'),
		'types'        => __('Every TopX data source type with its data source count.', 'topx'),
	];

	$panels = [];

	foreach ($descriptions as $key => $description) {
		$panels[] = topx_intropage_panel('topx_fleet_' . $key, (string) $meta[$key]['title'], $description, 'quarter-panel');
	}

	$sources = db_fetch_assoc('SELECT id, dt_name
		FROM plugin_topx_source
		ORDER BY id');

	foreach ($sources as $source) {
		$panels[] = topx_intropage_panel(
			'topx_fleet_src_' . (int) $source['id'],
			(string) $source['dt_name'],
			__('TopX rankings for %s.', (string) $source['dt_name'], 'topx'),
			'half-panel'
		);
	}

	return $panels;
}

/**
 * The request variable type for the panels' site selection: Intropage's
 * numeric_list when the installed Intropage supports it, otherwise string,
 * since older releases reject unknown types and with them the whole panel.
 *
 * @return string 'numeric_list' or 'string'.
 */
function topx_intropage_site_var_type(): string {
	return (function_exists('intropage_registration_request_var_types') && isset(intropage_registration_request_var_types()['numeric_list'])) ? 'numeric_list' : 'string';
}

/**
 * Builds a single TopX Intropage panel definition.
 *
 * @param string $panel_id    The panel id.
 * @param string $name        The panel title.
 * @param string $description The panel description.
 * @param string $width       The Intropage width: 'quarter-panel' (one of the
 *                            three dashboard columns) or 'half-panel' (two).
 *
 * @return array The intropage_register_panel() definition. Every panel starts
 *               at the 'normal' height; users grow it with Intropage's arrow.
 */
function topx_intropage_panel(string $panel_id, string $name, string $description, string $width): array {
	return [
		'panel_id'     => $panel_id,
		'plugin'       => 'topx',
		'name'         => topx_intropage_truncate($name, 30),
		'description'  => topx_intropage_truncate($description, 200),
		'class'        => 'topx',
		'level'        => defined('PANEL_SYSTEM') ? PANEL_SYSTEM : 0,
		'width'        => $width,
		'height'       => 'normal',
		'refresh'      => 300,
		'trefresh'     => 0,
		'update_func'  => 'topx_intropage_update',
		'include_file' => 'plugins/topx/includes/intropage.php',
		'enabled'      => true,
		'request_vars' => [['name' => 'site', 'type' => topx_intropage_site_var_type(), 'required' => false, 'default' => '-1']],
	];
}

/**
 * The plugin version from INFO, part of the registration hash so an upgrade
 * re-registers the panels.
 *
 * @return string The version, or '' when INFO cannot be read.
 */
function topx_intropage_version(): string {
	$info = @parse_ini_file(dirname(__DIR__) . '/INFO', true);

	return (string) ($info['info']['version'] ?? '');
}

/**
 * The stylesheet link prefixed to every TopX panel. Intropage loads only the
 * shared Card API stylesheet, so css/intropage.css styles the TopX classes the
 * panels use, scoped to the .topxIntropage panel wrapper. The plugin version is
 * a cache-buster.
 *
 * @return string The <link> element.
 *
 * @global array $config Cacti global configuration array.
 */
function topx_intropage_css_link(): string {
	global $config;

	return "<link rel='stylesheet' href='" . html_escape($config['url_path'] . 'plugins/topx/css/intropage.css?v=' . rawurlencode(topx_intropage_version())) . "'>";
}

/**
 * Registers the TopX panels with Intropage. Cheap when nothing changed: the
 * definitions and plugin version are hashed and the work is skipped while the
 * stored hash and the registered panel count still match. Panels of data
 * sources that no longer exist are unregistered. A panel that is already
 * registered keeps its enabled state, so a re-sync never re-enables a panel an
 * administrator disabled; only new panels start enabled. Called on install
 * (forced) and from the poller_bottom hook.
 *
 * @param bool $force Register even when the stored hash matches.
 *
 * @return void
 */
function topx_intropage_sync(bool $force = false): void {
	if (!function_exists('intropage_register_panel')) {
		return;
	}

	$panels     = topx_intropage_panels();
	$hash       = sha1(json_encode($panels) . topx_intropage_version());
	$enabled = [];

	foreach (intropage_get_panel_registrations('topx') as $row) {
		$enabled[$row['panel_id']] = (bool) ($row['enabled'] ?? true);
	}

	$registered = array_keys($enabled);

	if (!$force && read_config_option('topx_intropage_sync') === $hash && cacti_sizeof($registered) === cacti_sizeof($panels)) {
		return;
	}

	foreach (array_diff($registered, array_column($panels, 'panel_id')) as $stale) {
		intropage_unregister_panel($stale);
	}

	$ok = true;

	foreach ($panels as $panel) {
		if (isset($enabled[$panel['panel_id']])) {
			$panel['enabled'] = $enabled[$panel['panel_id']];
		}

		$result = intropage_register_panel($panel);

		if ($result !== true) {
			$ok = false;

			cacti_log('WARNING: TopX could not register Intropage panel ' . $panel['panel_id'] . ': ' . implode(' ', (array) $result), false, 'TOPX');
		}
	}

	if ($ok) {
		set_config_option('topx_intropage_sync', $hash);
	}
}

/**
 * Removes every TopX panel from Intropage and forgets the registration hash.
 * Called on uninstall.
 *
 * @return void
 */
function topx_intropage_unregister(): void {
	if (function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('topx');
	}

	db_execute_prepared('DELETE FROM settings
		WHERE name = ?',
		['topx_intropage_sync']);
}

/**
 * Maps a TopX card severity to an Intropage alarm colour.
 *
 * @param string $severity The severity (alert, warning, normal, none, ...).
 *
 * @return string 'red', 'yellow', 'green' or 'grey'.
 */
function topx_intropage_alarm(string $severity): string {
	return match ($severity) {
		'alert', 'crit', 'critical', 'down', 'error' => 'red',
		'warning', 'warn'                            => 'yellow',
		'normal', 'ok', 'up'                         => 'green',
		default                                      => 'grey',
	};
}

/**
 * The worst health band among a data source's ranked rows, for sources that
 * define Normal/Warning/Alert thresholds. Rows without a DS Stats sample (a
 * null value, e.g. the template's own row or a device not yet sampled) are
 * skipped rather than counted as zero.
 *
 * @param array $payload A topx_drilldown_payload() result.
 *
 * @return string 'alert', 'warning', 'normal' or 'none' without thresholds or
 *                measured rows.
 */
function topx_intropage_severity(array $payload): string {
	if (!topx_source_has_range($payload['source'])) {
		return 'none';
	}

	$rank  = ['normal' => 0, 'warning' => 1, 'alert' => 2];
	$worst = 'none';

	foreach ($payload['rows'] as $row) {
		if (!isset($row['xvalue'])) {
			continue;
		}

		$band = topx_range_class((float) $row['xvalue'], $payload['source']);

		if (isset($rank[$band]) && ($worst === 'none' || $rank[$band] > $rank[$worst])) {
			$worst = $band;
		}
	}

	return $worst;
}

/**
 * The row budget of a panel, the way Intropage's core panels size themselves:
 * the user's "Number of lines" setting, doubled or tripled for taller panels.
 * Falls back to 5 when Intropage's helper is not loaded.
 *
 * @param array $panel   The Intropage panel (carries its height).
 * @param int   $user_id The user the panel is rendered for.
 *
 * @return int The number of rows the panel body may use.
 */
function topx_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? (int) get_panel_lines_count((string) ($panel['height'] ?? 'normal'), (int) $user_id) : 5;
}

/**
 * Renders a TopX panel's body and severity within a row budget. Fixed cards
 * reuse the Overview card renderer in embed mode; data source panels reuse the
 * drilldown Rankings card over the last day, showing as many top rows as fit,
 * and take their alarm from the same ranking. Cut tables end with a "+N more"
 * line.
 *
 * @param string $panel_id The panel id.
 * @param int[]  $sites    The normalized site ids (empty for All Sites).
 * @param int    $lines    The row budget (see topx_intropage_lines()).
 *
 * @return array{html: string, severity: string}
 */
function topx_intropage_render(string $panel_id, array $sites, int $lines = 5): array {
	if (read_config_option('dsstats_enable') != 'on') {
		return ['html' => '<p>' . __esc('Please enable and configure DS Stats to use TopX.', 'topx') . '</p>', 'severity' => 'none'];
	}

	if (preg_match('/^topx_fleet_src_([0-9]+)$/', $panel_id, $matches)) {
		$ds_key = -1 * (int) $matches[1];
		$list   = topx_get_ds_list();

		if (!isset($list[$ds_key]) || $list[$ds_key]['supported'] !== 'true') {
			return ['html' => '<p class="ccEmpty">' . __esc('This data source is no longer available.', 'topx') . '</p>', 'severity' => 'none'];
		}

		$ds      = ['key' => $ds_key, 'supported' => true, 'entry' => $list[$ds_key]];
		$filter  = array_merge(topx_overview_card_filter($list[$ds_key]), ['records' => 0, 'span' => 86400]);
		$payload = topx_drilldown_payload($ds, $filter, $sites);

		return [
			'html'     => topx_drilldown_card_body('rankings', $ds, $filter, $sites, $lines, $payload),
			'severity' => topx_intropage_severity($payload),
		];
	}

	$key = substr($panel_id, strlen('topx_fleet_'));

	if (!str_starts_with($panel_id, 'topx_fleet_') || !array_key_exists($key, topx_overview_card_meta())) {
		return ['html' => '<p>' . __esc('Unknown TopX panel.', 'topx') . '</p>', 'severity' => 'none'];
	}

	return ['html' => topx_overview_card_body($key, $sites, true, $lines), 'severity' => 'none'];
}

/**
 * Intropage update_func for every TopX panel. TopX panels are PANEL_SYSTEM
 * panels, so they render fleet-wide and Intropage's panel grants control who
 * sees them. A Site selection passed by Intropage in $panel['vars']['site']
 * (an array of ints or a comma list) scopes the device-based figures; such a
 * filtered render is marked transient, so Intropage's save_panel_result()
 * buffers it for the current request instead of overwriting the shared,
 * fleet-wide stored result.
 *
 * @param array $panel   The Intropage panel (panel_id, id, vars, ...).
 * @param int   $user_id The user the panel is rendered for (0 from the poller).
 *
 * @return void
 *
 * @global array $config Cacti global configuration array.
 */
function topx_intropage_update(array $panel, int $user_id): void {
	global $config;

	$sites  = topx_site_normalize($panel['vars']['site'] ?? '-1');
	$result = topx_intropage_render((string) ($panel['panel_id'] ?? ''), $sites, topx_intropage_lines($panel, $user_id));
	$html   = topx_intropage_css_link() . '<div class="topxIntropage">' . $result['html'] . '</div>';

	if (strlen($html) > 60000) {
		$html = '<p>' . __esc('Too much data to show here.', 'topx') . ' <a class="pic" href="' . html_escape($config['url_path'] . 'plugins/topx/topx.php?action=dashboard') . '">' . __esc('Open the TopX Overview', 'topx') . '</a></p>';
	}

	$panel['data']  = $html;
	$panel['alarm'] = topx_intropage_alarm($result['severity']);

	if (cacti_sizeof($sites)) {
		$panel['transient'] = true;
	}

	save_panel_result($panel, $user_id);
}
