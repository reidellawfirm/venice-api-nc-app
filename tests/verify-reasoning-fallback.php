<?php
declare(strict_types=1);

namespace OCP\AppFramework {
    class Http { public const STATUS_INTERNAL_SERVER_ERROR = 500; }
}
namespace OCP {
    interface IL10N { public function t(string $text, array $vars = []): string; }
}
namespace Psr\Log {
    interface LoggerInterface {
        public function emergency($m, array $c = []): void;
        public function alert($m, array $c = []): void;
        public function critical($m, array $c = []): void;
        public function error($m, array $c = []): void;
        public function warning($m, array $c = []): void;
        public function notice($m, array $c = []): void;
        public function info($m, array $c = []): void;
        public function debug($m, array $c = []): void;
        public function log($level, $m, array $c = []): void;
    }
}

namespace OCA\VeniceApi\AppInfo {
    class Application { public const APP_ID = 'venice_api_nc_app'; }
}

namespace {
    require __DIR__ . '/../lib/Service/ServiceConfig.php';
    require __DIR__ . '/../lib/Service/VeniceAPIService.php';

    class NullLogger implements Psr\Log\LoggerInterface {
        public function emergency($m, array $c = []): void {}
        public function alert($m, array $c = []): void {}
        public function critical($m, array $c = []): void {}
        public function error($m, array $c = []): void {}
        public function warning($m, array $c = []): void {}
        public function notice($m, array $c = []): void {}
        public function info($m, array $c = []): void {}
        public function debug($m, array $c = []): void {}
        public function log($level, $m, array $c = []): void {}
    }

    $rc = new ReflectionClass(OCA\VeniceApi\Service\VeniceAPIService::class);
    $svc = $rc->newInstanceWithoutConstructor();
    $lp = $rc->getProperty('logger'); $lp->setAccessible(true); $lp->setValue($svc, new NullLogger());

    $only = $rc->getMethod('isReasoningOnlyResponse'); $only->setAccessible(true);
    $fallback = $rc->getMethod('buildThinkingDisabledParams'); $fallback->setAccessible(true);

    $fail = 0;
    $check = function (string $name, $actual, $expected) use (&$fail) {
        $ok = $actual === $expected;
        if (!$ok) { $fail++; }
        printf("%-64s %s\n", $name, $ok ? 'PASS' : 'FAIL got=' . var_export($actual, true) . ' want=' . var_export($expected, true));
    };

    // --- isReasoningOnlyResponse ---
    $check('normal content -> false', $only->invoke($svc, ['choices' => [['message' => ['content' => 'hi']]]]), false);
    $check('empty content, no reasoning -> false', $only->invoke($svc, ['choices' => [['message' => ['content' => '']]]]), false);
    $check('content empty + reasoning -> true', $only->invoke($svc, ['choices' => [['finish_reason' => 'length', 'message' => ['content' => '', 'reasoning_content' => 'thinking...']]]]), true);
    $check('content null + reasoning -> true', $only->invoke($svc, ['choices' => [['message' => ['content' => null, 'reasoning_content' => 'thinking...']]]]), true);
    $check('reasoning only, no content key -> true', $only->invoke($svc, ['choices' => [['message' => ['reasoning_content' => 'x']]]]), true);
    $check('whitespace content + reasoning -> true', $only->invoke($svc, ['choices' => [['message' => ['content' => "  \n ", 'reasoning_content' => 'x']]]]), true);
    $check('tool_calls present -> false', $only->invoke($svc, ['choices' => [['message' => ['content' => '', 'tool_calls' => [['id' => 'a']]]]]]), false);
    $check('no choices -> false', $only->invoke($svc, ['choices' => []]), false);
    $check('missing choices -> false', $only->invoke($svc, []), false);

    // --- buildThinkingDisabledParams ---
    $p = ['model' => 'kimi-k3-1-pro', 'max_tokens' => 1024, 'reasoning_effort' => 'max', 'venice_parameters' => ['enable_web_search' => 'auto']];
    $out = $fallback->invoke($svc, $p);
    $check('reasoning_effort removed', array_key_exists('reasoning_effort', $out), false);
    $check('disable_thinking set', $out['venice_parameters']['disable_thinking'] ?? null, true);
    $check('existing venice_parameters kept', $out['venice_parameters']['enable_web_search'] ?? null, 'auto');
    $check('other params kept', $out['max_tokens'] ?? null, 1024);
    $p2 = ['model' => 'kimi-k3-1-pro', 'reasoning' => ['effort' => 'high']];
    $out2 = $fallback->invoke($svc, $p2);
    $check('reasoning object removed', array_key_exists('reasoning', $out2), false);
    $check('venice_parameters created', is_array($out2['venice_parameters'] ?? null), true);

    printf("\n%s (%d failures)\n", $fail === 0 ? 'ALL PASS' : 'FAILURES', $fail);
    exit($fail === 0 ? 0 : 1);
}
