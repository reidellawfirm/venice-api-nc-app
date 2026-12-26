<?php

declare(strict_types=1);

/**
 * Minimal stand-in for Nextcloud's server Test\TestCase so the app's unit tests
 * can be loaded in a standalone checkout without the server tree.
 *
 * Tests tagged #[Group('DB')] need the real Nextcloud server container and
 * database; in standalone mode they are skipped instead of erroring.
 */

namespace Test;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;

class TestCase extends PhpUnitTestCase {
	/** The currently logged in user, when a test called loginAsUser() */
	protected ?string $currentUser = null;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if (self::isDatabaseTest() && !self::hasNextcloudServer()) {
			self::markTestSkipped('Requires the Nextcloud server container and database');
		}
	}

	protected function setUp(): void {
		parent::setUp();
		$this->currentUser = null;
	}

	protected function tearDown(): void {
		$this->currentUser = null;
		parent::tearDown();
	}

	public static function tearDownAfterClass(): void {
		parent::tearDownAfterClass();
	}

	/**
	 * Pretend the given user is logged in, as the server TestCase does.
	 */
	protected function loginAsUser(string $userId): void {
		$this->currentUser = $userId;
	}

	/** Whether the concrete test class is tagged as needing the server database */
	protected static function isDatabaseTest(): bool {
		$reflection = new \ReflectionClass(static::class);
		foreach ($reflection->getAttributes(Group::class) as $attribute) {
			if ($attribute->newInstance()->name() === 'DB') {
				return true;
			}
		}
		return false;
	}

	/** Whether the real Nextcloud server container is available */
	protected static function hasNextcloudServer(): bool {
		return class_exists(\OC::class) && isset(\OC::$server);
	}
}
