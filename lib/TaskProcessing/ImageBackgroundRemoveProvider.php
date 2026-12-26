<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Reidel Law Firm, PC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\VeniceApi\TaskProcessing;

use OCA\VeniceApi\Service\FileFormatDetector;
use OCA\VeniceApi\Service\VeniceAPIService;
use OCA\VeniceApi\Service\ServiceConfig;
use OCA\VeniceApi\Service\WatermarkingService;
use OCP\Files\File;
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\FileShaped;
use OCP\TaskProcessing\ISynchronousOptionsAwareProvider;
use OCP\TaskProcessing\SynchronousProviderOptions;
use Psr\Log\LoggerInterface;

/**
 * Removes the background of an image with Venice's fixed bria-bg-remover model.
 *
 * No model choice is involved, so the provider is registered once per service.
 */
class ImageBackgroundRemoveProvider implements ISynchronousOptionsAwareProvider {
	use ProviderIdentity;

	private const MAX_FILE_SIZE_BYTES = 25_000_000;

	public function __construct(
		private VeniceAPIService $openAiAPIService,
		private IL10N $l,
		private LoggerInterface $logger,
		private WatermarkingService $watermarkingService,
		private ServiceConfig $service,
		private string $model = 'bria-bg-remover',
	) {
	}

	public function getId(): string {
		return $this->buildProviderId();
	}

	public function getName(): string {
		return $this->l->t('Remove image background (Venice AI)');
	}

	public function getTaskTypeId(): string {
		return ImageBackgroundRemoveTaskType::ID;
	}

	public function getExpectedRuntime(): int {
		return $this->openAiAPIService->getExpImgProcessingTime($this->service);
	}

	public function getInputShapeEnumValues(): array {
		return [];
	}

	public function getInputShapeDefaults(): array {
		return [];
	}

	public function getOptionalInputShape(): array {
		return [];
	}

	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	public function getOutputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalOutputShape(): array {
		return [];
	}

	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}

	public function process(
		?string $userId,
		array $input,
		callable $reportProgress,
		SynchronousProviderOptions $options = new SynchronousProviderOptions(),
	): array {
		$startTime = time();
		$includeWatermark = $options->getIncludeWatermarks();

		if (!isset($input['input']) || !$input['input'] instanceof File || !$input['input']->isReadable()) {
			throw new ProcessingException('Invalid input file');
		}
		$inputFile = $input['input'];
		if ($inputFile->getSize() > self::MAX_FILE_SIZE_BYTES) {
			throw new UserFacingProcessingException(
				'Filesize of input file too large. Max is 25MB',
				0,
				null,
				$this->l->t('The size of the input file is too large. A maximum of 25MB is allowed.'),
			);
		}
		$image = [
			'content' => $inputFile->getContent(),
			'mimeType' => $inputFile->getMimeType() ?: 'image/png',
		];

		try {
			$apiResponse = $this->openAiAPIService->requestImageBackgroundRemove($userId, $this->service, $image);
			$b64 = $apiResponse['data'][0]['b64_json'] ?? null;
			if (!is_string($b64) || $b64 === '') {
				$this->logger->warning('Venice AI\'s background removal failed: no image returned');
				throw new ProcessingException('Venice AI\'s background removal failed: no image returned');
			}
			$bytes = base64_decode($b64);
			$bytes = $includeWatermark ? $this->watermarkingService->markImage($bytes) : $bytes;
			$endTime = time();
			$this->openAiAPIService->updateExpImgProcessingTime($endTime - $startTime, $this->service);
			return ['output' => new FileShaped(EShapeType::Image, $bytes, FileFormatDetector::getImageExtension($bytes))];
		} catch (UserFacingProcessingException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->warning('Venice AI\'s background removal failed with: ' . $e->getMessage(), ['exception' => $e]);
			throw new ProcessingException('Venice AI\'s background removal failed with: ' . $e->getMessage());
		}
	}
}
