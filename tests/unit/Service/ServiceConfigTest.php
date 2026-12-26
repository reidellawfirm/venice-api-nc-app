<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\VeniceApi\Tests\Unit\Service;

use OCA\VeniceApi\Service\ServiceConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ServiceConfigTest extends TestCase {
	public static function transcriptionChunkProvider(): array {
		return [
			// The empty URL means the default service, which is Venice
			'Venice by default' => ['', 3958],
			'Venice' => ['https://api.venice.ai/api/v1', 3958],
			// Services that are not the default one keep the generic chunking
			'other service' => ['http://localai:8080/v1', 5 * 60],
		];
	}

	#[DataProvider('transcriptionChunkProvider')]
	public function testTranscriptionChunkSecondsDependOnTheService(string $url, int $expected): void {
		$service = new ServiceConfig('s1', url: $url);

		$this->assertSame($expected, $service->getTranscriptionChunkSeconds());
	}

	public static function transcriptionUploadLimitProvider(): array {
		return [
			// The empty URL means the default service, which is Venice
			'Venice by default' => ['', 25 * 1000 * 1000],
			'Venice' => ['https://api.venice.ai/api/v1', 25 * 1000 * 1000],
			'other service' => ['http://localai:8080/v1', null],
		];
	}

	#[DataProvider('transcriptionUploadLimitProvider')]
	public function testTranscriptionUploadLimitDependsOnTheService(string $url, ?int $expected): void {
		$service = new ServiceConfig('s1', url: $url);

		$this->assertSame($expected, $service->getTranscriptionUploadLimitBytes());
	}
}
