<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use OCP\App\IAppManager;
use OCP\Server;

if (!defined('PHPUNIT_RUN')) {
	define('PHPUNIT_RUN', 1);
}

$nextcloudBase = __DIR__ . '/../../../lib/base.php';

if (is_file($nextcloudBase)) {
	// Running inside a Nextcloud server tree: use the real bootstrap.
	require_once $nextcloudBase;
	require_once __DIR__ . '/../../../tests/autoload.php';
} else {
	// Standalone run (no Nextcloud server checkout): autoload the app and the
	// OCP stubs from vendor/nextcloud/ocp so the pure unit tests can run.
	require_once __DIR__ . '/../vendor/autoload.php';

	spl_autoload_register(static function (string $class): void {
		$prefixes = [
			'OCA\\VeniceApi\\' => __DIR__ . '/../lib/',
			'OCP\\' => __DIR__ . '/../vendor/nextcloud/ocp/OCP/',
			'NCU\\' => __DIR__ . '/../vendor/nextcloud/ocp/NCU/',
		];
		foreach ($prefixes as $prefix => $baseDir) {
			if (!str_starts_with($class, $prefix)) {
				continue;
			}
			$relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
			$file = $baseDir . $relative;
			if (is_file($file)) {
				require_once $file;
			}
			return;
		}
	});
}

if (!class_exists(\Test\TestCase::class)) {
	require_once __DIR__ . '/stubs/test_testcase.php';
}

if (!class_exists(\Test\Util\User\Dummy::class)) {
	require_once __DIR__ . '/stubs/test_util_user_dummy.php';
}

if (!interface_exists(\OCP\TaskProcessing\ISynchronousOptionsAwareProvider::class)) {
	require_once __DIR__ . '/stubs/ocp_task_processing_i_provider.php';
	require_once __DIR__ . '/stubs/ocp_task_processing_isynchronous_provider.php';
	require_once __DIR__ . '/stubs/ocp_task_processing_synchronous_provider_options.php';
	require_once __DIR__ . '/stubs/ocp_task_processing_isynchronous_options_provider.php';
}

if (class_exists(Server::class)) {
	try {
		Server::get(IAppManager::class)->loadApp('venice_api_nc_app');
	} catch (Throwable $e) {
		// Standalone run: there is no server container to load the app into.
	}
}
