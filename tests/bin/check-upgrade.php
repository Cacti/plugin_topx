<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Verifies an in-place upgrade from TopX 0.7 against a real Cacti install. |
 | Run from the Cacti root after 0.7 was installed and enabled and this     |
 | branch's files replaced it:                                             |
 |   php plugins/topx/tests/bin/check-upgrade.php                          |
 | Seeds the realm row exactly as older cores stored 0.7's registration,   |
 | runs the upgrade the way a console page load does, then checks schema,  |
 | realms, grants and hooks. Non-zero exit on any failed check.            |
 +-------------------------------------------------------------------------+
*/

chdir(dirname(__DIR__, 4));

include('./include/cli_check.php');

$failures = [];

function topx_check(bool $ok, string $what): void {
	global $failures;

	print ($ok ? 'ok   ' : 'FAIL ') . $what . PHP_EOL;

	if (!$ok) {
		$failures[] = $what;
	}
}

function topx_has_grant(int $user_id, int $realm_id): bool {
	return (bool) db_fetch_cell_prepared('SELECT COUNT(*) FROM user_auth_realm WHERE user_id = ? AND realm_id = ?',
		[$user_id, $realm_id + 100]);
}

/*
 * 0.7 called api_plugin_register_realm('topx', 'topx.php,', 'Plugin topx - view').
 * Older cores stored that file string verbatim; current cores reject the empty
 * trailing entry, so recreate the row real 0.7 installs carry. Admin (1) and
 * guest (3, a plain viewer without Users/Groups) can both view TopX.
 */
db_execute("DELETE FROM plugin_realms WHERE plugin = 'topx'");
db_execute("INSERT INTO plugin_realms (plugin, file, display) VALUES ('topx', 'topx.php,', 'Plugin topx - view')");

$legacy_realm = (int) db_fetch_insert_id();

db_execute_prepared('REPLACE INTO user_auth_realm (user_id, realm_id) VALUES (1, ?), (3, ?)',
	[$legacy_realm + 100, $legacy_realm + 100]);

$sources_before = (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_topx_source');

topx_check($sources_before > 0, "0.7 seeded its source definitions ($sources_before rows)");
topx_check(!db_fetch_cell("SELECT COUNT(*) FROM plugin_hooks WHERE name = 'topx' AND hook = 'config_arrays'"),
	'0.7 left config_arrays unregistered');

// A console page load: the tab hook 0.7 registered runs plugin_topx_upgrade().
$_SERVER['SCRIPT_NAME'] = 'index.php';

include_once('./plugins/topx/setup.php');

plugin_topx_upgrade();

$info = plugin_topx_version();

topx_check(db_fetch_cell("SELECT version FROM plugin_config WHERE directory = 'topx'") === $info['version'],
	'plugin_config records version ' . $info['version']);

foreach (['id', 'range_type', 'range_normal', 'range_warning', 'range_alert', 'chart_label', 'final_decimals'] as $column) {
	// Query directly: db_column_exists() caches answers for the whole request.
	topx_check((bool) db_fetch_cell("SHOW COLUMNS FROM plugin_topx_source LIKE '$column'"), "plugin_topx_source has column $column");
}

topx_check((int) db_fetch_cell('SELECT COUNT(*) FROM plugin_topx_source') === $sources_before,
	'existing source definitions are preserved');

$load = db_fetch_row("SELECT final_number, final_decimals FROM plugin_topx_source WHERE operation = 'load_1min=load_1min'");

topx_check(($load['final_decimals'] ?? null) === '2' && ($load['final_number'] ?? null) === '',
	'strip-mode decimal places are migrated from final_number to final_decimals');
topx_check(!db_fetch_cell("SELECT COUNT(*) FROM plugin_topx_source WHERE final_operation = '/' AND final_decimals != '2'"),
	'divide-mode sources get the default two decimal places');

$view = db_fetch_row("SELECT id, file, display FROM plugin_realms WHERE plugin = 'topx' AND file LIKE 'topx.php%'");

topx_check(cacti_sizeof($view) && (int) $view['id'] === $legacy_realm, 'the legacy view realm row is kept, not duplicated');
topx_check(($view['file'] ?? '') === 'topx.php', "the view realm file is normalized to 'topx.php'");
topx_check(($view['display'] ?? '') === 'View TopX Charts', 'the view realm label is updated');

$mgmt = (int) db_fetch_cell("SELECT id FROM plugin_realms WHERE plugin = 'topx' AND file = 'topx_sources.php'");

topx_check($mgmt > 0, 'the management realm is registered');
topx_check(topx_has_grant(1, $mgmt), 'the administrator is granted the management realm');
topx_check(!topx_has_grant(3, $mgmt), 'a plain viewer is not granted the management realm');
topx_check(topx_has_grant(3, $legacy_realm), 'the viewer keeps the view realm');

foreach (['config_arrays', 'draw_navigation_text', 'poller_bottom'] as $hook) {
	topx_check((int) db_fetch_cell_prepared("SELECT status FROM plugin_hooks WHERE name = 'topx' AND hook = ?", [$hook]) === 1,
		"hook $hook is registered and enabled");
}

// A revoked management grant must survive later page loads.
db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id = 1 AND realm_id = ?', [$mgmt + 100]);

$GLOBALS['topx_upgrade_checked'] = false;

plugin_topx_upgrade();

topx_check(!topx_has_grant(1, $mgmt), 'a revoked management grant is not re-granted on the next page load');

if ($failures !== []) {
	print PHP_EOL . count($failures) . ' upgrade check(s) failed.' . PHP_EOL;

	exit(1);
}

print PHP_EOL . 'Upgrade from 0.7 verified.' . PHP_EOL;
