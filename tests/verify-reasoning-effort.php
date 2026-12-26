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
        public function emergency($message, array $context = []): void;
        public function alert($message, array $context = []): void;
        public function critical($message, array $context = []): void;
        public function error($message, array $context = []): void;
        public function warning($message, array $context = []): void;
        public function notice($message, array $context = []): void;
        public function info($message, array $context = []): void;
        public function debug($message, array $context = []): void;
        public function log($level, $message, array $context = []): void;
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

    class TestableVeniceAPIService extends OCA\VeniceApi\Service\VeniceAPIService {
        public array $fakeCapabilities = [];
        public bool $catalogKnown = true;
        public function __construct() {}
        public function getModelCapabilities(?string $userId, OCA\VeniceApi\Service\ServiceConfig $service, string $modality, string $model): array {
            return $this->catalogKnown ? $this->fakeCapabilities : [];
        }
    }

    $rcService = new ReflectionClass(OCA\VeniceApi\Service\ServiceConfig::class);
    $makeService = function (string $configured) use ($rcService) {
        $s = $rcService->newInstanceWithoutConstructor();
        $prop = $rcService->getProperty('reasoningEffort');
        $prop->setAccessible(true);
        $prop->setValue($s, $configured);
        return $s;
    };

    $svc = new TestableVeniceAPIService();
    $rcSvc = new ReflectionClass(OCA\VeniceApi\Service\VeniceAPIService::class);
    $loggerProp = $rcSvc->getProperty('logger');
    $loggerProp->setAccessible(true);
    $loggerProp->setValue($svc, new NullLogger());

    $m = new ReflectionMethod(OCA\VeniceApi\Service\VeniceAPIService::class, 'resolveReasoningEffort');
    $m->setAccessible(true);

    $fail = 0;
    $check = function (string $name, $actual, $expected) use (&$fail) {
        $ok = $actual === $expected;
        if (!$ok) { $fail++; }
        printf("%-62s %s\n", $name, $ok ? 'PASS' : 'FAIL got=' . var_export($actual, true) . ' want=' . var_export($expected, true));
    };

    $check('configured empty -> null', $m->invoke($svc, $makeService(''), 'kimi-k3'), null);

    $svc->catalogKnown = false;
    $check('unknown catalog -> sends configured', $m->invoke($svc, $makeService('medium'), 'kimi-k3'), 'medium');

    $svc->catalogKnown = true;
    $svc->fakeCapabilities = ['supportsReasoningEffort' => true, 'reasoningEffortOptions' => ['none','low','high','max']];
    $check('allowed value -> sent', $m->invoke($svc, $makeService('low'), 'kimi-k3'), 'low');
    $check('unsupported value -> withheld', $m->invoke($svc, $makeService('medium'), 'kimi-k3'), null);

    $svc->fakeCapabilities = ['supportsReasoning' => true, 'supportsReasoningEffort' => false];
    $check('no effort control -> withheld', $m->invoke($svc, $makeService('high'), 'z-ai-glm-5-3'), null);

    $svc->fakeCapabilities = ['supportsFunctionCalling' => true];
    $check('no reasoning support -> withheld', $m->invoke($svc, $makeService('high'), 'llama-3.3-70b'), null);

    $svc->fakeCapabilities = ['supportsReasoningEffort' => true];
    $check('flag true, no options list -> sent', $m->invoke($svc, $makeService('max'), 'some-model'), 'max');

    printf("\n%s (%d failures)\n", $fail === 0 ? 'ALL PASS' : 'FAILURES', $fail);
    exit($fail === 0 ? 0 : 1);
}
