<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/arrays.php';
require_once dirname(__DIR__, 2) . '/setup.php';

describe('topx_filter_arrays', function (): void {
	it('exposes the age, records, sort and what option sets', function (): void {
		$filters = topx_filter_arrays();

		expect($filters)->toHaveKeys(['age', 'records', 'sort', 'what']);
		expect($filters['age'])->toHaveKeys(['hour', 'day', 'week', 'month', 'year']);
		expect(array_keys($filters['records']))->toBe([5, 10, 20, 50, -5, -10, -20, -50, 0]);
		expect($filters['sort'])->toHaveKeys(['asc', 'desc']);
		expect($filters['what'])->toHaveKeys(['average', 'peak']);
	});
});

describe('topx_config_arrays', function (): void {
	beforeEach(function (): void {
		$GLOBALS['__test_augmented_roles'] = [];
	});

	afterEach(function (): void {
		unset($GLOBALS['user_auth_realms'], $GLOBALS['user_auth_realm_filenames']);
	});

	it('publishes the filter arrays as a global', function (): void {
		// Keep the upgrade trigger a no-op off relevant pages so this unit test
		// stays focused on the published arrays.
		test_set_current_page('graph_view.php');

		unset($GLOBALS['topx_filter_arrays']);

		topx_config_arrays();

		expect($GLOBALS['topx_filter_arrays'])->toBeArray();
		expect($GLOBALS['topx_filter_arrays'])->toHaveKey('age');
	});

	it('places the view realm in Normal User and the management realm in General Administration', function (): void {
		test_set_current_page('graph_view.php');

		topx_config_arrays();

		expect($GLOBALS['__test_augmented_roles'])->toBe([
			['Normal User', ['topx.php']],
			['General Administration', ['topx_sources.php']],
		]);
	});

	it('replaces the loaded TopX realm labels with their translations', function (): void {
		test_set_current_page('graph_view.php');

		$GLOBALS['user_auth_realms'] = [
			7   => 'View Graphs',
			105 => 'stored view label',
			106 => 'stored management label',
			107 => 'Other Plugin Realm',
		];
		$GLOBALS['user_auth_realm_filenames'] = [
			'graph_view.php'   => 7,
			'topx.php'         => 105,
			'topx_sources.php' => 106,
			'other.php'        => 107,
		];

		topx_config_arrays();

		expect($GLOBALS['user_auth_realms'])->toBe([
			7   => 'View Graphs',
			105 => 'View TopX Charts',
			106 => 'Manage TopX Data Sources',
			107 => 'Other Plugin Realm',
		]);
	});

	it('leaves the realm labels alone when the TopX realms are not loaded', function (): void {
		test_set_current_page('graph_view.php');

		$GLOBALS['user_auth_realms']          = [7 => 'View Graphs'];
		$GLOBALS['user_auth_realm_filenames'] = ['graph_view.php' => 7, 'topx.php' => 105];

		topx_config_arrays();

		expect($GLOBALS['user_auth_realms'])->toBe([7 => 'View Graphs']);
	});
});
