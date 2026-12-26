<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Reidel Law Firm, PC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\VeniceApi\TaskProcessing;

use OCA\VeniceApi\AppInfo\Application;
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\ITaskType;
use OCP\TaskProcessing\ShapeDescriptor;

/**
 * Upscale an image (2x to 4x). Nextcloud core has no task type for this yet,
 * so the app registers its own.
 */
class ImageUpscaleTaskType implements ITaskType {
	public const ID = Application::APP_ID . ':image_upscale';

	public function __construct(
		private IL10N $l,
	) {
	}

	public function getName(): string {
		return $this->l->t('Upscale image');
	}

	public function getDescription(): string {
		return $this->l->t('Enlarge an image by a factor of 2 to 4');
	}

	public function getId(): string {
		return self::ID;
	}

	/**
	 * @return ShapeDescriptor[]
	 */
	public function getInputShape(): array {
		return [
			'input' => new ShapeDescriptor(
				$this->l->t('Input image'),
				$this->l->t('The image to upscale'),
				EShapeType::Image
			),
		];
	}

	/**
	 * @return ShapeDescriptor[]
	 */
	public function getOutputShape(): array {
		return [
			'output' => new ShapeDescriptor(
				$this->l->t('Output image'),
				$this->l->t('The upscaled image'),
				EShapeType::Image
			),
		];
	}
}
