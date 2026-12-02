<?php

require_once __DIR__ . '/../bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/setup.php';

describe('topx_prune_files', function (): void {
	it('removes tombstoned paths plus tests/ and phpunit.xml, keeping whitelisted and shipped files', function (): void {
		$root    = sys_get_temp_dir() . '/topx_prune_' . uniqid();
		$plugin  = $root . '/plugins/topx';
		mkdir($plugin . '/themes', 0777, true);
		mkdir($plugin . '/tests', 0777, true);
		mkdir($plugin . '/css', 0777, true);
		mkdir($plugin . '/keepme', 0777, true);

		file_put_contents($plugin . '/themes/dark.css', '/* old */');
		file_put_contents($plugin . '/tests/x.php', '<?php');
		file_put_contents($plugin . '/phpunit.xml', '<phpunit/>');
		file_put_contents($plugin . '/css/topx.css', '.topx{}');
		file_put_contents($plugin . '/keepme/data.txt', 'user data');
		file_put_contents($plugin . '/manifest.json', json_encode([
			'tombstones' => ['themes/'],
			'expected'   => ['css/', 'manifest.json'],
			'whitelist'  => ['keepme/'],
		]));

		$GLOBALS['config']['base_path'] = $root;

		topx_prune_files();

		expect(is_dir($plugin . '/themes'))->toBeFalse();
		expect(is_dir($plugin . '/tests'))->toBeFalse();
		expect(file_exists($plugin . '/phpunit.xml'))->toBeFalse();
		expect(is_dir($plugin . '/css'))->toBeTrue();
		expect(file_exists($plugin . '/keepme/data.txt'))->toBeTrue();

		topx_rmtree($root);
	});

	it('refuses a tombstone that escapes the plugin directory', function (): void {
		$root   = sys_get_temp_dir() . '/topx_prune_esc_' . uniqid();
		$plugin = $root . '/plugins/topx';
		mkdir($plugin, 0777, true);
		mkdir($root . '/victim', 0777, true);
		file_put_contents($root . '/victim/keep.txt', 'safe');
		file_put_contents($plugin . '/manifest.json', json_encode([
			'tombstones' => ['../../victim'],
			'expected'   => [],
			'whitelist'  => [],
		]));

		$GLOBALS['config']['base_path'] = $root;

		topx_prune_files();

		expect(file_exists($root . '/victim/keep.txt'))->toBeTrue();

		topx_rmtree($root);
	});

	it('does nothing when there is no readable manifest', function (): void {
		$root   = sys_get_temp_dir() . '/topx_prune_nomf_' . uniqid();
		$plugin = $root . '/plugins/topx';
		mkdir($plugin . '/tests', 0777, true);

		$GLOBALS['config']['base_path'] = $root;
		$GLOBALS['__test_cacti_log']    = [];

		topx_prune_files();

		expect(is_dir($plugin . '/tests'))->toBeTrue();
		expect($GLOBALS['__test_cacti_log'])->toBe([]);

		topx_rmtree($root);
	});

	it('logs and skips the prune when manifest.json is not valid JSON', function (): void {
		$root   = sys_get_temp_dir() . '/topx_prune_bad_' . uniqid();
		$plugin = $root . '/plugins/topx';
		mkdir($plugin . '/tests', 0777, true);
		file_put_contents($plugin . '/manifest.json', '{not json');

		$GLOBALS['config']['base_path'] = $root;
		$GLOBALS['__test_cacti_log']    = [];

		topx_prune_files();

		expect(is_dir($plugin . '/tests'))->toBeTrue();
		expect($GLOBALS['__test_cacti_log'])->toBe(['WARNING: topx manifest.json could not be parsed; skipping file prune']);

		topx_rmtree($root);
	});

	it('keeps .git paths, skips missing tombstones and reports undescribed entries', function (): void {
		$root   = sys_get_temp_dir() . '/topx_prune_git_' . uniqid();
		$plugin = $root . '/plugins/topx';
		mkdir($plugin . '/.github', 0777, true);
		file_put_contents($plugin . '/.github/ci.yml', 'on: push');
		file_put_contents($plugin . '/stray.txt', 'unknown');
		file_put_contents($plugin . '/manifest.json', json_encode([
			'tombstones' => ['.github/', 'gone.php'],
			'expected'   => ['manifest.json'],
			'whitelist'  => [],
		]));

		$GLOBALS['config']['base_path'] = $root;
		$GLOBALS['__test_cacti_log']    = [];

		topx_prune_files();

		expect(file_exists($plugin . '/.github/ci.yml'))->toBeTrue();
		expect(file_exists($plugin . '/stray.txt'))->toBeTrue();
		expect($GLOBALS['__test_cacti_log'])->toBe(['WARNING: topx upgrade found a file/directory not described in manifest.json: stray.txt (left in place)']);

		topx_rmtree($root);
	});

	it('refuses a tombstone reached through a symlink that leaves the plugin directory', function (): void {
		$root   = sys_get_temp_dir() . '/topx_prune_link_' . uniqid();
		$plugin = $root . '/plugins/topx';
		mkdir($plugin, 0777, true);
		mkdir($root . '/victim', 0777, true);
		file_put_contents($root . '/victim/keep.txt', 'safe');
		symlink($root . '/victim', $plugin . '/linked');
		file_put_contents($plugin . '/manifest.json', json_encode([
			'tombstones' => ['linked/keep.txt'],
			'expected'   => ['manifest.json', 'linked'],
			'whitelist'  => [],
		]));

		$GLOBALS['config']['base_path'] = $root;
		$GLOBALS['__test_cacti_log']    = [];

		topx_prune_files();

		expect(file_exists($root . '/victim/keep.txt'))->toBeTrue();
		expect($GLOBALS['__test_cacti_log'])->toBe(['WARNING: topx prune refused to remove linked/keep.txt: path resolves outside the plugin directory (tampered manifest.json?)']);

		unlink($plugin . '/linked');
		topx_rmtree($root);
	});

	it('logs a tombstoned directory that cannot be fully removed', function (): void {
		if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
			$this->markTestSkipped('Permission failures cannot be simulated as root.');
		}

		$root   = sys_get_temp_dir() . '/topx_prune_perm_' . uniqid();
		$plugin = $root . '/plugins/topx';
		mkdir($plugin . '/old/locked', 0777, true);
		file_put_contents($plugin . '/old/locked/file.txt', 'stuck');
		file_put_contents($plugin . '/old/loose.txt', 'removable');
		chmod($plugin . '/old/locked', 0555);
		file_put_contents($plugin . '/manifest.json', json_encode([
			'tombstones' => ['old/'],
			'expected'   => ['manifest.json'],
			'whitelist'  => [],
		]));

		$GLOBALS['config']['base_path'] = $root;
		$GLOBALS['__test_cacti_log']    = [];

		try {
			// The production code suppresses the expected permission warnings
			// with @; keep PHPUnit's handler from reporting them as test warnings.
			$denied = [];
			set_error_handler(function (int $no, string $msg) use (&$denied): bool {
				$denied[] = $msg;

				return true;
			}, E_WARNING);

			try {
				topx_prune_files();
			} finally {
				restore_error_handler();
			}

			expect($denied)->not->toBe([]);
			expect(file_exists($plugin . '/old/locked/file.txt'))->toBeTrue();
			expect(file_exists($plugin . '/old/loose.txt'))->toBeFalse();
			expect($GLOBALS['__test_cacti_log'])->toBe(['WARNING: topx upgrade could not remove old (check file/directory permissions)']);
		} finally {
			chmod($plugin . '/old/locked', 0777);
			topx_rmtree($root);
		}
	});
});

describe('topx_rmtree', function (): void {
	it('removes nested directories and files, leaving symlink targets intact', function (): void {
		$root = sys_get_temp_dir() . '/topx_rmtree_' . uniqid();
		mkdir($root . '/tree/a/b', 0777, true);
		mkdir($root . '/target', 0777, true);
		file_put_contents($root . '/tree/a/b/f.txt', 'x');
		file_put_contents($root . '/target/keep.txt', 'keep');
		symlink($root . '/target', $root . '/tree/link');

		expect(topx_rmtree($root . '/tree'))->toBeTrue();
		expect(file_exists($root . '/tree'))->toBeFalse();
		expect(file_exists($root . '/target/keep.txt'))->toBeTrue();

		topx_rmtree($root);
	});
});
