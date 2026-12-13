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

/**
 * Returns the Content-Security-Policy nonce attribute for inline <script>
 * tags, safely across Cacti versions. Newer Cacti releases enforce a CSP that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string The nonce attribute when supported, otherwise an empty string.
 */
function plugin_topx_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

/**
 * Normalizes a Cacti Site selection into a sorted list of unique site ids.
 * Accepts an array or a comma-separated string. An empty selection or one
 * holding -1 means All Sites and returns an empty list; 0 means No Site and
 * positive values are site ids. Pieces that are not whole numbers are dropped.
 *
 * @param mixed $value The raw selection (array, comma list, int or null).
 *
 * @return int[] The selected site ids (0 = No Site); empty for All Sites.
 */
function topx_site_normalize($value): array {
	if (is_array($value)) {
		$pieces = $value;
	} elseif (is_int($value) || is_string($value)) {
		$pieces = explode(',', (string) $value);
	} else {
		return [];
	}

	$sites = [];

	foreach ($pieces as $piece) {
		$piece = trim((string) $piece);

		if (!preg_match('/^-?[0-9]+$/', $piece)) {
			continue;
		}

		$site = (int) $piece;

		if ($site < 0) {
			return [];
		}

		$sites[$site] = $site;
	}

	sort($sites);

	return array_values($sites);
}

/**
 * Builds the SQL fragments that scope a data source query to a Cacti Site
 * selection through the owning device. The join adds the data_local (dl) and
 * host (h) rows for the given local_data_id column; the where fragment starts
 * with ' AND '. No Site (0) matches devices whose site_id is 0 or points at a
 * site that no longer exists. Every id is bound through the returned params.
 *
 * @param int[]  $sites The normalized site ids (empty for All Sites).
 * @param string $ldid  The trusted local_data_id column to join on.
 *
 * @return array{join: string, where: string, params: array} Empty fragments
 *               and params when every site is selected.
 */
function topx_site_filter_sql(array $sites, string $ldid): array {
	if (!cacti_sizeof($sites)) {
		return ['join' => '', 'where' => '', 'params' => []];
	}

	$ids     = array_values(array_filter($sites, static fn(int $site): bool => $site > 0));
	$clauses = [];

	if (cacti_sizeof($ids)) {
		$clauses[] = 'h.site_id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')';
	}

	if (in_array(0, $sites, true)) {
		$clauses[] = 'NOT EXISTS (SELECT 1 FROM sites AS st WHERE st.id = h.site_id)';
	}

	return [
		'join'   => " INNER JOIN data_local AS dl ON dl.id = $ldid INNER JOIN host AS h ON h.id = dl.host_id",
		'where'  => ' AND (' . implode(' OR ', $clauses) . ')',
		'params' => $ids,
	];
}

/*
 * Cacti 1.3's dsstats tables keep one row per (local_data_id, rrd_name, cf): cf
 * 0 holds the statistics of the AVERAGE consolidation function and cf 1 those
 * of MAX (see lib/dsstats.php). TopX ranks the AVERAGE rows only, so every query
 * on a data_source_stats_* table that has a cf column filters on this value.
 */
if (!defined('TOPX_DSSTATS_CF_AVERAGE')) {
	define('TOPX_DSSTATS_CF_AVERAGE', 0);
}

/**
 * Returns the SQL predicates that keep only the AVERAGE consolidation rows of a
 * dsstats table. Cacti 1.2.x tables have no cf column (one row per data source
 * and rrd_name), so both predicates are empty there and the query is unchanged.
 *
 * @param string $table Whitelisted dsstats table name (see topx_age_table).
 * @param string $alias The alias of the joined dsstats table.
 *
 * @return array{join: string, sub: string} ' AND <alias>.cf = 0' for the joined
 *               table and ' AND cf = 0' for an unaliased sub-select, or empty
 *               strings when the table has no cf column.
 */
function topx_dsstats_cf_sql(string $table, string $alias = 't2'): array {
	if (!db_column_exists($table, 'cf')) {
		return ['join' => '', 'sub' => ''];
	}

	$cf = (int) TOPX_DSSTATS_CF_AVERAGE;

	return ['join' => " AND $alias.cf = $cf", 'sub' => " AND cf = $cf"];
}

/**
 * Returns the rows of a database fetch, treating a failed query (false) or any
 * other non-array result as no rows, so a database error cannot surface as a
 * TypeError in the callers.
 *
 * @param mixed $rows The result of a db_fetch_assoc*() call.
 *
 * @return array The rows, or an empty array when the query failed.
 */
function topx_db_rows($rows): array {
	return is_array($rows) ? $rows : [];
}

/**
 * Returns the whitelisted dsstats rollup table name for a requested age
 * bucket. Because a table name can never be bound as a prepared-statement
 * parameter, this allowlist is the only sanctioned way to turn untrusted
 * request input into a table identifier used in a query.
 *
 * @param string $age The requested age bucket (hour/day/week/month/year).
 *
 * @return string The corresponding data_source_stats_* table name, falling
 *                back to the hourly table for any unrecognised input.
 */
function topx_age_table(string $age): string {
	$map = [
		'hour'  => 'data_source_stats_hourly',
		'day'   => 'data_source_stats_daily',
		'week'  => 'data_source_stats_weekly',
		'month' => 'data_source_stats_monthly',
		'year'  => 'data_source_stats_yearly',
	];

	return $map[$age] ?? $map['hour'];
}

/**
 * Returns a whitelisted SQL sort direction for the requested order. Used so
 * the request-controlled sort value can never be concatenated into SQL
 * verbatim.
 *
 * @param string $sort The requested sort token (asc or desc).
 *
 * @return string 'ASC' for 'asc', otherwise 'DESC'.
 */
function topx_sort_direction(string $sort): string {
	return $sort === 'asc' ? 'ASC' : 'DESC';
}

/**
 * Returns the whitelisted statistics column to order by. Used so the
 * request-controlled "what" value can never be concatenated into SQL
 * verbatim.
 *
 * @param string $what The requested statistic token (average or peak).
 *
 * @return string 'peak' for 'peak', otherwise 'average'.
 */
function topx_order_column(string $what): string {
	return $what === 'peak' ? 'peak' : 'average';
}

/**
 * Clamps the requested record limit to one of the supported values so it is
 * safe to interpolate directly into a LIMIT clause. A negative value selects the
 * Bottom |N| end of the ranking (see topx_ranking_window()).
 *
 * @param int|string $topx The requested record count.
 *
 * @return int One of the supported counts (0, +/-5, +/-10, +/-20, +/-50); 5 otherwise.
 */
function topx_record_limit($topx): int {
	$allowed = [0, 5, 10, 20, 50, -5, -10, -20, -50];
	$topx    = (int) $topx;

	return in_array($topx, $allowed, true) ? $topx : 5;
}

/**
 * Resolve a records selector value into the LIMIT count and the effective sort
 * direction for a ranking query. A negative value selects the Bottom |N| by
 * flipping the sort direction so the lowest-ranked rows are returned; zero means
 * All (no limit).
 *
 * @param int    $records The validated records value (negative selects Bottom).
 * @param string $dir     The base sort direction ('ASC' or 'DESC').
 *
 * @return array{limit: int, dir: string} The absolute LIMIT and effective direction.
 */
function topx_ranking_window(int $records, string $dir): array {
	if ($records < 0) {
		$dir     = ($dir === 'ASC') ? 'DESC' : 'ASC';
		$records = -$records;
	}

	return ['limit' => $records, 'dir' => $dir];
}

/**
 * Formats a raw value into a human readable string using SI (decimal) or
 * binary scaling, picking an appropriate unit suffix. Used for the
 * "unsupported" data sources that have no explicit unit definition.
 *
 * @param float|int|null $bytes   The raw value to scale.
 * @param bool           $decimal When true scale by 1000, otherwise by 1024.
 *
 * @return string The scaled value rounded to two decimals with a unit suffix,
 *                or '0' for empty input.
 */
function topx_human_readable($bytes, bool $decimal = false): string {
	$factor = $decimal ? 1000 : 1024;

	// Catch every zero form (0, 0.0, '0'): log(0) is -INF, which PHP 8.5+ warns
	// about when cast to int.
	if ($bytes === null || (float) $bytes === 0.0) {
		return '0';
	} elseif ($bytes < 1) {
		$sizes = [-1 => 'm', -2 => 'µ', -3 => 'n', -4 => 'p'];
	} else {
		$sizes = [0 => '', 1 => 'K', 2 => 'M', 3 => 'G', 4 => 'T', 5 => 'P'];
	}

	$i = (int) floor(log(abs($bytes)) / log($factor));
	$d = $factor ** $i;

	if (!array_key_exists($i, $sizes)) {
		cacti_log('TOPX WARNING: Bytes = [' . $bytes . '], Factor = [' . $factor . '], i = [' . $i . '] d = [' . $d . ']', false, 'TOPX');

		$size = '<unknown>';
		$i    = 1;
	} else {
		$size = $sizes[$i];
	}

	return round(empty($d) ? 0 : ($bytes / $factor ** $i), 2) . ' ' . $size;
}

/**
 * Scales a sub-unit magnitude (|value| < 1) down with SI prefixes
 * (milli/micro/nano/pico) so a tiny fraction renders as e.g. "277.78 µ" instead
 * of rounding away to "0" or printing a long raw float. Values that are zero or
 * at least one are returned simply rounded, with no prefix. The returned string
 * never carries a unit; callers append their own. Kept free of database access
 * so it can be unit tested directly.
 *
 * @param float $value  The magnitude to scale.
 * @param int   $places Decimal places to round the scaled magnitude to.
 *
 * @return string The rounded magnitude, suffixed with a space and an SI prefix
 *                letter when |value| < 1 (e.g. "277.78 µ"), otherwise the bare
 *                rounded number (e.g. "0.43").
 */
function topx_subunit_scale(float $value, int $places): string {
	if ($value == 0.0 || abs($value) >= 1) {
		return (string) round($value, $places);
	}

	$prefixes  = ['m', 'µ', 'n', 'p']; // 10^-3, 10^-6, 10^-9, 10^-12
	$sign      = $value < 0 ? '-' : '';
	$magnitude = abs($value);
	$i         = -1;

	while ($magnitude < 1 && $i < cacti_count($prefixes) - 1) {
		$magnitude *= 1000;
		$i++;
	}

	return $sign . round($magnitude, $places) . ' ' . $prefixes[$i];
}

/**
 * Applies a data source's "final operation" to a computed value, producing
 * the display string shown in the TopX table. 'strip' simply rounds to the
 * configured number of decimal places and appends the unit; '/' walks a
 * slash-delimited set of divisors/suffixes (e.g. bit/Kbit/Mbit) and picks the
 * largest unit whose scaled value is greater than one. When the value is
 * smaller than every unit in the ladder it falls back to the smallest divisor
 * and scales the remainder down with SI sub-unit prefixes (milli/micro/nano/
 * pico), so a tiny value renders as e.g. "277.78 µ errors" rather than a raw
 * float or a rounded-away "0". Both modes round to $final_decimals places (an
 * empty value means "Auto", i.e. two places).
 *
 * @param float|int|string $value           The computed value to format.
 * @param string           $final_operation The operation token (strip or /).
 * @param string           $final_unit      Unit label, or slash-delimited set.
 * @param string           $final_number    Divisor ladder for the '/' mode
 *                                        (ignored by 'strip').
 * @param string           $final_decimals  Decimal places (0-4), or '' for Auto.
 *
 * @return string The formatted, unit-suffixed display string.
 */
function topx_final_operation($value, string $final_operation, string $final_unit, string $final_number, string $final_decimals = ''): string {
	$places = ($final_decimals === '') ? 2 : (int) $final_decimals;

	if ($final_operation === 'strip') {
		$value = round((float) $value, $places) . ' ' . $final_unit;
	} elseif ($final_operation === '/') {
		$num = array_reverse(explode('/', $final_number), true);
		$suf = array_reverse(explode('/', $final_unit), true);

		$scaled = null;

		for ($f = cacti_count($num) - 1; $f >= 0; $f--) {
			if ((float) $num[$f] == 0) {
				continue;
			}

			$xvalue = (float) $value / (float) $num[$f];

			if ($xvalue > 1) {
				$scaled = round($xvalue, $places) . ' ' . $suf[$f];

				break;
			}
		}

		if ($scaled === null) {
			// The magnitude is below the smallest unit in the ladder, so no
			// divisor ever exceeded one. Scale the remainder down with SI
			// sub-unit prefixes against the smallest non-zero divisor, so a
			// tiny value renders as e.g. "277.78 µ errors" instead of the raw
			// float (0.1232774838) that would otherwise fall through, or a
			// rounded-away "0".
			for ($f = 0; $f < cacti_count($num); $f++) {
				if ((float) $num[$f] != 0) {
					$scaled = topx_subunit_scale((float) $value / (float) $num[$f], $places) . ' ' . $suf[$f];

					break;
				}
			}
		}

		$value = $scaled ?? round((float) $value, $places);
	}

	return (string) $value;
}

/**
 * Builds the keyed data source list used to populate the filter dropdown from
 * the raw supported/unsupported rows. Supported sources (each a plugin_topx_source
 * definition) are keyed by the negative of their *definition* id, so a Data
 * Template can carry several independent definitions (e.g. traffic_in and
 * traffic_out ranked separately) and each appears as its own selectable entry.
 * Unsupported templates are keyed by their positive template id, so the two sets
 * never collide. Each entry also carries the underlying template_id used to look
 * up data source instances. Kept free of database access so it can be unit
 * tested directly.
 *
 * @param array $supported   Rows of supported definitions (dsname, dsid [the
 *                           plugin_topx_source id], tplid [the data template id],
 *                           dscount) flagged sup='true'.
 * @param array $unsupported Rows of unsupported data templates flagged
 *                           sup='false'.
 *
 * @return array The merged list keyed by signed id, each entry holding key,
 *               name, count, supported and template_id.
 */
function topx_build_ds_list(array $supported, array $unsupported): array {
	$list = [];

	foreach (array_merge($supported, $unsupported) as $ds) {
		$key = ($ds['sup'] === 'true') ? -1 * (int) $ds['dsid'] : (int) $ds['dsid'];

		$list[$key] = [
			'key'         => $key,
			'name'        => $ds['dsname'],
			'count'       => $ds['dscount'],
			'supported'   => $ds['sup'],
			'template_id' => isset($ds['tplid']) ? (int) $ds['tplid'] : (int) $ds['dsid'],
			'sorting'     => isset($ds['sorting']) && $ds['sorting'] === 'asc' ? 'asc' : 'desc',
		];
	}

	return $list;
}

/**
 * Fetches the supported and unsupported data templates from Cacti and returns
 * the merged, keyed list used by the TopX filter. Thin database wrapper around
 * topx_build_ds_list(); contains no request-controlled SQL. With a Site
 * selection only the data sources of devices in those sites are counted, so
 * templates without any such data source drop out of the list.
 *
 * @param int[] $sites The normalized site ids (empty for All Sites).
 *
 * @return array The merged data source list keyed by signed data template id.
 */
function topx_get_ds_list(array $sites = []): array {
	$site = topx_site_filter_sql($sites, 'dtd.local_data_id');

	// Only count data source *instances* that actually exist on a device
	// (local_data_id > 0); the data_template_data row with local_data_id = 0 is
	// the template master itself, so a template that is defined but not used on
	// any device is excluded rather than shown with a misleading count.
	$supported = db_fetch_assoc_prepared("SELECT t3.dt_name AS dsname, t3.id AS dsid, t1.id AS tplid, t3.sorting AS sorting, COUNT(DISTINCT dtd.local_data_id) AS dscount, 'true' AS sup
		FROM data_template AS t1
		INNER JOIN data_template_data AS dtd ON t1.id = dtd.data_template_id AND dtd.local_data_id > 0
		INNER JOIN plugin_topx_source AS t3 ON t1.hash = t3.hash{$site['join']}
		WHERE 1 = 1{$site['where']}
		GROUP BY t3.id, t3.dt_name, t1.id, t3.sorting
		ORDER BY dsname",
		$site['params']);

	$unsupported = db_fetch_assoc_prepared("SELECT CONCAT('unsupported - ', t1.name) AS dsname, t1.id AS dsid, COUNT(DISTINCT dtd.local_data_id) AS dscount, 'false' AS sup
		FROM data_template AS t1
		INNER JOIN data_template_data AS dtd ON t1.id = dtd.data_template_id AND dtd.local_data_id > 0{$site['join']}
		WHERE 1 = 1{$site['where']}
		GROUP BY t1.id, t1.name
		ORDER BY dsname",
		$site['params']);

	return topx_build_ds_list(topx_db_rows($supported), topx_db_rows($unsupported));
}

/**
 * Returns the arithmetic mean of the 'xvalue' column across a set of rows.
 * Kept free of database access so it can be unit tested directly.
 *
 * @param array|false $rows Rows each containing a numeric 'xvalue' entry, or
 *                          false when the query failed (treated as no rows).
 *
 * @return float The mean of all xvalue entries, or 0.0 when there are none.
 */
function topx_average_rows($rows): float {
	$rows  = topx_db_rows($rows);
	$sum   = 0;
	$count = cacti_count($rows);

	foreach ($rows as $row) {
		$sum += $row['xvalue'];
	}

	return $count > 0 ? $sum / $count : 0.0;
}

/**
 * Computes the "average all" figure for a combined two-metric data source by
 * averaging, per local data source, the ratio of the where-metric value to the
 * base-metric value. This preserves the original plugin's average calculation
 * for the errors+discards and traffic data sources.
 *
 * @param string $table     Whitelisted dsstats table name (see topx_age_table).
 * @param int    $id        The data template id to aggregate.
 * @param string $base_rrd  The rrd_name used in the correlated sub-select.
 * @param string $where_rrd The rrd_name the outer query filters on.
 * @param int[]  $sites     The normalized site ids (empty for All Sites).
 *
 * @return float The averaged ratio across the matching data sources.
 */
function topx_combined_sum_average(string $table, int $id, string $base_rrd, string $where_rrd, array $sites = []): float {
	$site = topx_site_filter_sql($sites, 't1.local_data_id');
	$cf   = topx_dsstats_cf_sql($table);

	$rows = db_fetch_assoc_prepared("SELECT t1.local_data_id AS ldid,
		average / (SELECT average FROM $table WHERE local_data_id = ldid AND rrd_name = ?{$cf['sub']}) AS xvalue
		FROM data_template_data AS t1
		LEFT JOIN $table AS t2 ON t1.local_data_id = t2.local_data_id{$cf['join']}{$site['join']}
		WHERE t1.data_template_id = ? AND rrd_name = ?{$site['where']}",
		array_merge([$base_rrd, $id, $where_rrd], $site['params']));

	return topx_average_rows($rows);
}

/**
 * Computes the mean of the two-field sum (A+B) across the instances of a data
 * template, for the generic "A+B" ranking expression. The field names are bound,
 * never concatenated.
 *
 * @param string $table   Whitelisted dsstats table name.
 * @param int    $id      The data template id to aggregate.
 * @param string $field_a The first rrd_name (the outer WHERE filter).
 * @param string $field_b The second rrd_name (the correlated sub-select).
 * @param int[]  $sites   The normalized site ids (empty for All Sites).
 *
 * @return float The mean of (A+B) across the matching data sources.
 */
function topx_combined_sum_mean(string $table, int $id, string $field_a, string $field_b, array $sites = []): float {
	$site = topx_site_filter_sql($sites, 't1.local_data_id');
	$cf   = topx_dsstats_cf_sql($table);

	$rows = db_fetch_assoc_prepared("SELECT t2.local_data_id AS ldid,
		(average + (SELECT average FROM $table WHERE local_data_id = t2.local_data_id AND rrd_name = ?{$cf['sub']})) AS xvalue
		FROM data_template_data AS t1
		LEFT JOIN $table AS t2 ON t1.local_data_id = t2.local_data_id{$cf['join']}{$site['join']}
		WHERE t1.data_template_id = ? AND rrd_name = ?{$site['where']}",
		array_merge([$field_b, $id, $field_a], $site['params']));

	return topx_average_rows($rows);
}

/**
 * Fetches the per-data-source rows for a combined two-metric data source,
 * summing the where-metric and base-metric values (optionally scaled, e.g. a
 * bytes-to-bits multiplier of 8) for both the average and the peak statistic.
 *
 * @param string $table        Whitelisted dsstats table name.
 * @param int    $id           The data template id to aggregate.
 * @param string $base_rrd     The rrd_name used in the correlated sub-select.
 * @param string $where_rrd    The rrd_name the outer query filters on.
 * @param int    $mult         A scaling multiplier applied to both metrics.
 * @param string $order_col    Whitelisted order column (xvalue or xpeak).
 * @param string $dir          Whitelisted sort direction (ASC or DESC).
 * @param string $limit_clause Pre-built, integer-only LIMIT clause (may be '').
 * @param int[]  $sites        The normalized site ids (empty for All Sites).
 *
 * @return array The result rows (name, ldid, xvalue, xpeak); empty when the
 *               query failed.
 */
function topx_combined_result(string $table, int $id, string $base_rrd, string $where_rrd, int $mult, string $order_col, string $dir, string $limit_clause, array $sites = []): array {
	$site = topx_site_filter_sql($sites, 't1.local_data_id');
	$cf   = topx_dsstats_cf_sql($table);

	return topx_db_rows(db_fetch_assoc_prepared("SELECT name_cache AS name, t2.local_data_id AS ldid,
		$mult * average + $mult * (SELECT average FROM $table WHERE local_data_id = ldid AND rrd_name = ?{$cf['sub']}) AS xvalue,
		$mult * peak + $mult * (SELECT peak FROM $table WHERE local_data_id = ldid AND rrd_name = ?{$cf['sub']}) AS xpeak
		FROM data_template_data AS t1
		LEFT JOIN $table AS t2 ON t1.local_data_id = t2.local_data_id{$cf['join']}{$site['join']}
		WHERE t1.data_template_id = ? AND rrd_name = ?{$site['where']}
		ORDER BY $order_col $dir$limit_clause",
		array_merge([$base_rrd, $base_rrd, $id, $where_rrd], $site['params'])));
}

/**
 * Maps a timespan length (in seconds) to the whitelisted dsstats rollup table
 * whose resolution best matches it. Lets the Cacti timespan selector drive which
 * dsstats bucket the dashboard reads, replacing the legacy fixed "age" filter.
 * Kept free of database access so it can be unit tested directly.
 *
 * @param int $seconds The selected timespan length in seconds.
 *
 * @return string The matching data_source_stats_* table name.
 */
function topx_timespan_bucket(int $seconds): string {
	if ($seconds <= 7200) {
		return 'data_source_stats_hourly';
	} elseif ($seconds <= 172800) {
		return 'data_source_stats_daily';
	} elseif ($seconds <= 1209600) {
		return 'data_source_stats_weekly';
	} elseif ($seconds <= 5270400) {
		return 'data_source_stats_monthly';
	}

	return 'data_source_stats_yearly';
}

/**
 * Buckets a list of per-host uptime values (in days) into the five fixed ranges
 * shown on the Uptime by Host card. Kept free of database access so it can be
 * unit tested directly.
 *
 * @param array $days_list A list of uptime values expressed in days.
 *
 * @return array Counts keyed by bucket: lt_day, day_week, week_month,
 *               month_six and gt_six.
 */
function topx_uptime_bucket_days(array $days_list): array {
	$buckets = [
		'lt_day'     => 0,
		'day_week'   => 0,
		'week_month' => 0,
		'month_six'  => 0,
		'gt_six'     => 0,
	];

	foreach ($days_list as $value) {
		$days = (float) $value;

		if ($days < 1) {
			$buckets['lt_day']++;
		} elseif ($days < 7) {
			$buckets['day_week']++;
		} elseif ($days < 30) {
			$buckets['week_month']++;
		} elseif ($days < 182) {
			$buckets['month_six']++;
		} else {
			$buckets['gt_six']++;
		}
	}

	return $buckets;
}

/**
 * Fetches the latest uptime reading per host from the hourly dsstats table and
 * returns each as a number of days. SNMP sysUpTime style counters are reported
 * in hundredths of a second (timeticks), so the raw value is divided by 100 and
 * then by 86400. Thin database wrapper around topx_uptime_bucket_days().
 *
 * @param int[] $sites The normalized site ids (empty for All Sites).
 *
 * @return array A list of per-host uptime values in days.
 */
function topx_uptime_host_days(array $sites = []): array {
	$site = topx_site_filter_sql($sites, 's.local_data_id');
	$cf   = topx_dsstats_cf_sql('data_source_stats_hourly', 's');

	// The host join is already part of this query, so only the site predicate
	// is applied.
	$rows = db_fetch_assoc_prepared("SELECT MAX(s.average) AS val
		FROM data_source_stats_hourly AS s
		INNER JOIN data_local AS dl ON s.local_data_id = dl.id
		INNER JOIN host AS h ON dl.host_id = h.id
		WHERE s.rrd_name LIKE '%uptime%'{$cf['join']} AND s.average > 0{$site['where']}
		GROUP BY h.id",
		$site['params']);

	$days = [];

	foreach (topx_db_rows($rows) as $row) {
		$days[] = ((float) $row['val'] / 100) / 86400;
	}

	return $days;
}

/**
 * Computes high-level counts across the TopX data source catalogue for the
 * overview dashboard tiles and distribution card. The catalogue also lists
 * every supported template in its raw (unsupported) form; such entries are not
 * counted as unsupported, so the counts match the TopX Data Sources page, where
 * a template is either supported or not.
 *
 * @param int[] $sites The normalized site ids (empty for All Sites).
 *
 * @return array Counts keyed by supported_types, unsupported_types,
 *               total_types and total_sources.
 */
function topx_overview_stats(array $sites = []): array {
	$list = topx_get_ds_list($sites);

	$supported_tpls = [];

	foreach ($list as $entry) {
		if ($entry['supported'] === 'true') {
			$supported_tpls[(int) ($entry['template_id'] ?? 0)] = true;
		}
	}

	$supported   = 0;
	$unsupported = 0;
	$sources     = 0;

	// A Data Template can carry several supported definitions, each its own list
	// entry; count the template's data source instances only once so the total
	// is not inflated by multi-definition templates.
	$counted = [];

	foreach ($list as $entry) {
		if ($entry['supported'] === 'true') {
			$supported++;
		} elseif (!isset($supported_tpls[(int) ($entry['template_id'] ?? 0)])) {
			$unsupported++;
		}

		$tpl = (int) ($entry['template_id'] ?? 0);

		if (!isset($counted[$tpl])) {
			$sources          += (int) $entry['count'];
			$counted[$tpl]     = true;
		}
	}

	return [
		'supported_types'   => $supported,
		'unsupported_types' => $unsupported,
		'total_types'       => $supported + $unsupported,
		'total_sources'     => $sources,
	];
}

/**
 * Parses the optional trailing constant divisor from a single-field Metric
 * Expression. A single-field source may be written "field/N" or
 * "field=field/N" to scale the raw metric uniformly by N (for example SNMP
 * uptime timeticks to days with /8640000), so the ranking, table and chart axis
 * all use the scaled value rather than only the display formatter. Combined and
 * percentage expressions carry no trailing /N and return 1. A zero or missing
 * divisor is treated as 1 so values are never divided by zero. Kept free of
 * database access so it can be unit tested directly.
 *
 * @param string $operation The Metric Expression.
 *
 * @return float The positive divisor, or 1.0 when none is specified.
 */
function topx_operation_divisor(string $operation): float {
	if (preg_match('~/\s*([0-9]*\.?[0-9]+)\s*$~', $operation, $matches)) {
		$divisor = (float) $matches[1];

		return $divisor != 0.0 ? $divisor : 1.0;
	}

	return 1.0;
}

/**
 * Computes the ranked rows and overall average for a single data source over a
 * whitelisted dsstats table, reproducing every per-operation branch of the
 * classic TopX view (single value, value/number, hdd percentage and the
 * combined errors/discards/traffic sources). Shared by the drilldown dashboard
 * cards so the ranking logic lives in one tested place.
 *
 * @param int    $ds_key         The signed data source key (negative when the
 *                              source is a supported, plugin-defined source).
 * @param bool   $supported      Whether $ds_key is a supported source.
 * @param string $table          Whitelisted dsstats table (see topx_age_table
 *                              or topx_timespan_bucket).
 * @param string $order          Whitelisted stat column for the direct branches.
 * @param string $dir            Whitelisted sort direction (ASC or DESC).
 * @param int    $limit          Record limit (0 for unlimited).
 * @param string $computed_order Whitelisted order column (xvalue or xpeak) for
 *                              the computed branches.
 * @param int[]  $sites          The normalized site ids (empty for All Sites)
 *                              limiting the ranking to devices in those sites.
 *
 * @return array{source: array, rows: array, avg: float} The source definition
 *               (empty for unsupported sources), the ranked rows and the overall
 *               average.
 */
function topx_compute_ranking(int $ds_key, bool $supported, string $table, string $order, string $dir, int $limit, string $computed_order, array $sites = []): array {
	$limit_clause = $limit > 0 ? " LIMIT $limit" : '';
	$site         = topx_site_filter_sql($sites, 't1.local_data_id');
	$cf           = topx_dsstats_cf_sql($table);
	$source       = [];
	$result       = [];
	$avg          = 0;

	if (!$supported) {
		$id = $ds_key;

		$from = " FROM data_template_data AS t1
			LEFT JOIN $table AS t2 ON t1.local_data_id = t2.local_data_id{$cf['join']}{$site['join']}
			WHERE t1.data_template_id = ?{$site['where']}";

		$avg = db_fetch_cell_prepared("SELECT AVG(average)$from", array_merge([$id], $site['params']));

		$result = db_fetch_assoc_prepared("SELECT t1.local_data_id AS ldid, CONCAT(t1.name_cache, ' - ', t2.rrd_name) AS name, t2.average AS xvalue, t2.peak AS xpeak
			$from ORDER BY $computed_order $dir$limit_clause", array_merge([$id], $site['params']));

		return ['source' => $source, 'rows' => topx_db_rows($result), 'avg' => (float) $avg];
	}

	// A supported entry is keyed by the negative of its plugin_topx_source id, so
	// a Data Template can carry several independent definitions. Resolve the
	// definition by its own id, then derive the data template id (via the stored
	// hash) that locates the data source instances to rank.
	$source = db_fetch_row_prepared('SELECT * FROM plugin_topx_source WHERE id = ?', [-1 * $ds_key]);

	if (!is_array($source)) {
		$source = [];
	}

	$id = (int) db_fetch_cell_prepared('SELECT id FROM data_template WHERE hash = ?', [$source['hash'] ?? '']);

	$operation = $source['operation'] ?? '';
	$divisor   = topx_operation_divisor($operation);

	// Single-field source: "field=field", or "field/N" / "field=field/N" with a
	// trailing constant divisor N that scales the raw metric uniformly (e.g.
	// timeticks to days), so the ranking, table and chart axis all use the
	// scaled value. Combined and percentage sources fall through to the branches
	// below.
	$single = str_contains($operation, '=') || preg_match('~^[a-z0-9_]+/[0-9.]+$~i', $operation);

	if ($single) {
		$from = " FROM data_template_data AS t1
			LEFT JOIN $table AS t2 ON t1.local_data_id = t2.local_data_id{$cf['join']}{$site['join']}
			WHERE t1.data_template_id = ?{$site['where']}";

		$avg    = db_fetch_cell_prepared("SELECT AVG(average) / ?$from", array_merge([$divisor, $id], $site['params']));
		$result = db_fetch_assoc_prepared("SELECT t1.local_data_id AS ldid, CONCAT(t1.name_cache, ' - ', t2.rrd_name) AS name, t2.average / ? AS xvalue, t2.peak / ? AS xpeak
			$from ORDER BY t2.$order $dir$limit_clause", array_merge([$divisor, $divisor, $id], $site['params']));
	} elseif (str_contains($operation, '%')) {
		// Percentage "A%B": rank each instance by 100 * B / A. The field names
		// come from the saved expression, so they are bound, never concatenated.
		[$denom_rrd, $numer_rrd] = array_pad(explode('%', $operation, 2), 2, '');

		$columns = "name_cache AS name, t2.local_data_id AS ldid,
			100 * average / (SELECT average FROM $table WHERE local_data_id = ldid AND rrd_name = ?{$cf['sub']}) AS xvalue,
			100 * peak / (SELECT peak FROM $table WHERE local_data_id = ldid AND rrd_name = ?{$cf['sub']}) AS xpeak";

		$from = " FROM data_template_data AS t1
			LEFT JOIN $table AS t2 ON t1.local_data_id = t2.local_data_id{$cf['join']}{$site['join']}
			WHERE t1.data_template_id = ? AND rrd_name = ?{$site['where']}";

		$result = db_fetch_assoc_prepared("SELECT $columns $from ORDER BY $computed_order $dir$limit_clause", array_merge([$denom_rrd, $denom_rrd, $id, $numer_rrd], $site['params']));

		$xavg = db_fetch_assoc_prepared("SELECT t1.local_data_id AS ldid,
			100 * average / (SELECT average FROM $table WHERE local_data_id = ldid AND rrd_name = ?{$cf['sub']}) AS xvalue
			$from", array_merge([$denom_rrd, $id, $numer_rrd], $site['params']));

		$avg = topx_average_rows($xavg);
	} elseif ($operation === 'discards_in+errors_in') {
		$avg    = topx_combined_sum_average($table, $id, 'discards_in', 'errors_in', $sites);
		$result = topx_combined_result($table, $id, 'discards_in', 'errors_in', 1, $computed_order, $dir, $limit_clause, $sites);
	} elseif ($operation === 'discards_out+errors_out') {
		$avg    = topx_combined_sum_average($table, $id, 'discards_out', 'errors_out', $sites);
		$result = topx_combined_result($table, $id, 'discards_out', 'errors_out', 1, $computed_order, $dir, $limit_clause, $sites);
	} elseif ($operation === 'traffic_in+traffic_out') {
		$avg    = 8 * topx_combined_sum_average($table, $id, 'traffic_in', 'traffic_out', $sites);
		$result = topx_combined_result($table, $id, 'traffic_in', 'traffic_out', 8, $computed_order, $dir, $limit_clause, $sites);
	} elseif (str_contains($operation, '+')) {
		// Generic two-field sum "A+B": rank by A+B and average the sums across
		// the instances. Field names come from the saved expression and are
		// bound inside the helpers, never concatenated.
		[$field_a, $field_b] = array_pad(explode('+', $operation, 2), 2, '');

		$avg    = topx_combined_sum_mean($table, $id, $field_a, $field_b, $sites);
		$result = topx_combined_result($table, $id, $field_a, $field_b, 1, $computed_order, $dir, $limit_clause, $sites);
	}

	return ['source' => $source, 'rows' => topx_db_rows($result), 'avg' => (float) $avg];
}

/**
 * Derives a short, readable axis label from a data source's full name. Data
 * source names are long device-qualified strings such as
 * "Device - Traffic - 10.0.0.1 - wan1 - traffic_out"; the chart only needs the
 * most specific part (the interface/alias, e.g. "wan1"). When the final segment
 * looks like an rrd field name (all-lowercase with an underscore, e.g.
 * "traffic_out") the segment before it is used instead. The full name is still
 * shown on hover. Kept free of database access so it can be unit tested.
 *
 * @param string $name The full data source name.
 *
 * @return string A short label for the chart axis.
 */
function topx_short_label(string $name): string {
	$parts = array_values(array_filter(array_map(trim(...), explode(' - ', $name)), fn($part) => $part !== ''));

	$count = cacti_count($parts);

	if ($count === 0) {
		return $name;
	}

	$last = $parts[$count - 1];

	if ($count >= 2 && preg_match('/^[a-z0-9]+(_[a-z0-9]+)+$/', $last)) {
		return $parts[$count - 2];
	}

	return $last;
}
