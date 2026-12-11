<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/intropage.php';
require_once dirname(__DIR__, 2) . '/setup.php';

function topx_test_intropage_reset(): void {
	$GLOBALS['__test_intropage_registered']           = [];
	$GLOBALS['__test_intropage_registrations']        = [];
	$GLOBALS['__test_intropage_unregistered']         = [];
	$GLOBALS['__test_intropage_unregistered_plugins'] = [];
	$GLOBALS['__test_saved_panels']                   = [];
	$GLOBALS['__test_set_config_option_calls']        = [];
	$GLOBALS['__test_config_options']                 = [];
	$GLOBALS['__test_cacti_log']                      = [];
	$GLOBALS['__test_db_calls']                       = [];

	unset(
		$GLOBALS['__test_intropage_register_result'],
		$GLOBALS['__test_db_fetch_assoc'],
		$GLOBALS['__test_db_fetch_assoc_prepared'],
		$GLOBALS['__test_db_fetch_row_prepared'],
		$GLOBALS['__test_db_fetch_cell_prepared']
	);
}

function topx_test_intropage_sources(array $sources): void {
	$GLOBALS['__test_db_fetch_assoc'] = function ($sql) use ($sources) {
		return str_contains($sql, 'SELECT id, dt_name') ? $sources : [];
	};
}

describe('TopX Intropage panels without Intropage', function (): void {
	beforeEach(function (): void {
		topx_test_intropage_reset();
	});

	it('skips the sync and still forgets the hash on unregister', function (): void {
		if (function_exists('intropage_register_panel')) {
			$this->markTestSkipped('The Intropage stubs were already loaded by an earlier test.');
		}

		expect(topx_intropage_site_var_type())->toBe('string');
		expect(topx_intropage_lines(['height' => 'double'], 3))->toBe(5);

		topx_intropage_sync(true);
		topx_intropage_unregister();

		expect($GLOBALS['__test_set_config_option_calls'])->toBe([]);
		expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('DELETE FROM settings');
		expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(['topx_intropage_sync']);
	});
});

describe('topx_intropage_panels', function (): void {
	beforeEach(function (): void {
		topx_test_intropage_reset();
	});

	it('defines the four fixed cards and one panel per configured source within the limits', function (): void {
		topx_test_intropage_sources([
			['id' => 3, 'dt_name' => 'Interface - Errors_in + Discards_in'],
			['id' => 12, 'dt_name' => 'APC load'],
		]);

		$panels = topx_intropage_panels();
		$ids    = array_column($panels, 'panel_id');

		expect($ids)->toBe(['topx_fleet_summary', 'topx_fleet_distribution', 'topx_fleet_uptime', 'topx_fleet_types', 'topx_fleet_src_3', 'topx_fleet_src_12']);
		expect(array_unique($ids))->toHaveCount(cacti_count($ids));

		foreach ($panels as $panel) {
			expect($panel['panel_id'])->toMatch('/^[a-z0-9_]{1,50}$/');
			expect(is_numeric($panel['panel_id']))->toBeFalse();
			expect(strlen($panel['name']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['description']))->toBeLessThanOrEqual(200);
			expect(strlen($panel['update_func']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['class']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['width']))->toBeLessThanOrEqual(20);
			expect($panel['level'])->toBe(1);
			expect($panel['request_vars'][0]['name'])->toBe('site');
		}

		expect(array_column(array_slice($panels, 0, 4), 'width'))->toBe(array_fill(0, 4, 'quarter-panel'));
		expect(array_unique(array_column($panels, 'height')))->toBe(['normal']);
		expect($panels[4]['name'])->toBe('Interface - Errors_in + Dis...');
		expect($panels[4]['width'])->toBe('half-panel');
		expect($panels[5]['width'])->toBe('half-panel');
		expect($panels[5]['name'])->toBe('APC load');
	});


	it('truncates without splitting a multibyte character', function (): void {
		expect(topx_intropage_truncate(str_repeat('é', 20), 30))->toBe(str_repeat('é', 13) . '...');
	});

	it('links the scoped panel stylesheet with a version cache-buster', function (): void {
		$version = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true)['info']['version'];

		expect(topx_intropage_css_link())->toBe("<link rel='stylesheet' href='/cacti/plugins/topx/css/intropage.css?v=" . $version . "'>");
		expect(is_readable(dirname(__DIR__, 2) . '/css/intropage.css'))->toBeTrue();
	});

	it('keeps every rule of the linked stylesheet scoped to the panel wrapper', function (): void {
		$css = preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 2) . '/css/intropage.css'));

		preg_match_all('/([^{}]+)\{/', $css, $matches);

		expect($matches[1])->not->toBeEmpty();

		foreach ($matches[1] as $group) {
			foreach (explode(',', $group) as $selector) {
				expect(trim($selector))->toStartWith('.topxIntropage ');
			}
		}
	});

	it('reads the plugin version from INFO', function (): void {
		expect(topx_intropage_version())->toBe(parse_ini_file(dirname(__DIR__, 2) . '/INFO', true)['info']['version']);
	});
});

describe('topx_intropage_sync', function (): void {
	beforeEach(function (): void {
		topx_test_load_intropage_stubs();
		topx_test_intropage_reset();
		topx_test_intropage_sources([['id' => 3, 'dt_name' => 'CPU']]);
	});

	afterEach(function (): void {
		topx_test_intropage_reset();
	});

	it('registers every panel and stores the hash', function (): void {
		topx_intropage_sync();

		expect($GLOBALS['__test_intropage_registered'])->toHaveCount(5);
		expect($GLOBALS['__test_set_config_option_calls'][0]['name'])->toBe('topx_intropage_sync');
	});

	it('skips an unchanged sync unless forced', function (): void {
		topx_intropage_sync();

		$hash = $GLOBALS['__test_set_config_option_calls'][0]['value'];

		$GLOBALS['__test_config_options']['topx_intropage_sync'] = $hash;
		$GLOBALS['__test_intropage_registrations']               = array_map(fn($panel) => ['panel_id' => $panel['panel_id']], $GLOBALS['__test_intropage_registered']);
		$GLOBALS['__test_intropage_registered']                  = [];

		topx_intropage_sync();

		expect($GLOBALS['__test_intropage_registered'])->toBe([]);

		topx_intropage_sync(true);

		expect($GLOBALS['__test_intropage_registered'])->toHaveCount(5);
	});

	it('re-syncs and unregisters panels of removed sources', function (): void {
		$GLOBALS['__test_config_options']['topx_intropage_sync'] = 'stale';
		$GLOBALS['__test_intropage_registrations']               = [['panel_id' => 'topx_fleet_summary'], ['panel_id' => 'topx_fleet_src_99']];

		topx_intropage_sync();

		expect($GLOBALS['__test_intropage_unregistered'])->toBe(['topx_fleet_src_99']);
		expect($GLOBALS['__test_intropage_registered'])->toHaveCount(5);
	});

	it('logs a rejected panel and keeps the hash unset', function (): void {
		$GLOBALS['__test_intropage_register_result'] = function ($panel) {
			return $panel['panel_id'] === 'topx_fleet_uptime' ? ['Bad width.'] : true;
		};

		topx_intropage_sync();

		expect($GLOBALS['__test_set_config_option_calls'])->toBe([]);
		expect($GLOBALS['__test_cacti_log'][0])->toBe('WARNING: TopX could not register Intropage panel topx_fleet_uptime: Bad width.');
	});

	it('declares the site variable as numeric_list only when Intropage supports it', function (): void {
		unset($GLOBALS['__test_intropage_numeric_list']);

		expect(topx_intropage_site_var_type())->toBe('string');

		topx_intropage_sync();

		$hash = $GLOBALS['__test_set_config_option_calls'][0]['value'];

		$GLOBALS['__test_intropage_numeric_list'] = true;

		expect(topx_intropage_site_var_type())->toBe('numeric_list');
		expect(topx_intropage_panels()[0]['request_vars'][0])->toBe(['name' => 'site', 'type' => 'numeric_list', 'required' => false, 'default' => '-1']);

		topx_intropage_sync();

		// The changed definition changes the hash, so an Intropage upgrade re-registers.
		expect($GLOBALS['__test_set_config_option_calls'][1]['value'])->not->toBe($hash);

		unset($GLOBALS['__test_intropage_numeric_list']);
	});

	it('hashes the definitions with SHA-256', function (): void {
		topx_intropage_sync();

		expect($GLOBALS['__test_set_config_option_calls'][0]['value'])->toMatch('/^[0-9a-f]{64}$/');
	});

	it('drops the shared render of a panel that changes from PANEL_SYSTEM to PANEL_USER', function (): void {
		$GLOBALS['__test_intropage_registrations'] = [
			['panel_id' => 'topx_fleet_summary', 'enabled' => '1', 'level' => '0'],
			['panel_id' => 'topx_fleet_uptime', 'enabled' => '1', 'level' => '1'],
		];

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			return str_contains($sql, 'FROM plugin_intropage_panel_data') ? [['id' => 41]] : [];
		};

		topx_intropage_sync();

		$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], fn($call) => str_starts_with($call['sql'], 'DELETE')));

		expect($deletes)->toHaveCount(2);
		expect($deletes[0]['sql'])->toContain('DELETE FROM plugin_intropage_panel_dashboard');
		expect($deletes[0]['params'])->toBe([41]);
		expect($deletes[1]['sql'])->toContain('DELETE FROM plugin_intropage_panel_data');
		expect($deletes[1]['sql'])->toContain('AND user_id = 0');
		expect($deletes[1]['params'])->toBe(['topx_fleet_summary']);
	});

	it('keeps the enabled state of panels that are already registered', function (): void {
		$GLOBALS['__test_intropage_registrations'] = [
			['panel_id' => 'topx_fleet_summary', 'enabled' => '0'],
			['panel_id' => 'topx_fleet_uptime', 'enabled' => '1'],
		];

		topx_intropage_sync();

		$enabled = array_column($GLOBALS['__test_intropage_registered'], 'enabled', 'panel_id');

		expect($enabled['topx_fleet_summary'])->toBeFalse();
		expect($enabled['topx_fleet_uptime'])->toBeTrue();
		expect($enabled['topx_fleet_src_3'])->toBeTrue();
	});

	it('unregisters every TopX panel', function (): void {
		topx_intropage_unregister();

		expect($GLOBALS['__test_intropage_unregistered_plugins'])->toBe(['topx']);
	});

	it('runs from the poller_bottom hook', function (): void {
		topx_poller_bottom();

		expect($GLOBALS['__test_intropage_registered'])->toHaveCount(5);
	});
});

describe('topx_intropage_alarm and severity', function (): void {
	it('maps card severities to alarm colours', function (): void {
		expect(topx_intropage_alarm('alert'))->toBe('red');
		expect(topx_intropage_alarm('down'))->toBe('red');
		expect(topx_intropage_alarm('warning'))->toBe('yellow');
		expect(topx_intropage_alarm('normal'))->toBe('green');
		expect(topx_intropage_alarm('ok'))->toBe('green');
		expect(topx_intropage_alarm('none'))->toBe('grey');
		expect(topx_intropage_alarm('unknown'))->toBe('grey');
	});

	it('reports the worst health band among the ranked rows', function (): void {
		$source = ['range_type' => 0, 'range_normal' => 50, 'range_warning' => 75, 'range_alert' => 90];

		expect(topx_intropage_severity(['rows' => [['xvalue' => 10], ['xvalue' => 80]], 'source' => $source]))->toBe('warning');
		expect(topx_intropage_severity(['rows' => [['xvalue' => 95], ['xvalue' => 80]], 'source' => $source]))->toBe('alert');
		expect(topx_intropage_severity(['rows' => [['xvalue' => 10]], 'source' => $source]))->toBe('normal');
		expect(topx_intropage_severity(['rows' => [], 'source' => $source]))->toBe('none');
		expect(topx_intropage_severity(['rows' => [['xvalue' => 10]], 'source' => []]))->toBe('none');
	});

	it('skips rows without a DS Stats sample', function (): void {
		$decreasing = ['range_type' => 1, 'range_normal' => 50, 'range_warning' => 25, 'range_alert' => 10];

		expect(topx_intropage_severity(['rows' => [['xvalue' => 60], ['xvalue' => null]], 'source' => $decreasing]))->toBe('normal');
		expect(topx_intropage_severity(['rows' => [['xvalue' => null]], 'source' => $decreasing]))->toBe('none');
		expect(topx_intropage_severity(['rows' => [['xvalue' => 60], ['xvalue' => 5]], 'source' => $decreasing]))->toBe('alert');
	});
});

describe('topx_intropage_update', function (): void {
	beforeEach(function (): void {
		topx_test_load_intropage_stubs();
		topx_test_intropage_reset();

		$_SESSION = [];
		$GLOBALS['__test_config_options']['dsstats_enable'] = 'on';

		// The View TopX Charts realm is registered as id 7.
		$GLOBALS['__test_db_fetch_cell_prepared'] = function ($sql, $p) {
			return str_contains($sql, 'plugin_realms') ? 7 : '';
		};
	});

	afterEach(function (): void {
		topx_test_intropage_reset();

		$_SESSION = [];
		unset($GLOBALS['__test_is_realm_allowed']);
	});

	it('shows a grey permission notice and no data without the TopX realm', function (): void {
		$GLOBALS['__test_is_realm_allowed'] = function ($realm, $user) {
			$GLOBALS['__test_realm_checks'][] = [$realm, $user];

			return false;
		};

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			throw new RuntimeException('No data may be queried without the realm.');
		};

		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_types'], 4);

		$saved = $GLOBALS['__test_saved_panels'][0];

		expect($GLOBALS['__test_realm_checks'])->toBe([[107, 4]]);
		expect($saved['user_id'])->toBe(4);
		expect($saved['panel']['data'])->toBe('<p class="ccEmpty">You do not have permission to view TopX.</p>');
		expect($saved['panel']['alarm'])->toBe('grey');

		unset($GLOBALS['__test_realm_checks']);
	});

	it('denies user 0 and an unregistered realm', function (): void {
		expect(topx_intropage_realm_allowed(0))->toBeFalse();

		$GLOBALS['__test_db_fetch_cell_prepared'] = function ($sql, $p) {
			return '';
		};

		expect(topx_intropage_realm_allowed(4))->toBeFalse();
	});

	it('renders the data for a user with the TopX realm', function (): void {
		$GLOBALS['__test_is_realm_allowed'] = function ($realm, $user) {
			return $realm === 107 && $user === 4;
		};

		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_summary'], 4);

		expect($GLOBALS['__test_saved_panels'][0]['panel']['data'])->toContain('ccTiles');
	});

	it('asks for DS Stats when it is disabled', function (): void {
		$GLOBALS['__test_config_options']['dsstats_enable'] = '';

		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_summary'], 1);

		expect($GLOBALS['__test_saved_panels'][0]['panel']['data'])->toContain('DS Stats');
		expect($GLOBALS['__test_saved_panels'][0]['panel']['alarm'])->toBe('grey');
	});

	it('renders a fixed card body scoped to the panel site selection', function (): void {
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			$GLOBALS['__test_intropage_params'][] = $p;

			return [];
		};

		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_summary', 'vars' => ['site' => [4, 0]]], 1);

		$saved = $GLOBALS['__test_saved_panels'][0];

		expect($saved['user_id'])->toBe(1);
		expect($saved['panel']['data'])->toStartWith(topx_intropage_css_link() . '<div class="topxIntropage">');
		expect(substr_count($saved['panel']['data'], '<link'))->toBe(1);
		expect($saved['panel']['data'])->toContain('ccTiles');
		expect($saved['panel']['data'])->not->toContain('ccCardHeader');
		expect($saved['panel']['alarm'])->toBe('grey');
		expect($GLOBALS['__test_intropage_params'][0])->toBe([4]);

		unset($GLOBALS['__test_intropage_params']);
	});

	it('marks only site-filtered renders transient so they do not overwrite the shared result', function (): void {
		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_summary'], 1);
		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_summary', 'vars' => ['site' => '-1']], 1);
		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_summary', 'vars' => ['site' => [4]]], 1);

		expect($GLOBALS['__test_saved_panels'][0]['panel'])->not->toHaveKey('transient');
		expect($GLOBALS['__test_saved_panels'][1]['panel'])->not->toHaveKey('transient');
		expect($GLOBALS['__test_saved_panels'][2]['panel']['transient'])->toBeTrue();
	});

	it('lists every type in the shared panel regardless of the viewer preference', function (): void {
		$_SESSION = ['sess_topx_overview_supported' => '1'];

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			return str_contains($sql, 'plugin_topx_source')
				? [['dsname' => 'CPU', 'dsid' => '7', 'tplid' => '12', 'sorting' => 'desc', 'dscount' => '2', 'sup' => 'true']]
				: [['dsname' => 'unsupported - Disk', 'dsid' => '9', 'dscount' => '1', 'sup' => 'false']];
		};

		topx_intropage_update(['id' => 8, 'panel_id' => 'topx_fleet_types'], 1);

		expect($GLOBALS['__test_saved_panels'][0]['panel']['data'])->toContain('unsupported - Disk');

		// The TopX Overview itself still honours the preference.
		expect(topx_overview_card_body('types', []))->not->toContain('unsupported - Disk');
	});

	it('accepts the site selection as a comma list as well as an array', function (): void {
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			$GLOBALS['__test_intropage_params'][] = $p;

			return [];
		};

		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_summary', 'vars' => ['site' => '7,0,3']], 1);
		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_summary', 'vars' => ['site' => [7, 0, 3]]], 1);
		topx_intropage_update(['id' => 5, 'panel_id' => 'topx_fleet_summary', 'vars' => ['site' => '-1']], 1);

		expect($GLOBALS['__test_intropage_params'][0])->toBe([3, 7]);
		expect($GLOBALS['__test_intropage_params'][2])->toBe([3, 7]);
		expect($GLOBALS['__test_intropage_params'][4])->toBe([]);

		unset($GLOBALS['__test_intropage_params']);
	});

	it('renders a data source rankings panel with its health alarm', function (): void {
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			if (str_contains($sql, 'dscount')) {
				return str_contains($sql, 'plugin_topx_source') ? [['dsname' => 'CPU', 'dsid' => '7', 'tplid' => '12', 'sorting' => 'desc', 'dscount' => '2', 'sup' => 'true']] : [];
			}

			$GLOBALS['__test_intropage_sql'][] = $sql;

			return [['ldid' => 1, 'name' => 'CPU0', 'xvalue' => 95, 'xpeak' => 99]];
		};

		$GLOBALS['__test_db_fetch_row_prepared'] = function ($sql, $p) {
			return ['hash' => 'abc', 'operation' => 'cpu=cpu', 'final_operation' => 'strip', 'final_unit' => '%', 'final_number' => '', 'final_decimals' => '0', 'range_type' => 0, 'range_normal' => 50, 'range_warning' => 75, 'range_alert' => 90];
		};

		$GLOBALS['__test_db_fetch_cell_prepared'] = function ($sql, $p) {
			return 12;
		};

		topx_intropage_update(['id' => 6, 'panel_id' => 'topx_fleet_src_7'], 1);

		$saved = $GLOBALS['__test_saved_panels'][0]['panel'];

		expect($saved['data'])->toContain('CPU0');
		expect($saved['alarm'])->toBe('red');

		// One ranking query serves both the table and the alarm.
		expect($GLOBALS['__test_intropage_sql'])->toHaveCount(1);
		expect($GLOBALS['__test_intropage_sql'][0])->toContain('data_source_stats_daily');
		expect($GLOBALS['__test_intropage_sql'][0])->not->toContain('LIMIT');

		unset($GLOBALS['__test_intropage_sql']);
	});

	it('shows as many top rankings as fit with a +N more line', function (): void {
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			if (str_contains($sql, 'dscount')) {
				return str_contains($sql, 'plugin_topx_source') ? [['dsname' => 'CPU', 'dsid' => '7', 'tplid' => '12', 'sorting' => 'desc', 'dscount' => '10', 'sup' => 'true']] : [];
			}

			$rows = [];

			for ($i = 1; $i <= 10; $i++) {
				$rows[] = ['ldid' => $i, 'name' => 'CPU' . $i, 'xvalue' => 10, 'xpeak' => 20];
			}

			return $rows;
		};

		$GLOBALS['__test_db_fetch_row_prepared'] = function ($sql, $p) {
			return ['hash' => 'abc', 'operation' => 'cpu=cpu', 'final_operation' => 'strip', 'final_unit' => '%', 'final_number' => '', 'final_decimals' => '0'];
		};

		topx_intropage_update(['id' => 6, 'panel_id' => 'topx_fleet_src_7', 'height' => 'normal'], 1);

		$data = $GLOBALS['__test_saved_panels'][0]['panel']['data'];

		expect(substr_count($data, '<tr>'))->toBe(4);
		expect($data)->toContain('CPU3');
		expect($data)->not->toContain('CPU4<');
		expect($data)->toContain('+7 more');

		// The TopX dashboard itself renders every row and no "+N more" line.
		$list = topx_get_ds_list();
		$body = topx_drilldown_card_body('rankings', ['key' => -7, 'supported' => true, 'entry' => $list[-7]], ['records' => 0, 'sort' => 'desc', 'what' => 'average', 'span' => 86400]);

		expect(substr_count($body, '<tr>'))->toBe(11);
		expect($body)->not->toContain('topxDashMore');
	});

	it('shows a grey notice for a removed data source', function (): void {
		topx_intropage_update(['id' => 6, 'panel_id' => 'topx_fleet_src_7'], 1);

		expect($GLOBALS['__test_saved_panels'][0]['panel']['data'])->toContain('no longer available');
		expect($GLOBALS['__test_saved_panels'][0]['panel']['alarm'])->toBe('grey');
	});

	it('rejects an unknown panel id', function (): void {
		topx_intropage_update(['id' => 7, 'panel_id' => 'topx_fleet_bogus'], 1);
		topx_intropage_update(['id' => 7, 'panel_id' => 'other_summary'], 1);

		expect($GLOBALS['__test_saved_panels'][0]['panel']['data'])->toContain('Unknown TopX panel.');
		expect($GLOBALS['__test_saved_panels'][1]['panel']['data'])->toContain('Unknown TopX panel.');
	});

	it('sizes the row budget like the core panels', function (): void {
		expect(topx_intropage_lines(['height' => 'normal'], 0))->toBe(5);
		expect(topx_intropage_lines([], 0))->toBe(5);
		expect(topx_intropage_lines(['height' => 'double'], 0))->toBe(10);
		expect(topx_intropage_lines(['height' => 'triple'], 0))->toBe(15);

		$GLOBALS['__test_intropage_lines'] = 8;

		expect(topx_intropage_lines(['height' => 'double'], 0))->toBe(16);

		unset($GLOBALS['__test_intropage_lines']);
	});

	it('cuts a table panel to its normal height with a +N more line', function (): void {
		$_SESSION = ['sess_topx_overview_supported' => '0'];

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			if (!str_contains($sql, 'plugin_topx_source')) {
				return [];
			}

			$rows = [];

			for ($i = 1; $i <= 8; $i++) {
				$rows[] = ['dsname' => 'Source ' . $i, 'dsid' => (string) $i, 'tplid' => (string) $i, 'sorting' => 'desc', 'dscount' => '1', 'sup' => 'true'];
			}

			return $rows;
		};

		topx_intropage_update(['id' => 8, 'panel_id' => 'topx_fleet_types', 'height' => 'normal'], 1);

		$data = $GLOBALS['__test_saved_panels'][0]['panel']['data'];

		// Header + 3 rows + the "+N more" line fill the 5-line budget.
		expect(substr_count($data, '<tr>'))->toBe(4);
		expect($data)->toContain('+5 more');
		expect(substr_count($data, 'topxDashMore'))->toBe(1);

		topx_intropage_update(['id' => 8, 'panel_id' => 'topx_fleet_types', 'height' => 'triple'], 1);

		expect(substr_count($GLOBALS['__test_saved_panels'][1]['panel']['data'], '<tr>'))->toBe(9);
		expect($GLOBALS['__test_saved_panels'][1]['panel']['data'])->not->toContain('topxDashMore');
	});

	it('cuts the embedded uptime table to the budget', function (): void {
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			return [['val' => 100 * 86400 * 3]];
		};

		$html = topx_overview_card_body('uptime', [], true, 3);

		expect(substr_count($html, '<tr>'))->toBe(2);
		expect($html)->toContain('+3 more');
	});

	it('replaces an oversized body with a link to the Overview', function (): void {
		$_SESSION = ['sess_topx_overview_supported' => '0'];
		$GLOBALS['__test_intropage_lines'] = 1000;

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			if (!str_contains($sql, 'plugin_topx_source')) {
				return [];
			}

			$rows = [];

			for ($i = 1; $i <= 400; $i++) {
				$rows[] = ['dsname' => str_repeat('Long data source name ', 4) . $i, 'dsid' => (string) $i, 'tplid' => (string) $i, 'sorting' => 'desc', 'dscount' => '1', 'sup' => 'true'];
			}

			return $rows;
		};

		topx_intropage_update(['id' => 8, 'panel_id' => 'topx_fleet_types'], 1);

		$data = $GLOBALS['__test_saved_panels'][0]['panel']['data'];

		expect(strlen($data))->toBeLessThan(60000);
		expect(substr_count($data, '<link'))->toBeLessThanOrEqual(1);
		expect($data)->toContain('Too much data to show here.');
		expect($data)->toContain('plugins/topx/topx.php?action=dashboard');

		unset($GLOBALS['__test_intropage_lines']);
	});
});
