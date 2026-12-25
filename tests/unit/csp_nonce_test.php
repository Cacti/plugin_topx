<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

/*
 * plugin_topx_csp_nonce() has two branches that hinge on whether Cacti's
 * CactiSecureHeaders class is present. A single PHP process only ever sees the
 * class as present or absent, so the delegation branch is exercised in an
 * isolated child process that defines a controlled double.
 */

describe('plugin_topx_csp_nonce', function (): void {
	it('returns an empty string when CactiSecureHeaders is unavailable', function (): void {
		$probe = <<<'PHP'
require 'tests/bootstrap-unit.php';
require 'includes/functions.php';
echo json_encode(plugin_topx_csp_nonce(), JSON_THROW_ON_ERROR);
PHP;
		$process = new Symfony\Component\Process\Process([PHP_BINARY, '-r', $probe], dirname(__DIR__, 2));

		expect(json_decode($process->mustRun()->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe('');
	});

	it('is declared to return a string', function (): void {
		$ref = new ReflectionFunction('plugin_topx_csp_nonce');

		expect((string) $ref->getReturnType())->toBe('string');
	});

	it('delegates to CactiSecureHeaders when the class is available', function (): void {
		$functions = realpath(dirname(__DIR__, 2) . '/includes/functions.php');
		$bootstrap = realpath(__DIR__ . '/../bootstrap-unit.php');

		$script = <<<'CHILD'
<?php
error_reporting(0);
ini_set('display_errors', '0');

class CactiSecureHeaders {
	public static function getNonceAttribute(): string {
		return ' nonce="pest-controlled-double"';
	}
}

require $argv[1];
require $argv[2];

echo "<<<" . plugin_topx_csp_nonce() . ">>>";
CHILD;

		$tmp = tempnam(sys_get_temp_dir(), 'topx_csp_');
		expect($tmp)->not->toBeFalse();

		try {
			file_put_contents($tmp, $script);

			$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($bootstrap) . ' ' . escapeshellarg($functions);
			$output  = shell_exec($command);

			preg_match('/<<<(.*)>>>/s', (string) $output, $matches);

			expect($matches)->toHaveKey(1);
			expect($matches[1])->toBe(' nonce="pest-controlled-double"');
		} finally {
			@unlink($tmp);
		}
	});

	it('returns the CactiSecureHeaders nonce attribute in-process once the class is loaded', function (): void {
		// Return an empty attribute outside this test so later renders are unaffected.
		if (!class_exists('CactiSecureHeaders', false)) {
			class CactiSecureHeaders {
				public static function getNonceAttribute(): string {
					return $GLOBALS['__test_csp_nonce'] ?? '';
				}
			}
		} elseif ((new ReflectionClass('CactiSecureHeaders'))->getFileName() !== __FILE__) {
			$this->markTestSkipped('A real CactiSecureHeaders class is loaded; the delegation path is already exercised.');
		}

		$GLOBALS['__test_csp_nonce'] = ' nonce="in-process-double"';

		try {
			expect(plugin_topx_csp_nonce())->toBe(' nonce="in-process-double"');
		} finally {
			unset($GLOBALS['__test_csp_nonce']);
		}

		expect(plugin_topx_csp_nonce())->toBe('');
	});
});
