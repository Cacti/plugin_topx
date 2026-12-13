<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

/*
 * Cacti's dsstats tables hold one row per consolidation function (cf 0 =
 * AVERAGE, cf 1 = MAX) for each (local_data_id, rrd_name). Every read of a
 * data_source_stats_* table must keep only the cf 0 rows, or the correlated
 * sub-selects return two rows (MySQL error 1242) and the joins double count.
 */
function topx_test_capture_ranking_sql(string $operation, bool $supported = true): array {
	$sql = [];

	$GLOBALS['__test_db_fetch_row_prepared'] = function ($q, $p) use ($operation) {
		return ['id' => 8, 'hash' => 'abc', 'operation' => $operation];
	};

	$GLOBALS['__test_db_fetch_cell_prepared'] = function ($q, $p) use (&$sql) {
		if (strpos($q, 'data_source_stats_') !== false) {
			$sql[] = $q;
		}

		return 12;
	};

	$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($q, $p) use (&$sql) {
		$sql[] = $q;

		return [['ldid' => 1, 'name' => 'eth0', 'xvalue' => 1, 'xpeak' => 2]];
	};

	topx_compute_ranking($supported ? -8 : 8, $supported, 'data_source_stats_weekly', 'average', 'DESC', 5, 'xvalue', [1]);

	unset($GLOBALS['__test_db_fetch_row_prepared'], $GLOBALS['__test_db_fetch_cell_prepared'], $GLOBALS['__test_db_fetch_assoc_prepared']);

	return $sql;
}

describe('dsstats AVERAGE consolidation filter', function (): void {
	it('filters every dsstats table reference of a ranking on cf 0', function (string $operation, bool $supported): void {
		$queries = topx_test_capture_ranking_sql($operation, $supported);

		expect($queries)->not->toBeEmpty();

		foreach ($queries as $sql) {
			$tables = substr_count($sql, 'data_source_stats_weekly');

			expect($tables)->toBeGreaterThan(0);
			// One cf predicate per table reference: the join and each sub-select.
			expect(preg_match_all('/\bcf = 0\b/', $sql))->toBe($tables);
			expect($sql)->toContain('t2.local_data_id AND t2.cf = 0');
		}
	})->with([
		'unsupported'          => ['', false],
		'single field'         => ['cpu=cpu', true],
		'single field divisor' => ['uptime=uptime/8640000', true],
		'percentage'           => ['total%used', true],
		'discards and errors'  => ['discards_in+errors_in', true],
		'traffic'              => ['traffic_in+traffic_out', true],
		'generic sum'          => ['reads+writes', true],
	]);

	it('filters the uptime lookup on cf 0', function (): void {
		$captured = '';

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) use (&$captured) {
			$captured = $sql;

			return [['val' => 8640000]];
		};

		expect(topx_uptime_host_days())->toBe([1.0]);
		expect($captured)->toContain('WHERE s.cf = 0 AND');

		unset($GLOBALS['__test_db_fetch_assoc_prepared']);
	});
});

describe('failed dsstats queries', function (): void {
	it('averages a failed query as no rows', function (): void {
		expect(topx_average_rows(false))->toBe(0.0);
	});

	it('returns an empty ranking instead of throwing when every query fails', function (string $operation, bool $supported): void {
		$GLOBALS['__test_db_fetch_row_prepared'] = function ($q, $p) use ($operation) {
			return ['id' => 8, 'hash' => 'abc', 'operation' => $operation];
		};

		$GLOBALS['__test_db_fetch_cell_prepared'] = function ($q, $p) {
			return strpos($q, 'FROM data_template WHERE hash') !== false ? 12 : false;
		};

		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($q, $p) {
			return false;
		};

		$out = topx_compute_ranking($supported ? -8 : 8, $supported, 'data_source_stats_daily', 'average', 'DESC', 5, 'xvalue');

		expect($out['rows'])->toBe([]);
		expect($out['avg'])->toBe(0.0);

		unset($GLOBALS['__test_db_fetch_row_prepared'], $GLOBALS['__test_db_fetch_cell_prepared'], $GLOBALS['__test_db_fetch_assoc_prepared']);
	})->with([
		'unsupported'         => ['', false],
		'single field'        => ['cpu=cpu', true],
		'percentage'          => ['total%used', true],
		'discards and errors' => ['discards_in+errors_in', true],
		'traffic'             => ['traffic_in+traffic_out', true],
		'generic sum'         => ['reads+writes', true],
	]);

	it('treats failed list and uptime queries as empty', function (): void {
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($q, $p) {
			return false;
		};

		expect(topx_get_ds_list())->toBe([]);
		expect(topx_uptime_host_days())->toBe([]);

		unset($GLOBALS['__test_db_fetch_assoc_prepared']);
	});
});
