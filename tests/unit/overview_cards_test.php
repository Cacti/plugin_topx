<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/arrays.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/sources.php';
require_once dirname(__DIR__, 2) . '/includes/dashboard.php';

describe('topx_overview composite card keys', function (): void {
	it('builds and parses a composite data-source card key', function (): void {
		expect(topx_overview_composite_key(-5, 'chart'))->toBe('ds-5:chart');
		expect(topx_overview_parse_composite_key('ds-5:chart'))->toBe(['ds_key' => -5, 'card' => 'chart']);
	});

	it('returns null for a plain aggregate card key', function (): void {
		expect(topx_overview_parse_composite_key('summary'))->toBeNull();
		expect(topx_overview_parse_composite_key('uptime'))->toBeNull();
	});
});

describe('topx_overview_datasource_cards', function (): void {
	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_assoc']);
	});

	it('lists each supported source card and omits unsupported sources', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [['dsname' => 'Device - Uptime', 'dsid' => '3', 'tplid' => '12', 'sorting' => 'asc', 'dscount' => '2', 'sup' => 'true']];
			}

			return [['dsname' => 'unsupported - X', 'dsid' => '9', 'dscount' => '1', 'sup' => 'false']];
		};

		$cards = topx_overview_datasource_cards();

		// Supported source keyed by the negative of its definition id (-3), with
		// one composite per drilldown card type and a "<name> : <card>" title.
		expect($cards)->toHaveKey('ds-3:rankings');
		expect($cards['ds-3:rankings']['title'])->toBe('Device - Uptime : Rankings');
		expect($cards['ds-3:chart']['title'])->toBe('Device - Uptime : Ranking Chart');
		expect($cards['ds-3:chart']['ds_key'])->toBe(-3);
		expect($cards['ds-3:chart']['card'])->toBe('chart');

		// The unsupported template (positive key 9) contributes no cards.
		expect($cards)->not->toHaveKey('ds9:rankings');
		expect(cacti_count($cards))->toBe(cacti_count(topx_drilldown_available_cards()));
	});
});

describe('topx_overview_card_catalog and available cards', function (): void {
	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_assoc']);
	});

	it('keeps the aggregate cards first, then appends composite cards', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [['dsname' => 'CPU', 'dsid' => '7', 'tplid' => '12', 'sorting' => 'desc', 'dscount' => '2', 'sup' => 'true']];
			}

			return [];
		};

		$keys = topx_overview_available_cards();

		expect(array_slice($keys, 0, 4))->toBe(['summary', 'distribution', 'uptime', 'types']);
		expect($keys)->toContain('ds-7:tiles');
		expect($keys)->toContain('ds-7:rankings');
	});
});

describe('topx_overview_records', function (): void {
	beforeEach(function (): void {
		$_SESSION = [];
		$GLOBALS['__test_request']         = [];
		$GLOBALS['__test_nfilter_request'] = [];
	});

	it('defaults to Top 5 when nothing is stored', function (): void {
		expect(topx_overview_records())->toBe(5);
	});

	it('persists a validated request value', function (): void {
		$GLOBALS['__test_request']         = ['records' => '20'];
		$GLOBALS['__test_nfilter_request'] = ['records' => '20'];

		expect(topx_overview_records())->toBe(20);
		expect($_SESSION['sess_topx_overview_records'])->toBe('20');
	});

	it('ignores an invalid request value', function (): void {
		$GLOBALS['__test_request']         = ['records' => '999'];
		$GLOBALS['__test_nfilter_request'] = ['records' => '999'];

		expect(topx_overview_records())->toBe(5);
	});
});

describe('topx_overview_supported_only', function (): void {
	beforeEach(function (): void {
		$_SESSION = [];
		$GLOBALS['__test_request']         = [];
		$GLOBALS['__test_nfilter_request'] = [];
	});

	it('defaults to on (supported-only) when nothing is stored', function (): void {
		expect(topx_overview_supported_only())->toBeTrue();
		expect($_SESSION['sess_topx_overview_supported'])->toBe('1');
	});

	it('persists an off request value', function (): void {
		$GLOBALS['__test_request']         = ['supported' => '0'];
		$GLOBALS['__test_nfilter_request'] = ['supported' => '0'];

		expect(topx_overview_supported_only())->toBeFalse();
		expect($_SESSION['sess_topx_overview_supported'])->toBe('0');
	});

	it('persists an on request value', function (): void {
		$GLOBALS['__test_request']         = ['supported' => '1'];
		$GLOBALS['__test_nfilter_request'] = ['supported' => '1'];

		expect(topx_overview_supported_only())->toBeTrue();
		expect($_SESSION['sess_topx_overview_supported'])->toBe('1');
	});

	it('honours a stored off preference', function (): void {
		$_SESSION = ['sess_topx_overview_supported' => '0'];

		expect(topx_overview_supported_only())->toBeFalse();
	});
});

describe('topx_dashboard_toolbar_supported', function (): void {
	it('renders the Supported toggle as a Cacti switch, checked, when on', function (): void {
		ob_start();
		topx_dashboard_toolbar_supported(true);
		$html = (string) ob_get_clean();

		expect($html)->toContain('id="topx_dashboard_supported"');
		expect($html)->toContain('class="checkboxSwitch"');
		expect($html)->toContain('checkboxSlider checkboxRound');
		expect($html)->toContain('Supported');
		expect($html)->toContain('checked');
	});

	it('renders the Supported switch unchecked when off', function (): void {
		ob_start();
		topx_dashboard_toolbar_supported(false);
		$html = (string) ob_get_clean();

		expect($html)->toContain('class="checkboxSwitch"');
		expect($html)->not->toContain('checked');
	});
});

describe('topx_overview_card_body types supported filter', function (): void {
	beforeEach(function (): void {
		$_SESSION = [];
		$GLOBALS['__test_request']         = [];
		$GLOBALS['__test_nfilter_request'] = [];
		$GLOBALS['__test_db_fetch_assoc']  = function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [['dsname' => 'Device - Uptime', 'dsid' => '3', 'tplid' => '12', 'sorting' => 'asc', 'dscount' => '2', 'sup' => 'true']];
			}

			return [['dsname' => 'Legacy RAM', 'dsid' => '9', 'dscount' => '1', 'sup' => 'false']];
		};
	});

	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_assoc']);
		$_SESSION = [];
	});

	it('lists only supported sources by default', function (): void {
		$body = topx_overview_card_body('types');

		expect($body)->toContain('Device - Uptime');
		expect($body)->not->toContain('Legacy RAM');
	});

	it('includes unsupported sources when the toggle is off', function (): void {
		$_SESSION = ['sess_topx_overview_supported' => '0'];

		$body = topx_overview_card_body('types');

		expect($body)->toContain('Device - Uptime');
		expect($body)->toContain('Legacy RAM');
	});
});

describe('topx_overview_card_filter', function (): void {
	beforeEach(function (): void {
		$GLOBALS['__test_request']         = [];
		$GLOBALS['__test_nfilter_request'] = [];
	});

	it('takes the record limit from the overview selector and the sort from the source', function (): void {
		$_SESSION = ['sess_topx_overview_records' => '10'];

		expect(topx_overview_card_filter(['sorting' => 'asc']))->toBe(['records' => 10, 'sort' => 'asc', 'what' => 'average']);
	});

	it('defaults the sort direction to desc', function (): void {
		$_SESSION = ['sess_topx_overview_records' => '5'];

		expect(topx_overview_card_filter([])['sort'])->toBe('desc');
	});
});

describe('topx_dashboard_toolbar_records', function (): void {
	it('prints a TopX record-limit selector sharing the drilldown records id', function (): void {
		ob_start();
		topx_dashboard_toolbar_records(10);
		$html = (string) ob_get_clean();

		expect($html)->toContain('topx_dashboard_records');
		expect($html)->toContain('TopX');
		expect($html)->toContain('Top 10');
	});
});

describe('topx_overview_datasource_card_body', function (): void {
	afterEach(function (): void {
		unset(
			$GLOBALS['__test_db_fetch_assoc'],
			$GLOBALS['__test_db_fetch_row_prepared'],
			$GLOBALS['__test_db_fetch_cell_prepared'],
			$GLOBALS['__test_db_fetch_assoc_prepared']
		);
	});

	it('renders a supported source drilldown card via the composite dispatch', function (): void {
		$_SESSION = [];
		$GLOBALS['__test_request']         = [];
		$GLOBALS['__test_nfilter_request'] = [];

		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [['dsname' => 'CPU', 'dsid' => '7', 'tplid' => '12', 'sorting' => 'desc', 'dscount' => '2', 'sup' => 'true']];
			}

			return [];
		};

		$GLOBALS['__test_db_fetch_row_prepared'] = function ($sql, $p) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [
					'id'              => 7,
					'hash'            => 'abc',
					'operation'       => 'cpu=cpu',
					'unit'            => 'Utilization',
					'final_operation' => 'strip',
					'final_unit'      => '%',
					'final_number'    => '1',
					'final_decimals'  => '',
					'system'          => 'decimal',
					'sorting'         => 'desc',
				];
			}

			return false;
		};

		$GLOBALS['__test_db_fetch_cell_prepared']  = function ($sql, $p) { return 20; };
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			// The data source list is answered by the plain lookup stub above.
			if (strpos($sql, 'dscount') !== false) {
				return ($GLOBALS['__test_db_fetch_assoc'])($sql);
			}

			return [['ldid' => 1, 'name' => 'CPU0', 'xvalue' => 30, 'xpeak' => 40]];
		};

		// Routed through topx_overview_card_body so the composite dispatch runs.
		$body = topx_overview_card_body('ds-7:tiles');

		expect($body)->toContain('ccTiles');
	});

	it('shows an empty state when the source is no longer available', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			return [];
		};

		expect(topx_overview_datasource_card_body(-7, 'tiles'))->toContain('no longer available');
	});

	it('rejects an unknown drilldown card for a valid source', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [['dsname' => 'CPU', 'dsid' => '7', 'tplid' => '12', 'sorting' => 'desc', 'dscount' => '2', 'sup' => 'true']];
			}

			return [];
		};

		expect(topx_overview_datasource_card_body(-7, 'bogus'))->toContain('Unknown card');
	});
});

describe('topx_overview_render_card', function (): void {
	afterEach(function (): void {
		unset(
			$GLOBALS['__test_db_fetch_assoc'],
			$GLOBALS['__test_db_fetch_row_prepared'],
			$GLOBALS['__test_db_fetch_cell_prepared'],
			$GLOBALS['__test_db_fetch_assoc_prepared']
		);
	});

	it('wraps a composite data-source card in card chrome with its full title', function (): void {
		$_SESSION = [];
		$GLOBALS['__test_request']         = [];
		$GLOBALS['__test_nfilter_request'] = [];

		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [['dsname' => 'CPU', 'dsid' => '7', 'tplid' => '12', 'sorting' => 'desc', 'dscount' => '2', 'sup' => 'true']];
			}

			return [];
		};

		$GLOBALS['__test_db_fetch_row_prepared'] = function ($sql, $p) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [
					'id'              => 7,
					'hash'            => 'abc',
					'operation'       => 'cpu=cpu',
					'unit'            => 'Utilization',
					'final_operation' => 'strip',
					'final_unit'      => '%',
					'final_number'    => '1',
					'final_decimals'  => '',
					'system'          => 'decimal',
					'sorting'         => 'desc',
				];
			}

			return false;
		};

		$GLOBALS['__test_db_fetch_cell_prepared']  = function ($sql, $p) { return 20; };
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			// The data source list is answered by the plain lookup stub above.
			if (strpos($sql, 'dscount') !== false) {
				return ($GLOBALS['__test_db_fetch_assoc'])($sql);
			}

			return [['ldid' => 1, 'name' => 'CPU0', 'xvalue' => 30, 'xpeak' => 40]];
		};

		$html = topx_overview_render_card('ds-7:tiles');

		expect($html)->toContain('ccCard');
		expect($html)->toContain('data-card="ds-7:tiles"');
		expect($html)->toContain('CPU : Summary');
	});

	it('returns an empty string for an unknown card key', function (): void {
		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			return [];
		};

		expect(topx_overview_render_card('does-not-exist'))->toBe('');
	});
});

describe('stat tile drilldown links', function (): void {
	beforeEach(function (): void {
		// topx_sources.php is plugin realm 8 (realm id 108).
		$GLOBALS['__test_db_fetch_cell_prepared'] = function ($sql, $p) {
			return ($p[1] ?? '') === 'topx_sources.php' ? '8' : '';
		};

		$GLOBALS['__test_db_fetch_assoc'] = function ($sql) {
			if (strpos($sql, 'plugin_topx_source') !== false) {
				return [['dsname' => 'CPU', 'dsid' => '7', 'tplid' => '12', 'sorting' => 'desc', 'dscount' => '2', 'sup' => 'true']];
			}

			return [
				['dsname' => 'unsupported - CPU', 'dsid' => '12', 'dscount' => '2', 'sup' => 'false'],
				['dsname' => 'unsupported - X', 'dsid' => '9', 'dscount' => '1', 'sup' => 'false'],
			];
		};
	});

	afterEach(function (): void {
		unset($GLOBALS['__test_db_fetch_cell_prepared'], $GLOBALS['__test_db_fetch_assoc'], $GLOBALS['__test_db_fetch_assoc_prepared'], $GLOBALS['__test_is_realm_allowed']);
	});

	it('renders a linked tile as an escaped anchor and a plain tile as a div', function (): void {
		expect(topx_dashboard_tile('3', 'Up', 'up', '/x.php?a=1&b="2"', 'Open'))
			->toBe('<a class="ccTile ccTile--up topxDashTileLink" href="/x.php?a=1&amp;b=&quot;2&quot;" title="Open"><span class="ccTileValue">3</span><span class="ccTileLabel">Up</span></a>');
		expect(topx_dashboard_tile('3', 'Up', '', '/x.php'))->toBe('<a class="ccTile topxDashTileLink" href="/x.php"><span class="ccTileValue">3</span><span class="ccTileLabel">Up</span></a>');
		expect(topx_dashboard_tile('3', 'Up'))->toBe('<div class="ccTile"><span class="ccTileValue">3</span><span class="ccTileLabel">Up</span></div>');
	});

	it('checks the core Data Sources realm and the offset plugin realm for a user', function (): void {
		$GLOBALS['__test_is_realm_allowed'] = function ($realm, $user) {
			$GLOBALS['__test_realm_checks'][] = [$realm, $user];

			return true;
		};

		expect(topx_dashboard_can_open('data_sources.php', 4))->toBeTrue();
		expect(topx_dashboard_can_open('topx_sources.php'))->toBeTrue();
		expect(topx_dashboard_can_open('topx.php'))->toBeFalse();
		expect($GLOBALS['__test_realm_checks'])->toBe([[3, 4], [108, false]]);

		unset($GLOBALS['__test_realm_checks']);
	});

	it('links every summary tile to its list with the Site carried', function (): void {
		$links = topx_overview_summary_links([5]);

		expect($links['types'])->toBe('/cacti/plugins/topx/topx_sources.php?filter=&has_data=true&site_id=5&page=1&supported=-1');
		expect($links['supported'])->toEndWith('&site_id=5&page=1&supported=1');
		expect($links['unsupported'])->toEndWith('&site_id=5&page=1&supported=0');
		expect($links['sources'])->toBe('/cacti/data_sources.php?rfilter=&host_id=-1&site_id=5&template_id=-1&profile=-1&input_type=-1&status=-1&orphans=false&page=1');
		expect($links['note'])->toBeFalse();

		expect(topx_overview_summary_links([])['sources'])->toContain('&site_id=-1&');
		expect(topx_overview_summary_links([])['note'])->toBeFalse();
	});

	it('opens all Sites and adds a note when a page cannot apply the Site selection', function (): void {
		$none = topx_overview_summary_links([0]);

		expect($none['types'])->toContain('&site_id=0&');
		expect($none['sources'])->toContain('&site_id=-1&');
		expect($none['note'])->toBeTrue();

		$many = topx_overview_summary_links([3, 5]);

		expect($many['types'])->toContain('&site_id=-1&');
		expect($many['note'])->toBeTrue();
	});

	it('leaves the tiles unlinked without the realms', function (): void {
		$GLOBALS['__test_is_realm_allowed'] = fn ($realm, $user): bool => false;

		expect(topx_overview_summary_links([3, 5]))->toBe(['types' => '', 'supported' => '', 'unsupported' => '', 'sources' => '', 'note' => false]);
		expect(topx_overview_card_body('summary', []))->not->toContain('topxDashTileLink');
	});

	it('renders the summary tiles as links whose counts match the lists', function (): void {
		$GLOBALS['__test_db_fetch_assoc_prepared'] = fn ($sql, $p) => ($GLOBALS['__test_db_fetch_assoc'])($sql);

		$body = topx_overview_card_body('summary', [3, 5], false, null, 4);

		// The raw form of the supported CPU template is not counted as unsupported.
		expect($body)->toContain('supported=-1" title="List these source types"><span class="ccTileValue">2</span>');
		expect($body)->toContain('supported=0" title="List the Data Templates without a TopX definition"><span class="ccTileValue">1</span>');
		expect(substr_count($body, 'topxDashTileLink'))->toBe(4);
		expect($body)->toContain('class="topxDashNote"');
	});

	it('links the composite Data Sources tile to the drilldown with its ranking', function (): void {
		$GLOBALS['__test_db_fetch_assoc_prepared'] = function ($sql, $p) {
			return [['ldid' => 1, 'name' => 'a', 'xvalue' => 1, 'xpeak' => 2]];
		};

		$ds   = ['key' => -7, 'supported' => false, 'entry' => ['key' => -7]];
		$body = topx_drilldown_card_body('tiles', $ds, ['records' => -10, 'sort' => 'asc', 'what' => 'average']);

		expect($body)->toContain('<a class="ccTile topxDashTileLink" href="/cacti/plugins/topx/topx.php?action=view&amp;ds=-7&amp;records=-10&amp;sort=asc&amp;what=average"');
		// The drilldown cannot apply a Site, so a Site-scoped tile stays plain.
		expect(topx_drilldown_card_body('tiles', $ds, ['records' => 5, 'sort' => 'desc', 'what' => 'peak'], [3]))->not->toContain('topxDashTileLink');
	});
});
