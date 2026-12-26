<?php

/**
 * SPDX-FileCopyrightText: 2026 Reidel Law Firm, PC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\VeniceApi\Tests\Unit\Service;

use OCA\VeniceApi\Service\ContentChunkParserService;
use OCA\VeniceApi\Service\StreamingService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Replays real Venice responses captured 2026-12-26.
 *
 * The brotli fixture is the same request answered with Content-Encoding: br,
 * which is what produced the "Text generation error: []" outage: the SSE
 * parser reads binary and rebuilds no choices at all.
 */
class VeniceStreamingFixturesTest extends TestCase {
	private const RES_DIR = __DIR__ . '/../../res/';

	private function service(): StreamingService {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return new StreamingService($l10n, new ContentChunkParserService());
	}

	/**
	 * @return array{0: array<string, mixed>, 1: string, 2: string}
	 */
	private function parseFixture(string $file): array {
		$body = fopen(self::RES_DIR . $file, 'rb');
		$this->assertIsResource($body);

		$generator = $this->service()->parseStreamChatResponse([
			'body' => $body,
			'content-type' => 'text/event-stream; charset=utf-8',
		]);
		$content = '';
		$reasoning = '';
		foreach ($generator as $chunk) {
			if (($chunk['kind'] ?? '') === 'content') {
				$content .= $chunk['text'];
			}
			if (($chunk['kind'] ?? '') === 'reasoning_content') {
				$reasoning .= $chunk['text'];
			}
		}

		return [$generator->getReturn(), $content, $reasoning];
	}

	public function testIdentityStreamYieldsContentAndUsage(): void {
		[$result, $content] = $this->parseFixture('venice-stream-content.sse');

		$this->assertCount(1, $result['choices']);
		$this->assertStringContainsString('the parser works.', $content);
		$this->assertArrayHasKey('total_tokens', $result['usage']);
	}

	public function testReasoningStreamYieldsReasoningDeltas(): void {
		[$result, , $reasoning] = $this->parseFixture('venice-stream-reasoning.sse');

		$this->assertCount(1, $result['choices']);
		$this->assertNotSame('', $reasoning);
	}

	public function testBrotliStreamRebuildsNoChoices(): void {
		// This is the exact shape of the outage: binary brotli bytes are not
		// SSE events, so the parser needs no error to rebuild zero choices.
		[$result] = $this->parseFixture('venice-stream-brotli.bin');

		$this->assertSame([], $result['choices'] ?? []);
	}
}
