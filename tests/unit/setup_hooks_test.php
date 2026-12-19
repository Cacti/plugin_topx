<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/setup.php';

describe('plugin_topx_install', function (): void {
	beforeEach(function (): void {
		$GLOBALS['__test_registered_hooks']  = [];
		$GLOBALS['__test_registered_realms'] = [];
		$GLOBALS['__test_db_calls']          = [];

		// The install also syncs the Intropage panels from the source table.
		unset($GLOBALS['__test_db_fetch_assoc']);
	});

	it('registers the config_arrays, tab and poller_bottom hooks', function (): void {
		plugin_topx_install();

		$hooks = array_column($GLOBALS['__test_registered_hooks'], 'function', 'hook');

		expect($hooks)->toHaveKey('config_arrays');
		expect($hooks)->toHaveKey('top_header_tabs');
		expect($hooks)->toHaveKey('top_graph_header_tabs');
		expect($hooks['poller_bottom'])->toBe('topx_poller_bottom');
	});

	it('registers the view and management realms', function (): void {
		plugin_topx_install();

		expect($GLOBALS['__test_registered_realms'])->toHaveCount(2);

		$files = array_column($GLOBALS['__test_registered_realms'], 'file');

		expect($files)->toContain('topx.php');
		expect($files)->toContain('topx_sources.php');
	});

	it('provisions both plugin tables idempotently', function (): void {
		plugin_topx_install();

		$tables = array_values(array_filter(array_map(function ($call) {
			return $call['fn'] === 'api_plugin_db_table_create' ? $call['table'] : null;
		}, $GLOBALS['__test_db_calls'])));

		expect($tables)->toContain('plugin_topx_source');
		expect($tables)->toContain('plugin_topx_average');
	});

	it('defines plugin_topx_source with an id primary key', function (): void {
		plugin_topx_install();

		$create = null;

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if (($call['fn'] ?? '') === 'api_plugin_db_table_create' && ($call['table'] ?? '') === 'plugin_topx_source') {
				$create = $call['data'];
			}
		}

		expect($create)->not->toBeNull();
		expect($create['primary'])->toBe('id');

		$names = array_column($create['columns'], 'name');
		expect($names)->toContain('id');
	});

	it('backfills the id column when a legacy table lacks it', function (): void {
		$GLOBALS['__test_db_calls'] = [];

		// bootstrap db_column_exists() returns false, i.e. a pre-UI table.
		plugin_topx_install();

		$alters = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return ($call['fn'] ?? '') === 'db_execute'
				&& strpos($call['sql'] ?? '', 'ADD COLUMN id') !== false
				&& strpos($call['sql'] ?? '', 'auto_increment') !== false;
		}));

		expect($alters)->toHaveCount(1);
	});

	it('migrates the decimal places out of final_number on first upgrade', function (): void {
		$GLOBALS['__test_db_calls'] = [];

		// The table already exists (an upgrade) and final_decimals is absent on
		// the pre-check. Like core's db_column_exists(), the stub keeps reporting
		// it missing for the rest of the request, so the migration must confirm
		// the column with its own query; every other column already exists so
		// the id backfill is skipped.
		$GLOBALS['__test_table_exists'] = ['plugin_topx_source' => true];

		$GLOBALS['__test_db_column_exists'] = function ($t, $c) {
			return $c !== 'final_decimals';
		};

		// Sources already exist (seeding is skipped) and SHOW COLUMNS finds the
		// newly added column.
		$GLOBALS['__test_db_fetch_cell'] = function ($sql) {
			return strpos($sql, "SHOW COLUMNS FROM plugin_topx_source LIKE 'final_decimals'") !== false ? 'final_decimals' : 9;
		};

		topx_setup_database();

		$migrations = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return ($call['fn'] ?? '') === 'db_execute'
				&& strpos($call['sql'] ?? '', 'final_decimals = final_number') !== false;
		}));

		expect($migrations)->toHaveCount(1);

		unset($GLOBALS['__test_db_column_exists'], $GLOBALS['__test_db_fetch_cell'], $GLOBALS['__test_table_exists']);
	});
});

describe('topx_seed_sources', function (): void {
	it('skips seeding when sources already exist', function (): void {
		$GLOBALS['__test_db_calls']     = [];
		$GLOBALS['__test_db_fetch_cell'] = function ($sql) {
			return 9;
		};

		topx_seed_sources();

		$inserts = array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute_prepared';
		});

		expect($inserts)->toBeEmpty();

		unset($GLOBALS['__test_db_fetch_cell']);
	});

	it('seeds the default sources when the table is empty', function (): void {
		$GLOBALS['__test_db_calls']      = [];
		$GLOBALS['__test_db_fetch_cell'] = function ($sql) {
			return 0;
		};

		topx_seed_sources();

		$inserts = array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute_prepared';
		});

		expect(count($inserts))->toBe(9);

		foreach ($inserts as $insert) {
			expect($insert['sql'])->toContain('`system`');
		}

		unset($GLOBALS['__test_db_fetch_cell']);
	});
});

describe('plugin_topx_version', function (): void {
	it('reads the version from the INFO file', function (): void {
		$tmp = sys_get_temp_dir() . '/topx_info_' . uniqid();
		mkdir($tmp . '/plugins/topx', 0777, true);
		copy(dirname(__DIR__, 2) . '/INFO', $tmp . '/plugins/topx/INFO');

		$GLOBALS['config']['base_path'] = $tmp;

		$info = plugin_topx_version();

		expect($info)->toHaveKey('version');
		expect($info['name'])->toBe('topx');

		unlink($tmp . '/plugins/topx/INFO');
		rmdir($tmp . '/plugins/topx');
		rmdir($tmp . '/plugins');
		rmdir($tmp);
	});
});

describe('plugin_topx_check_config', function (): void {
	it('returns true and short-circuits the upgrade off relevant pages', function (): void {
		test_set_current_page('graph_view.php');

		expect(plugin_topx_check_config())->toBeTrue();
	});
});

describe('plugin_topx_upgrade', function (): void {
	beforeEach(function (): void {
		$this->tmp = sys_get_temp_dir() . '/topx_upg_' . uniqid();
		mkdir($this->tmp . '/plugins/topx', 0777, true);
		copy(dirname(__DIR__, 2) . '/INFO', $this->tmp . '/plugins/topx/INFO');

		$this->base_path = $GLOBALS['config']['base_path'];

		$GLOBALS['config']['base_path']      = $this->tmp;
		$GLOBALS['topx_upgrade_checked']     = false;
		$GLOBALS['__test_registered_hooks']  = [];
		$GLOBALS['__test_registered_realms'] = [];
		$GLOBALS['__test_db_calls']          = [];
	});

	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_cell'], $GLOBALS['__test_db_fetch_assoc']);

		$GLOBALS['config']['base_path'] = $this->base_path;
		$GLOBALS['topx_upgrade_checked'] = false;
		test_set_current_page('');

		unlink($this->tmp . '/plugins/topx/INFO');
		rmdir($this->tmp . '/plugins/topx');
		rmdir($this->tmp . '/plugins');
		rmdir($this->tmp);
	});

	it('normalizes the legacy view realm and back-registers missing hooks on a version change', function (): void {
		// 0.7 state: old version recorded, no management realm, only the tab hooks.
		$GLOBALS['__test_db_fetch_cell'] = function ($sql) {
			return strpos($sql, 'SELECT version') !== false ? '0.7' : '';
		};
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			return [['hook' => 'top_header_tabs'], ['hook' => 'top_graph_header_tabs']];
		};

		test_set_current_page('index.php');

		expect(plugin_topx_upgrade())->toBeFalse();

		// Re-registering 'topx.php' is what lets core match and rewrite 0.7's 'topx.php,' row.
		expect($GLOBALS['__test_registered_realms'][0])->toMatchArray([
			'file'        => 'topx.php',
			'description' => 'View TopX Charts',
		]);
		expect(array_column($GLOBALS['__test_registered_realms'], 'file'))->toContain('topx_sources.php');

		$hooks = array_column($GLOBALS['__test_registered_hooks'], 'enabled', 'hook');
		expect($hooks)->toBe(['config_arrays' => true, 'draw_navigation_text' => true, 'poller_bottom' => true]);
	});

	it('only reconciles hooks when the version is unchanged', function (): void {
		$current = plugin_topx_version()['version'];

		$GLOBALS['__test_db_fetch_cell'] = function ($sql) use ($current) {
			return strpos($sql, 'SELECT version') !== false ? $current : '';
		};
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			return [['hook' => 'config_arrays'], ['hook' => 'draw_navigation_text'], ['hook' => 'poller_bottom']];
		};

		test_set_current_page('topx.php');

		expect(plugin_topx_upgrade())->toBeFalse();
		expect($GLOBALS['__test_registered_realms'])->toBe([]);
		expect($GLOBALS['__test_registered_hooks'])->toBe([]);
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});

	it('runs at most once per request, including when triggered from the tab hook', function (): void {
		$lookups = 0;

		$GLOBALS['__test_db_fetch_cell'] = function ($sql) use (&$lookups) {
			if (strpos($sql, 'SELECT version') !== false) {
				$lookups++;
			}

			return '';
		};

		test_set_current_page('index.php');

		ob_start();
		topx_show_tab();
		ob_end_clean();

		expect($GLOBALS['topx_upgrade_checked'])->toBeTrue();
		expect(plugin_topx_upgrade())->toBeFalse();
		expect($lookups)->toBe(1);
	});
});

describe('topx_draw_navigation_text', function (): void {
	it('registers the management page breadcrumb entries', function (): void {
		$nav = topx_draw_navigation_text([]);

		expect($nav)->toHaveKey('topx_sources.php:');
		expect($nav)->toHaveKey('topx_sources.php:edit');
		expect($nav)->toHaveKey('topx_sources.php:import');
		expect($nav)->toHaveKey('topx_sources.php:actions');
		expect($nav['topx_sources.php:']['url'])->toBe('topx_sources.php');
	});
});

describe('topx_show_tab', function (): void {
	beforeEach(function (): void {
		// Off a relevant page the upgrade check returns before touching the database.
		test_set_current_page('graph_view.php');
	});

	afterEach(function (): void {
		unset($GLOBALS['__test_is_realm_allowed'], $GLOBALS['__test_api_user_realm_auth']);
	});

	it('renders the TopX console tab link', function (): void {
		$_SERVER['PHP_SELF'] = '/plugins/topx/topx.php';

		ob_start();
		topx_show_tab();
		$html = (string) ob_get_clean();

		expect($html)->toContain('plugins/topx/topx.php');
	});

	it('renders nothing for a user without the realm', function (): void {
		$GLOBALS['__test_is_realm_allowed']    = function ($r) { return false; };
		$GLOBALS['__test_api_user_realm_auth'] = function ($f) { return false; };

		ob_start();
		topx_show_tab();
		$html = (string) ob_get_clean();

		expect($html)->toBe('');
	});
});

describe('topx_upgrade_management_realm', function (): void {
	beforeEach(function (): void {
		$GLOBALS['__test_db_calls']          = [];
		$GLOBALS['__test_registered_realms'] = [];
	});

	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_cell'], $GLOBALS['__test_config_options']['admin_user']);

		$GLOBALS['__test_db_calls']          = [];
		$GLOBALS['__test_registered_realms'] = [];
	});

	it('is named so Cacti api_plugin_valid_entrypoint permits realm registration', function (): void {
		// Cacti only allows api_plugin_register_realm() when the directly-calling
		// function name matches this regex; renaming the function would make the
		// realm registration silently fail (the cause of the upgrade 401).
		expect(preg_match('/(install|upgrade|setup)/i', 'topx_upgrade_management_realm'))->toBe(1);
		expect(preg_match('/(install|upgrade|setup)/i', 'topx_upgrade_hooks'))->toBe(1);
	});

	it('leaves an existing management realm and its grants alone', function (): void {
		$GLOBALS['__test_db_fetch_cell'] = function ($sql) {
			return 5;
		};

		topx_upgrade_management_realm();

		expect($GLOBALS['__test_registered_realms'])->toBe([]);
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});

	it('creates the realm without core auto-grant and grants it to administrators only', function (): void {
		$GLOBALS['__test_config_options']['admin_user'] = '1';

		$lookups = 0;
		$GLOBALS['__test_db_fetch_cell'] = function ($sql) use (&$lookups) {
			// Missing on the first lookup, present after registration.
			return $lookups++ === 0 ? '' : 5;
		};

		topx_upgrade_management_realm();

		expect($GLOBALS['__test_registered_realms'])->toHaveCount(1);
		expect($GLOBALS['__test_registered_realms'][0])->toMatchArray([
			'file'    => 'topx_sources.php',
			'enabled' => false,
		]);

		$calls = array_map(function ($call) {
			return [preg_replace('/\s+/', ' ', $call['sql']), $call['params']];
		}, $GLOBALS['__test_db_calls']);

		expect($calls)->toBe([
			['INSERT IGNORE INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)', [1, 105]],
			['INSERT IGNORE INTO user_auth_realm (user_id, realm_id) SELECT user_id, ? FROM user_auth_realm WHERE realm_id = 1', [105]],
			['INSERT IGNORE INTO user_auth_group_realm (group_id, realm_id) SELECT group_id, ? FROM user_auth_group_realm WHERE realm_id = 1', [105]],
		]);
	});

	it('skips the admin-user grant when no admin user is configured', function (): void {
		$GLOBALS['__test_config_options']['admin_user'] = '0';

		$lookups = 0;
		$GLOBALS['__test_db_fetch_cell'] = function ($sql) use (&$lookups) {
			return $lookups++ === 0 ? '' : 5;
		};

		topx_upgrade_management_realm();

		expect($GLOBALS['__test_db_calls'])->toHaveCount(2);
		expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('WHERE realm_id = 1');
	});

	it('grants nothing when the realm could not be registered', function (): void {
		$GLOBALS['__test_db_fetch_cell'] = function ($sql) {
			return '';
		};

		topx_upgrade_management_realm();

		expect($GLOBALS['__test_registered_realms'])->toHaveCount(1);
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});
});

describe('plugin_topx_uninstall', function (): void {
	it('clears the version and drops both plugin tables', function (): void {
		$GLOBALS['__test_db_calls']               = [];
		$GLOBALS['__test_set_config_option_calls'] = [];

		plugin_topx_uninstall();

		$drops = array_values(array_filter(array_map(function ($call) {
			return $call['fn'] === 'db_execute' ? $call['sql'] : null;
		}, $GLOBALS['__test_db_calls'])));

		expect($drops)->toContain('DROP TABLE IF EXISTS plugin_topx_source');
		expect($drops)->toContain('DROP TABLE IF EXISTS plugin_topx_average');
		expect($GLOBALS['__test_set_config_option_calls'][0]['name'])->toBe('topx_version');
	});
});

describe('topx_rmtree', function (): void {
	it('recursively removes a directory tree', function (): void {
		$root = sys_get_temp_dir() . '/topx_rmtree_' . uniqid();
		mkdir($root . '/nested', 0777, true);
		file_put_contents($root . '/nested/file.txt', 'x');

		expect(topx_rmtree($root))->toBeTrue();
		expect(is_dir($root))->toBeFalse();
	});
});
