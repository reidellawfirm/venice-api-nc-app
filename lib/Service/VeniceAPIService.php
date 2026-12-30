<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\VeniceApi\Service;

use DateTime;
use Exception;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\CachingStream;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use GuzzleHttp\Utils;
use OCA\VeniceApi\AppInfo\Application;
use OCA\VeniceApi\Db\QuotaUsageMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\Db\Exception as DBException;
use OCP\Files\File;
use OCP\Files\GenericFileException;
use OCP\Files\NotPermittedException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\Lock\LockedException;
use OCP\Notification\IManager as INotificationManager;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use function json_encode;

/**
 * Service to make requests to Venice AI REST API
 */
class VeniceAPIService {
	private IClient $client;

	public function __construct(
		private LoggerInterface $logger,
		private IL10N $l10n,
		private IAppConfig $appConfig,
		private ICacheFactory $cacheFactory,
		private QuotaUsageMapper $quotaUsageMapper,
		private VeniceSettingsService $openAiSettingsService,
		private StreamingService $streamingService,
		private ContentChunkParserService $contentChunkParserService,
		private VeniceFileService $openAiFileService,
		private INotificationManager $notificationManager,
		private QuotaRuleService $quotaRuleService,
		private ServicesService $servicesService,
		private AudioTranscodingService $audioTranscodingService,
		IClientService $clientService,
		private bool $isCLI,
	) {
		// chooseHandler returns a wrapper that chooses the StreamHandler if the request 'stream' option is set
		/** @psalm-suppress TooManyArguments */
		$this->client = $clientService->newClient(Utils::chooseHandler());
	}

	/**
	 * @param string $userId It can be an empty string
	 * @param int $type
	 * @param int $usage
	 * @param ServiceConfig $service the service the usage happened on
	 * @throws Exception If there is an error creating the quota usage.
	 */
	public function createQuotaUsage(string $userId, int $type, int $usage, ServiceConfig $service): void {
		$rule = $this->quotaRuleService->getRule($type, $userId, $service);
		$this->quotaUsageMapper->createQuotaUsage($userId, $type, $usage, $rule['pool'] ? $rule['id'] : -1, $service->getId());
	}

	/**
	 * @param mixed $models
	 * @return boolean
	 */
	private function isModelListValid($models): bool {
		if (!is_array($models) || !array_is_list($models)) {
			return false;
		}
		if (count($models) === 0) {
			return false;
		}
		foreach ($models as $model) {
			if (!isset($model['id'])) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Get the model list of a service, freshly fetched from it.
	 *
	 * The list is not cached: it only feeds the model picker of the admin
	 * settings, which asks for it when the admin refreshes a service, and a
	 * stale list there would be worse than a slightly slower page.
	 *
	 * @param ?string $userId
	 * @param ServiceConfig $service
	 * @return array the model list response, with the models in the 'data' key
	 * @throws Exception
	 */
	public function getModels(?string $userId, ServiceConfig $service): array {
		// Venice only returns text models unless an explicit type is requested, so
		// the catalog is queried once per modality and merged into the single list
		// the model picker expects.
		$veniceTypes = ['text', 'image', 'tts', 'asr', 'inpaint'];
		$models = [];
		foreach ($veniceTypes as $type) {
			try {
				$this->logger->debug('Getting the ' . $type . ' models of service ' . $service->getId() . ' with a network request');
				$modelsResponse = $this->request($userId, $service, 'models', ['type' => $type]);
			} catch (Exception $e) {
				$this->logger->warning('Error retrieving ' . $type . ' models (exc): ' . $e->getMessage());
				if ($type === 'text') {
					throw $e;
				}
				continue;
			}
			if (isset($modelsResponse['error'])) {
				$this->logger->warning('Error retrieving ' . $type . ' models: ' . json_encode($modelsResponse));
				if ($type === 'text') {
					throw new Exception($modelsResponse['error'], Http::STATUS_INTERNAL_SERVER_ERROR);
				}
				continue;
			}
			$list = $modelsResponse['data'] ?? $modelsResponse;
			if (!is_array($list) || !$this->isModelListValid($list)) {
				$this->logger->warning('Invalid ' . $type . ' models response: ' . json_encode($modelsResponse));
				if ($type === 'text') {
					throw new Exception($this->l10n->t('Invalid models response received'), Http::STATUS_INTERNAL_SERVER_ERROR);
				}
				continue;
			}
			foreach ($list as $model) {
				if (!is_array($model) || !isset($model['id']) || !is_string($model['id'])) {
					continue;
				}
				// E2EE models need a different transport and cannot be used over the
				// plain Venice API, so they are not offered in the picker.
				if (str_starts_with($model['id'], 'e2ee-')) {
					continue;
				}
				$models[$model['id']] = $model;
			}
		}

		return ['data' => array_values($models)];
	}

	/**
	 * Eden AI keeps one catalogue per modality, so its main models endpoint
	 * returns the text models only. Speech to text and text to speech have
	 * their own endpoints, and without them the transcription and speech model
	 * selectors in the admin settings have nothing to offer.
	 *
	 * A failure here is not fatal. The text models have already been retrieved
	 * and are usable on their own, so we log and return what we have.
	 *
	 * @param ?string $userId
	 * @param ServiceConfig $service
	 * @return list<array> the audio models, or an empty list
	 */
	private function getEdenAiAudioModels(?string $userId, ServiceConfig $service): array {
		$models = [];
		foreach (['audio/transcriptions/models', 'audio/speech/models'] as $endPoint) {
			try {
				$response = $this->request($userId, $service, $endPoint);
			} catch (Exception $e) {
				$this->logger->warning('Error retrieving Eden AI models from ' . $endPoint . ' (exc): ' . $e->getMessage());
				continue;
			}
			if (isset($response['error']) || !isset($response['data']) || !is_array($response['data'])) {
				$this->logger->warning('Error retrieving Eden AI models from ' . $endPoint . ': ' . json_encode($response));
				continue;
			}
			foreach ($response['data'] as $model) {
				if (is_array($model) && isset($model['id'])) {
					$models[] = $model;
				}
			}
		}

		return $models;
	}

	/**
	 * Check whether quota is exceeded for a user
	 *
	 * @param string|null $userId
	 * @param int $type
	 * @param ServiceConfig $service the service the request would be made to
	 * @return bool
	 * @throws Exception
	 */
	public function isQuotaExceeded(?string $userId, int $type, ServiceConfig $service): bool {
		if ($userId === null) {
			$this->logger->warning('Cannot check quota for anonymous user', ['app' => Application::APP_ID]);
			return false;
		}

		if (!array_key_exists($type, Application::DEFAULT_QUOTAS)) {
			throw new Exception('Invalid quota type', Http::STATUS_BAD_REQUEST);
		}

		if ($this->servicesService->userHasOwnCredentials($userId, $service)) {
			// User has specified their own credentials for this service, no quota limit:
			return false;
		}
		$rule = $this->quotaRuleService->getRule($type, $userId, $service);
		$quota = $rule['amount'];
		$pool = $rule['pool'] ? $rule['id'] : null;
		// quota rules belong to a service, so a budget is always spent on one
		$serviceId = $service->getId();

		if ($quota === 0) {
			//  Unlimited quota:
			return false;
		}

		$quotaStart = $this->openAiSettingsService->getQuotaStart();

		try {
			$quotaUsage = $this->quotaUsageMapper->getQuotaUnitsOfUserInTimePeriod($userId, $type, $quotaStart, $pool, $serviceId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|DBException|RuntimeException $e) {
			$this->logger->warning('Could not retrieve quota usage for user: ' . $userId . ' and quota type: ' . $type . '. Error: ' . $e->getMessage());
			throw new Exception('Could not retrieve quota usage.', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		if ($quotaUsage < $quota) {
			return false;
		}
		$cache = $this->cacheFactory->createLocal(Application::APP_ID);
		if ($cache->get('quota_exceeded_' . $userId . '_' . $type . '_' . $service->getId()) === null) {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($userId)
				->setDateTime(new DateTime())
				->setObject('quota_exceeded', (string)$type)
				->setSubject('quota_exceeded', ['type' => $type]);
			$this->notificationManager->notify($notification);
			$cache->set('quota_exceeded_' . $userId . '_' . $type . '_' . $service->getId(), true, 3600);
		}
		return true;
	}

	/**
	 * Translate the quota type
	 *
	 * @param int $type
	 */
	public function translatedQuotaType(int $type): string {
		switch ($type) {
			case Application::QUOTA_TYPE_TEXT:
				return $this->l10n->t('Text generation');
			case Application::QUOTA_TYPE_IMAGE:
				return $this->l10n->t('Image generation');
			case Application::QUOTA_TYPE_TRANSCRIPTION:
				return $this->l10n->t('Audio transcription');
			case Application::QUOTA_TYPE_SPEECH:
				return $this->l10n->t('Text to speech');
			default:
				return $this->l10n->t('Unknown');
		}
	}

	/**
	 * Get translated unit of quota type
	 *
	 * @param int $type
	 */
	public function translatedQuotaUnit(int $type): string {
		switch ($type) {
			case Application::QUOTA_TYPE_TEXT:
				return $this->l10n->t('tokens');
			case Application::QUOTA_TYPE_IMAGE:
				return $this->l10n->t('images');
			case Application::QUOTA_TYPE_TRANSCRIPTION:
				return $this->l10n->t('seconds');
			case Application::QUOTA_TYPE_SPEECH:
				return $this->l10n->t('characters');
			default:
				return $this->l10n->t('Unknown');
		}
	}

	/**
	 * Quota usage and limits of a user, per service
	 *
	 * @param string $userId
	 * @return array{services: list<array<string, mixed>>, period: array, start: int, end: int}
	 * @throws Exception
	 */
	public function getUserQuotaInfo(string $userId): array {
		$quotaPeriod = $this->openAiSettingsService->getQuotaPeriod();
		$quotaStart = $this->openAiSettingsService->getQuotaStart();
		$quotaEnd = $this->openAiSettingsService->getQuotaEnd();

		$services = [];
		foreach ($this->servicesService->getServices() as $service) {
			// if the user has their own credentials for a service, no quota applies to it
			$ownCredentials = $this->servicesService->userHasOwnCredentials($userId, $service);
			$quotaInfo = [];
			foreach (Application::DEFAULT_QUOTAS as $quotaType => $_) {
				$rule = $ownCredentials ? null : $this->quotaRuleService->getRule($quotaType, $userId, $service);
				$quotaInfo[$quotaType] = [
					'type' => $this->translatedQuotaType($quotaType),
					'unit' => $this->translatedQuotaUnit($quotaType),
					'limit' => $rule === null ? 0 : $rule['amount'],
				];
				try {
					$quotaInfo[$quotaType]['used'] = $this->quotaUsageMapper->getQuotaUnitsOfUserInTimePeriod(
						$userId, $quotaType, $quotaStart, null, $service->getId(),
					);
					if ($rule !== null && $rule['pool']) {
						$quotaInfo[$quotaType]['used_pool'] = $this->quotaUsageMapper->getQuotaUnitsOfUserInTimePeriod(
							$userId, $quotaType, $quotaStart, $rule['id'], $service->getId(),
						);
					}
				} catch (DoesNotExistException|MultipleObjectsReturnedException|DBException|RuntimeException $e) {
					$this->logger->warning('Could not retrieve quota usage for user: ' . $userId . ' and quota type: ' . $quotaType . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
					throw new Exception($this->l10n->t('Unknown error while retrieving quota usage.'), Http::STATUS_INTERNAL_SERVER_ERROR);
				}
			}
			$services[] = [
				'id' => $service->getId(),
				'name' => $service->getDisplayName(),
				'has_own_credentials' => $ownCredentials,
				'quota_usage' => $quotaInfo,
			];
		}

		return [
			'services' => $services,
			'period' => $quotaPeriod,
			'start' => $quotaStart,
			'end' => $quotaEnd,
		];
	}

	/**
	 * Instance-wide quota usage, per service
	 *
	 * @return list<array<string, mixed>>
	 * @throws Exception
	 */
	public function getAdminQuotaInfo(): array {
		$startTime = $this->openAiSettingsService->getQuotaStart();
		$services = [];
		foreach ($this->servicesService->getServices() as $service) {
			$quotaInfo = [];
			foreach (Application::DEFAULT_QUOTAS as $quotaType => $_) {
				$quotaInfo[$quotaType] = [
					'type' => $this->translatedQuotaType($quotaType),
					'unit' => $this->translatedQuotaUnit($quotaType),
					'limit' => $service->getQuota($quotaType),
				];
				try {
					$quotaInfo[$quotaType]['used'] = $this->quotaUsageMapper->getQuotaUnitsInTimePeriod($quotaType, $startTime, $service->getId());
				} catch (DoesNotExistException|MultipleObjectsReturnedException|DBException|RuntimeException $e) {
					$this->logger->warning('Could not retrieve quota usage for quota type: ' . $quotaType . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
					// We can pass detailed error info to the UI here since the user is an admin in any case:
					throw new Exception('Could not retrieve quota usage: ' . $e->getMessage(), Http::STATUS_INTERNAL_SERVER_ERROR);
				}
			}
			$services[] = [
				'id' => $service->getId(),
				'name' => $service->getDisplayName(),
				'quota_usage' => $quotaInfo,
			];
		}
		return $services;
	}

	/**
	 * @param string|null $userId
	 * @param string $prompt
	 * @param int $n
	 * @param string $model
	 * @param int|null $maxTokens
	 * @param array|null $extraParams
	 * @return string[]
	 * @throws Exception
	 */
	public function createCompletion(
		?string $userId,
		ServiceConfig $service,
		string $prompt,
		int $n,
		string $model,
		?int $maxTokens = null,
		?array $extraParams = null,
	): array {

		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_TEXT, $service)) {
			throw new Exception($this->l10n->t('Text generation quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}

		$maxTokensLimit = $service->getMaxTokens();
		if ($maxTokens === null || $maxTokens > $maxTokensLimit) {
			$maxTokens = $maxTokensLimit;
		}

		$params = [];
		$modelParam = $this->modelParam($service, $model, Application::DEFAULT_COMPLETION_MODEL_ID);
		if ($modelParam !== null) {
			$params['model'] = $modelParam;
		}
		// Venice does not implement the legacy /completions endpoint (HTTP 404),
		// so single-prompt completions are sent as a one-message chat request.
		$params['messages'] = [
			['role' => 'user', 'content' => $prompt],
		];
		$params['max_tokens'] = $maxTokens;
		$params['n'] = $n;
		if ($userId !== null) {
			$params['user'] = $userId;
		}

		$adminExtraParams = $service->getLlmExtraParamsArray();
		if ($adminExtraParams !== null) {
			$params = array_merge($adminExtraParams, $params);
		}
		if ($extraParams !== null) {
			$params = array_merge($extraParams, $params);
		}
		$reasoningEffort = $this->resolveReasoningEffort($service, $modelParam, $userId);
		if ($reasoningEffort !== null) {
			$params['reasoning_effort'] = $reasoningEffort;
		}
		// 1 is the API default, and some models reject an explicit n
		if ($n === 1) {
			unset($params['n']);
		}

		$response = $this->requestChatWithThinkingFallback($userId, $service, $params);

		if (!isset($response['choices'])) {
			$this->logger->warning('Text generation error: ' . json_encode($response));
			throw new Exception($this->l10n->t('Unknown text generation error'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		if (isset($response['usage'], $response['usage']['total_tokens'])) {
			$usage = $response['usage']['total_tokens'];
			try {
				$this->createQuotaUsage($userId ?? '', Application::QUOTA_TYPE_TEXT, $usage, $service);
			} catch (DBException $e) {
				$this->logger->warning('Could not create quota usage for user: ' . $userId . ' and quota type: ' . Application::QUOTA_TYPE_TEXT . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		$completions = [];

		foreach ($response['choices'] as $choice) {
			if (isset($choice['message']['content']) && is_string($choice['message']['content'])) {
				$completions[] = $choice['message']['content'];
				continue;
			}
			if (isset($choice['text']) && is_string($choice['text'])) {
				$completions[] = $choice['text'];
				continue;
			}
			$this->logger->debug('Text generation yielded empty or invalid response: ' . json_encode($choice));
		}

		return $completions;
	}

	public function createStreamedChatCompletion(
		?string $userId,
		ServiceConfig $service,
		string $model,
		?string $userPrompt = null,
		?string $systemPrompt = null,
		?array $history = null,
		int $n = 1,
		?int $maxTokens = null,
		?array $extraParams = null,
		?string $toolMessage = null,
		?array $tools = null,
		?array $files = null,
		bool $includeFileIds = false,
	): \Generator {
		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_TEXT, $service)) {
			throw new Exception($this->l10n->t('Text generation quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}

		$params = $this->buildChatCompletionRequestParams(
			$userId,
			$service,
			$model,
			$userPrompt,
			$systemPrompt,
			$history,
			$n,
			$maxTokens,
			$extraParams,
			$toolMessage,
			$tools,
			$files,
			true,
			$includeFileIds,
		);

		$response = $this->request(
			$userId,
			$service,
			'chat/completions',
			$params,
			'POST',
			null,
			true,
			0,
			true,
		);

		$streamResult = yield from $this->streamingService->parseStreamChatResponse($response);

		// A reasoning model can spend the whole output budget on reasoning and
		// stream no content at all. Retry once with thinking disabled so the
		// caller gets an answer instead of an empty one.
		if ($this->isReasoningOnlyResponse($streamResult)) {
			$fallbackParams = $this->buildThinkingDisabledParams($params);
			if ($fallbackParams !== $params) {
				$this->logger->warning(
					'Venice model streamed only reasoning and no content; retrying with thinking disabled',
					['app' => Application::APP_ID],
				);
				$fallbackResponse = $this->request(
					$userId, $service, 'chat/completions', $fallbackParams, 'POST', null, true, 0, false,
				);
				if (!isset($streamResult['usage']['total_tokens']) && isset($fallbackResponse['usage']['total_tokens'])) {
					$streamResult['usage'] = $fallbackResponse['usage'];
				}
				$streamResult = $fallbackResponse;
			}
		}

		if (isset($streamResult['usage']['total_tokens'])) {
			$usage = $streamResult['usage']['total_tokens'];
			try {
				$this->createQuotaUsage($userId ?? '', Application::QUOTA_TYPE_TEXT, $usage, $service);
			} catch (DBException $e) {
				$this->logger->warning('Could not create quota usage for user: ' . $userId . ' and quota type: ' . Application::QUOTA_TYPE_TEXT . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}

		return $this->normalizeChatCompletionResponse($streamResult);
	}

	public function createChatCompletion(
		?string $userId,
		ServiceConfig $service,
		string $model,
		?string $userPrompt = null,
		?string $systemPrompt = null,
		?array $history = null,
		int $n = 1,
		?int $maxTokens = null,
		?array $extraParams = null,
		?string $toolMessage = null,
		?array $tools = null,
		?array $files = null,
		bool $includeFileIds = false,
	): array {
		$response = $this->requestChatCompletion(
			$userId, $service, $model, $userPrompt, $systemPrompt, $history,
			$n, $maxTokens, $extraParams, $toolMessage, $tools, $files,
			false, $includeFileIds,
		);

		if (isset($response['usage'], $response['usage']['total_tokens'])) {
			$usage = $response['usage']['total_tokens'];
			try {
				$this->createQuotaUsage($userId ?? '', Application::QUOTA_TYPE_TEXT, $usage, $service);
			} catch (DBException $e) {
				$this->logger->warning('Could not create quota usage for user: ' . $userId . ' and quota type: ' . Application::QUOTA_TYPE_TEXT . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		return $this->normalizeChatCompletionResponse($response);
	}

	/**
	 * Returns an array of completions
	 *
	 * @param string|null $userId
	 * @param string $model
	 * @param string|null $userPrompt
	 * @param string|null $systemPrompt
	 * @param array|null $history
	 * @param int $n
	 * @param int|null $maxTokens
	 * @param array|null $extraParams
	 * @param string|null $toolMessage JSON string with role, content, tool_call_id
	 * @param array|null $tools
	 * @param array|null $files Array of File objects
	 * @return array{messages?: array<string>, tool_calls?: array<string>, audio_messages?: list<array<string, mixed>>, usage?: array<string, mixed>}
	 * @throws Exception
	 */
	public function requestChatCompletion(
		?string $userId,
		ServiceConfig $service,
		string $model,
		?string $userPrompt = null,
		?string $systemPrompt = null,
		?array $history = null,
		int $n = 1,
		?int $maxTokens = null,
		?array $extraParams = null,
		?string $toolMessage = null,
		?array $tools = null,
		?array $files = null,
		bool $stream = false,
		bool $includeFileIds = false,
	): array {
		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_TEXT, $service)) {
			throw new Exception($this->l10n->t('Text generation quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}

		$params = $this->buildChatCompletionRequestParams(
			$userId,
			$service,
			$model,
			$userPrompt,
			$systemPrompt,
			$history,
			$n,
			$maxTokens,
			$extraParams,
			$toolMessage,
			$tools,
			$files,
			$stream,
			$includeFileIds,
		);

		return $this->requestChatWithThinkingFallback($userId, $service, $params, $stream);
	}

	/**
	 * @param string|null $userId
	 * @param string $model
	 * @param string|null $userPrompt
	 * @param string|null $systemPrompt
	 * @param array|null $history
	 * @param int $n
	 * @param int|null $maxTokens
	 * @param array|null $extraParams
	 * @param string|null $toolMessage
	 * @param array|null $tools
	 * @param array|null $files Array of File objects
	 * @param bool $stream
	 * @param bool $includeFileIds Expose the IDs of attached files to the model so it can pass them to tools
	 * @return array<string, mixed>
	 */
	private function buildChatCompletionRequestParams(
		?string $userId,
		ServiceConfig $service,
		string $model,
		?string $userPrompt = null,
		?string $systemPrompt = null,
		?array $history = null,
		int $n = 1,
		?int $maxTokens = null,
		?array $extraParams = null,
		?string $toolMessage = null,
		?array $tools = null,
		?array $files = null,
		bool $stream = false,
		bool $includeFileIds = false,
	): array {
		$modelRequestParam = $this->modelParam($service, $model, Application::DEFAULT_COMPLETION_MODEL_ID);

		$messages = [];
		if ($systemPrompt !== null) {
			$messages[] = [
				// o1-* models don't support system messages
				// system prompts as a user message seems to work fine though
				'role' => ($service->isUsingOpenAi() && str_starts_with($modelRequestParam ?? '', 'o1-'))
					? 'user'
					: 'system',
				'content' => $systemPrompt,
			];
		}
		if ($history !== null) {
			foreach ($history as $historyEntry) {
				$message = json_decode($historyEntry, true);
				if ($message['role'] === 'human') {
					$message['role'] = 'user';
				}
				if (isset($message['tool_calls']) && is_array($message['tool_calls'])) {
					$message['tool_calls'] = array_map(static function ($toolCall) {
						$formattedToolCall = [
							'id' => $toolCall['id'],
							'type' => 'function',
							'function' => $toolCall,
						];
						$formattedToolCall['function']['arguments'] = json_encode($toolCall['args']);
						if ($formattedToolCall['function']['arguments'] === '[]') {
							$formattedToolCall['function']['arguments'] = '{}';
						}
						unset($formattedToolCall['function']['id']);
						unset($formattedToolCall['function']['args']);
						unset($formattedToolCall['function']['type']);
						return $formattedToolCall;
					}, $message['tool_calls']);
				}
				// Handle file attachments in the history
				if (isset($message['content']) && is_array($message['content'])) {
					$content = [];
					foreach ($message['content'] as $item) {
						if (is_string($item)) {
							// Some providers build history content as a mix of
							// bare text strings and typed file parts
							$content[] = ['type' => 'text', 'text' => $item];
							continue;
						}
						if (!is_array($item)) {
							throw new UserFacingProcessingException(
								'Invalid message history content',
								0,
								null,
								$this->l10n->t('Invalid message history content'),
							);
						}
						if (!isset($item['type'])) {
							if (isset($item['text']) && is_string($item['text'])) {
								// Untyped text part, normalize it
								$content[] = ['type' => 'text', 'text' => $item['text']];
								continue;
							}
							throw new UserFacingProcessingException(
								'Invalid message history content',
								0,
								null,
								$this->l10n->t('Invalid message history content'),
							);
						}
						if ($item['type'] === 'file') {
							if (!isset($item['file_id'])) {
								throw new UserFacingProcessingException(
									'Invalid message history content',
									0,
									null,
									$this->l10n->t('Invalid message history content'),
								);
							}
							// If the history contains a file that isn't supported anymore we should skip it so the chat isn't broken
							try {
								$content = array_merge($content, $this->openAiFileService->buildFileContentFromId($item['file_id'], $userId, $item['ocp_task_id'] ?? null, $service, $includeFileIds));
							} catch (ProcessingException|UserFacingProcessingException $e) {
								$this->logger->warning('Could not build file content from id: ' . $item['file_id'] . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
							}
						} else {
							$content[] = $item;
						}
					}
					$message['content'] = $content;
				}
				$messages[] = $message;
			}
		}
		// Attach all files when necessary
		if ($files !== null && count($files) > 0) {
			if (count($files) > 500) {
				throw new UserFacingProcessingException($this->l10n->t('Too many files. Max is 500'), Http::STATUS_BAD_REQUEST);
			}
			$content = [];
			foreach ($files as $file) {
				$content = array_merge($content, $this->openAiFileService->buildFileContentFromFile($file, $service, $userId, $includeFileIds));
			}
			if ($userPrompt !== null) {
				$content[] = [
					'type' => 'text',
					'text' => $userPrompt,
				];
			}
			$messages[] = [
				'role' => 'user',
				'content' => $content,
			];
		} elseif ($userPrompt !== null) {
			$messages[] = [
				'role' => 'user',
				'content' => $userPrompt,
			];
		}
		if ($toolMessage !== null) {
			$msgs = json_decode($toolMessage, true);
			foreach ($msgs as $msg) {
				$msg['role'] = 'tool';
				if (!is_string($msg['content'])) {
					// IONOS requires tool contents to be strings
					$msg['content'] = json_encode($msg['content']);
				}
				$messages[] = $msg;
			}
		}

		$params = [];
		if ($modelRequestParam !== null) {
			$params['model'] = $modelRequestParam;
		}
		$params['messages'] = $messages;
		// Venice only supports one response per prompt ("Only support one response per
		// prompt."), so n is never sent.
		$params['n'] = 1;
		$params['stream'] = $stream;

		$maxTokensLimit = $service->getMaxTokens();
		if ($maxTokens === null || $maxTokens > $maxTokensLimit) {
			$maxTokens = $maxTokensLimit;
		}
		if ($service->getUseMaxCompletionTokensParam()) {
			// max_tokens is now deprecated https://platform.openai.com/docs/api-reference/chat/create
			$params['max_completion_tokens'] = $maxTokens;
		} else {
			$params['max_tokens'] = $maxTokens;
		}

		// IONOS does not like an empty tool array
		if ($tools !== null && count($tools) > 0) {
			$params['tools'] = $tools;
		}
		if ($userId !== null && $service->isUsingOpenAi()) {
			$params['user'] = $userId;
		}

		$adminExtraParams = $service->getLlmExtraParamsArray();
		if ($adminExtraParams !== null) {
			$params = array_merge($adminExtraParams, $params);
		}
		if ($extraParams !== null) {
			$params = array_merge($extraParams, $params);
		}

		// Venice-only request options configured in the admin settings
		$veniceParameters = [];
		$webSearch = $service->getVeniceWebSearch();
		if ($webSearch !== 'off') {
			$veniceParameters['enable_web_search'] = $webSearch;
		}
		if ($service->getVeniceXSearch()) {
			$veniceParameters['enable_x_search'] = true;
		}
		if ($service->getVeniceWebScraping()) {
			$veniceParameters['enable_web_scraping'] = true;
		}
		if (!$service->getVeniceIncludeSystemPrompt()) {
			$veniceParameters['include_venice_system_prompt'] = false;
		}
		if ($veniceParameters !== []) {
			$existing = is_array($params['venice_parameters'] ?? null) ? $params['venice_parameters'] : [];
			$params['venice_parameters'] = array_merge($existing, $veniceParameters);
		}
		$reasoningEffort = $this->resolveReasoningEffort($service, $modelRequestParam, $userId);
		if ($reasoningEffort !== null) {
			$params['reasoning_effort'] = $reasoningEffort;
		}

		// 1 is the API default, and some models reject an explicit n
		if ($n === 1) {
			unset($params['n']);
		}
		if ($stream && $service->isUsingOpenAi()) {
			$params['stream_options'] = array_merge(
				is_array($params['stream_options'] ?? null) ? $params['stream_options'] : [],
				['include_usage' => true],
			);
		}

		return $params;
	}

	/**
	 * The value of the model request parameter, or null when it should not be
	 * sent at all.
	 *
	 * The "Default" pseudo model means the service serves one fixed model and
	 * does not expect the parameter. OpenAI always requires it, so we fall back
	 * to a sensible default there.
	 */
	private function modelParam(ServiceConfig $service, string $model, string $openAiFallback): ?string {
		if ($model !== Application::DEFAULT_MODEL_ID) {
			return $model;
		}
		return $service->isUsingOpenAi() ? $openAiFallback : null;
	}

	/**
	 * @param string|null $userId
	 * @param string $audioBase64
	 * @param bool $translate
	 * @return string
	 * @throws Exception
	 */
	public function transcribeBase64Mp3(
		?string $userId,
		ServiceConfig $service,
		string $audioBase64,
		bool $translate = true,
		string $model = Application::DEFAULT_MODEL_ID,
	): string {
		$this->checkTranscriptionQuota($userId, $service);
		return $this->transcribe(
			$userId,
			$service,
			Psr7Utils::streamFor(base64_decode(str_replace('data:audio/mp3;base64,', '', $audioBase64))),
			'mp3',
			$translate,
			$model
		);
	}

	/**
	 * @param string|null $userId
	 * @param File $file
	 * @param bool $translate
	 * @param string $model
	 * @param string $language
	 * @param string $responseFormat
	 * @return string
	 * @throws Exception|UserFacingProcessingException
	 */
	public function transcribeFile(
		?string $userId,
		ServiceConfig $service,
		File $file,
		bool $translate = false,
		string $model = Application::DEFAULT_MODEL_ID,
		string $language = 'default',
		string $responseFormat = 'verbose_json',
	): string {
		$this->checkTranscriptionQuota($userId, $service);
		$uploadLimit = $service->getTranscriptionUploadLimitBytes();
		$parts = [];
		try {
			foreach ($this->audioTranscodingService->prepareForTranscription($file, $service->getTranscriptionChunkSeconds()) as $chunk) {
				if ($uploadLimit !== null && $chunk['size'] > $uploadLimit) {
					throw new UserFacingProcessingException(
						'Audio of ' . $chunk['size'] . ' bytes exceeds the upload limit of ' . $service->getDisplayName() . ' (' . $uploadLimit . ' bytes)',
						userFacingMessage: $this->l10n->t('The input file is too large for %1$s. A maximum of %2$s MB is allowed.', [
							$service->getDisplayName(), intdiv($uploadLimit, 1000 * 1000),
						]),
					);
				}
				if ($parts !== []) {
					$this->checkTranscriptionQuota($userId, $service);
				}
				$audio = Psr7Utils::streamFor($chunk['stream'], ['size' => $chunk['size']]);
				if (!$audio->isSeekable()) {
					// keeps what was sent in a temporary stream, so that a rate-limited upload can be repeated
					$audio = new CachingStream($audio);
				}
				$parts[] = [
					'body' => $this->transcribe(
						$userId, $service, $audio, $chunk['extension'], $translate, $model, $language, $responseFormat,
					),
					'offset' => $chunk['offset'],
				];
			}
		} catch (NotPermittedException|LockedException|GenericFileException $e) {
			$this->logger->warning('Could not read audio file: ' . $file->getPath() . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			throw new Exception($this->l10n->t('Could not read audio file.'), Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (Exception $e) {
			if ($parts !== []) {
				$this->logger->warning(
					'Transcription of ' . $file->getPath() . ' failed after ' . count($parts) . ' chunk(s) were already transcribed and billed by the service: ' . $e->getMessage(),
					['app' => Application::APP_ID],
				);
			}
			throw $e;
		}

		if (count($parts) === 1) {
			return $parts[0]['body'];
		}
		if (in_array($responseFormat, Application::SUPPORTED_SUBTITLE_FORMATS, true)) {
			return SubtitleMerger::merge($parts, $responseFormat);
		}
		return implode(' ', array_filter(array_map(static fn (array $part) => trim($part['body']), $parts)));
	}

	/**
	 * @throws Exception
	 */
	private function checkTranscriptionQuota(?string $userId, ServiceConfig $service): void {
		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_TRANSCRIPTION, $service)) {
			throw new Exception($this->l10n->t('Audio transcription quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}
	}

	/**
	 * @param string|null $userId
	 * @param StreamInterface $audio the audio, which is read while it is uploaded
	 * @param string $extension file extension matching the format of the audio
	 * @param bool $translate
	 * @param string $model
	 * @param string $language
	 * @param string $responseFormat
	 * @return string
	 * @throws Exception
	 */
	private function transcribe(
		?string $userId,
		ServiceConfig $service,
		StreamInterface $audio,
		string $extension,
		bool $translate = true,
		string $model = Application::DEFAULT_MODEL_ID,
		string $language = 'default',
		string $responseFormat = 'verbose_json', // Verbose needed for extraction of audio duration
	): string {
		$params = [];
		$modelParam = $this->modelParam($service, $model, Application::DEFAULT_TRANSCRIPTION_MODEL_ID);
		if ($modelParam !== null) {
			$params['model'] = $modelParam;
		}
		$params['file'] = [
			'name' => 'file',
			'contents' => $audio,
			'filename' => 'file.' . $extension,
		];
		// Venice only accepts "json" or "text" here; verbose_json and the subtitle
		// formats are rejected with HTTP 400. Subtitles are built from the text.
		$isSubtitleFormat = in_array($responseFormat, Application::SUPPORTED_SUBTITLE_FORMATS, true);
		$params['response_format'] = $isSubtitleFormat ? 'json' : ($responseFormat === 'text' ? 'text' : 'json');
		// Gets the user's preferred language if it's not the default one
		if ($language === 'default') {
			$language = $this->openAiSettingsService->getUserSTTLanguage($userId);
		}
		if ($language !== 'detect_language') {
			$params['language'] = $language;
		}
		// Venice has no /audio/translations endpoint (HTTP 404), so transcription
		// always goes through /audio/transcriptions. Translation of audio content
		// is done afterwards by the text translation pipeline.
		$endpoint = 'audio/transcriptions';
		$contentType = 'multipart/form-data';

		$response = $this->request($userId, $service, $endpoint, $params, 'POST', $contentType);

		if ($isSubtitleFormat) {
			// Venice returns plain text only (no cues), so the subtitle file is built
			// from the transcribed text; a provider that answers with ready-made timed
			// cues is handled further down through the response body.
			$subtitleText = isset($response['text']) && is_string($response['text'])
				? $response['text']
				: null;
			if ($subtitleText === null) {
				if (!isset($response['body'])) {
					$this->logger->warning('Audio subtitling error: ' . json_encode($response));
					throw new Exception($this->l10n->t('Unknown audio subtitling error'), Http::STATUS_INTERNAL_SERVER_ERROR);
				}
				// Extract audio duration from ready-made cues and store quota usage
				$matches = [];
				$isMatch = preg_match_all('/(\d\d):(\d\d):(\d\d)[\.,](\d\d\d)/', $response['body'], $matches, PREG_SET_ORDER);
				if ($isMatch !== false && $isMatch > 0) {
					$lastTimestamp = end($matches);
					$audioDuration = intval($lastTimestamp[1]) * 3600
						+ intval($lastTimestamp[2]) * 60
						+ intval($lastTimestamp[3])
						+ intval(round(floatval($lastTimestamp[4]) / 1000.0));
					$this->recordTranscriptionQuota($userId, $service, $audioDuration);
				}
				return $response['body'];
			}

			[$subtitleBody, $estimatedDuration] = $this->buildSubtitlesFromText($subtitleText, $responseFormat);
			$this->recordTranscriptionQuota($userId, $service, $estimatedDuration);
			return $subtitleBody;
		}

		if (!isset($response['text'])) {
			$this->logger->warning('Audio transcription error: ' . json_encode($response));
			throw new Exception($this->l10n->t('Unknown audio transcription error'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		// Venice does not report segments or durations, so fall back to an estimate
		// from the transcript length when no timing data is present.
		$audioDuration = null;
		if (isset($response['segments']) && is_array($response['segments']) && count($response['segments']) > 0) {
			$lastSegment = array_pop($response['segments']);
			if (is_array($lastSegment) && isset($lastSegment['end'])) {
				$audioDuration = intval(round(floatval($lastSegment['end'])));
			}
		}
		if ($audioDuration === null && is_string($response['text']) && $response['text'] !== '') {
			$audioDuration = $this->estimateSpeechDuration($response['text']);
		}
		if ($audioDuration !== null) {
			$this->recordTranscriptionQuota($userId, $service, $audioDuration);
		}
		return $response['text'];
	}

	/**
	 * Rough speaking duration of a transcript, in seconds.
	 *
	 * Venice's transcription response carries no timing information, so this is
	 * used for quota accounting and to place subtitle cues.
	 */
	private function estimateSpeechDuration(string $text): int
	{
		$length = mb_strlen(trim($text));
		if ($length === 0) {
			return 0;
		}
		// About 15 characters per second for normal speech
		return max(1, (int)round($length / 15.0));
	}

	/**
	 * Record transcription quota usage for a duration, clamped to a sane range.
	 */
	private function recordTranscriptionQuota(?string $userId, ServiceConfig $service, int $audioDuration): void
	{
		if ($audioDuration < 0) {
			$this->logger->warning('Audio duration is less than 0: ' . $audioDuration);
			$audioDuration = 0;
		}
		// Audio durations higher than this can cause errors in the database: https://github.com/nextcloud/venice_api_nc_app/issues/394
		if ($audioDuration > 2147483647) {
			$this->logger->warning('Audio duration is greater than 2147483647 seconds: ' . $audioDuration);
			$audioDuration = 2147483647;
		}
		try {
			$this->createQuotaUsage($userId ?? '', Application::QUOTA_TYPE_TRANSCRIPTION, $audioDuration, $service);
		} catch (DBException $e) {
			$this->logger->warning('Could not create quota usage for user: ' . $userId . ' and quota type: ' . Application::QUOTA_TYPE_TRANSCRIPTION . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
	}

	/**
	 * Build an SRT or WebVTT subtitle file from a plain transcript.
	 *
	 * Venice returns only the text, so cues are derived by wrapping the text into
	 * short lines and spreading them over the estimated speaking duration.
	 *
	 * @return array{0: string, 1: int} the subtitle body and the estimated duration in seconds
	 */
	private function buildSubtitlesFromText(string $text, string $format): array
	{
		$text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
		if ($text === '') {
			return [$format === 'vtt' ? "WEBVTT\n\n" : '', 0];
		}

		$maxCueChars = 80;
		$words = preg_split('/\s+/u', $text) ?: [];
		$lines = [];
		$current = '';
		foreach ($words as $word) {
			if ($word === '') {
				continue;
			}
			if ($current === '') {
				$current = $word;
				continue;
			}
			if (mb_strlen($current) + 1 + mb_strlen($word) > $maxCueChars) {
				$lines[] = $current;
				$current = $word;
			} else {
				$current .= ' ' . $word;
			}
		}
		if ($current !== '') {
			$lines[] = $current;
		}

		$totalChars = 0;
		foreach ($lines as $line) {
			$totalChars += mb_strlen($line);
		}
		$totalChars = max(1, $totalChars);
		$totalDuration = $this->estimateSpeechDuration($text);

		$blocks = [];
		$cursor = 0.0;
		foreach ($lines as $index => $line) {
			$lineDuration = $totalDuration * (mb_strlen($line) / $totalChars);
			$start = $cursor;
			$end = $cursor + $lineDuration;
			$cursor = $end;
			$blocks[] = sprintf(
				"%s --> %s\n%s",
				self::formatSubtitleTimestamp($start, $format),
				self::formatSubtitleTimestamp($end, $format),
				$line,
			);
		}

		if ($format === 'vtt') {
			return ["WEBVTT\n\n" . implode("\n\n", $blocks) . "\n", $totalDuration];
		}
		$numbered = [];
		foreach ($blocks as $index => $block) {
			$numbered[] = ($index + 1) . "\n" . $block;
		}
		return [implode("\n\n", $numbered) . "\n", $totalDuration];
	}

	private static function formatSubtitleTimestamp(float $seconds, string $format): string
	{
		$milliseconds = (int)round($seconds * 1000.0);
		return sprintf(
			'%02d:%02d:%02d%s%03d',
			intdiv($milliseconds, 3_600_000),
			intdiv($milliseconds, 60_000) % 60,
			intdiv($milliseconds, 1000) % 60,
			$format === 'srt' ? ',' : '.',
			$milliseconds % 1000,
		);
	}

	/**
	 * @param string|null $userId
	 * @param string $prompt
	 * @param string $model
	 * @param int $n
	 * @param string $size
	 * @return array
	 * @throws Exception
	 */
	public function requestImageCreation(
		?string $userId,
		ServiceConfig $service,
		string $prompt,
		string $model,
		int $n = 1,
		string $size = Application::DEFAULT_DEFAULT_IMAGE_SIZE,
	): array {
		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_IMAGE, $service)) {
			throw new Exception($this->l10n->t('Image generation quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}

		// Venice accepts at most one image per request ("Number must be less than
		// or equal to 1"), so n is pinned to 1.
		$n = 1;
		$params = [
			'prompt' => $prompt,
			'size' => $size,
			'n' => $n,
		];
		$modelParam = $this->modelParam($service, $model, Application::DEFAULT_IMAGE_MODEL_ID);
		if ($modelParam !== null) {
			$params['model'] = $modelParam;
		}

		$apiResponse = $this->request($userId, $service, 'images/generations', $params, 'POST');

		if (!isset($apiResponse['data']) || !is_array($apiResponse['data'])) {
			$this->logger->warning('Venice image generation error', ['api_response' => $apiResponse]);
			throw new Exception($this->l10n->t('Unknown image generation error'), Http::STATUS_INTERNAL_SERVER_ERROR);
		} else {
			try {
				$this->createQuotaUsage($userId ?? '', Application::QUOTA_TYPE_IMAGE, $n, $service);
			} catch (DBException $e) {
				$this->logger->warning('Could not create quota usage for user: ' . $userId . ' and quota type: ' . Application::QUOTA_TYPE_IMAGE . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		return $apiResponse;
	}

	/**
	 * @param ServiceConfig $service
	 * @return bool
	 */
	public function isLocalAIService(ServiceConfig $service): bool {
		$serviceUrl = $service->getUrl();
		$url = rtrim($serviceUrl, '/');
		// LocalAI urls always have a v1
		if (!str_ends_with($url, '/v1')) {
			return false;
		}
		$cacheKey = 'localai_service_' . base64_encode($url);
		$wellKnownUrl = substr($url, 0, -2) . '.well-known/localai.json';
		$cache = $this->cacheFactory->createLocal();
		$result = $cache->get($cacheKey);
		if ($result !== null) {
			return $result;
		}
		$this->logger->debug('Checking if service is a LocalAI service at URL: ' . $url, ['app' => Application::APP_ID]);
		try {
			$wellKnownService = $this->client->get($wellKnownUrl, ['http_errors' => false, 'nextcloud' => ['allow_local_address' => true]]);
			if ($wellKnownService->getStatusCode() !== 200) {
				$result = false;
			} else {
				$jsonResponse = json_decode($wellKnownService->getBody(), true);
				$result = $jsonResponse !== null;
			}
		} catch (Exception $e) {
			$this->logger->warning('Could not check if service is a LocalAI service at URL: ' . $url . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			$result = false;
		}
		$cache->set($cacheKey, $result);
		return $result;
	}

	/**
	 * @param string|null $userId
	 * @param string $prompt
	 * @param list<array{content: string, mimeType: string}> $images
	 * @param string $model
	 * @param string $size
	 * @return array
	 * @throws Exception
	 * @throws UserFacingProcessingException
	 */
	public function requestImageEdit(
		?string $userId,
		ServiceConfig $service,
		string $prompt,
		array $images,
		string $model,
		?string $aspectRatio = null,
		?string $resolution = null,
		?string $quality = null,
	): array {
		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_IMAGE, $service)) {
			throw new Exception($this->l10n->t('Image generation quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}

		$modelParam = $this->modelParam($service, $model, Application::DEFAULT_IMAGE_MODEL_ID);

		// Venice is the only supported service; several images go to multi-edit
		if (count($images) > 1) {
			$apiResponse = $this->requestImageMultiEdit(
				$userId, $service, $prompt, $images, $modelParam, $resolution, $quality, $aspectRatio,
			);
		} else {
			$apiResponse = $this->requestVeniceImageEdit(
				$userId, $service, $prompt, $images, $modelParam, $aspectRatio, $resolution,
			);
		}

		if (!isset($apiResponse['data']) || !is_array($apiResponse['data'])) {
			$this->logger->warning('Venice image edit error', ['api_response' => $apiResponse]);
			throw new Exception($this->l10n->t('Unknown image generation error'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		try {
			$this->createQuotaUsage($userId ?? '', Application::QUOTA_TYPE_IMAGE, 1, $service);
		} catch (DBException $e) {
			$this->logger->warning('Could not create quota usage for user: ' . $userId . ' and quota type: ' . Application::QUOTA_TYPE_IMAGE . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}

		return $apiResponse;
	}

	/**
	 * @param list<array{content: string, mimeType: string}> $images
	 * @return array
	 * @throws Exception
	 */
	private function requestVeniceImageEdit(
		?string $userId,
		ServiceConfig $service,
		string $prompt,
		array $images,
		?string $model,
		?string $aspectRatio = null,
		?string $resolution = null,
	): array {
		if (count($images) === 0) {
			throw new UserFacingProcessingException(
				'No input image for image editing',
				0,
				null,
				$this->l10n->t('An input image is required for image editing.'),
			);
		}

		// Venice has no /images/edits endpoint: image editing lives at
		// /image/edit, takes a single image as a data URI in the JSON body, and
		// answers with the edited image bytes instead of an OpenAI style
		// {"data": [{"b64_json": ...}]} envelope.
		$image = $images[0];
		$mimeType = is_string($image['mimeType'] ?? null) && $image['mimeType'] !== ''
			? $image['mimeType']
			: 'image/png';
		$params = [
			'prompt' => $prompt,
			'image' => 'data:' . $mimeType . ';base64,' . base64_encode($image['content']),
		];
		if ($model !== null && $model !== '') {
			$params['model'] = $model;
		}
		// /image/edit rejects unknown fields, so only send what was asked for
		if ($aspectRatio !== null && $aspectRatio !== '') {
			$params['aspect_ratio'] = $aspectRatio;
		}
		if ($resolution !== null && $resolution !== '') {
			$params['resolution'] = $resolution;
		}

		$response = $this->request($userId, $service, 'image/edit', $params, 'POST');
		if (isset($response['error'])) {
			throw new Exception((string)$response['error'], Http::STATUS_BAD_REQUEST);
		}

		$body = $response['body'] ?? null;
		if (is_resource($body)) {
			$body = stream_get_contents($body);
		}
		if (!is_string($body) || $body === '') {
			$this->logger->warning('Venice image edit returned no image bytes', ['response_type' => gettype($body)]);
			throw new Exception($this->l10n->t('Unknown image generation error'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return [
			'data' => [
				['b64_json' => base64_encode($body)],
			],
		];
	}


	/**
	 * Combine several images into one with a prompt (Venice /image/multi-edit).
	 *
	 * The first image is the base, the rest are layered as references.
	 *
	 * @param list<array{content: string, mimeType: string}> $images
	 * @param string|null $model an inpaint model id from /models?type=inpaint
	 * @param string|null $resolution optional tier ("1K", "2K", "4K")
	 * @param string|null $quality optional tier ("low", "medium", "high")
	 * @param string|null $aspectRatio optional e.g. "16:9"
	 * @return array{data: list<array{b64_json: string}>}
	 * @throws Exception
	 */
	public function requestImageMultiEdit(
		?string $userId,
		ServiceConfig $service,
		string $prompt,
		array $images,
		?string $model = null,
		?string $resolution = null,
		?string $quality = null,
		?string $aspectRatio = null,
	): array {
		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_IMAGE, $service)) {
			throw new Exception($this->l10n->t('Image generation quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}
		if (count($images) === 0) {
			throw new UserFacingProcessingException(
				'No input image for image multi-edit',
				0,
				null,
				$this->l10n->t('An input image is required for image editing.'),
			);
		}

		$dataUris = [];
		foreach ($images as $image) {
			$mimeType = is_string($image['mimeType'] ?? null) && $image['mimeType'] !== ''
				? $image['mimeType']
				: 'image/png';
			$dataUris[] = 'data:' . $mimeType . ';base64,' . base64_encode($image['content']);
		}

		// /image/multi-edit only accepts modelId (sending "model" is a 400)
		$params = [
			'prompt' => $prompt,
			'images' => $dataUris,
		];
		if ($model !== null && $model !== '') {
			$params['modelId'] = $model;
		}
		if ($resolution !== null && $resolution !== '') {
			$params['resolution'] = $resolution;
		}
		if ($quality !== null && $quality !== '') {
			$params['quality'] = $quality;
		}
		if ($aspectRatio !== null && $aspectRatio !== '') {
			$params['aspect_ratio'] = $aspectRatio;
		}

		$response = $this->request($userId, $service, 'image/multi-edit', $params, 'POST');
		if (isset($response['error'])) {
			throw new Exception((string)$response['error'], Http::STATUS_BAD_REQUEST);
		}
		$body = $this->responseBytes($response, 'Venice image multi-edit');
		$this->createQuotaUsageSafe($userId, Application::QUOTA_TYPE_IMAGE, 1, $service);

		return ['data' => [['b64_json' => base64_encode($body)]]];
	}

	/**
	 * Upscale an image 2x-4x with the Venice upscaler.
	 *
	 * @param array{content: string, mimeType: string} $image
	 * @param int|float $scale 2 to 4
	 * @param float|null $creativity 0 to 0.02
	 * @return array{data: list<array{b64_json: string}>}
	 * @throws Exception
	 */
	public function requestImageUpscale(
		?string $userId,
		ServiceConfig $service,
		array $image,
		int|float $scale = 2,
		?float $creativity = null,
	): array {
		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_IMAGE, $service)) {
			throw new Exception($this->l10n->t('Image generation quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}

		$scale = (float)$scale;
		if ($scale < 2 || $scale > 4) {
			throw new UserFacingProcessingException(
				'Invalid upscale factor',
				0,
				null,
				$this->l10n->t('The upscale factor must be between 2 and 4.'),
			);
		}
		// /image/upscale only accepts RAW base64 in JSON (no data URI prefix)
		$params = [
			'image' => base64_encode($image['content']),
			'scale' => $scale,
		];
		if ($creativity !== null) {
			$params['creativity'] = max(0.0, min(0.02, $creativity));
		}

		$response = $this->request($userId, $service, 'image/upscale', $params, 'POST');
		if (isset($response['error'])) {
			throw new Exception((string)$response['error'], Http::STATUS_BAD_REQUEST);
		}
		$body = $this->responseBytes($response, 'Venice image upscale');
		$this->createQuotaUsageSafe($userId, Application::QUOTA_TYPE_IMAGE, 1, $service);

		return ['data' => [['b64_json' => base64_encode($body)]]];
	}

	/**
	 * Remove the background of an image (Venice /image/background-remove).
	 *
	 * @param array{content: string, mimeType: string} $image
	 * @return array{data: list<array{b64_json: string}>}
	 * @throws Exception
	 */
	public function requestImageBackgroundRemove(
		?string $userId,
		ServiceConfig $service,
		array $image,
	): array {
		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_IMAGE, $service)) {
			throw new Exception($this->l10n->t('Image generation quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}

		$mimeType = is_string($image['mimeType'] ?? null) && $image['mimeType'] !== ''
			? $image['mimeType']
			: 'image/png';
		// background-remove accepts a base64 data URI in the "image" field
		$params = [
			'image' => 'data:' . $mimeType . ';base64,' . base64_encode($image['content']),
		];

		$response = $this->request($userId, $service, 'image/background-remove', $params, 'POST');
		if (isset($response['error'])) {
			throw new Exception((string)$response['error'], Http::STATUS_BAD_REQUEST);
		}
		$body = $this->responseBytes($response, 'Venice background removal');
		$this->createQuotaUsageSafe($userId, Application::QUOTA_TYPE_IMAGE, 1, $service);

		return ['data' => [['b64_json' => base64_encode($body)]]];
	}

	/**
	 * Read the raw image bytes out of a Venice image endpoint response.
	 *
	 * @param array<string, mixed> $response
	 * @throws Exception when no bytes were returned
	 */
	private function responseBytes(array $response, string $context): string
	{
		$body = $response['body'] ?? null;
		if (is_resource($body)) {
			$body = stream_get_contents($body);
		}
		if (!is_string($body) || $body === '') {
			$this->logger->warning($context . ' returned no image bytes', ['response_type' => gettype($body)]);
			throw new Exception($this->l10n->t('Unknown image generation error'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return $body;
	}

	private function createQuotaUsageSafe(?string $userId, int $type, int $amount, ServiceConfig $service): void
	{
		try {
			$this->createQuotaUsage($userId ?? '', $type, $amount, $service);
		} catch (DBException $e) {
			$this->logger->warning('Could not create quota usage for user: ' . $userId . ' and quota type ' . $type . '. Error: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
	}

	/**
	 * @param string|null $userId
	 * @return array
	 */
	public function getImageRequestOptions(?string $userId, ServiceConfig $service): array {
		$service = $this->servicesService->applyUserCredentials($service, $userId);
		$requestOptions = [
			'timeout' => $service->getRequestTimeout(),
			'headers' => [
				'User-Agent' => Application::USER_AGENT,
			],
		];

		if ($service->getImageRequestAuth()) {
			if ($service->usesBasicAuth()) {
				if ($service->getBasicUser() !== '' && $service->getBasicPassword() !== '') {
					$requestOptions['headers']['Authorization'] = 'Basic ' . base64_encode($service->getBasicUser() . ':' . $service->getBasicPassword());
				}
			} else {
				$requestOptions['headers']['Authorization'] = 'Bearer ' . $service->getApiKey();
			}
		}
		return $requestOptions;
	}

	/**
	 * @param string|null $userId
	 * @param string $prompt
	 * @param string $model
	 * @param string $voice
	 * @param float $speed
	 * @return array
	 * @throws Exception
	 */
	public function requestSpeechCreation(
		?string $userId,
		ServiceConfig $service,
		string $prompt,
		string $model,
		string $voice,
		float $speed = 1,
	): array {
		if ($this->isQuotaExceeded($userId, Application::QUOTA_TYPE_SPEECH, $service)) {
			throw new Exception($this->l10n->t('Speech generation quota exceeded'), Http::STATUS_TOO_MANY_REQUESTS);
		}

		$params = [
			'input' => $prompt,
			'voice' => $voice === Application::DEFAULT_MODEL_ID ? Application::DEFAULT_SPEECH_VOICE : $voice,
		];
		$modelParam = $this->modelParam($service, $model, Application::DEFAULT_SPEECH_MODEL_ID);
		if ($modelParam !== null) {
			$params['model'] = $modelParam;
		}
		$params['response_format'] = 'mp3';
		if (!$service->isUsingMistral()) {
			$params['speed'] = $speed;
		}

		$apiResponse = $this->request($userId, $service, 'audio/speech', $params, 'POST');

		try {
			$charCount = mb_strlen($prompt);
			$this->createQuotaUsage($userId ?? '', Application::QUOTA_TYPE_SPEECH, $charCount, $service);
		} catch (DBException $e) {
			$this->logger->warning('Could not create quota usage for user: ' . $userId . ' and quota type: ' . Application::QUOTA_TYPE_SPEECH . '. Error: ' . $e->getMessage());
		}

		if (isset($apiResponse['audio_data']) && is_string($apiResponse['audio_data'])) {
			$decodedAudio = base64_decode($apiResponse['audio_data'], true);
			if ($decodedAudio !== false && $decodedAudio !== '') {
				return ['body' => $decodedAudio, 'content-type' => 'audio/mpeg'];
			}
		}
		return $apiResponse;
	}

	/**
	 * The measured processing time of a service, in seconds
	 */
	public function getExpTextProcessingTime(ServiceConfig $service): int {
		return $this->getExpProcessingTime(
			$service,
			ServicesService::TEXT_PROCESSING_TIME_KEY,
			$service->isUsingOpenAi()
				? Application::DEFAULT_OPENAI_TEXT_GENERATION_TIME
				: Application::DEFAULT_LOCALAI_TEXT_GENERATION_TIME,
		);
	}

	public function updateExpTextProcessingTime(int $runtime, ServiceConfig $service): void {
		$this->updateExpProcessingTime(
			$service,
			ServicesService::TEXT_PROCESSING_TIME_KEY,
			$this->getExpTextProcessingTime($service),
			$runtime,
		);
	}

	/**
	 * The measured image processing time of a service, in seconds
	 */
	public function getExpImgProcessingTime(ServiceConfig $service): int {
		return $this->getExpProcessingTime(
			$service,
			ServicesService::IMAGE_PROCESSING_TIME_KEY,
			$service->isUsingOpenAi()
				? Application::DEFAULT_OPENAI_IMAGE_GENERATION_TIME
				: Application::DEFAULT_LOCALAI_IMAGE_GENERATION_TIME,
		);
	}

	public function updateExpImgProcessingTime(int $runtime, ServiceConfig $service): void {
		$this->updateExpProcessingTime(
			$service,
			ServicesService::IMAGE_PROCESSING_TIME_KEY,
			$this->getExpImgProcessingTime($service),
			$runtime,
		);
	}

	/**
	 * The processing times are measured per service, so that a slow service
	 * does not skew the runtime estimate of a fast one. Until a service has
	 * answered once, the default of the kind of service it is applies.
	 */
	private function getExpProcessingTime(ServiceConfig $service, string $key, int $default): int {
		return $this->appConfig->getValueInt(
			Application::APP_ID,
			$key . '_' . $service->getId(),
			$default,
			lazy: true,
		);
	}

	private function updateExpProcessingTime(ServiceConfig $service, string $key, int $oldTime, int $runtime): void {
		$newTime = (1.0 - Application::EXPECTED_RUNTIME_LOWPASS_FACTOR) * floatval($oldTime)
			+ Application::EXPECTED_RUNTIME_LOWPASS_FACTOR * floatval($runtime);
		$this->appConfig->setValueInt(
			Application::APP_ID,
			$key . '_' . $service->getId(),
			intval($newTime),
			lazy: true,
		);
	}

	/**
	 * Make an HTTP request to the OpenAI API
	 * @param string|null $userId
	 * @param string $endPoint The path to reach
	 * @param array $params Query parameters (key/val pairs)
	 * @param string $method HTTP query method
	 * @param string|null $contentType
	 * @param bool $logErrors if set to false error logs will be suppressed
	 * @param int $retryCount number of retries that have been attempted so far
	 * @return array decoded request result or error
	 * @throws Exception|UserFacingProcessingException
	 */
	public function request(
		?string $userId, ServiceConfig $service, string $endPoint, array $params = [], string $method = 'GET',
		?string $contentType = null, bool $logErrors = true,
		int $retryCount = 0,
		bool $stream = false,
	): array {
		try {
			// the user's own credentials take precedence over the admin ones
			$service = $this->servicesService->applyUserCredentials($service, $userId);
			$serviceUrl = $service->getRequestUrl();
			$apiKey = $service->getApiKey();
			$basicUser = $service->getBasicUser();
			$basicPassword = $service->getBasicPassword();
			$timeout = $service->getRequestTimeout();

			$url = rtrim($serviceUrl, '/') . '/' . $endPoint;
			$options = [
				'timeout' => $timeout,
				'headers' => [
					'User-Agent' => Application::USER_AGENT,
				],
			];

			if ($serviceUrl === Application::VENICE_API_BASE_URL && $apiKey === '') {
				return ['error' => 'A Venice API key is required'];
			}

			if (!$service->usesBasicAuth()) {
				if ($apiKey !== '') {
					$options['headers']['Authorization'] = 'Bearer ' . $apiKey;
				}
			} else {
				if ($basicUser !== '' && $basicPassword !== '') {
					$options['headers']['Authorization'] = 'Basic ' . base64_encode($basicUser . ':' . $basicPassword);
				}
			}

			if (!$service->isUsingOpenAi()) {
				$options['nextcloud']['allow_local_address'] = true;
			}

			if ($contentType === null) {
				$options['headers']['Content-Type'] = 'application/json';
			} elseif ($contentType === 'multipart/form-data') {
				// no header in this case
				// $options['headers']['Content-Type'] = $contentType;
			} else {
				$options['headers']['Content-Type'] = $contentType;
			}

			if ($stream) {
				$options['headers']['Accept'] = 'text/event-stream';
				// Nextcloud core advertises "br, gzip" when libcurl has brotli, but
				// Guzzle's StreamHandler can only inflate gzip/deflate. Venice answers
				// streamed requests with Content-Encoding: br, so the SSE parser would
				// read compressed bytes and end up with an empty response.
				// Request identity encoding so the stream arrives readable.
				$options['headers']['Accept-Encoding'] = 'identity';
				$options['stream'] = true;
				// Guzzle's StreamHandler only supports HTTP/1.x, so streamed
				// responses must not force the default HTTP/2 transport settings.
				$options['version'] = '1.1';
				$options['curl'] = [];
				$options['curl'][\CURLOPT_HTTP_VERSION] = \CURL_HTTP_VERSION_1_1;
			}

			if (count($params) > 0) {
				if ($method === 'GET') {
					$paramsContent = http_build_query($params);
					$url .= '?' . $paramsContent;
				} else {
					if ($contentType === 'multipart/form-data') {
						$multipart = [];
						foreach ($params as $key => $value) {
							if (is_array($value) && array_key_exists('contents', $value)) {
								$part = $value;
							} else {
								$part = [
									'name' => $key,
									'contents' => $value,
								];
							}
							$multipart[] = $part;
						}
						$options['multipart'] = $multipart;
					} else {
						$options['body'] = json_encode($params);
					}
				}
			}

			if ($method === 'GET') {
				$response = $this->client->get($url, $options);
			} elseif ($method === 'POST') {
				$response = $this->client->post($url, $options);
			} elseif ($method === 'PUT') {
				$response = $this->client->put($url, $options);
			} elseif ($method === 'DELETE') {
				$response = $this->client->delete($url, $options);
			} else {
				return ['error' => $this->l10n->t('Bad HTTP method')];
			}
			$body = $response->getBody();
			$respCode = $response->getStatusCode();
			$contentTypeHeader = $response->getHeader('Content-Type');

			if ($respCode >= 400) {
				// Venice reports errors as {"error": "string", "venice_request_id": "..."}.
				// Other OpenAI-compatible services use {"error": {"message": "..."}}.
				$errorBody = $body;
				if (is_resource($errorBody)) {
					$errorBody = stream_get_contents($errorBody);
				}
				$parsedError = is_string($errorBody) ? json_decode($errorBody, true) : null;
				$message = self::extractErrorMessage($parsedError, $errorBody)
					?? $this->l10n->t('Bad credentials');
				return ['error' => $message];
			}
			if (str_starts_with(strtolower($contentTypeHeader), 'application/json')) {
				if (is_resource($body)) {
					$body = stream_get_contents($body);
				}
				if (!is_string($body)) {
					$this->logger->warning('Could not read the JSON response body', ['body_type' => gettype($body)]);
					return ['error' => 'Could not read the JSON response body'];
				}
				$parsedBody = json_decode($body, true);
				if ($parsedBody === null) {
					$this->logger->warning('Could not JSON parse the response', ['body' => $body]);
					return ['error' => 'Could not JSON parse the response'];
				}
				if ($stream) {
					return [
						'body' => $parsedBody,
						'content-type' => $contentTypeHeader,
					];
				}
				return $parsedBody;
			}
			return [
				'body' => $body,
				'content-type' => $contentTypeHeader,
			];
		} catch (ClientException|ServerException $e) {
			if ($e->getResponse()->getStatusCode() === Http::STATUS_TOO_MANY_REQUESTS) {
				if ($retryCount < 3 && $this->isCLI && !self::rewindUploadStreams($params)) {
					$this->logger->warning('Rate limit exceeded, the upload cannot be repeated', ['retry_count' => $retryCount]);
				} elseif ($retryCount < 3 && $this->isCLI) {
					if (empty($e->getResponse()->getHeader('Retry-After'))) {
						$sleep = random_int(10, 120);
					} else {
						$retryAfter = $e->getResponse()->getHeader('Retry-After')[0];
						if ((string)(int)$retryAfter !== $retryAfter) {
							// if it's not an integer, it might be a date
							$retryAfterTime = strtotime($retryAfter);
							if ($retryAfterTime !== false) {
								$sleep = max(0, $retryAfterTime - time());
							} else {
								// fallback to random sleep if the header is not parsable
								$sleep = random_int(10, 120);
							}
						} else {
							$sleep = (int)$retryAfter;
						}
						$sleep += random_int(5, 30); // add some jitter to avoid thundering herd problem
					}
					$this->logger->warning("Rate limit exceeded, retrying in $sleep seconds", ['retry_count' => $retryCount]);
					sleep($sleep);
					return $this->request($userId, $service, $endPoint, $params, $method, $contentType, $logErrors, $retryCount + 1, $stream);
				} else {
					$this->logger->warning('Rate limit exceeded, maximum retries reached', ['retry_count' => $retryCount]);
				}
			}
			$responseBody = $e->getResponse()->getBody();
			$parsedResponseBody = json_decode($responseBody, true);
			if ($logErrors) {
				if ($e->getResponse()->getStatusCode() === 404) {
					$this->logger->debug('API request error : ' . $e->getMessage(), ['response_body' => $responseBody, 'exception' => $e]);
				} else {
					$this->logger->warning('API request error : ' . $e->getMessage(), ['response_body' => $responseBody, 'exception' => $e]);
				}
			}
			$apiErrorMessage = self::extractErrorMessage($parsedResponseBody, $responseBody);

			// Venice locks some sampling parameters per model and rejects requests that
			// try to override them with HTTP 400 "Cannot override enforced sampling
			// params". The locked values are not published in the model catalog, so
			// drop the offending parameters and retry once instead of failing the task.
			if (
				$retryCount < 1
				&& $e->getResponse()->getStatusCode() === 400
				&& $method === 'POST'
				&& $apiErrorMessage !== null
				&& str_contains($apiErrorMessage, 'Cannot override enforced sampling params')
			) {
				$lockedKeys = self::extractLockedParamKeys($apiErrorMessage);
				if ($lockedKeys !== []) {
					$retryParams = $params;
					foreach ($lockedKeys as $key) {
						unset($retryParams[$key]);
					}
					if ($retryParams !== $params) {
						$this->logger->warning('Venice locked sampling params, retrying without: ' . implode(', ', $lockedKeys), ['app' => Application::APP_ID]);
						return $this->request($userId, $service, $endPoint, $retryParams, $method, $contentType, $logErrors, $retryCount + 1, $stream);
					}
				}
			}

			$errorMessage = (
				$e->getResponse()->getStatusCode() === 401
					? $this->l10n->t('Invalid API Key/Basic Auth: ')
					: ''
			) . ($apiErrorMessage ?? $e->getMessage());
			if ($e->getResponse()->getStatusCode() == 401 && $e->getResponse()->getStatusCode() < 500) {
				throw new UserFacingProcessingException(
					$this->l10n->t('API request error: ') . $errorMessage,
					intval($e->getCode()),
					userFacingMessage: $this->l10n->t('%s API error: Invalid API key or invalid Basic Authentication. Contact your system administrator.', [$service->getDisplayName()]),
				);
			}
			if ($e->getResponse()->getStatusCode() === Http::STATUS_REQUEST_ENTITY_TOO_LARGE) {
				throw new UserFacingProcessingException(
					$this->l10n->t('API request error: ') . $errorMessage,
					intval($e->getCode()),
					userFacingMessage: $this->l10n->t('%s API error: The input is too large for the AI backend.', [$service->getDisplayName()]),
				);
			}
			if ($e->getResponse()->getStatusCode() >= 500) {
				throw new UserFacingProcessingException(
					$this->l10n->t('API request error: ') . $errorMessage,
					intval($e->getCode()),
					userFacingMessage: $this->l10n->t('%s API error: AI backend is currently not available. Contact your system administrator.', [$service->getDisplayName()]),
				);
			}
			throw new Exception(
				$this->l10n->t('API request error: ') . $errorMessage,
				intval($e->getCode()),
			);
		} catch (ConnectException $e) {
			if ($logErrors) {
				$this->logger->warning('API connection error: ' . $e->getMessage(), ['exception' => $e]);
			}
			throw new UserFacingProcessingException(
				$this->l10n->t('API connection error: ') . $e->getMessage(),
				intval($e->getCode()),
				userFacingMessage: $this->l10n->t('%s API error: AI backend is currently not reachable. Contact your system administrator.', [$service->getDisplayName()]),
			);
		}
	}

	/**
	 * Pull the parameter names out of a Venice "Cannot override enforced sampling
	 * params" error message.
	 *
	 * Venice formats the offending values like a Python dict, e.g.
	 * Cannot override enforced sampling params: {'top_p': 1.0}. Locked values for
	 * this model: {'top_p': 0.95}
	 *
	 * @return list<string> the parameter names to drop before retrying
	 */
	private static function extractLockedParamKeys(string $errorMessage): array {
		$keys = [];
		if (preg_match('/Cannot override enforced sampling params:\s*\{([^}]*)\}/i', $errorMessage, $matches) === 1) {
			if (preg_match_all('/[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\s*:/', $matches[1], $keyMatches) > 0) {
				foreach ($keyMatches[1] as $key) {
					$keys[] = $key;
				}
			}
		}
		return array_values(array_unique($keys));
	}

	/**
	 * Extract a human-readable error message from an API error response.
	 *
	 * Venice returns {"error": "string", "venice_request_id": "..."} while other
	 * OpenAI-compatible services nest the message as {"error": {"message": "..."}}.
	 */
	private static function extractErrorMessage(mixed $parsedBody, mixed $rawBody = null): ?string {
		if (is_array($parsedBody)) {
			$error = $parsedBody['error'] ?? null;
			if (is_string($error) && $error !== '') {
				$suffix = '';
				if (isset($parsedBody['venice_request_id']) && is_string($parsedBody['venice_request_id'])) {
					$suffix = ' (venice_request_id: ' . $parsedBody['venice_request_id'] . ')';
				}
				return $error . $suffix;
			}
			if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
				return $error['message'];
			}
			if (isset($parsedBody['message']) && is_string($parsedBody['message'])) {
				return $parsedBody['message'];
			}
		}
		if (is_string($rawBody) && $rawBody !== '') {
			$trimmed = trim($rawBody);
			if ($trimmed !== '' && strlen($trimmed) < 2000) {
				return $trimmed;
			}
		}
		return null;
	}

	/**
	 * Rewinds the streams of a multipart upload so that it can be sent again
	 *
	 * @param array<string, mixed> $params
	 * @return bool false if one of the streams cannot be rewound
	 */
	public static function rewindUploadStreams(array $params): bool {
		foreach ($params as $value) {
			if (is_array($value) && ($value['contents'] ?? null) instanceof StreamInterface) {
				if (!$value['contents']->isSeekable()) {
					return false;
				}
				$value['contents']->rewind();
			}
		}
		return true;
	}

	/**
	 * Whether a chat completion produced reasoning but no usable content.
	 *
	 * Reasoning models such as kimi-k3-1-pro default to a high reasoning effort,
	 * and the reasoning tokens count toward the completion budget. When the
	 * output budget is small the whole budget can go to reasoning, leaving
	 * `content` empty or null with `finish_reason: length`. Without this check
	 * the caller sees an empty message list and fails with
	 * "No result in Venice AI response.".
	 *
	 * @param array<string, mixed> $response
	 */
	private function isReasoningOnlyResponse(array $response): bool {
		if (!isset($response['choices']) || !is_array($response['choices']) || $response['choices'] === []) {
			return false;
		}
		$sawReasoning = false;
		foreach ($response['choices'] as $choice) {
			if (!is_array($choice)) {
				continue;
			}
			$message = $choice['message'] ?? [];
			$content = $message['content'] ?? null;
			if (is_string($content) && trim($content) !== '') {
				return false;
			}
			if (is_array($content) && $content !== []) {
				return false;
			}
			if (isset($message['tool_calls']) && is_array($message['tool_calls']) && $message['tool_calls'] !== []) {
				return false;
			}
			if (isset($message['images']) && is_array($message['images']) && $message['images'] !== []) {
				return false;
			}
			$reasoning = $message['reasoning_content'] ?? null;
			if (is_string($reasoning) && trim($reasoning) !== '') {
				$sawReasoning = true;
			}
		}
		return $sawReasoning;
	}

	/**
	 * Copy of the request parameters with thinking disabled, used for the retry
	 * when a model spent its whole output budget on reasoning. An explicit
	 * reasoning effort is dropped because it would keep thinking on.
	 *
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private function buildThinkingDisabledParams(array $params): array {
		unset($params['reasoning_effort'], $params['reasoning']);
		$veniceParameters = is_array($params['venice_parameters'] ?? null) ? $params['venice_parameters'] : [];
		$veniceParameters['disable_thinking'] = true;
		$params['venice_parameters'] = $veniceParameters;
		return $params;
	}

	/**
	 * Send a chat completion request and retry once with thinking disabled when
	 * the model returned only reasoning and no content.
	 *
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	private function requestChatWithThinkingFallback(
		?string $userId, ServiceConfig $service, array $params, bool $stream = false,
	): array {
		$response = $this->request($userId, $service, 'chat/completions', $params, 'POST', null, true, 0, $stream);
		if ($stream || !$this->isReasoningOnlyResponse($response)) {
			return $response;
		}
		$fallbackParams = $this->buildThinkingDisabledParams($params);
		if ($fallbackParams === $params) {
			return $response;
		}
		$this->logger->warning(
			'Venice model returned only reasoning and no content; retrying with thinking disabled',
			['app' => Application::APP_ID],
		);
		return $this->request($userId, $service, 'chat/completions', $fallbackParams, 'POST', null, true, 0, false);
	}

	/**
	 * @param array<string, mixed> $response
	 * @return array{messages: array<string>, reasoning_messages: array<string>, tool_calls: array<string>, audio_messages: list<array<string, mixed>>}
	 * @throws Exception
	 */
	private function normalizeChatCompletionResponse(array $response): array {
		if (!isset($response['choices']) || !is_array($response['choices'])) {
			$this->logger->warning('Text generation error: ' . json_encode($response));
			throw new Exception($this->l10n->t('Unknown text generation error'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$completions = [
			'messages' => [],
			'reasoning_messages' => [],
			'tool_calls' => [],
			'audio_messages' => [],
			'images' => [],
		];

		foreach ($response['choices'] as $choice) {
			if (!is_array($choice)) {
				continue;
			}

			if (
				($choice['finish_reason'] ?? null) === 'tool_calls'
				&& isset($choice['message']['tool_calls'])
				&& is_array($choice['message']['tool_calls'])
			) {
				$formattedToolCalls = array_map(static function ($toolCall) {
					if (!is_array($toolCall) || !isset($toolCall['function']) || !is_array($toolCall['function'])) {
						return null;
					}
					$function = $toolCall['function'];
					$function['id'] = $toolCall['id'] ?? ($function['id'] ?? '');
					$function['args'] = json_decode($function['arguments'] ?? '{}') ?: (object)[];
					unset($function['arguments']);
					return $function;
				}, $choice['message']['tool_calls']);
				$formattedToolCalls = array_values(array_filter($formattedToolCalls, static fn ($toolCall) => is_array($toolCall)));

				$toolCalls = json_encode($formattedToolCalls);
				if ($toolCalls === false) {
					$this->logger->debug('Tool calls JSON encoding error: ' . json_last_error_msg());
				} else {
					$completions['tool_calls'][] = $toolCalls;
				}
			}

			if (isset($choice['message']['content'])) {
				if (is_string($choice['message']['content'])) {
					$completions['messages'][] = $choice['message']['content'];
				} elseif (is_array($choice['message']['content'])) {
					// Handles more complex mistral message content (TODO: missing reasoning for now look at https://github.com/nextcloud/venice_api_nc_app/pull/409#discussion_r3638108824)
					$completions['messages'][] = $this->contentChunkParserService->contentChunksToText($choice['message']['content']);
				}
			}
			if (isset($choice['message']['reasoning_content']) && is_string($choice['message']['reasoning_content'])) {
				$completions['reasoning_messages'][] = $choice['message']['reasoning_content'];
			}
			if (isset($choice['message']['audio'], $choice['message']['audio']['data']) && is_string($choice['message']['audio']['data'])) {
				$completions['audio_messages'][] = $choice['message'];
			}
			if (isset($choice['message']['images']) && is_array($choice['message']['images'])) {
				foreach ($choice['message']['images'] as $image) {
					$completions['images'][] = $image;
				}
			}
		}

		return $completions;
	}

	/**
	 * Check whether a service can generate images
	 */
	public function isT2IAvailable(ServiceConfig $service): bool {
		if ($service->isUsingOpenAi()) {
			return true;
		}
		try {
			$params = [
				'prompt' => 'a',
				'model' => 'invalid-model',
			];
			$this->request(null, $service, 'images/generations', $params, 'POST', logErrors: false);
		} catch (Exception $e) {
			return $e->getCode() !== Http::STATUS_NOT_FOUND && $e->getCode() !== Http::STATUS_UNAUTHORIZED;
		}
		return true;
	}

	/**
	 * Capability flags of one selected model, read from the Venice catalog.
	 *
	 * The catalog is cached per service and modality for an hour so provider
	 * registration does not hit the network on every task. Unknown models and
	 * catalog failures fall back to permissive defaults so that a transient
	 * network problem never hides a working provider.
	 *
	 * @return array<string, mixed> capabilities of the model (empty on failure)
	 */
	public function getModelCapabilities(?string $userId, ServiceConfig $service, string $modality, string $model): array
	{
		$type = match ($modality) {
			ServiceConfig::MODALITY_IMAGE => 'image',
			ServiceConfig::MODALITY_STT => 'asr',
			ServiceConfig::MODALITY_TTS => 'tts',
			ServiceConfig::MODALITY_INPAINT => 'inpaint',
			default => 'text',
		};
		$catalog = $this->getModalityCatalog($userId, $service, $type);
		$entry = $catalog[$model] ?? null;
		if (!is_array($entry)) {
			return [];
		}
		$capabilities = $entry['model_spec']['capabilities'] ?? null;
		return is_array($capabilities) ? $capabilities : [];
	}

	/**
	 * The model catalog of one modality, cached for an hour.
	 *
	 * @return array<string, array<string, mixed>> models keyed by id
	 */
	private function getModalityCatalog(?string $userId, ServiceConfig $service, string $type): array
	{
		$cache = $this->cacheFactory->createLocal(Application::APP_ID);
		$cacheKey = 'venice_catalog_' . $service->getId() . '_' . $type;
		$cached = $cache->get($cacheKey);
		if (is_array($cached)) {
			return $cached;
		}
		$models = [];
		try {
			$response = $this->request($userId, $service, 'models', ['type' => $type], 'GET', null, false);
			$list = $response['data'] ?? null;
			if (is_array($list)) {
				foreach ($list as $model) {
					if (is_array($model) && isset($model['id']) && is_string($model['id'])) {
						$models[$model['id']] = $model;
					}
				}
			}
		} catch (Exception $e) {
			$this->logger->debug('Could not fetch the ' . $type . ' model catalog: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			return [];
		}
		if ($models !== []) {
			$cache->set($cacheKey, $models, 3600);
		} 
		return $models;
	}

	/**
	 * The reasoning effort to send for one model.
	 *
	 * The admin configures one effort for the whole service, but each model
	 * advertises its own accepted values (for example kimi-k3 allows
	 * none/low/high/max while gemini-4-carbon allows none/low/high/max too).
	 * The configured value is only sent when the model supports reasoning
	 * effort control and lists that value; otherwise the request is left
	 * without a reasoning_effort so the model keeps its own default.
	 *
	 * Unknown models fall back to sending the configured value.
	 */
	private function resolveReasoningEffort(ServiceConfig $service, ?string $model, ?string $userId = null): ?string
	{
		$configured = $service->getReasoningEffort();
		if ($configured === '' || $model === null) {
			return $configured === '' ? null : $configured;
		}
		$capabilities = $this->getModelCapabilities($userId, $service, ServiceConfig::MODALITY_TEXT, $model);
		if ($capabilities === []) {
			// the catalog is unknown (network issue, custom model): send as configured
			return $configured;
		}
		if (empty($capabilities['supportsReasoningEffort'])) {
			return null;
		}
		$options = $capabilities['reasoningEffortOptions'] ?? null;
		if (!is_array($options) || $options === []) {
			// the model accepts reasoning effort but does not list the values:
			// trust the configured value
			return $configured;
		}
		if (in_array($configured, $options, true)) {
			return $configured;
		}
		$this->logger->debug(
			'Reasoning effort ' . $configured . ' is not supported by ' . $model
			. ', supported values: ' . implode(', ', $options),
			['app' => Application::APP_ID],
		);
		return null;
	}

	/**
	 * Whether a text model supports a capability, defaulting to true when the
	 * catalog does not know the model.
	 */
	public function modelSupports(?string $userId, ServiceConfig $service, string $model, string $capability): bool
	{
		$capabilities = $this->getModelCapabilities($userId, $service, ServiceConfig::MODALITY_TEXT, $model);
		if ($capabilities === [] || !array_key_exists($capability, $capabilities)) {
			return true;
		}
		return (bool)$capabilities[$capability];
	}

	/**
	 * Check whether a service can transcribe audio
	 */
	public function isSTTAvailable(ServiceConfig $service): bool {
		if ($service->isUsingOpenAi()) {
			return true;
		}
		try {
			$params = [
				'model' => 'invalid-model',
				'file' => ['name' => 'file', 'contents' => 'a', 'filename' => 'file.mp3'],
			];
			$this->request(null, $service, 'audio/transcriptions', $params, 'POST', 'multipart/form-data', logErrors: false);
		} catch (Exception $e) {
			return $e->getCode() !== Http::STATUS_NOT_FOUND && $e->getCode() !== Http::STATUS_UNAUTHORIZED;
		}
		return true;
	}

	/**
	 * Check whether a service can generate speech
	 */
	public function isTTSAvailable(ServiceConfig $service): bool {
		if ($service->isUsingOpenAi()) {
			return true;
		}
		try {
			$params = [
				'input' => 'a',
				'voice' => 'invalid-voice',
				'model' => 'invalid-model',
				'response_format' => 'mp3',
			];

			$this->request(null, $service, 'audio/speech', $params, 'POST', logErrors: false);
		} catch (Exception $e) {
			return $e->getCode() !== Http::STATUS_NOT_FOUND && $e->getCode() !== Http::STATUS_UNAUTHORIZED;
		}
		return true;
	}

	/**
	 * Detect which modalities a service supports and switch off the ones it
	 * does not. The text modality is always assumed to be available.
	 *
	 * @return array<string, bool> the detected modality switches
	 * @throws Exception
	 */
	public function autoDetectModalities(ServiceConfig $service): array {
		$detected = [
			'image_enabled' => $this->isT2IAvailable($service),
			'stt_enabled' => $this->isSTTAvailable($service),
			'tts_enabled' => $this->isTTSAvailable($service),
		];
		$this->servicesService->updateService($service->getId(), $detected);
		return $detected;
	}
}
