<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/arrays.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/dashboard.php';

/*
 * Page-level dashboard rendering, AJAX handlers and the refresh/tab chrome.
 * The full-page renderers include Cacti's lib/timespan_settings.php and stamp
 * js/topx_dashboard.js with its mtime, so they run against a throwaway Cacti
 * base path holding a stub timespan library and dashboard script.
 */

if (!function_exists('topx_test_page_fixture')) {
	function topx_test_page_fixture(): string {
		static $dir = null;

		if ($dir === null) {
			$dir = sys_get_temp_dir() . '/topx_page_' . getmypid() . '_' . uniqid();

			mkdir($dir . '/lib', 0777, true);
			mkdir($dir . '/plugins/topx/js', 0777, true);

			file_put_contents($dir . '/lib/timespan_settings.php', '<?php $GLOBALS[\'__test_timespan_includes\'] = ($GLOBALS[\'__test_timespan_includes\'] ?? 0) + 1;');
			file_put_contents($dir . '/plugins/topx/js/topx_dashboard.js', '/* stub */');
		}

		return $dir;
	}
}

if (!function_exists('topx_test_ds_rows')) {
	/**
	 * A db_fetch_assoc double returning one supported and one unsupported source.
	 */
	function topx_test_ds_rows(): Closure {
		return function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [['dsname' => 'CPU', 'dsid' => '3', 'tplid' => '12', 'sorting' => 'desc', 'dscount' => '2', 'sup' => 'true']];
			}

			if (strpos($sql, "'false' AS sup") !== false) {
				return [['dsname' => 'unsupported - RAM', 'dsid' => '9', 'dscount' => '4', 'sup' => 'false']];
			}

			return [];
		};
	}
}

beforeEach(function (): void {
	$this->savedBasePath = $GLOBALS['config']['base_path'];

	$GLOBALS['config']['base_path']    = topx_test_page_fixture();
	$GLOBALS['__test_request']         = [];
	$GLOBALS['__test_nfilter_request'] = [];
	$GLOBALS['__test_user_settings']   = [];
	$GLOBALS['__test_config_options']  = [];
	$GLOBALS['__test_csrf_ok']         = true;
	$_SERVER['REQUEST_METHOD']         = 'POST';
	$_SESSION                          = [];
});

afterEach(function (): void {
	$GLOBALS['config']['base_path'] = $this->savedBasePath;

	unset(
		$GLOBALS['__test_db_fetch_assoc'],
		$GLOBALS['__test_db_fetch_assoc_prepared'],
		$GLOBALS['__test_db_fetch_cell_prepared'],
		$GLOBALS['__test_csrf_ok'],
		$GLOBALS['__test_config_options']
	);

	$GLOBALS['__test_request']         = [];
	$GLOBALS['__test_nfilter_request'] = [];
	$GLOBALS['__test_user_settings']   = [];
	$_SERVER['REQUEST_METHOD']         = 'GET';
	$_SESSION                          = [];
});

afterAll(function (): void {
	$dir = topx_test_page_fixture();

	@unlink($dir . '/lib/timespan_settings.php');
	@unlink($dir . '/plugins/topx/js/topx_dashboard.js');
	@rmdir($dir . '/plugins/topx/js');
	@rmdir($dir . '/plugins/topx');
	@rmdir($dir . '/plugins');
	@rmdir($dir . '/lib');
	@rmdir($dir);
});

describe('topx_dashboard_init_timespan', function (): void {
	it('includes the Cacti timespan library exactly once per request', function (): void {
		// The fixture counts includes for the same lifetime as the function's
		// static guard, even if an earlier page render initialized it.

		topx_dashboard_init_timespan();
		topx_dashboard_init_timespan();

		expect($GLOBALS['__test_timespan_includes'])->toBe(1);
	});
});

describe('topx_dashboard_print_css', function (): void {
	it('emits the base and dashboard stylesheets', function (): void {
		ob_start();
		topx_dashboard_print_css();
		$out = ob_get_clean();

		expect($out)->toContain('plugins/topx/css/topx.css');
		expect($out)->toContain('plugins/topx/css/topx_dashboard.css');
	});
});

describe('topx_dashboard_dsstats_ready', function (): void {
	it('returns true silently when DS Stats is enabled', function (): void {
		$GLOBALS['__test_config_options'] = ['dsstats_enable' => 'on'];

		ob_start();
		$ready = topx_dashboard_dsstats_ready();
		$out   = ob_get_clean();

		expect($ready)->toBeTrue();
		expect($out)->toBe('');
	});

	it('prints a settings link and returns false when DS Stats is off', function (): void {
		ob_start();
		$ready = topx_dashboard_dsstats_ready();
		$out   = ob_get_clean();

		expect($ready)->toBeFalse();
		expect($out)->toContain('settings.php?tab=data');
	});
});

describe('topx_dashboard_print_refresh', function (): void {
	it('prints nothing when the interval is disabled', function (): void {
		ob_start();
		topx_dashboard_print_refresh(0, 'topx.php');
		topx_dashboard_print_refresh(-5, 'topx.php');

		expect(ob_get_clean())->toBe('');
	});

	it('arms the Cacti page timer with the interval in milliseconds and the page URL', function (): void {
		ob_start();
		topx_dashboard_print_refresh(30, '/cacti/plugins/topx/topx.php?action=dashboard&header=false');
		$out = ob_get_clean();

		expect($out)->toContain('<script type="text/javascript"');
		expect($out)->toContain('refreshMSeconds = 30000;');
		expect($out)->toContain('refreshPage = "\/cacti\/plugins\/topx\/topx.php?action=dashboard\u0026header=false";');
		expect($out)->toContain('topxDashStartRefresh()');
	});
});

describe('topx_dashboard_layout_store limits', function (): void {
	it('refuses to store a layout larger than the settings column allows', function (): void {
		$order = [];

		for ($i = 0; $i < 3000; $i++) {
			$order[] = 'card_with_a_fairly_long_identifier_' . $i;
		}

		expect(topx_dashboard_layout_store('overview', $order, []))->toBeFalse();
		expect($GLOBALS['__test_user_settings'])->not->toHaveKey('topx_dashboard_layout_overview');
	});

	it('reports an error from layout_save when the posted layout is too large', function (): void {
		$available = [];

		for ($i = 0; $i < 3000; $i++) {
			$available[] = 'card_with_a_fairly_long_identifier_' . $i;
		}

		$GLOBALS['__test_request']['layout'] = json_encode(['order' => $available, 'expanded' => []]);

		$out = json_decode(topx_dashboard_layout_save('drill', $available), true);

		expect($out['error'])->toBe('This dashboard has too many cards to save its layout.');
		expect($GLOBALS['__test_user_settings'])->not->toHaveKey('topx_dashboard_layout_drill');
	});
});

describe('topx_dashboard_refresh_save', function (): void {
	afterEach(function (): void {
		unset($GLOBALS['page_refresh_interval']);
	});

	it('rejects a request that fails the CSRF check', function (): void {
		$GLOBALS['__test_csrf_ok']            = false;
		$GLOBALS['__test_request']['refresh'] = '60';

		$out = json_decode(topx_dashboard_refresh_save('overview'), true);

		expect($out['error'])->toBe('Invalid request. Please try again.');
		expect($GLOBALS['__test_user_settings'])->toBe([]);
	});

	it('stores an interval offered by Cacti for the drill scope', function (): void {
		$GLOBALS['page_refresh_interval']     = [15 => '15 Seconds', 120 => '2 Minutes'];
		$GLOBALS['__test_request']['refresh'] = '120';

		$out = json_decode(topx_dashboard_refresh_save('drill'), true);

		expect($out)->toBe(['ok' => true]);
		expect($GLOBALS['__test_user_settings']['topx_dashboard_refresh_drill'])->toBe(120);
	});

	it('falls back to the built-in intervals and always allows 0 (no refresh)', function (): void {
		unset($GLOBALS['page_refresh_interval']);

		$GLOBALS['__test_request']['refresh'] = '300';
		expect(json_decode(topx_dashboard_refresh_save('overview'), true))->toBe(['ok' => true]);
		expect($GLOBALS['__test_user_settings']['topx_dashboard_refresh_overview'])->toBe(300);

		$GLOBALS['__test_request']['refresh'] = '0';
		expect(json_decode(topx_dashboard_refresh_save('overview'), true))->toBe(['ok' => true]);
		expect($GLOBALS['__test_user_settings']['topx_dashboard_refresh_overview'])->toBe(0);
	});

	it('rejects an interval the picker does not offer, or a non-numeric value', function (): void {
		$GLOBALS['page_refresh_interval'] = [30 => '30 Seconds'];

		$GLOBALS['__test_request']['refresh'] = '45';
		expect(json_decode(topx_dashboard_refresh_save('overview'), true)['error'])->toBe('Invalid refresh interval.');

		$GLOBALS['__test_request']['refresh'] = '30; DROP';
		expect(json_decode(topx_dashboard_refresh_save('overview'), true)['error'])->toBe('Invalid refresh interval.');

		expect($GLOBALS['__test_user_settings'])->toBe([]);
	});
});

describe('topx_dashboard_tabs', function (): void {
	it('renders both tabs and marks the current one selected', function (): void {
		ob_start();
		topx_dashboard_tabs('drill');
		$out = ob_get_clean();

		expect($out)->toContain("<a class='pic' href='topx.php?action=dashboard'>Overview</a>");
		expect($out)->toContain("<a class='pic selected' href='topx.php?action=view'>Data Source</a>");
	});
});

describe('topx_dashboard_toolbar_refresh', function (): void {
	afterEach(function (): void {
		unset($GLOBALS['page_refresh_interval']);
	});

	it('falls back to the default intervals and selects the current one', function (): void {
		unset($GLOBALS['page_refresh_interval']);

		ob_start();
		topx_dashboard_toolbar_refresh(60);
		$out = ob_get_clean();

		expect($out)->toContain('<option value="30">30 Seconds</option>');
		expect($out)->toContain('<option value="60" selected>1 Minute</option>');
		expect($out)->toContain('<option value="300">5 Minutes</option>');
		// The 0 entry is rendered once, as the explicit "No Refresh" option.
		expect(substr_count($out, 'value="0"'))->toBe(1);
	});
});

describe('topx_overview_card_ajax', function (): void {
	it('rejects a non-POST request', function (): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';

		expect(json_decode(topx_overview_card_ajax(), true)['error'])->toBe('Invalid request. Please try again.');
	});

	it('rejects an unknown card key', function (): void {
		$GLOBALS['__test_request']['card'] = 'bogus';

		expect(json_decode(topx_overview_card_ajax(), true)['error'])->toBe('Unknown card.');
	});

	it('renders a known card expanded on request', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = topx_test_ds_rows();
		$GLOBALS['__test_request']        = ['card' => 'types', 'expanded' => '1'];

		$out = json_decode(topx_overview_card_ajax(), true);

		expect($out['card'])->toBe('types');
		expect($out['html'])->toContain('data-card="types"');
		expect($out['html'])->toContain('data-expanded="1"');
		expect($out['html'])->toContain('CPU');
	});
});

describe('topx_dashboard_resolve_ds', function (): void {
	it('returns null when no data sources exist', function (): void {
		expect(topx_dashboard_resolve_ds())->toBeNull();
	});

	it('uses and remembers a valid requested data source', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = topx_test_ds_rows();
		$GLOBALS['__test_request']['ds']  = '9';

		$ds = topx_dashboard_resolve_ds();

		expect($ds['key'])->toBe(9);
		expect($ds['supported'])->toBeFalse();
		expect($ds['entry']['name'])->toBe('unsupported - RAM');
		expect($GLOBALS['__test_user_settings']['topx_dashboard_ds'])->toBe(9);
	});

	it('falls back to the remembered data source when the request is invalid', function (): void {
		$GLOBALS['__test_db_fetch_assoc']                    = topx_test_ds_rows();
		$GLOBALS['__test_request']['ds']                     = '12345';
		$GLOBALS['__test_user_settings']['topx_dashboard_ds'] = 9;

		expect(topx_dashboard_resolve_ds()['key'])->toBe(9);
	});

	it('falls back to the first catalogue entry when nothing usable is stored', function (): void {
		$GLOBALS['__test_db_fetch_assoc']                    = topx_test_ds_rows();
		$GLOBALS['__test_user_settings']['topx_dashboard_ds'] = 777;

		$ds = topx_dashboard_resolve_ds();

		expect($ds['key'])->toBe(-3);
		expect($ds['supported'])->toBeTrue();
	});
});

describe('topx_dashboard_drill_filter', function (): void {
	it('stores validated records and what selections from the request', function (): void {
		$GLOBALS['__test_request'] = ['records' => '-10', 'what' => 'peak'];

		$filter = topx_dashboard_drill_filter('asc');

		expect($filter)->toBe(['records' => -10, 'sort' => 'asc', 'what' => 'peak']);
		expect($_SESSION['sess_topx_records'])->toBe('-10');
		expect($_SESSION['sess_topx_what'])->toBe('peak');
	});
});

describe('topx_drilldown_card_body tiles and gauges', function (): void {
	beforeEach(function (): void {
		$GLOBALS['__test_db_fetch_cell_prepared'] = function ($sql, $p) {
			return 2048;
		};

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			return [
				['ldid' => 1, 'name' => 'a', 'xvalue' => 2048, 'xpeak' => 4096],
				['ldid' => 2, 'name' => 'b', 'xvalue' => 1024, 'xpeak' => 2048],
			];
		};

		$this->ds = ['key' => 9, 'supported' => false, 'entry' => ['key' => 9, 'name' => 'x', 'count' => '2', 'supported' => 'false']];
	});

	it('formats unsupported tiles with the human-readable scaler', function (): void {
		$body = topx_drilldown_card_body('tiles', $this->ds);

		expect($body)->toContain('<span class="ccTileValue">2</span><span class="ccTileLabel">Data Sources</span>');
		expect($body)->toContain('<span class="ccTileValue">2 K</span><span class="ccTileLabel">Average</span>');
		expect($body)->toContain('<span class="ccTileValue">4 K</span><span class="ccTileLabel">Peak</span>');
	});

	it('renders an average and a peak gauge scaled just above the peak', function (): void {
		$body = topx_drilldown_card_body('gauges', $this->ds);

		expect(substr_count($body, 'class="ccGauge"'))->toBe(2);
		expect($body)->toContain('aria-label="2 K"');
		expect($body)->toContain('aria-label="4 K"');
		// Scale = peak * 1.05, so the average arc fills 2048 / 4300.8 = 47.62%.
		expect($body)->toContain('stroke-dasharray="47.62 100"');
		// Only the max tick is drawn; the null min tick is omitted.
		expect(substr_count($body, 'ccGaugeTick'))->toBe(2);
	});
});

describe('topx_drilldown_card_body distribution bands', function (): void {
	it('places values into every quarter band of the peak', function (): void {
		$GLOBALS['__test_db_fetch_cell_prepared']  = function ($sql, $p) {
			return 1;
		};
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			return [
				['ldid' => 1, 'name' => 'a', 'xvalue' => 10, 'xpeak' => 100],
				['ldid' => 2, 'name' => 'b', 'xvalue' => 30, 'xpeak' => 100],
				['ldid' => 3, 'name' => 'c', 'xvalue' => 60, 'xpeak' => 100],
				['ldid' => 4, 'name' => 'd', 'xvalue' => 90, 'xpeak' => 100],
			];
		};

		$ds   = ['key' => 9, 'supported' => false, 'entry' => ['key' => 9, 'name' => 'x', 'count' => '4', 'supported' => 'false']];
		$body = topx_drilldown_card_body('distribution', $ds);

		expect(substr_count($body, 'style="width:25.00%"'))->toBe(4);
		expect($body)->toContain('0–25% (1)');
		expect($body)->toContain('25–50% (1)');
		expect($body)->toContain('50–75% (1)');
		expect($body)->toContain('75–100% (1)');
	});
});

describe('topx_drilldown_render_card', function (): void {
	it('returns an empty string for an unknown card', function (): void {
		expect(topx_drilldown_render_card('bogus', ['key' => 9, 'supported' => false, 'entry' => []]))->toBe('');
	});

	it('wraps a known card body in the card chrome', function (): void {
		$ds   = ['key' => 9, 'supported' => false, 'entry' => ['key' => 9, 'name' => 'x', 'count' => '0', 'supported' => 'false']];
		$html = topx_drilldown_render_card('rankings', $ds, true);

		expect($html)->toContain('data-card="rankings"');
		expect($html)->toContain('<h2 class="ccTitle">Rankings</h2>');
		expect($html)->toContain('ccCardExpanded');
		expect($html)->toContain('No data for this source over the selected timespan.');
	});
});

describe('topx_drilldown_card_ajax', function (): void {
	it('rejects a non-POST request', function (): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';

		expect(json_decode(topx_drilldown_card_ajax(), true)['error'])->toBe('Invalid request. Please try again.');
	});

	it('reports when no data source can be resolved', function (): void {
		$GLOBALS['__test_request']['card'] = 'tiles';

		expect(json_decode(topx_drilldown_card_ajax(), true)['error'])->toBe('No data source selected.');
	});

	it('rejects an unknown card key', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = topx_test_ds_rows();
		$GLOBALS['__test_request']        = ['ds' => '9', 'card' => 'bogus'];

		expect(json_decode(topx_drilldown_card_ajax(), true)['error'])->toBe('Unknown card.');
	});

	it('renders the requested card for the resolved data source', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = topx_test_ds_rows();
		$GLOBALS['__test_request']        = ['ds' => '9', 'card' => 'rankings', 'expanded' => '1'];

		$out = json_decode(topx_drilldown_card_ajax(), true);

		expect($out['card'])->toBe('rankings');
		expect($out['html'])->toContain('data-card="rankings"');
		expect($out['html'])->toContain('data-expanded="1"');
	});
});

describe('topx_overview_dashboard', function (): void {
	it('stops after the tabs when DS Stats is disabled', function (): void {
		ob_start();
		topx_overview_dashboard();
		$out = ob_get_clean();

		expect($out)->toContain('topx_dashboard.css');
		expect($out)->toContain("<div class='tabs'>");
		expect($out)->toContain('settings.php?tab=data');
		expect($out)->not->toContain('id="topx_dashboard"');
	});

	it('renders the toolbar, the saved card layout, refresh timer and catalogue', function (): void {
		$GLOBALS['__test_config_options']                                   = ['dsstats_enable' => 'on'];
		$GLOBALS['__test_db_fetch_assoc']                                   = topx_test_ds_rows();
		$GLOBALS['__test_user_settings']['topx_dashboard_refresh_overview'] = 60;
		$GLOBALS['__test_user_settings']['topx_dashboard_layout_overview']  = json_encode(['order' => ['types', 'summary'], 'expanded' => ['types' => true]]);

		ob_start();
		topx_overview_dashboard();
		$out = ob_get_clean();

		expect($out)->toContain("<a class='pic selected' href='topx.php?action=dashboard'>Overview</a>");
		expect($out)->toContain('plugins/topx/js/topx_dashboard.js?v=' . filemtime(topx_test_page_fixture() . '/plugins/topx/js/topx_dashboard.js'));
		expect($out)->toContain('refreshMSeconds = 60000;');
		expect($out)->toContain('data-card-action="overview_card"');
		expect($out)->toContain('data-card="types"');
		expect($out)->toContain('data-card="summary"');
		expect($out)->not->toContain('data-card="uptime"');
		// Absent cards (including the composite data-source cards) are offered in the Add selector.
		expect($out)->toContain('<option value="uptime">Uptime by Host</option>');
		expect($out)->toContain('<option value="ds-3:chart">CPU : Ranking Chart</option>');
		expect($out)->toContain('var topxDashCatalog = {"summary":"Catalogue Summary"');
		expect($out)->toContain('initTopxDashboard();');
	});
});

describe('topx_drilldown_dashboard', function (): void {
	it('stops after the tabs when DS Stats is disabled', function (): void {
		ob_start();
		topx_drilldown_dashboard();
		$out = ob_get_clean();

		expect($out)->toContain("<a class='pic selected' href='topx.php?action=view'>Data Source</a>");
		expect($out)->toContain('settings.php?tab=data');
		expect($out)->not->toContain('id="topx_dashboard"');
	});

	it('explains that no data sources are available yet', function (): void {
		$GLOBALS['__test_config_options'] = ['dsstats_enable' => 'on'];

		ob_start();
		topx_drilldown_dashboard();
		$out = ob_get_clean();

		expect($out)->toContain('No TopX data sources are available yet.');
		expect($out)->toContain('<!-- html_end_box -->');
		expect($out)->not->toContain('id="topx_dashboard"');
	});

	it('renders the filters, cards and catalogue for the resolved data source', function (): void {
		$GLOBALS['__test_config_options']                                = ['dsstats_enable' => 'on'];
		$GLOBALS['__test_db_fetch_assoc']                                = topx_test_ds_rows();
		$GLOBALS['__test_db_fetch_cell_prepared']                        = function ($sql, $p) {
			return strpos($sql, 'SELECT hash FROM data_template') !== false ? 'abc123' : 5;
		};
		$GLOBALS['__test_request']['ds']                                 = '9';
		$GLOBALS['__test_user_settings']['topx_dashboard_refresh_drill'] = 30;
		$GLOBALS['__test_user_settings']['topx_dashboard_layout_drill']  = json_encode(['order' => ['tiles'], 'expanded' => []]);

		ob_start();
		topx_drilldown_dashboard();
		$out = ob_get_clean();

		expect($out)->toContain('refreshMSeconds = 30000;');
		expect($out)->toContain('topx.php?action=view\u0026ds=9\u0026header=false');
		expect($out)->toContain('<option value="9" selected>unsupported - RAM (4)</option>');
		expect($out)->toContain('topx_sources.php?action=edit&amp;hash=abc123');
		expect($out)->toContain('data-scope="9"');
		expect($out)->toContain('data-card="tiles"');
		expect($out)->not->toContain('data-card="rankings"');
		expect($out)->toContain('<option value="rankings">Rankings</option>');
		expect($out)->toContain('var topxDashCatalog = {"rankings":"Rankings","chart":"Ranking Chart","tiles":"Summary","gauges":"Average and Peak","distribution":"Values by % of Peak"}');
	});
});
