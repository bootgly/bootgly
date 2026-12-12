<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

declare(strict_types=1);

// Offline test suite for `.github/scripts/announce.php` and `announce/*.Network.php`.
// Uses explicit check() assertions (never `assert()`, which compiles out under
// `zend.assertions=-1`) and in-process transport stubs (zero live network calls).

/** @var array{passed: int, failed: int} $stats */
$stats = ['passed' => 0, 'failed' => 0];

function check (bool $condition, string $label): void
{
   global $stats;
   if ($condition) {
      $stats['passed']++;
      return;
   }
   $stats['failed']++;
   fwrite(STDERR, "FAIL: {$label}\n");
}

function failedCount (): int
{
   global $stats;
   return $stats['failed'];
}

function passedCount (): int
{
   global $stats;
   return $stats['passed'];
}

// --- Test harness globals intercepted before requiring announce.php ---

/** @var list<array{level: string, message: string}> $reports */
$reports = [];
/** @var list<array{method: string, url: string, headers: array<int,string>, body: null|string|array<string,mixed>, maxBytes: int}> $requests */
$requests = [];
/** @var null|Closure(string,string,array<int,string>,null|string|array<string,mixed>,int):array{int,string,string} $handler */
$handler = null;

function report (string $level, string $message): void
{
   global $reports;
   $reports[] = ['level' => $level, 'message' => $message];
}

/**
 * @param non-empty-string $method
 * @param array<int,string> $headers
 * @param null|string|array<string,mixed> $body
 *
 * @return array{int,string,string}
 */
function request (
   string $method,
   #[SensitiveParameter] string $URL,
   #[SensitiveParameter] array $headers = [],
   #[SensitiveParameter] null|string|array $body = null,
   int $maxBytes = 0
): array
{
   global $requests, $handler;
   $requests[] = [
      'method' => $method,
      'url' => $URL,
      'headers' => $headers,
      'body' => $body,
      'maxBytes' => $maxBytes,
   ];
   if ($handler !== null) {
      return $handler($method, $URL, $headers, $body, $maxBytes);
   }

   return [500, '{}', 'no test handler configured'];
}

require __DIR__ . '/announce.php';

/**
 * @param array<string,string> $vars
 * @param Closure():int $fn
 *
 * @return array{int,string}
 */
function runWithEnv (array $vars, Closure $fn): array
{
   $keys = [
      'TAG', 'POST', 'HIGHLIGHT', 'WAIT', 'NETWORKS', 'ROTATE', 'DRY_RUN',
      'GITHUB_REPOSITORY', 'GITHUB_EVENT_NAME', 'GH_TOKEN', 'GITHUB_STEP_SUMMARY',
      'TELEGRAM_BOT_TOKEN', 'TELEGRAM_CHAT', 'DISCORD_WEBHOOK_URL',
      'X_CLIENT_ID', 'X_CLIENT_SECRET', 'X_REFRESH_TOKEN', 'X_ENVIRONMENT',
      'GH_SECRETS_PAT', 'PATH',
   ];
   $saved = [];
   foreach ($keys as $k) {
      $saved[$k] = getenv($k);
   }
   try {
      foreach ($keys as $k) {
         if ($k === 'PATH') {
            continue;
         }
         putenv($k);
      }
      foreach ($vars as $k => $v) {
         putenv("{$k}={$v}");
      }

      ob_start();
      try {
         $res = $fn();
      }
      finally {
         $out = ob_get_clean();
      }

      return [$res, is_string($out) ? $out : ''];
   }
   finally {
      foreach ($saved as $k => $v) {
         if ($v === false) {
            putenv($k);
         }
         else {
            putenv("{$k}={$v}");
         }
      }
   }
}

function resetCapture (): void
{
   global $reports, $requests;
   $reports = [];
   $requests = [];
}

function hasReport (string $level, string $needle): bool
{
   global $reports;
   foreach ($reports as $r) {
      if ($r['level'] === $level && str_contains($r['message'], $needle)) {
         return true;
      }
   }

   return false;
}

/**
 * @return null|array<mixed>
 */
function decodeJsonString (mixed $raw): null|array
{
   if (is_string($raw) === false) {
      return null;
   }
   $decoded = json_decode($raw, true);

   return is_array($decoded) ? $decoded : null;
}

$validPng = "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 64);
$validSha = hash('sha256', $validPng);
$validBytes = strlen($validPng);

/**
 * @param array<string,mixed> $overrides
 */
function makeManifest (string $slug, string $sha, int $bytes, array $overrides = []): string
{
   $base = [
      'schema' => 1,
      'slug' => $slug,
      'release' => 'v1.5.0-alpha.2',
      'template' => 'benchmark',
      'networks' => ['telegram', 'discord', 'x'],
      'alt' => 'Bootgly v1.5.0 static files benchmark card',
      'copy' => [
         'telegram' => 'In **Bootgly v1.5.0**: `static-tls` hit **400k req/s** (+76%).',
         'discord' => 'In **Bootgly v1.5.0**: `static-tls` hit **400k req/s** (+76%).',
         'x' => 'In Bootgly v1.5.0: static files hit 400k req/s (+76%). https://bootgly.com',
      ],
      'image' => [
         'path' => "/social/{$slug}.png",
         'url' => "https://bootgly.com/social/{$slug}.png",
         'sha256' => $sha,
         'bytes' => $bytes,
         'width' => 2160,
         'height' => 2160,
      ],
   ];
   $merged = array_replace_recursive($base, $overrides);
   if (array_key_exists('networks', $overrides)) {
      $merged['networks'] = $overrides['networks'];
   }
   if (array_key_exists('copy', $overrides)) {
      $merged['copy'] = $overrides['copy'];
   }

   return json_encode($merged, JSON_THROW_ON_ERROR);
}

$tmpDir = sys_get_temp_dir() . '/bootgly-announce-test-' . bin2hex(random_bytes(6));
mkdir($tmpDir, 0700, true);

try {
   // Create stub `gh` executable on a private PATH dir that records stdin secrets
   // (x.Network.php::save() intentionally passes a minimal env without extra vars)
   $ghLog = "{$tmpDir}/gh.log";
   $ghBin = "{$tmpDir}/gh";
   $ghScript = "#!/usr/bin/env sh\nval=\$(cat)\nprintf '%s | %s\\n' \"\$*\" \"\$val\" >> " . escapeshellarg($ghLog) . "\nexit 0\n";
   file_put_contents($ghBin, $ghScript);
   chmod($ghBin, 0700);
   $testPath = $tmpDir . ':' . (string) getenv('PATH');

   // 1. Mutual exclusion: HIGHLIGHT + TAG and HIGHLIGHT + POST
   resetCapture();
   [$code] = runWithEnv(['HIGHLIGHT' => 'demo', 'TAG' => 'v1.5.0', 'NETWORKS' => 'telegram', 'WAIT' => '0'], static fn (): int => run());
   check($code === 1 && hasReport('error', 'cannot be combined'), 'HIGHLIGHT + TAG refused');

   resetCapture();
   [$code] = runWithEnv(['HIGHLIGHT' => 'demo', 'POST' => 'blog-post', 'NETWORKS' => 'telegram', 'WAIT' => '0'], static fn (): int => run());
   check($code === 1 && hasReport('error', 'cannot be combined'), 'HIGHLIGHT + POST refused');

   // 2. Path traversal and invalid slug refusal
   resetCapture();
   [$code] = runWithEnv(['HIGHLIGHT' => '../etc/passwd', 'NETWORKS' => 'telegram', 'WAIT' => '0'], static fn (): int => run());
   check($code === 1 && hasReport('error', 'social highlight slug') && $requests === [], 'path traversal slug refused before any HTTP call');

   // 3. Public-text leak guard: slug, copy, alt, and credentials
   resetCapture();
   [$code] = runWithEnv(['HIGHLIGHT' => '2026-12-12-roadmap-task-50', 'NETWORKS' => 'telegram', 'WAIT' => '0'], static fn (): int => run());
   check($code === 1 && hasReport('error', 'public-text guard') && $requests === [], 'leaky slug blocked before HTTP');

   foreach (['Sources: internal ref', 'Fixed H-HSC-35', 'token ghp_1234567890123456789012345678901234'] as $badText) {
      resetCapture();
      $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes, $badText): array {
         if (str_ends_with($url, '.json')) {
            return [200, makeManifest('leak-case', $validSha, $validBytes, ['copy' => ['telegram' => $badText], 'networks' => ['telegram']]), ''];
         }
         return [200, $validPng, ''];
      };
      [$code] = runWithEnv(['HIGHLIGHT' => 'leak-case', 'NETWORKS' => 'telegram', 'DRY_RUN' => '1', 'WAIT' => '0'], static fn (): int => run());
      check($code === 1 && hasReport('error', 'public-text guard'), "leaky copy blocked ({$badText})");
   }

   // Leaky alt text with clean copy must also be blocked
   resetCapture();
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('leak-alt', $validSha, $validBytes, ['alt' => 'Fixed H-HSC-35', 'networks' => ['telegram']]), ''];
      }
      return [200, $validPng, ''];
   };
   [$code] = runWithEnv(['HIGHLIGHT' => 'leak-alt', 'NETWORKS' => 'telegram', 'DRY_RUN' => '1', 'WAIT' => '0'], static fn (): int => run());
   check($code === 1 && hasReport('error', 'alt text blocked by public-text guard'), 'leaky alt text blocked');

   // 4. PNG integrity checks (bad magic, byte mismatch, SHA-256 mismatch, retry recovery)
   resetCapture();
   $handler = static function (string $m, string $url) use ($validSha, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('bad-magic', $validSha, $validBytes), ''];
      }
      return [200, 'NOT_A_PNG' . str_repeat('x', $validBytes - 9), ''];
   };
   [$code] = runWithEnv(['HIGHLIGHT' => 'bad-magic', 'NETWORKS' => 'telegram', 'DRY_RUN' => '1', 'WAIT' => '0'], static fn (): int => run());
   check($code === 1 && hasReport('error', 'not a valid PNG'), 'bad PNG magic rejected');

   resetCapture();
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('bad-size', $validSha, $validBytes + 10), ''];
      }
      return [200, $validPng, ''];
   };
   [$code] = runWithEnv(['HIGHLIGHT' => 'bad-size', 'NETWORKS' => 'telegram', 'DRY_RUN' => '1', 'WAIT' => '0'], static fn (): int => run());
   check($code === 1 && hasReport('error', 'byte size mismatch'), 'PNG actualBytes !== expectedBytes rejected');

   resetCapture();
   $handler = static function (string $m, string $url) use ($validPng, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('bad-sha', str_repeat('a', 64), $validBytes), ''];
      }
      return [200, $validPng, ''];
   };
   [$code] = runWithEnv(['HIGHLIGHT' => 'bad-sha', 'NETWORKS' => 'telegram', 'DRY_RUN' => '1', 'WAIT' => '0'], static fn (): int => run());
   check($code === 1 && hasReport('error', 'SHA-256 mismatch'), 'PNG SHA-256 mismatch rejected');

   // Verify Cache-Control: no-cache and maxBytes on manifest & PNG requests
   check(
      count($requests) === 2
      && in_array('Cache-Control: no-cache', $requests[0]['headers'], true)
      && $requests[0]['maxBytes'] === 262_144
      && in_array('Cache-Control: no-cache', $requests[1]['headers'], true)
      && $requests[1]['maxBytes'] === 5_242_880,
      'manifest and PNG GET requests pass Cache-Control: no-cache and strict maxBytes caps'
   );

   // Retry loop recovery when CDN serves stale PNG on attempt 1 and synced PNG on attempt 2
   resetCapture();
   $pngAttempts = 0;
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes, &$pngAttempts): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('retry-png', $validSha, $validBytes, ['networks' => ['telegram']]), ''];
      }
      $pngAttempts++;
      if ($pngAttempts === 1) {
         return [200, "\x89PNG\r\n\x1a\n" . str_repeat("\x01", 64), ''];
      }
      return [200, $validPng, ''];
   };
   [$code] = runWithEnv(['HIGHLIGHT' => 'retry-png', 'NETWORKS' => 'telegram', 'DRY_RUN' => '1', 'WAIT' => '2'], static fn (): int => run());
   check($code === 0 && $pngAttempts === 2, 'PNG retry loop recovers from transient stale CDN digest');

   // 5. Subset-network skipping: manifest targets [telegram], run with NETWORKS=x -> zero X calls, zero gh calls
   resetCapture();
   @unlink($ghLog);
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('tg-only', $validSha, $validBytes, ['networks' => ['telegram'], 'copy' => ['telegram' => 'Hello Telegram']]), ''];
      }
      if (str_ends_with($url, '.png')) {
         return [200, $validPng, ''];
      }
      return [500, '{}', 'unexpected network request'];
   };
   [$code] = runWithEnv([
      'HIGHLIGHT' => 'tg-only',
      'NETWORKS' => 'x',
      'WAIT' => '0',
      'X_CLIENT_ID' => 'cid',
      'X_CLIENT_SECRET' => 'csec',
      'X_REFRESH_TOKEN' => 'old_tok',
      'GH_SECRETS_PAT' => 'pat',
      'PATH' => $testPath,
   ], static fn (): int => run());
   $xCalls = array_filter($requests, static fn (array $r): bool => str_contains($r['url'], 'api.x.com'));
   check($code === 0 && hasReport('notice', 'x: skipped') && $xCalls === [] && !file_exists($ghLog), 'subset-network skip spends zero X requests and zero gh secret writes');

   // 6. Telegram caption length parity (parsed visible text <= 1024 accepted, 1025 rejected) + live sendPhoto multipart check
   resetCapture();
   $richTg = trim(str_repeat("• `static-tls` & `static-h2` **fast** ", 25)); // 950 raw Markdown -> 1675 HTML -> 750 visible chars
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes, $richTg): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('tg-rich', $validSha, $validBytes, ['networks' => ['telegram'], 'copy' => ['telegram' => $richTg]]), ''];
      }
      if (str_ends_with($url, '.png')) {
         return [200, $validPng, ''];
      }
      if (str_contains($url, 'api.telegram.org')) {
         return [200, '{"ok":true}', ''];
      }
      return [500, '{}', 'unexpected'];
   };
   [$code] = runWithEnv([
      'HIGHLIGHT' => 'tg-rich',
      'NETWORKS' => 'telegram',
      'WAIT' => '0',
      'TELEGRAM_BOT_TOKEN' => '123456:ABCDEF_valid_bot_token',
      'TELEGRAM_CHAT' => '@bootgly',
   ], static fn (): int => run());
   $tgReq = $requests[2] ?? null;
   $tgCaption = is_array($tgReq['body'] ?? null) && is_string($tgReq['body']['caption'] ?? null) ? $tgReq['body']['caption'] : '';
   check(
      $code === 0
      && $tgReq !== null
      && str_ends_with($tgReq['url'], '/sendPhoto')
      && is_array($tgReq['body'])
      && ($tgReq['body']['chat_id'] ?? '') === '@bootgly'
      && ($tgReq['body']['parse_mode'] ?? '') === 'HTML'
      && str_contains($tgCaption, '<code>static-tls</code>')
      && ($tgReq['body']['photo'] ?? null) instanceof CURLFile,
      'Telegram accepts 950-char Markdown (1675 raw HTML, 750 visible) and sends sendPhoto multipart'
   );

   resetCapture();
   $overTg = str_repeat('a', 1025);
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes, $overTg): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('tg-over', $validSha, $validBytes, ['networks' => ['telegram'], 'copy' => ['telegram' => $overTg]]), ''];
      }
      return [200, $validPng, ''];
   };
   [$code] = runWithEnv(['HIGHLIGHT' => 'tg-over', 'NETWORKS' => 'telegram', 'DRY_RUN' => '1', 'WAIT' => '0'], static fn (): int => run());
   check($code === 1 && hasReport('error', 'more than the 1024'), 'Telegram rejects 1025 visible chars');

   // 7. Discord live multipart attachment with alt text description + allowed_mentions
   resetCapture();
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('dc-live', $validSha, $validBytes, ['networks' => ['discord']]), ''];
      }
      if (str_ends_with($url, '.png')) {
         return [200, $validPng, ''];
      }
      if (str_contains($url, 'discord.com/api/webhooks/')) {
         return [200, '{"id":"99999"}', ''];
      }
      return [500, '{}', 'unexpected'];
   };
   [$code] = runWithEnv([
      'HIGHLIGHT' => 'dc-live',
      'NETWORKS' => 'discord',
      'WAIT' => '0',
      'DISCORD_WEBHOOK_URL' => 'https://discord.com/api/webhooks/123456789/valid_webhook_token',
   ], static fn (): int => run());
   $dcReq = $requests[2] ?? null;
   $dcPayload = is_array($dcReq['body'] ?? null) ? decodeJsonString($dcReq['body']['payload_json'] ?? null) : null;
   $dcAllowed = is_array($dcPayload['allowed_mentions'] ?? null) ? ($dcPayload['allowed_mentions']['parse'] ?? null) : null;
   $dcAttach0 = is_array($dcPayload['attachments'] ?? null) && is_array($dcPayload['attachments'][0] ?? null) ? $dcPayload['attachments'][0] : null;
   check(
      $code === 0
      && $dcReq !== null
      && is_array($dcReq['body'])
      && ($dcReq['body']['files[0]'] ?? null) instanceof CURLFile
      && $dcAllowed === []
      && ($dcAttach0['description'] ?? null) === 'Bootgly v1.5.0 static files benchmark card',
      'Discord sends multipart payload_json (allowed_mentions + attachment alt description) and files[0] CURLFile'
   );

   // 8. X full highlight flow via run() -> $X->post()
   resetCapture();
   @unlink($ghLog);
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('x-live', $validSha, $validBytes, ['networks' => ['x']]), ''];
      }
      if (str_ends_with($url, '.png')) {
         return [200, $validPng, ''];
      }
      if ($url === 'https://api.x.com/2/oauth2/token') {
         return [200, '{"access_token":"acc_123","refresh_token":"rot_456"}', ''];
      }
      if ($url === 'https://api.x.com/2/media/upload/initialize') {
         return [200, '{"data":{"id":"190001234567890"}}', ''];
      }
      if ($url === 'https://api.x.com/2/media/upload/190001234567890/append') {
         return [204, '', ''];
      }
      if ($url === 'https://api.x.com/2/media/upload/190001234567890/finalize') {
         return [200, '{"data":{"id":"190001234567890"}}', ''];
      }
      if ($url === 'https://api.x.com/2/media/metadata') {
         return [200, '{"data":{"id":"190001234567890"}}', ''];
      }
      if ($url === 'https://api.x.com/2/tweets') {
         return [201, '{"data":{"id":"777777"}}', ''];
      }
      return [500, '{}', "unexpected URL {$url}"];
   };
   [$code] = runWithEnv([
      'HIGHLIGHT' => 'x-live',
      'NETWORKS' => 'x',
      'WAIT' => '0',
      'X_CLIENT_ID' => 'cid',
      'X_CLIENT_SECRET' => 'csec',
      'X_REFRESH_TOKEN' => 'old_tok',
      'X_ENVIRONMENT' => 'x',
      'GH_SECRETS_PAT' => 'pat',
      'PATH' => $testPath,
   ], static fn (): int => run());

   $byUrl = [];
   foreach ($requests as $r) {
      $byUrl[$r['url']] = $r;
   }
   $initJson = decodeJsonString($byUrl['https://api.x.com/2/media/upload/initialize']['body'] ?? null);
   $appendBody = $byUrl['https://api.x.com/2/media/upload/190001234567890/append']['body'] ?? null;
   $finalizeReq = $byUrl['https://api.x.com/2/media/upload/190001234567890/finalize'] ?? null;
   $metaJson = decodeJsonString($byUrl['https://api.x.com/2/media/metadata']['body'] ?? null);
   $metaInner = is_array($metaJson['metadata'] ?? null) && is_array($metaJson['metadata']['alt_text'] ?? null) ? $metaJson['metadata']['alt_text'] : null;
   $tweetJson = decodeJsonString($byUrl['https://api.x.com/2/tweets']['body'] ?? null);
   $tweetMedia = is_array($tweetJson['media'] ?? null) ? $tweetJson['media'] : null;
   $ghSaved = file_exists($ghLog) ? (string) file_get_contents($ghLog) : '';

   check($code === 0, 'X full highlight post succeeds');
   check(is_array($initJson) && ($initJson['media_type'] ?? '') === 'image/png' && ($initJson['total_bytes'] ?? 0) === $validBytes && ($initJson['media_category'] ?? '') === 'tweet_image', 'X initialize sends media_type/total_bytes/media_category');
   check(is_array($appendBody) && ($appendBody['segment_index'] ?? '') === '0' && ($appendBody['media'] ?? null) instanceof CURLFile, 'X append sends segment_index=0 and CURLFile');
   check($finalizeReq !== null && in_array('Content-Type:', $finalizeReq['headers'], true) && $finalizeReq['body'] === '', 'X finalize suppresses libcurl form Content-Type');
   check(is_array($metaJson) && ($metaJson['id'] ?? '') === '190001234567890' && ($metaInner['text'] ?? '') === 'Bootgly v1.5.0 static files benchmark card', 'X metadata sends alt_text');
   check(is_array($tweetMedia) && ($tweetMedia['media_ids'] ?? null) === ['190001234567890'], 'X /2/tweets wires media.media_ids');
   check(str_contains($ghSaved, 'old_tok') && str_contains($ghSaved, 'rot_456'), 'X pre-trade and rotated refresh tokens saved via gh');

   // 9. X negative paths: 403 media.write hint + saved===false, non-numeric mediaId, append/finalize failure, metadata non-fatal warning
   resetCapture();
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('x-403', $validSha, $validBytes, ['networks' => ['x']]), ''];
      }
      if (str_ends_with($url, '.png')) {
         return [200, $validPng, ''];
      }
      if ($url === 'https://api.x.com/2/oauth2/token') {
         return [200, '{"access_token":"acc_123"}', ''];
      }
      if ($url === 'https://api.x.com/2/media/upload/initialize') {
         return [403, '{"detail":"Missing media.write scope"}', ''];
      }
      return [500, '{}', 'unexpected'];
   };
   [$code] = runWithEnv([
      'HIGHLIGHT' => 'x-403',
      'NETWORKS' => 'x',
      'WAIT' => '0',
      'X_CLIENT_ID' => 'cid',
      'X_CLIENT_SECRET' => 'csec',
      'X_REFRESH_TOKEN' => 'old_tok',
      'GH_SECRETS_PAT' => 'pat',
      'PATH' => $testPath,
   ], static fn (): int => run());
   check($code === 1 && hasReport('error', 'media.write scope') && hasReport('error', 'rotated refresh token was not saved'), 'X 403 reports media.write hint AND saved===false warning');

   resetCapture();
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('x-badid', $validSha, $validBytes, ['networks' => ['x']]), ''];
      }
      if (str_ends_with($url, '.png')) {
         return [200, $validPng, ''];
      }
      if ($url === 'https://api.x.com/2/oauth2/token') {
         return [200, '{"access_token":"acc_123","refresh_token":"rot_2"}', ''];
      }
      if ($url === 'https://api.x.com/2/media/upload/initialize') {
         return [200, '{"data":{"id":"../evil"}}', ''];
      }
      return [500, '{}', 'should never reach append'];
   };
   [$code] = runWithEnv([
      'HIGHLIGHT' => 'x-badid',
      'NETWORKS' => 'x',
      'WAIT' => '0',
      'X_CLIENT_ID' => 'cid',
      'X_CLIENT_SECRET' => 'csec',
      'X_REFRESH_TOKEN' => 'old_tok',
      'GH_SECRETS_PAT' => 'pat',
      'PATH' => $testPath,
   ], static fn (): int => run());
   $appendCalled = array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/append'));
   check($code === 1 && $appendCalled === [], 'X rejects non-numeric mediaId before calling /append');

   // X metadata failure warns only and still posts /2/tweets
   resetCapture();
   $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes): array {
      if (str_ends_with($url, '.json')) {
         return [200, makeManifest('x-metawarn', $validSha, $validBytes, ['networks' => ['x']]), ''];
      }
      if (str_ends_with($url, '.png')) {
         return [200, $validPng, ''];
      }
      if ($url === 'https://api.x.com/2/oauth2/token') {
         return [200, '{"access_token":"acc_123","refresh_token":"rot_3"}', ''];
      }
      if ($url === 'https://api.x.com/2/media/upload/initialize') {
         return [200, '{"data":{"id":"190001234567891"}}', ''];
      }
      if ($url === 'https://api.x.com/2/media/upload/190001234567891/append') {
         return [204, '', ''];
      }
      if ($url === 'https://api.x.com/2/media/upload/190001234567891/finalize') {
         return [200, '{"data":{"id":"190001234567891"}}', ''];
      }
      if ($url === 'https://api.x.com/2/media/metadata') {
         return [500, '{"detail":"temporary error"}', ''];
      }
      if ($url === 'https://api.x.com/2/tweets') {
         return [201, '{"data":{"id":"777778"}}', ''];
      }
      return [500, '{}', 'unexpected'];
   };
   [$code] = runWithEnv([
      'HIGHLIGHT' => 'x-metawarn',
      'NETWORKS' => 'x',
      'WAIT' => '0',
      'X_CLIENT_ID' => 'cid',
      'X_CLIENT_SECRET' => 'csec',
      'X_REFRESH_TOKEN' => 'old_tok',
      'GH_SECRETS_PAT' => 'pat',
      'PATH' => $testPath,
   ], static fn (): int => run());
   check($code === 0 && hasReport('warning', 'media alt text metadata failed'), 'X metadata error warns without aborting tweet post');

   // X /append and /finalize HTTP 500 failure paths
   foreach (['append', 'finalize'] as $failStage) {
      resetCapture();
      $handler = static function (string $m, string $url) use ($validPng, $validSha, $validBytes, $failStage): array {
         if (str_ends_with($url, '.json')) {
            return [200, makeManifest("x-{$failStage}", $validSha, $validBytes, ['networks' => ['x']]), ''];
         }
         if (str_ends_with($url, '.png')) {
            return [200, $validPng, ''];
         }
         if ($url === 'https://api.x.com/2/oauth2/token') {
            return [200, '{"access_token":"acc_123","refresh_token":"rot_4"}', ''];
         }
         if ($url === 'https://api.x.com/2/media/upload/initialize') {
            return [200, '{"data":{"id":"190001234567892"}}', ''];
         }
         if (str_ends_with($url, '/append')) {
            return $failStage === 'append' ? [500, '{"detail":"append boom"}', ''] : [204, '', ''];
         }
         if (str_ends_with($url, '/finalize')) {
            return [500, '{"detail":"finalize boom"}', ''];
         }
         return [500, '{}', 'should not post tweet'];
      };
      [$code] = runWithEnv([
         'HIGHLIGHT' => "x-{$failStage}",
         'NETWORKS' => 'x',
         'WAIT' => '0',
         'X_CLIENT_ID' => 'cid',
         'X_CLIENT_SECRET' => 'csec',
         'X_REFRESH_TOKEN' => 'old_tok',
         'GH_SECRETS_PAT' => 'pat',
         'PATH' => $testPath,
      ], static fn (): int => run());
      $tweetPosted = array_filter($requests, static fn (array $r): bool => $r['url'] === 'https://api.x.com/2/tweets');
      check($code === 1 && $tweetPosted === [] && hasReport('error', "media upload {$failStage} failed"), "X {$failStage} failure aborts cleanly before /2/tweets");
   }

   // 10. Offline stable PATCH release dry-run regression check (zero live api.github.com call)
   resetCapture();
   $handler = static function (string $m, string $url): array {
      if ($url === 'https://api.github.com/repos/bootgly/bootgly/releases/tags/v1.4.18') {
         return [200, json_encode([
            'draft' => false,
            'prerelease' => false,
            'html_url' => 'https://github.com/bootgly/bootgly/releases/tag/v1.4.18',
            'body' => "> Focus: **Hardened HTTP/2 parser**\r\n\r\n## Changes\r\n- **Fixed header frame limit**.\r\n",
         ], JSON_THROW_ON_ERROR), ''];
      }
      return [500, '{}', "unexpected {$url}"];
   };
   [$code, $out] = runWithEnv([
      'TAG' => 'v1.4.18',
      'NETWORKS' => 'telegram,discord,x',
      'DRY_RUN' => '1',
      'WAIT' => '0',
   ], static fn (): int => run());
   check(
      $code === 0
      && str_contains($out, '::group::telegram (dry run)')
      && str_contains($out, '::group::discord (dry run)')
      && str_contains($out, '::group::x (dry run)')
      && str_contains($out, 'Hardened HTTP/2 parser'),
      'offline PATCH release dry-run regression passes for all 3 networks'
   );

   // 11. Real request() HTTPS-only protocol check, $maxBytes streaming cap, and premature-EOF fail-closed check
   $probeCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
      'require ' . var_export(__DIR__ . '/announce.php', true) . ';'
      . '[$st, $b, $err] = request("GET", "http://127.0.0.1:1/nope", [], null, 1024);'
      . 'echo json_encode([$st, $err]);'
   );
   $probeOut = shell_exec($probeCmd);
   $probe = is_string($probeOut) ? json_decode($probeOut, true) : null;
   $probeErr = is_array($probe) && is_string($probe[1] ?? null) ? strtolower($probe[1]) : '';
   check(is_array($probe) && ($probe[0] ?? -1) === 0 && str_contains($probeErr, 'protocol'), 'real request() enforces CURLPROTO_HTTPS');

   // Ephemeral loopback TLS server testing real CURLOPT_WRITEFUNCTION cap and partial-read abort
   $certFile = "{$tmpDir}/tls.pem";
   $keyFile = "{$tmpDir}/tls.key";
   $tlsGenCmd = sprintf(
      'openssl req -x509 -newkey rsa:2048 -nodes -keyout %s -out %s -days 1 -subj /CN=127.0.0.1 -addext %s 2>/dev/null',
      escapeshellarg($keyFile),
      escapeshellarg($certFile),
      escapeshellarg('subjectAltName=IP:127.0.0.1')
   );
   exec($tlsGenCmd, $tlsGenOut, $tlsGenCode);
   check($tlsGenCode === 0 && file_exists($certFile), 'generated ephemeral loopback TLS cert for real request() test');

   if ($tlsGenCode === 0 && file_exists($certFile)) {
      $srvScript = <<<'PHP'
<?php
$ctx = stream_context_create(['ssl' => [
   'local_cert' => $argv[1],
   'local_pk' => $argv[2],
   'allow_self_signed' => true,
   'verify_peer' => false,
]]);
$srv = stream_socket_server('tls://127.0.0.1:0', $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if ($srv === false) { exit(1); }
echo stream_socket_get_name($srv, false) . "\n";
fflush(STDOUT);
for ($i = 0; $i < 3; $i++) {
   $c = @stream_socket_accept($srv, 5);
   if ($c === false) { break; }
   $req = fread($c, 4096);
   if (is_string($req) && str_contains($req, 'GET /ok ')) {
      $body = str_repeat('A', 64);
      fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 64\r\nConnection: close\r\n\r\n{$body}");
   } elseif (is_string($req) && str_contains($req, 'GET /big ')) {
      $body = str_repeat('B', 200);
      fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 200\r\nConnection: close\r\n\r\n{$body}");
   } else {
      // Mid-stream premature EOF after HTTP 200 headers + partial Markdown body
      fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 5000\r\nConnection: close\r\n\r\n# Bootgly v1.5.0\n\n> Truncated");
   }
   fclose($c);
}
fclose($srv);
PHP;
      $srvFile = "{$tmpDir}/tls-server.php";
      file_put_contents($srvFile, $srvScript);
      $srvProc = proc_open(
         [PHP_BINARY, $srvFile, $certFile, $keyFile],
         [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
         $srvPipes
      );
      if (is_resource($srvProc)) {
         fclose($srvPipes[0]);
         $addr = trim((string) fgets($srvPipes[1]));
         $clientCmd = escapeshellarg(PHP_BINARY)
            . ' -d ' . escapeshellarg("curl.cainfo={$certFile}")
            . ' -r ' . escapeshellarg(
               'require ' . var_export(__DIR__ . '/announce.php', true) . ';'
               . '$a = request("GET", "https://' . $addr . '/ok", [], null, 100);'
               . '$b = request("GET", "https://' . $addr . '/big", [], null, 100);'
               . '$c = request("GET", "https://' . $addr . '/partial", [], null, 262144);'
               . 'echo json_encode([$a, $b, $c]);'
            );
         $clientOut = shell_exec($clientCmd);
         fclose($srvPipes[1]);
         fclose($srvPipes[2]);
         proc_close($srvProc);

         $res = is_string($clientOut) ? json_decode($clientOut, true) : null;
         $rOk = is_array($res) && is_array($res[0] ?? null) ? $res[0] : [];
         $rBig = is_array($res) && is_array($res[1] ?? null) ? $res[1] : [];
         $rPartial = is_array($res) && is_array($res[2] ?? null) ? $res[2] : [];

         check(($rOk[0] ?? 0) === 200 && ($rOk[1] ?? '') === str_repeat('A', 64) && ($rOk[2] ?? 'x') === '', 'real request() returns full body when within $maxBytes');
         check(($rBig[0] ?? -1) === 0 && ($rBig[1] ?? 'x') === '' && str_contains(is_string($rBig[2] ?? null) ? $rBig[2] : '', 'exceeded 100 byte limit'), 'real request() aborts via CURLOPT_WRITEFUNCTION when body exceeds $maxBytes');
         check(($rPartial[0] ?? -1) === 0 && ($rPartial[1] ?? 'x') === '' && is_string($rPartial[2] ?? null) && $rPartial[2] !== '', 'real request() fails closed ([0, "", err]) on mid-stream premature EOF under $maxBytes > 0');
      }
      else {
         check(false, 'failed to spawn ephemeral loopback TLS test server');
      }
   }
}
finally {
   foreach (glob("{$tmpDir}/*") ?: [] as $f) {
      @unlink($f);
   }
   @rmdir($tmpDir);
}

if (failedCount() > 0) {
   fwrite(STDERR, "\nANNOUNCE TEST SUITE FAILED: " . failedCount() . ' failed, ' . passedCount() . " passed.\n");
   exit(1);
}

echo 'ALL ANNOUNCE TESTS PASSED (' . passedCount() . " checks, 0 failures)!\n";
