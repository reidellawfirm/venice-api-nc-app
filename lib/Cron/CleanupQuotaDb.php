<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\VeniceApi\Cron;

use OCA\VeniceApi\AppInfo\Application;
use OCA\VeniceApi\Db\QuotaUsageMapper;
use OCA\VeniceApi\Service\VeniceSettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

class CleanupQuotaDb extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private QuotaUsageMapper $quotaUsageMapper,
		private LoggerInterface $logger,
		private VeniceSettingsService $openAiSettingsService,
	) {
		parent::__construct($time);
		$this->setInterval(60 * 60 * 24); // Daily
	}

	protected function run($argument) {
		$this->logger->debug('Run cleanup job for Venice AI quota db');
		$quota = $this->openAiSettingsService->getQuotaPeriod();
		$quotaDays = $quota['length'];
		if ($quota['unit'] == 'month') {
			$quotaDays *= 30;
		}
		$days = $this->openAiSettingsService->getUsageStorageTime();
		$this->quotaUsageMapper->cleanupQuotaUsages(
			// The mimimum period is limited to DEFAULT_QUOTA_PERIOD to not lose
			// the stored quota usage data below this limit.
			max($quotaDays, $days, Application::DEFAULT_QUOTA_PERIOD)
		);

	}
}
