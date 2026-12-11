<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/arrays.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/sources.php';
require_once dirname(__DIR__, 2) . '/includes/dashboard.php';

describe('topx_site_normalize', function (): void {
	it('treats empty and -1 as All Sites', function (): void {
		expect(topx_site_normalize(''))->toBe([]);
		expect(topx_site_normalize('-1'))->toBe([]);
		expect(topx_site_normalize(-1))->toBe([]);
		expect(topx_site_normalize([3, -1]))->toBe([]);
		expect(topx_site_normalize(null))->toBe([]);
	});

	it('returns unique sorted ids from a comma list or an array', function (): void {
		expect(topx_site_normalize('7,3,0,3'))->toBe([0, 3, 7]);
		expect(topx_site_normalize(['7', 3, ' 0 ']))->toBe([0, 3, 7]);
		expect(topx_site_normalize(5))->toBe([5]);
	});

	it('drops pieces that are not whole numbers', function (): void {
		expect(topx_site_normalize('2,abc,1.5,,4'))->toBe([2, 4]);
	});
});

describe('topx_site_filter_sql', function (): void {
	it('adds nothing for All Sites', function (): void {
		expect(topx_site_filter_sql([], 't1.local_data_id'))->toBe(['join' => '', 'where' => '', 'params' => []]);
	});

	it('binds positive site ids through the device join', function (): void {
		$site = topx_site_filter_sql([3, 7], 't1.local_data_id');

		expect($site['join'])->toContain('INNER JOIN data_local AS dl ON dl.id = t1.local_data_id');
		expect($site['join'])->toContain('INNER JOIN host AS h ON h.id = dl.host_id');
		expect($site['where'])->toBe(' AND (h.site_id IN (?, ?))');
		expect($site['params'])->toBe([3, 7]);
	});

	it('matches No Site as a missing or unknown site and combines with ids', function (): void {
		expect(topx_site_filter_sql([0], 'x')['where'])->toBe(' AND (NOT EXISTS (SELECT 1 FROM sites AS st WHERE st.id = h.site_id))');

		$site = topx_site_filter_sql([0, 4], 'x');

		expect($site['where'])->toBe(' AND (h.site_id IN (?) OR NOT EXISTS (SELECT 1 FROM sites AS st WHERE st.id = h.site_id))');
		expect($site['params'])->toBe([4]);
	});
});

describe('site scoped queries', function (): void {
	beforeEach(function (): void {
		$GLOBALS['__test_prepared'] = [];

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			$GLOBALS['__test_prepared'][] = ['sql' => $sql, 'params' => $p];

			return [];
		};

		$GLOBALS['__test_db_fetch_cell_prepared'] = function ($sql, $p) {
			$GLOBALS['__test_prepared'][] = ['sql' => $sql, 'params' => $p];

			return 12;
		};
	});

	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_assoc_prepared'], $GLOBALS['__test_db_fetch_cell_prepared'], $GLOBALS['__test_db_fetch_row_prepared'], $GLOBALS['__test_prepared']);
	});

	it('scopes the data source list and its counts to the selected sites', function (): void {
		topx_get_ds_list([2]);

		expect($GLOBALS['__test_prepared'])->toHaveCount(2);

		foreach ($GLOBALS['__test_prepared'] as $call) {
			expect($call['sql'])->toContain('INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id');
			expect($call['sql'])->toContain('h.site_id IN (?)');
			expect($call['params'])->toBe([2]);
		}
	});

	it('scopes the uptime hosts and the overview stats', function (): void {
		topx_uptime_host_days([5]);
		topx_overview_stats([5]);

		expect($GLOBALS['__test_prepared'][0]['sql'])->toContain("s.average > 0 AND (h.site_id IN (?))");
		expect($GLOBALS['__test_prepared'][0]['params'])->toBe([5]);
		expect($GLOBALS['__test_prepared'][1]['params'])->toBe([5]);
	});

	it('appends the site ids after the existing ranking parameters', function (): void {
		topx_compute_ranking(9, false, 'data_source_stats_daily', 'average', 'DESC', 5, 'xvalue', [1, 2]);

		expect($GLOBALS['__test_prepared'][0]['params'])->toBe([9, 1, 2]);
		expect($GLOBALS['__test_prepared'][1]['sql'])->toContain('WHERE t1.data_template_id = ? AND (h.site_id IN (?, ?))');
		expect($GLOBALS['__test_prepared'][1]['params'])->toBe([9, 1, 2]);
	});

	it('passes the sites to the combined two-metric helpers', function (): void {
		$GLOBALS['__test_db_fetch_row_prepared'] = function ($sql, $p) {
			return ['hash' => 'h', 'operation' => 'traffic_in+traffic_out'];
		};

		topx_compute_ranking(-4, true, 'data_source_stats_daily', 'average', 'DESC', 5, 'xvalue', [3]);

		$assoc = array_values(array_filter($GLOBALS['__test_prepared'], fn($call) => str_contains($call['sql'], 'rrd_name = ?')));

		expect($assoc)->toHaveCount(2);
		expect($assoc[0]['params'])->toBe(['traffic_in', 12, 'traffic_out', 3]);
		expect($assoc[1]['params'])->toBe(['traffic_in', 'traffic_in', 12, 'traffic_out', 3]);
	});
});

describe('topx_overview_sites', function (): void {
	afterEach(function (): void {
		$_SESSION = [];
		$GLOBALS['__test_request']         = [];
		$GLOBALS['__test_nfilter_request'] = [];
	});

	it('defaults to All Sites', function (): void {
		$_SESSION = [];

		expect(topx_overview_sites())->toBe([]);
		expect($_SESSION['sess_topx_overview_site'])->toBe('-1');
	});

	it('remembers a validated request selection', function (): void {
		$_SESSION = [];
		$GLOBALS['__test_request']['site']         = '7,0';
		$GLOBALS['__test_nfilter_request']['site'] = '7,0';

		expect(topx_overview_sites())->toBe([0, 7]);
		expect($_SESSION['sess_topx_overview_site'])->toBe('0,7');

		$GLOBALS['__test_request']['site']         = '-1';
		$GLOBALS['__test_nfilter_request']['site'] = '-1';

		expect(topx_overview_sites())->toBe([]);
		expect($_SESSION['sess_topx_overview_site'])->toBe('-1');
	});
});

describe('topx_dashboard_toolbar_site', function (): void {
	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_assoc']);
	});

	it('renders a multi-select with No Site and every site, marking the selection', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			return [['id' => 3, 'name' => 'Edge <A>'], ['id' => 8, 'name' => 'Core']];
		};

		ob_start();
		topx_dashboard_toolbar_site([0, 8]);
		$html = ob_get_clean();

		expect($html)->toContain("<select id=\"site\" class=\"topxSiteFilter\" multiple");
		expect($html)->toContain('data-none-text="All Sites"');
		expect($html)->toContain('<option value="0" selected>No Site</option>');
		expect($html)->toContain('<option value="3">Edge &lt;A&gt;</option>');
		expect($html)->toContain('<option value="8" selected>Core</option>');
	});
});

describe('topx_overview_card_body with sites', function (): void {
	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_assoc_prepared'], $GLOBALS['__test_db_fetch_assoc']);
		$_SESSION = [];
	});

	it('renders the uptime buckets as a table when embedded', function (): void {
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			$GLOBALS['__test_uptime_params'] = $p;

			return [['val' => 100 * 86400 * 3], ['val' => 100 * 86400 * 400]];
		};

		$html = topx_overview_card_body('uptime', [6], true);

		expect($GLOBALS['__test_uptime_params'])->toBe([6]);
		expect($html)->toContain('<table class="cactiTable">');
		expect($html)->toContain('<td>1 day – 1 week</td><td class="right">1</td>');
		expect($html)->not->toContain('topx-bb-chart');

		unset($GLOBALS['__test_uptime_params']);
	});

	it('uses the remembered Overview selection when no sites are passed', function (): void {
		$_SESSION = ['sess_topx_overview_site' => '4', 'sess_topx_overview_supported' => '0'];

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			$GLOBALS['__test_types_params'][] = $p;

			return [];
		};

		expect(topx_overview_card_body('types'))->toContain('No data sources are available yet.');
		expect($GLOBALS['__test_types_params'])->toBe([[4], [4]]);

		unset($GLOBALS['__test_types_params']);
	});
});

describe('topx_drilldown_payload span', function (): void {
	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_cell_prepared']);
	});

	it('picks the dsstats bucket from an explicit span', function (): void {
		$GLOBALS['__test_db_fetch_cell_prepared'] = function ($sql, $p) {
			$GLOBALS['__test_span_sql'] = $sql;

			return 0;
		};

		topx_drilldown_payload(['key' => 9, 'supported' => false], ['records' => 5, 'sort' => 'desc', 'what' => 'average', 'span' => 86400]);

		expect($GLOBALS['__test_span_sql'])->toContain('data_source_stats_daily');

		unset($GLOBALS['__test_span_sql']);
	});
});
