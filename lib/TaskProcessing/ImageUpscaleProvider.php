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
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\SynchronousProviderOptions;
use Psr\Log\LoggerInterface;

/**
 * Upscales an image 2x to 4x with the Venice upscaler.
 *
 * The upscale endpoint takes no model choice: Venice runs its fixed
 * "upscaler" model, so the provider does not depend on the selected image
 * model. It is registered once per service.
 */
class ImageUpscaleProvider implements ISynchronousOptionsAwareProvider {
	use ProviderIdentity;

	private const VALID_IMAGE_MIME_TYPES = [
		'image/jpeg',
		'image/png',
		'image/webp',
	];

	private const MAX_FILE_SIZE_BYTES = 25_000_000;
	private const DEFAULT_SCALE = 2;
	private const MIN_SCALE = 2;
	private const MAX_SCALE = 4;
	private const MAX_CREATIVITY = 0.02;

	public function __construct(
		private VeniceAPIService $openAiAPIService,
		private IL10N $l,
		private LoggerInterface $logger,
		private WatermarkingService $watermarkingService,
		private ServiceConfig $service,
		private string $model = 'upscaler',
	) {
	}

	public function getId(): string {
		return $this->buildProviderId();
	}

	public function getName(): string {
		return $this->l->t('Upscale image (Venice AI)');
	}

	public function getTaskTypeId(): string {
		return ImageUpscaleTaskType::ID;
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
		return [
			'scale' => new ShapeDescriptor(
				$this->l->t('Upscale factor'),
				$this->l->t('Enlarge the image by this factor (2 to 4). Default is 2.'),
				EShapeType::Number
			),
			'creativity' => new ShapeDescriptor(
				$this->l->t('Creativity'),
				$this->l->t('How much new detail and texture the upscaler adds (0 to 0.02). Default is 0.01.'),
				EShapeType::Text
			),
		];
	}

	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalInputShapeDefaults(): array {
		return [
			'scale' => self::DEFAULT_SCALE,
		];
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

		if (!isset($input['input'])) {
			throw new ProcessingException('Invalid input file');
		}
		$image = $this->readImage($input['input']);

		$scale = self::DEFAULT_SCALE;
		if (isset($input['scale'])) {
			$scale = is_int($input['scale']) ? $input['scale'] : (int)$input['scale'];
		}
		if ($scale < self::MIN_SCALE || $scale > self::MAX_SCALE) {
			throw new UserFacingProcessingException(
				'scale is out of bounds',
				0,
				null,
				$this->l->t('The upscale factor must be between %1$d and %2$d.', [self::MIN_SCALE, self::MAX_SCALE]),
			);
		}

		$creativity = null;
		if (isset($input['creativity']) && $input['creativity'] !== '') {
			$parsed = (float)$input['creativity'];
			if ($parsed < 0 || $parsed > self::MAX_CREATIVITY) {
				throw new UserFacingProcessingException(
					'creativity is out of bounds',
					0,
					null,
					$this->l->t('The creativity value must be between 0 and %s.', [self::MAX_CREATIVITY]),
				);
			}
			$creativity = $parsed;
		}

		try {
			$apiResponse = $this->openAiAPIService->requestImageUpscale(
				$userId, $this->service, $image, $scale, $creativity,
			);
			$b64 = $apiResponse['data'][0]['b64_json'] ?? null;
			if (!is_string($b64) || $b64 === '') {
				$this->logger->warning('Venice AI\'s image upscale failed: no image returned');
				throw new ProcessingException('Venice AI\'s image upscale failed: no image returned');
			}
			$bytes = base64_decode($b64);
			$bytes = $includeWatermark ? $this->watermarkingService->markImage($bytes) : $bytes;
			$endTime = time();
			$this->openAiAPIService->updateExpImgProcessingTime($endTime - $startTime, $this->service);
			return ['output' => new FileShaped(EShapeType::Image, $bytes, FileFormatDetector::getImageExtension($bytes))];
		} catch (UserFacingProcessingException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->warning('Venice AI\'s image upscale failed with: ' . $e->getMessage(), ['exception' => $e]);
			throw new ProcessingException('Venice AI\'s image upscale failed with: ' . $e->getMessage());
		}
	}

	/**
	 * @return array{content: string, mimeType: string}
	 */
	private function readImage(mixed $inputFile): array
	{
		if (!$inputFile instanceof File || !$inputFile->isReadable()) {
			throw new ProcessingException('Invalid input file');
		}
		if ($inputFile->getSize() > self::MAX_FILE_SIZE_BYTES) {
			throw new UserFacingProcessingException(
				'Filesize of input file too large. Max is 25MB',
				0,
				null,
				$this->l->t('The size of the input file is too large. A maximum of 25MB is allowed.'),
			);
		}
		$mimeType = $inputFile->getMimeType();
		if (!in_array($mimeType, self::VALID_IMAGE_MIME_TYPES, true)) {
			throw new UserFacingProcessingException(
				'Invalid input file type ' . $mimeType,
				0,
				null,
				$this->l->t('Invalid input file type "%1$s".', [$mimeType]),
			);
		}
		return [
			'content' => $inputFile->getContent(),
			'mimeType' => $mimeType,
		];
	}
}
