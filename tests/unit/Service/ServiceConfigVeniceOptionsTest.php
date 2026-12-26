<?php

/**
 * SPDX-FileCopyrightText: 2026 Reidel Law Firm, PC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\VeniceApi\Tests\Unit\Service;

use OCA\VeniceApi\Service\ServiceConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the Venice-only service configuration: the image editing (inpaint)
 * modality, the Venice request toggles, and the guarded reasoning effort.
 */
class ServiceConfigVeniceOptionsTest extends TestCase {
	public function testInpaintModalityIsExposedWhenEnabled(): void {
		$service = ServiceConfig::fromArray('s1', [
			'inpaint_enabled' => true,
			'inpaint_models' => ['firered-image-edit', 'nano-banana-2-edit'],
		]);

		$this->assertSame(
			['firered-image-edit', 'nano-banana-2-edit'],
			$service->getModels(ServiceConfig::MODALITY_INPAINT),
		);
		$this->assertSame('firered-image-edit', $service->getFirstModel(ServiceConfig::MODALITY_INPAINT));
	}

	public function testInpaintModelsAreHiddenWhenDisabled(): void {
		$service = ServiceConfig::fromArray('s1', [
			'inpaint_enabled' => false,
			'inpaint_models' => ['firered-image-edit'],
		]);

		$this->assertSame([], $service->getModels(ServiceConfig::MODALITY_INPAINT));
		$this->assertNull($service->getFirstModel(ServiceConfig::MODALITY_INPAINT));
	}

	#[DataProvider('webSearchProvider')]
	public function testWebSearchOnlyAcceptsKnownModes(string $given, string $expected): void {
		$service = ServiceConfig::fromArray('s1', ['venice_web_search' => $given]);

		$this->assertSame($expected, $service->getVeniceWebSearch());
	}

	/** @return array<string, array{string, string}> */
	public static function webSearchProvider(): array {
		return [
			'off' => ['off', 'off'],
			'auto' => ['auto', 'auto'],
			'on' => ['on', 'on'],
			'unknown value falls back to off' => ['sometimes', 'off'],
		];
	}

	#[DataProvider('reasoningEffortProvider')]
	public function testReasoningEffortOnlyAcceptsKnownValues(string $given, string $expected): void {
		$service = ServiceConfig::fromArray('s1', ['reasoning_effort' => $given]);

		$this->assertSame($expected, $service->getReasoningEffort());
	}

	/** @return array<string, array{string, string}> */
	public static function reasoningEffortProvider(): array {
		return [
			'empty (model default)' => ['', ''],
			'none' => ['none', 'none'],
			'low' => ['low', 'low'],
			'high' => ['high', 'high'],
			'max' => ['max', 'max'],
			'xhigh' => ['xhigh', 'xhigh'],
			'unsupported value is dropped' => ['extreme', ''],
		];
	}

	public function testVeniceOptionsRoundTripThroughSerialization(): void {
		$service = ServiceConfig::fromArray('s1', [
			'venice_web_search' => 'auto',
			'venice_x_search' => true,
			'venice_web_scraping' => true,
			'venice_include_system_prompt' => false,
			'reasoning_effort' => 'high',
		]);
		$serialized = $service->jsonSerialize();

		$this->assertSame('auto', $serialized['venice_web_search']);
		$this->assertTrue($serialized['venice_x_search']);
		$this->assertTrue($serialized['venice_web_scraping']);
		$this->assertFalse($serialized['venice_include_system_prompt']);
		$this->assertSame('high', $serialized['reasoning_effort']);
	}

	public function testDisplayNameIsVeniceAi(): void {
		$this->assertSame('Venice AI', ServiceConfig::fromArray('s1', [])->getDisplayName());
	}
}
