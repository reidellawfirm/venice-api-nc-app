<?php
declare(strict_types=1);

namespace OCP\AppFramework {
    class Http {
        public const STATUS_INTERNAL_SERVER_ERROR = 500;
    }
}

namespace OCP {
    interface IL10N {
        public function t(string $text, array $vars = []): string;
    }
}

namespace {
    require '/a0/usr/workdir/nc_apps/apps/venice_api_nc_app/lib/Service/ContentChunkParserService.php';
    require '/a0/usr/workdir/nc_apps/apps/venice_api_nc_app/lib/Service/StreamingService.php';

    $l10n = new class implements \OCP\IL10N {
        public function t(string $text, array $vars = []): string { return $text; }
    };

    $service = new \OCA\VeniceApi\Service\StreamingService(
        $l10n,
        new \OCA\VeniceApi\Service\ContentChunkParserService(),
    );

    $fail = 0;
    $check = function (string $name, bool $ok, string $detail = '') use (&$fail) {
        if (!$ok) { $fail++; }
        printf("%-58s %s%s\n", $name, $ok ? 'PASS' : 'FAIL', $detail !== '' ? '  ' . $detail : '');
    };

    $run = function (string $file) use ($service): array {
        $fh = fopen($file, 'rb');
        $response = [
            'body' => $fh,
            'content-type' => 'text/event-stream; charset=utf-8',
        ];
        $text = '';
        $reasoning = '';
        $gen = $service->parseStreamChatResponse($response);
        foreach ($gen as $chunk) {
            if (($chunk['kind'] ?? '') === 'content') { $text .= $chunk['text']; }
            if (($chunk['kind'] ?? '') === 'reasoning_content') { $reasoning .= $chunk['text']; }
        }
        $result = $gen->getReturn();
        return [$result, $text, $reasoning];
    };

    // 1. Real Venice SSE stream, fetched with Accept-Encoding: identity (the fix)
    [$result, $text, $reasoning] = $run(__DIR__ . '/res/venice-stream-content.sse');
    $choices = $result['choices'] ?? [];
    $check('identity stream: rebuilt choices', count($choices) > 0, 'choices=' . count($choices));
    $check('identity stream: content present', str_contains($text, 'the parser works.'), 'text=' . json_encode($text));
    $check('identity stream: usage captured', isset($result['usage']['total_tokens']), 'total=' . ($result['usage']['total_tokens'] ?? 'n/a'));
    [$r3, $t3, $reason3] = $run(__DIR__ . '/res/venice-stream-reasoning.sse');
    $check('identity stream: reasoning deltas parsed', $reason3 !== '', 'chars=' . strlen($reason3));
    $check('reasoning fixture: choices rebuilt too', count($r3['choices'] ?? []) > 0);

    // 2. Same request answered with Content-Encoding: br (the outage)
    [$result2, $text2] = $run(__DIR__ . '/res/venice-stream-brotli.bin');
    $choices2 = $result2['choices'] ?? [];
    $check('brotli stream: yields NO choices (outage signature)', count($choices2) === 0, 'choices=' . count($choices2));
    $check('brotli stream: empty result array == "Text generation error: []"', $result2 === [] || $result2 === ['usage' => $result2['usage'] ?? null], json_encode(array_keys($result2)));

    printf("\n%s (%d failures)\n", $fail === 0 ? 'ALL PASS' : 'FAILURES', $fail);
    exit($fail === 0 ? 0 : 1);
}
