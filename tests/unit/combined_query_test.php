<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

describe('topx_get_ds_list', function (): void {
	it('merges the supported and unsupported template queries', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [['dsname' => 'CPU', 'dsid' => '3', 'tplid' => '11', 'dscount' => '2', 'sup' => 'true']];
			}

			return [['dsname' => 'unsupported - RAM', 'dsid' => '9', 'dscount' => '1', 'sup' => 'false']];
		};

		$list = topx_get_ds_list();

		expect($list)->toHaveKey(-3);
		expect($list)->toHaveKey(9);
		expect($list[-3]['template_id'])->toBe(11);

		unset($GLOBALS['__test_db_fetch_assoc']);
	});
});

describe('topx_overview_stats', function (): void {
	it('counts a multi-definition template\'s data sources only once', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				// Two definitions on the same template (id 11), 4 instances.
				return [
					['dsname' => 'Traffic In',  'dsid' => '3', 'tplid' => '11', 'dscount' => '4', 'sup' => 'true'],
					['dsname' => 'Traffic Out', 'dsid' => '4', 'tplid' => '11', 'dscount' => '4', 'sup' => 'true'],
				];
			}

			return [['dsname' => 'unsupported - RAM', 'dsid' => '9', 'dscount' => '1', 'sup' => 'false']];
		};

		$stats = topx_overview_stats();

		expect($stats['supported_types'])->toBe(2);
		expect($stats['unsupported_types'])->toBe(1);
		// 4 (template 11, counted once) + 1 (template 9) = 5, not 4 + 4 + 1.
		expect($stats['total_sources'])->toBe(5);

		unset($GLOBALS['__test_db_fetch_assoc']);
	});
});

describe('topx_combined_sum_mean', function (): void {
	it('binds the rrd names and template id in order and averages the sums', function (): void {
		$captured = null;

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $params) use (&$captured) {
			$captured = ['sql' => $sql, 'params' => $params];

			return [['ldid' => 1, 'xvalue' => 10], ['ldid' => 2, 'xvalue' => 20]];
		};

		$avg = topx_combined_sum_mean('data_source_stats_hourly', 42, 'discards_in', 'errors_in');

		expect($avg)->toBe(15.0);
		expect($captured['params'])->toBe(['errors_in', 42, 'discards_in']);
		expect($captured['sql'])->toContain('average + (SELECT average FROM data_source_stats_hourly');

		unset($GLOBALS['__test_db_fetch_assoc_prepared']);
	});
});

describe('topx_combined_result', function (): void {
	it('builds a whitelisted ordered query with the scaling multiplier', function (): void {
		$captured = null;

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $params) use (&$captured) {
			$captured = ['sql' => $sql, 'params' => $params];

			return [['name' => 'eth0', 'ldid' => 1, 'xvalue' => 5, 'xpeak' => 9]];
		};

		$rows = topx_combined_result('data_source_stats_daily', 7, 'traffic_in', 'traffic_out', 8, 'xvalue', 'DESC', ' LIMIT 5');

		expect($rows)->toHaveCount(1);
		expect($captured['params'])->toBe(['traffic_in', 'traffic_in', 7, 'traffic_out']);
		expect($captured['sql'])->toContain('8 * average');
		expect($captured['sql'])->toMatch('/HAVING xvalue IS NOT NULL\s+ORDER BY xvalue DESC LIMIT 5$/');

		unset($GLOBALS['__test_db_fetch_assoc_prepared']);
	});
});

describe('topx_compute_ranking', function (): void {
	beforeEach(function (): void {
		$this->queries = [];
		$this->fields  = ['traffic_in', 'traffic_out'];

		$GLOBALS['__test_db_fetch_cell_prepared'] = function ($sql, $params) {
			if (str_contains($sql, 'FROM data_template_rrd')) {
				return $params[0] === 7 && in_array($params[1], $this->fields, true) ? '3' : '0';
			}

			if (str_contains($sql, 'FROM data_template WHERE hash')) {
				return '7';
			}

			$this->queries[] = ['sql' => $sql, 'params' => $params];

			return '550';
		};

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $params) {
			$this->queries[] = ['sql' => $sql, 'params' => $params];

			return [['ldid' => 1, 'xvalue' => 1500], ['ldid' => 2, 'xvalue' => 500]];
		};
	});

	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_row_prepared'], $GLOBALS['__test_db_fetch_cell_prepared'], $GLOBALS['__test_db_fetch_assoc_prepared']);
	});

	it('ranks only the field a single-field source names', function (string $operation, float $divisor): void {
		$GLOBALS['__test_db_fetch_row_prepared'] = fn() => ['hash' => 'h', 'operation' => $operation];

		$ranking = topx_compute_ranking(-4, true, 'data_source_stats_hourly', 'average', 'DESC', 5, 'xvalue', [3]);

		expect($ranking['avg'])->toBe(550.0);
		expect($ranking['rows'])->toHaveCount(2);
		expect($this->queries)->toHaveCount(2);

		foreach ($this->queries as $query) {
			expect($query['sql'])->toContain('h.site_id IN (?)) AND t2.rrd_name = ?');
		}

		expect($this->queries[0]['params'])->toBe([$divisor, 7, 3, 'traffic_in']);
		expect($this->queries[1]['params'])->toBe([$divisor, $divisor, 7, 3, 'traffic_in']);
	})->with([
		'field'           => ['traffic_in', 1.0],
		'field=field'     => ['traffic_in=traffic_in', 1.0],
		'field/N'         => ['traffic_in/100', 100.0],
		'field=field/N'   => ['traffic_in=traffic_in/100', 100.0],
	]);

	it('keeps ranking every field when the template has no field of that name', function (): void {
		$GLOBALS['__test_db_fetch_row_prepared'] = fn() => ['hash' => 'h', 'operation' => 'load=load'];

		topx_compute_ranking(-4, true, 'data_source_stats_hourly', 'average', 'DESC', 5, 'xvalue');

		expect($this->queries)->toHaveCount(2);

		foreach ($this->queries as $query) {
			expect($query['sql'])->not->toContain('rrd_name = ?');
		}

		expect($this->queries[1]['params'])->toBe([1.0, 1.0, 7]);
	});

	it('leaves out data sources without a value for the ranked statistic', function (string $operation, bool $supported, string $condition): void {
		$GLOBALS['__test_db_fetch_row_prepared'] = fn() => ['hash' => 'h', 'operation' => $operation];

		topx_compute_ranking($supported ? -4 : 4, $supported, 'data_source_stats_hourly', 'peak', 'ASC', 2, 'xpeak');

		$ranked = array_values(array_filter($this->queries, fn($query) => str_contains($query['sql'], 'LIMIT 2')));

		expect($ranked)->toHaveCount(1);
		expect($ranked[0]['sql'])->toMatch('/' . $condition . '\s+ORDER BY/');
	})->with([
		'unsupported'  => ['', false, 'HAVING xpeak IS NOT NULL'],
		'single field' => ['traffic_in=traffic_in', true, 't2\.peak IS NOT NULL'],
		'percentage'   => ['total%used', true, 'HAVING xpeak IS NOT NULL'],
		'sum'          => ['traffic_in+traffic_out', true, 'HAVING xpeak IS NOT NULL'],
	]);
});

describe('topx_operation_field', function (): void {
	it('is empty for expressions that combine fields', function (string $operation): void {
		expect(topx_operation_field($operation))->toBe('');
	})->with(['', 'traffic_in+traffic_out', 'hdd_total%hdd_used', 'not an expression']);
});
