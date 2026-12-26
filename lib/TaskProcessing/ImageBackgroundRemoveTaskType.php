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
 * Remove the background of an image, producing a transparent PNG.
 * Nextcloud core has no task type for this yet, so the app registers its own.
 */
class ImageBackgroundRemoveTaskType implements ITaskType {
	public const ID = Application::APP_ID . ':image_background_remove';

	public function __construct(
		private IL10N $l,
	) {
	}

	public function getName(): string {
		return $this->l->t('Remove image background');
	}

	public function getDescription(): string {
		return $this->l->t('Remove the background of an image and return a transparent PNG');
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
				$this->l->t('The image whose background to remove'),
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
				$this->l->t('The image with a transparent background'),
				EShapeType::Image
			),
		];
	}
}
