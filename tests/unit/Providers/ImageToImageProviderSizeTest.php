<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\VeniceApi\Tests\Unit\Provider;

use OCA\VeniceApi\Service\VeniceAPIService;
use OCA\VeniceApi\Service\ServiceConfig;
use OCA\VeniceApi\Service\WatermarkingService;
use OCA\VeniceApi\TaskProcessing\ImageToImageProvider;
use OCP\Files\File;
use OCP\Http\Client\IClientService;
use OCP\IL10N;
use OCP\TaskProcessing\FileShaped;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Venice image editing takes aspect_ratio, resolution and quality instead of a
 * pixel size, so the provider only forwards those three optional inputs.
 */
class ImageToImageProviderSizeTest extends TestCase {
	/** @var VeniceAPIService&MockObject */
	private VeniceAPIService $openAiAPIService;
	/** @var IL10N&MockObject */
	private IL10N $l10n;

	protected function setUp(): void {
		parent::setUp();

		$this->openAiAPIService = $this->createMock(VeniceAPIService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf(str_replace('%%', '%', preg_replace('/%\d+\$/', '%', $text) ?? $text), $parameters)
		);
	}

	public function testVeniceEditOptionsAreForwarded(): void {
		$provider = $this->createProvider(ServiceConfig::fromArray('venice', []), 'firered-image-edit');

		$this->openAiAPIService->expects($this->once())
			->method('requestImageEdit')
			->with(
				'user',
				$this->isInstanceOf(ServiceConfig::class),
				'edit me',
				$this->isType('array'),
				'firered-image-edit',
				'16:9',
				'2K',
				'high',
			)
			->willReturn(['data' => [['b64_json' => base64_encode('img')]]]);

		$result = $provider->process('user', $this->validInput([
			'aspect_ratio' => '16:9',
			'resolution' => '2K',
			'quality' => 'high',
		]), static fn () => null);

		$this->assertInstanceOf(FileShaped::class, $result['output']);
		$this->assertSame('img', $result['output']->getData());
	}

	public function testVeniceEditOptionsDefaultToNull(): void {
		$provider = $this->createProvider(ServiceConfig::fromArray('venice', []), 'firered-image-edit');

		$this->openAiAPIService->expects($this->once())
			->method('requestImageEdit')
			->with(
				'user',
				$this->isInstanceOf(ServiceConfig::class),
				'edit me',
				$this->isType('array'),
				'firered-image-edit',
				null,
				null,
				null,
			)
			->willReturn(['data' => [['b64_json' => base64_encode('img')]]]);

		$provider->process('user', $this->validInput(), static fn () => null);
	}

	public function testBlankEditOptionsAreTreatedAsUnset(): void {
		$provider = $this->createProvider(ServiceConfig::fromArray('venice', []), 'firered-image-edit');

		$this->openAiAPIService->expects($this->once())
			->method('requestImageEdit')
			->with(
				'user',
				$this->isInstanceOf(ServiceConfig::class),
				'edit me',
				$this->isType('array'),
				'firered-image-edit',
				null,
				null,
				null,
			)
			->willReturn(['data' => [['b64_json' => base64_encode('img')]]]);

		$provider->process('user', $this->validInput([
			'aspect_ratio' => '  ',
			'resolution' => '',
			'quality' => ' ',
		]), static fn () => null);
	}

	private function createProvider(ServiceConfig $service, string $model): ImageToImageProvider {
		$watermarking = $this->createMock(WatermarkingService::class);
		$watermarking->method('markImage')->willReturnArgument(0);

		return new ImageToImageProvider(
			$this->openAiAPIService,
			$this->l10n,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IClientService::class),
			$watermarking,
			$service,
			$model,
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function validInput(array $overrides = []): array {
		$file = $this->createMock(File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getContent')->willReturn('png-bytes');
		$file->method('getSize')->willReturn(9);
		$file->method('getMimeType')->willReturn('image/png');

		return array_merge([
			'input' => [$file],
			'prompt' => 'edit me',
		], $overrides);
	}
}
