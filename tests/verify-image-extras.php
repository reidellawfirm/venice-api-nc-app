<?php
declare(strict_types=1);

namespace OCP\AppFramework { class Http { public const STATUS_INTERNAL_SERVER_ERROR = 500; public const STATUS_BAD_REQUEST = 400; public const STATUS_TOO_MANY_REQUESTS = 429; } }
namespace OCP { interface IL10N { public function t(string $text, array $vars = []): string; } }
namespace OCA\VeniceApi\AppInfo {
    class Application {
        public const APP_ID = 'venice_api_nc_app';
        public const DEFAULT_DEFAULT_IMAGE_SIZE = '1024x1024';
        public const DEFAULT_QUOTAS = [0,0,0,0];
        public const OPENAI_DEFAULT_REQUEST_TIMEOUT = 240;
        public const DEFAULT_SPEECH_VOICES = ['af_bella'];
        public const DEFAULT_SPEECH_VOICE = 'af_bella';
        public const DEFAULT_MAX_NUM_OF_TOKENS = 1000;
        public const DEFAULT_CHUNK_SIZE = 10000;
    }
}
namespace OCA\VeniceApi\Service {
    class FileFormatDetector { public static function getImageExtension(string $bytes): string { return 'png'; } }
}

namespace {
    require __DIR__ . '/../lib/Service/ServiceConfig.php';

    $fail = 0;
    $check = function (string $name, $actual, $expected) use (&$fail) {
        $ok = $actual === $expected;
        if (!$ok) { $fail++; }
        printf("%-58s %s\n", $name, $ok ? 'PASS' : 'FAIL got=' . var_export($actual, true) . ' want=' . var_export($expected, true));
    };

    $service = new OCA\VeniceApi\Service\ServiceConfig('s1');

    // The inpaint modality is a first-class modality
    $check('MODALITY_INPAINT constant', OCA\VeniceApi\Service\ServiceConfig::MODALITY_INPAINT, 'inpaint');

    // A fresh service exposes no inpaint models (none selected yet)
    $check('fresh service: no inpaint models', $service->getModels(OCA\VeniceApi\Service\ServiceConfig::MODALITY_INPAINT), []);

    // Switching inpaint on and selecting models exposes them
    $with = $service->with(['inpaint_enabled' => true, 'inpaint_models' => ['firered-image-edit', 'nano-banana-2-edit']]);
    $check('inpaint models exposed when enabled', $with->getModels(OCA\VeniceApi\Service\ServiceConfig::MODALITY_INPAINT), ['firered-image-edit', 'nano-banana-2-edit']);
    $check('inpaint disabled hides models', $with->with(['inpaint_enabled' => false])->getModels(OCA\VeniceApi\Service\ServiceConfig::MODALITY_INPAINT), []);
    $check('jsonSerialize has inpaint models', $with->jsonSerialize()['inpaint_models'], ['firered-image-edit', 'nano-banana-2-edit']);
    $check('jsonSerialize has inpaint_enabled', $with->jsonSerialize()['inpaint_enabled'], true);

    // The new service methods and endpoints are present in the service source
    $source = file_get_contents(__DIR__ . '/../lib/Service/VeniceAPIService.php') ?: '';
    foreach (['requestImageMultiEdit', 'requestImageUpscale', 'requestImageBackgroundRemove'] as $method) {
        $check("VeniceAPIService defines $method", str_contains($source, 'function ' . $method . '('), true);
    }
    $check('multi-edit uses modelId (Venice rejects model)', str_contains($source, "['modelId'] = \$model"), true);
    $check('upscale sends raw base64', str_contains($source, "'image' => base64_encode(\$image['content'])"), true);
    $check('multi-edit endpoint used', str_contains($source, "'image/multi-edit'"), true);
    $check('upscale endpoint used', str_contains($source, "'image/upscale'"), true);
    $check('background-remove endpoint used', str_contains($source, "'image/background-remove'"), true);

    // The new providers and task types exist as files
    foreach ([
        'ImageUpscaleTaskType.php',
        'ImageBackgroundRemoveTaskType.php',
        'ImageUpscaleProvider.php',
        'ImageBackgroundRemoveProvider.php',
    ] as $file) {
        $check("$file exists", is_file(__DIR__ . '/../lib/TaskProcessing/' . $file), true);
    }

    printf("\n%s (%d failures)\n", $fail === 0 ? 'ALL PASS' : 'FAILURES', $fail);
    exit($fail === 0 ? 0 : 1);
}
