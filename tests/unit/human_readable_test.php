<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

describe('topx_human_readable', function (): void {
	it('returns 0 for empty input', function (): void {
		expect(topx_human_readable(0))->toBe('0');
		expect(topx_human_readable(null))->toBe('0');
	});

	it('returns 0 for float and string zero without taking log(0)', function (): void {
		$GLOBALS['__test_cacti_log'] = [];

		expect(topx_human_readable(0.0))->toBe('0');
		expect(topx_human_readable('0'))->toBe('0');
		expect($GLOBALS['__test_cacti_log'])->toBe([]);
	});

	it('scales using binary factors by default', function (): void {
		expect(topx_human_readable(2048))->toBe('2 K');
	});

	it('scales using decimal factors when requested', function (): void {
		expect(topx_human_readable(2000, true))->toBe('2 K');
	});

	it('handles sub-unit values with fractional suffixes', function (): void {
		expect(topx_human_readable(0.5, true))->toBeString();
	});

	it('logs a warning and marks the unit unknown when the magnitude is beyond the scale', function (): void {
		$GLOBALS['__test_cacti_log'] = [];

		// 5e21 / 1000^7 is past the largest (P) prefix.
		expect(topx_human_readable(5e21, true))->toBe('5.0E+18 <unknown>');
		expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
		expect($GLOBALS['__test_cacti_log'][0])->toContain('TOPX WARNING: Bytes = [5.0E+21], Factor = [1000], i = [7]');

		unset($GLOBALS['__test_cacti_log']);
	});
});
