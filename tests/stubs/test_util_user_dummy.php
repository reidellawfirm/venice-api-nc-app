<?php

declare(strict_types=1);

/**
 * Minimal stand-in for Nextcloud's server Test\Util\User\Dummy user backend,
 * so tests tagged #[Group('DB')] can load in a standalone checkout.
 */

namespace Test\Util\User;

class Dummy {
	/** @var array<string, string> */
	private array $users = [];

	public function createUser(string $uid, string $password): bool {
		$this->users[$uid] = $password;
		return true;
	}

	public function deleteUser(string $uid): bool {
		unset($this->users[$uid]);
		return true;
	}

	public function userExists(string $uid): bool {
		return isset($this->users[$uid]);
	}

	/** @return array<string, string> */
	public function getUsers(): array {
		return $this->users;
	}

	public function implementsActions(int $actions): bool {
		return ($actions & self::CHECK_PASSWORD) === self::CHECK_PASSWORD;
	}

	public function checkPassword(string $uid, string $password): bool|string {
		return ($this->users[$uid] ?? null) === $password ? $uid : false;
	}
}
