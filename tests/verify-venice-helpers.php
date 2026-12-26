<?php
declare(strict_types=1);


if (!function_exists('mb_strlen')) {
    function mb_strlen(string $s, ?string $enc = null): int { return strlen($s); }
}
require '/a0/usr/workdir/nc_apps/apps/venice_api_nc_app/lib/Service/VeniceAPIService.php';

$rc = new ReflectionClass(OCA\VeniceApi\Service\VeniceAPIService::class);
$svc = $rc->newInstanceWithoutConstructor();
$fail = 0;
$check = function (string $name, $actual, $expected) use (&$fail) {
    $ok = $actual === $expected;
    if (!$ok) { $fail++; }
    printf("%-52s %s\n", $name, $ok ? 'PASS' : 'FAIL  got=' . var_export($actual, true) . ' want=' . var_export($expected, true));
};

$locked = $rc->getMethod('extractLockedParamKeys');
$locked->setAccessible(true);
$check('locked: venice top_p message', $locked->invoke(null, "Cannot override enforced sampling params: {'top_p': 1.0}. Locked values for this model: {'top_p': 0.95}"), ['top_p']);
$check('locked: two params', $locked->invoke(null, "Cannot override enforced sampling params: {'top_p': 1.0, 'temperature': 0.9}"), ['top_p', 'temperature']);
$check('locked: unrelated message', $locked->invoke(null, 'Some other error'), []);

$err = $rc->getMethod('extractErrorMessage');
$err->setAccessible(true);
$check('err: venice flat string + request id', $err->invoke(null, ['error' => 'Invalid model', 'venice_request_id' => 'abc123'], null), 'Invalid model (venice_request_id: abc123)');
$check('err: openai nested message', $err->invoke(null, ['error' => ['message' => 'Bad key']], null), 'Bad key');
$check('err: top-level message', $err->invoke(null, ['message' => 'Nope'], null), 'Nope');
$check('err: raw body fallback', $err->invoke(null, null, 'plain text error'), 'plain text error');
$check('err: nothing to say', $err->invoke(null, null, null), null);

$est = $rc->getMethod('estimateSpeechDuration');
$est->setAccessible(true);
$check('duration: 150 chars -> 10s', $est->invoke($svc, str_repeat('a', 150)), 10);
$check('duration: empty -> 0', $est->invoke($svc, '   '), 0);
$check('duration: tiny text -> >=1', $est->invoke($svc, 'hi') >= 1, true);

$subs = $rc->getMethod('buildSubtitlesFromText');
$subs->setAccessible(true);
[$srt, $dur] = $subs->invoke($svc, 'Hello world.', 'srt');
$check('srt: starts with cue number', str_starts_with($srt, "1\n"), true);
$check('srt: has arrow timing', str_contains($srt, ' --> '), true);
$check('srt: comma in timestamp', str_contains($srt, ',') || str_contains($srt, '00:00:00,'), true);
$check('srt: contains text', str_contains($srt, 'Hello world.'), true);
$check('srt: duration >=1', $dur >= 1, true);
[$vtt, ] = $subs->invoke($svc, 'Hello world.', 'vtt');
$check('vtt: WEBVTT header', str_starts_with($vtt, "WEBVTT\n\n"), true);
$check('vtt: dot in timestamp', (bool)preg_match('/\d\d:\d\d:\d\d\.\d{3} --> /', $vtt), true);
[$empty, $emptyDur] = $subs->invoke($svc, '   ', 'srt');
$check('srt: empty transcript', $empty, '');
$check('srt: empty duration 0', $emptyDur, 0);
[$longSrt, ] = $subs->invoke($svc, str_repeat('word ', 400), 'srt');
$check('srt: long text has multiple cues', substr_count($longSrt, ' --> ') > 1, true);

$ts = $rc->getMethod('formatSubtitleTimestamp');
$ts->setAccessible(true);
$check('ts: srt format', $ts->invoke(null, 3725.5, 'srt'), '01:02:05,500');
$check('ts: vtt format', $ts->invoke(null, 65.25, 'vtt'), '00:01:05.250');

printf("\n%s (%d failures)\n", $fail === 0 ? 'ALL PASS' : 'FAILURES', $fail);
exit($fail === 0 ? 0 : 1);
