<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\VeniceApi\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Operations of this app that are written to the admin audit log
 */
enum Operation: string {
	case ServiceCreated = 'venice_api_nc_app.service.created';
	case ServiceCredentialsUpdated = 'venice_api_nc_app.service_credentials.updated';
	case ServiceUpdated = 'venice_api_nc_app.service.updated';
	case ServiceDeleted = 'venice_api_nc_app.service.deleted';
	case UserCredentialsUpdated = 'venice_api_nc_app.user_credentials.updated';
	case QuotaRuleCreated = 'venice_api_nc_app.quota_rule.created';
	case QuotaRuleUpdated = 'venice_api_nc_app.quota_rule.updated';
	case QuotaRuleDeleted = 'venice_api_nc_app.quota_rule.deleted';
	case AdminConfigUpdated = 'venice_api_nc_app.admin_config.updated';
	case QuotaUsageExported = 'venice_api_nc_app.quota_usage.exported';

	/**
	 * Builds the audit event; the operation is attached on servers whose event supports it (Nextcloud 36+).
	 * Null parameters are logged as empty strings, as admin_audit drops entries with null parameters.
	 *
	 * @param array<string, string|int|null> $parameters named scalar parameters
	 */
	public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
		$parameters = array_map(static fn (string|int|null $value): string|int => $value ?? '', $parameters);
		$arguments = [$message, $parameters, false];
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = $this->value;
		}
		return new CriticalActionPerformedEvent(...$arguments);
	}
}
