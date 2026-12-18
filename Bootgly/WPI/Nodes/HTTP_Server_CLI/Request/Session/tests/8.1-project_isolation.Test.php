<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache as CacheResource;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication\Session as AuthSession;


/**
 * Default `File` and `Cache` session handlers isolate storage directories,
 * HMAC/encryption secrets, contexts, key prefixes, and derived SysV segment
 * keys per mounted project.
 */
return new Test(
   description: 'File and Cache session handlers isolate storage, secrets, contexts and SysV keys per project',
   skip: function_exists('openssl_encrypt') === false,

   test: function () {
      $suffix = bin2hex(random_bytes(8));
      $projectA = "Alpha~Session_{$suffix}";
      $projectB = "Beta~Session_{$suffix}";
      $projectC = "Gamma~Session_{$suffix}";
      $projectD = "Delta~Session_{$suffix}";

      $Cleanup = null;
      $Cleanup = static function (string $path) use (&$Cleanup): void {
         if ($path === '') {
            return;
         }
         if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
         }
         if (is_dir($path) === false) {
            return;
         }
         @chmod($path, 0700);
         foreach (@scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            $Cleanup($path . DIRECTORY_SEPARATOR . $entry);
         }
         @rmdir($path);
      };
      $Mode = static function (string $path): null|int {
         $state = @lstat($path);

         return is_array($state) ? ((int) $state['mode'] & 0777) : null;
      };

      $FileReflection = new ReflectionClass(File::class);
      $PathProperty = $FileReflection->getProperty('path');
      $SecretProperty = $FileReflection->getProperty('secret');
      $SecretPathProperty = $FileReflection->getProperty('secretPath');
      $ScopedPathProperty = $FileReflection->getProperty('scopedPath');
      $InitializedProperty = $FileReflection->getProperty('initialized');
      $previousPath = (string) $PathProperty->getValue();
      $previousSecret = (string) $SecretProperty->getValue();
      $previousSecretPath = (string) $SecretPathProperty->getValue();
      $previousScopedPath = (string) $ScopedPathProperty->getValue();
      $previousInitialized = $InitializedProperty->getValue();
      $PreviousHandler = Handler::$instance;

      $SharedDriverA = null;
      $SharedDriverB = null;
      $SharedDriverC = null;
      $SharedDriverD = null;

      try {
         // # 1. File handler: distinct per-project directories, secrets and isolation
         Context::bind($projectA);
         $dirA = Context::locate('sessions');
         $FileA = new File();
         $sessionID = bin2hex(random_bytes(16));
         $payloadA = serialize(['project' => 'A', 'user' => 101]);
         $writtenA = $FileA->write($sessionID, $payloadA);
         $readA = $FileA->read($sessionID);

         Context::bind($projectB);
         $dirB = Context::locate('sessions');
         $FileB = new File();
         $readAByB = $FileB->read($sessionID);
         $otherID = bin2hex(random_bytes(16));
         $payloadB = serialize(['project' => 'B', 'user' => 202]);
         $writtenB = $FileB->write($otherID, $payloadB);

         // @ Verify FileA remains pinned to Project A after switching to B, AND
         //   that a subsequent default `new File()` while bound to B still lands
         //   in Project B even after `$FileA->read()` ran `activate()`.
         $readAAfterSwitch = $FileA->read($sessionID);
         $FileB2 = new File();
         $readB2 = $FileB2->read($otherID);
         $readAByB2 = $FileB2->read($sessionID);

         $secretA = (string) @file_get_contents("{$dirA}/.secret");
         $secretB = (string) @file_get_contents("{$dirB}/.secret");

         // @ Even copying Project A's raw session file into Project B's
         //   directory must fail HMAC authentication because secrets differ.
         $copiedID = bin2hex(random_bytes(16));
         $FileA->write($copiedID, $payloadA);
         @copy("{$dirA}/session_{$copiedID}", "{$dirB}/session_{$copiedID}");
         @chmod("{$dirB}/session_{$copiedID}", 0600);
         $forgedReadB = $FileB->read($copiedID);

         // @ End-to-end Session object rejects Project A's cookie ID in Project B
         Handler::$instance = $FileB;
         $SessionB = new Session($sessionID);
         $sessionBLoaded = $SessionB->loaded;

         yield assert(
            assertion: $writtenA === true
               && $readA === $payloadA
               && $writtenB === true
               && $dirA !== $dirB
               && str_ends_with($dirA, "projects/{$projectA}/sessions")
               && str_ends_with($dirB, "projects/{$projectB}/sessions")
               && $Mode($dirA) === 0700
               && $Mode($dirB) === 0700
               && $Mode("{$dirA}/.secret") === 0600
               && $Mode("{$dirB}/.secret") === 0600
               && $secretA !== ''
               && $secretB !== ''
               && $secretA !== $secretB
               && $readAByB === false
               && $readAAfterSwitch === $payloadA
               && $readB2 === $payloadB
               && $readAByB2 === false
               && $forgedReadB === false
               && $sessionBLoaded === false,
            description: 'File handler isolates directories, .secret keys and sessions across projects even after context switches'
         );

         // # 2. Cache handler (default file backend): distinct directories, keys,
         //   contexts, prefixes, and cross-project rejection
         Context::bind($projectA);
         $CacheA = new Cache();
         $cacheID = bin2hex(random_bytes(16));
         $cachePayloadA = serialize(['project' => 'A', 'handler' => 'cache']);
         $cacheWrittenA = $CacheA->write($cacheID, $cachePayloadA);
         $cacheReadA = $CacheA->read($cacheID);

         Context::bind($projectB);
         $CacheB = new Cache();
         $cacheReadAByB = $CacheB->read($cacheID);
         $cacheReadAAfterSwitch = $CacheA->read($cacheID);

         $ReflectA = new ReflectionObject($CacheA);
         $ReflectB = new ReflectionObject($CacheB);
         /** @var CacheResource $StoreA */
         $StoreA = $ReflectA->getProperty('Cache')->getValue($CacheA);
         /** @var CacheResource $StoreB */
         $StoreB = $ReflectB->getProperty('Cache')->getValue($CacheB);
         $contextA = (string) $ReflectA->getProperty('context')->getValue($CacheA);
         $contextB = (string) $ReflectB->getProperty('context')->getValue($CacheB);
         $keyA = (string) @file_get_contents("{$dirA}/.cache.key");
         $keyB = (string) @file_get_contents("{$dirB}/.cache.key");

         yield assert(
            assertion: $cacheWrittenA === true
               && $cacheReadA === $cachePayloadA
               && $cacheReadAByB === false
               && $cacheReadAAfterSwitch === $cachePayloadA
               && $StoreA->Config->path === "{$dirA}/cache"
               && $StoreB->Config->path === "{$dirB}/cache"
               && $Mode("{$dirA}/cache") === 0700
               && $Mode("{$dirB}/cache") === 0700
               && $Mode("{$dirA}/.cache.key") === 0600
               && $Mode("{$dirB}/.cache.key") === 0600
               && $keyA !== ''
               && $keyB !== ''
               && $keyA !== $keyB
               && $contextA !== ''
               && $contextB !== ''
               && $contextA !== $contextB
               && $StoreA->Config->prefix === "session:{$contextA}:"
               && $StoreB->Config->prefix === "session:{$contextB}:"
               && $StoreA->Config->prefix !== $StoreB->Config->prefix,
            description: 'Cache handler (default file) isolates directories, .cache.key files, contexts and prefixes per project'
         );

         // # 3. Cache handler with explicit shared secret on fresh project trees
         //   (proves Cache::store() creates projects/<scope>/sessions recursively
         //   and AAD context still separates identical secrets on a shared store)
         $sharedSecret = str_repeat('s', 32);
         Context::bind($projectC);
         $dirC = Context::locate('sessions');
         $CacheC = new Cache(['secret' => $sharedSecret]);
         $freshID = bin2hex(random_bytes(16));
         $freshPayload = serialize(['project' => 'C']);
         $freshRoundtrip = $CacheC->write($freshID, $freshPayload)
            && $CacheC->read($freshID) === $freshPayload;

         Context::bind($projectD);
         $dirD = Context::locate('sessions');
         $CacheD = new Cache(['secret' => $sharedSecret]);
         $freshCrossRead = $CacheD->read($freshID);

         $ReflectC = new ReflectionObject($CacheC);
         $ReflectD = new ReflectionObject($CacheD);
         $contextC = (string) $ReflectC->getProperty('context')->getValue($CacheC);
         $contextD = (string) $ReflectD->getProperty('context')->getValue($CacheD);

         // @ Same backing Memory store + same explicit prefix + same explicit
         //   secret: AAD context derived from Context::identify() still rejects!
         $SharedMemory = new CacheResource([
            'driver' => 'memory',
            'prefix' => 'shared-session:',
         ]);
         Context::bind($projectC);
         $MemC = new Cache($SharedMemory);
         $memID = bin2hex(random_bytes(16));
         $memPayload = serialize(['shared-backend' => 'C']);
         $memWritten = $MemC->write($memID, $memPayload);

         // Also test array config with identical secret + identical Memory store
         $ExplicitA = new Cache([
            'driver' => 'memory',
            'prefix' => 'same:',
            'secret' => $sharedSecret,
         ]);
         $ExplicitAReflect = new ReflectionObject($ExplicitA);
         /** @var CacheResource $ExplicitAStore */
         $ExplicitAStore = $ExplicitAReflect->getProperty('Cache')->getValue($ExplicitA);
         $ExplicitA->write($memID, $memPayload);
         $rawRecord = $ExplicitAStore->fetch($memID);

         Context::bind($projectD);
         $MemD = new Cache($SharedMemory);
         $memCrossRead = $MemD->read($memID);

         $ExplicitB = new Cache([
            'driver' => 'memory',
            'prefix' => 'same:',
            'secret' => $sharedSecret,
         ]);
         $ExplicitBReflect = new ReflectionObject($ExplicitB);
         /** @var CacheResource $ExplicitBStore */
         $ExplicitBStore = $ExplicitBReflect->getProperty('Cache')->getValue($ExplicitB);
         $ExplicitBStore->store($memID, $rawRecord, 60);
         $sameSecretCrossRead = $ExplicitB->read($memID);

         yield assert(
            assertion: $freshRoundtrip === true
               && $freshCrossRead === false
               && is_dir("{$dirC}/cache")
               && is_dir("{$dirD}/cache")
               && $contextC !== $contextD
               && $memWritten === true
               && $memCrossRead === false
               && $rawRecord !== null
               && $sameSecretCrossRead === false,
            description: 'Cache handler creates fresh project stores recursively and separates AAD contexts even with an identical secret'
         );

         // # 4. Cache handler with `shared` SysV driver derives distinct segments
         //   per project (both with default keys and with identical explicit secret)
         if (extension_loaded('sysvshm') && extension_loaded('sysvsem')) {
            Context::bind($projectA);
            $SharedA = new Cache(['driver' => 'shared', 'size' => 262_144]);
            $SharedAReflect = new ReflectionObject($SharedA);
            /** @var CacheResource $SharedACache */
            $SharedACache = $SharedAReflect->getProperty('Cache')->getValue($SharedA);
            $SharedDriverA = $SharedACache->Driver;
            $sharedID = bin2hex(random_bytes(16));
            $sharedPayload = serialize(['shared' => 'A']);
            $sharedWritten = $SharedA->write($sharedID, $sharedPayload);

            Context::bind($projectB);
            $SharedB = new Cache(['driver' => 'shared', 'size' => 262_144]);
            $SharedBReflect = new ReflectionObject($SharedB);
            /** @var CacheResource $SharedBCache */
            $SharedBCache = $SharedBReflect->getProperty('Cache')->getValue($SharedB);
            $SharedDriverB = $SharedBCache->Driver;
            $sharedCrossRead = $SharedB->read($sharedID);

            Context::bind($projectC);
            $SharedC = new Cache(['driver' => 'shared', 'size' => 262_144, 'secret' => $sharedSecret]);
            $SharedCReflect = new ReflectionObject($SharedC);
            /** @var CacheResource $SharedCCache */
            $SharedCCache = $SharedCReflect->getProperty('Cache')->getValue($SharedC);
            $SharedDriverC = $SharedCCache->Driver;

            Context::bind($projectD);
            $SharedD = new Cache(['driver' => 'shared', 'size' => 262_144, 'secret' => $sharedSecret]);
            $SharedDReflect = new ReflectionObject($SharedD);
            /** @var CacheResource $SharedDCache */
            $SharedDCache = $SharedDReflect->getProperty('Cache')->getValue($SharedD);
            $SharedDriverD = $SharedDCache->Driver;

            yield assert(
               assertion: $sharedWritten === true
                  && $sharedCrossRead === false
                  && $SharedACache->Config->segment > 0
                  && $SharedBCache->Config->segment > 0
                  && $SharedACache->Config->segment !== $SharedBCache->Config->segment
                  && $SharedCCache->Config->segment > 0
                  && $SharedDCache->Config->segment > 0
                  && $SharedCCache->Config->segment !== $SharedDCache->Config->segment
                  && str_starts_with($SharedACache->Config->prefix, 'session:')
                  && $SharedACache->Config->prefix !== $SharedBCache->Config->prefix,
               description: 'Cache handler (shared driver) derives distinct SysV segment keys and prefixes per project'
            );
         }

         // # 5. Fresh kits (existing or missing `storage/`): File, Cache (default key)
         //   and Cache (explicit secret via store()) create `storage/` and `storage/projects`
         //   as 0755 (never 0700), and fail closed on symlinked `storage/projects`
         if (function_exists('shell_exec')) {
            $freshBase = (string) realpath(Temporaries::reserve('session-fresh-kit'));
            $probeFresh = static function (string $sub, string $snippet, bool $createRoot = true) use ($freshBase): array {
               $dir = $createRoot ? "{$freshBase}/{$sub}" : "{$freshBase}/{$sub}/storage";
               if ($createRoot) {
                  mkdir($dir, 0700, true);
               }
               $script = 'define("BOOTGLY_STORAGE_DIR", rtrim($argv[2], "/") . "/");'
                  . ' require rtrim($argv[1], "/") . "/autoboot.php";'
                  . ' Bootgly\ABI\Context::bind("FreshSess");'
                  . " {$snippet}"
                  . ' $r = @lstat(rtrim(BOOTGLY_STORAGE_DIR, "/"));'
                  . ' $p = @lstat(rtrim(BOOTGLY_STORAGE_DIR, "/") . "/projects");'
                  . ' $s = @lstat(rtrim(BOOTGLY_STORAGE_DIR, "/") . "/projects/FreshSess/sessions");'
                  . ' echo json_encode(["storage" => is_array($r) ? ((int) $r["mode"] & 07777) : -1, "projects" => is_array($p) ? ((int) $p["mode"] & 07777) : -1, "sessions" => is_array($s) ? ((int) $s["mode"] & 07777) : -1]);';
               $out = trim((string) shell_exec(
                  escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
                  . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
                  . ' ' . escapeshellarg($dir)
                  . ' 2>&1'
               ));
               $decoded = json_decode($out, true);

               return is_array($decoded) ? $decoded : ['raw' => $out];
            };
            $probeSymlink = static function (string $sub, string $snippet) use ($freshBase): array {
               $root = "{$freshBase}/sym-{$sub}";
               $storageDir = "{$root}/storage";
               $outsideDir = "{$root}/outside";
               mkdir($storageDir, 0755, true);
               mkdir($outsideDir, 0700, true);
               symlink($outsideDir, "{$storageDir}/projects");

               $script = 'define("BOOTGLY_STORAGE_DIR", rtrim($argv[2], "/") . "/");'
                  . ' require rtrim($argv[1], "/") . "/autoboot.php";'
                  . ' Bootgly\ABI\Context::bind("SymSess");'
                  . ' $err = "";'
                  . " try { {$snippet} }"
                  . ' catch (RuntimeException $E) { $err = $E->getMessage(); }'
                  . ' echo json_encode(["error" => $err]);';

               $outMissing = trim((string) shell_exec(
                  escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
                  . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
                  . ' ' . escapeshellarg($storageDir)
                  . ' 2>&1'
               ));
               $missingDecoded = json_decode($outMissing, true);
               $outsideMissingEntries = array_values(array_diff((array) @scandir($outsideDir), ['.', '..']));

               // Pre-create target directories behind the symlinked storage/projects
               $outsideSessions = "{$outsideDir}/SymSess/sessions";
               $outsideCache = "{$outsideSessions}/cache";
               mkdir($outsideCache, 0700, true);
               $outExisting = trim((string) shell_exec(
                  escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
                  . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
                  . ' ' . escapeshellarg($storageDir)
                  . ' 2>&1'
               ));
               $existingDecoded = json_decode($outExisting, true);
               $sessionsEntries = array_values(array_diff((array) @scandir($outsideSessions), ['.', '..']));
               $cacheEntries = array_values(array_diff((array) @scandir($outsideCache), ['.', '..']));

               return [
                  'missingError' => is_array($missingDecoded) ? (string) ($missingDecoded['error'] ?? '') : $outMissing,
                  'outsideMissingEntries' => $outsideMissingEntries,
                  'existingError' => is_array($existingDecoded) ? (string) ($existingDecoded['error'] ?? '') : $outExisting,
                  'sessionsEntries' => $sessionsEntries,
                  'cacheEntries' => $cacheEntries,
               ];
            };
            try {
               $freshFile = $probeFresh('file', 'new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File();');
               $freshCacheKey = $probeFresh('cache-key', 'new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache();');
               $freshCacheStore = $probeFresh('cache-store', 'new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache(["secret" => str_repeat("s", 32)]);');
               yield assert(
                  assertion: ($freshFile['projects'] ?? null) === 0755
                     && ($freshFile['sessions'] ?? null) === 0700
                     && ($freshCacheKey['projects'] ?? null) === 0755
                     && ($freshCacheKey['sessions'] ?? null) === 0700
                     && ($freshCacheStore['projects'] ?? null) === 0755
                     && ($freshCacheStore['sessions'] ?? null) === 0700,
                  description: 'first creation by File and Cache session handlers on a fresh kit leaves storage/projects as 0755 (never 0700) and sessions as 0700 (' . var_export([$freshFile, $freshCacheKey, $freshCacheStore], true) . ')'
               );

               // # 5b. Fresh kit with missing `storage/` creates storage/ (0755) and storage/projects/ (0755)
               $missingFile = $probeFresh('missing-file', 'new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File();', false);
               $missingCacheKey = $probeFresh('missing-cache-key', 'new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache();', false);
               $missingCacheStore = $probeFresh('missing-cache-store', 'new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache(["secret" => str_repeat("s", 32)]);', false);
               yield assert(
                  assertion: ($missingFile['storage'] ?? null) === 0755
                     && ($missingFile['projects'] ?? null) === 0755
                     && ($missingFile['sessions'] ?? null) === 0700
                     && ($missingCacheKey['storage'] ?? null) === 0755
                     && ($missingCacheKey['projects'] ?? null) === 0755
                     && ($missingCacheKey['sessions'] ?? null) === 0700
                     && ($missingCacheStore['storage'] ?? null) === 0755
                     && ($missingCacheStore['projects'] ?? null) === 0755
                     && ($missingCacheStore['sessions'] ?? null) === 0700,
                  description: 'File and Cache session handlers on a fresh kit with missing storage/ create storage/ (0755), storage/projects/ (0755) and sessions (0700) (' . var_export([$missingFile, $missingCacheKey, $missingCacheStore], true) . ')'
               );

               // # 5c. Symlinked `storage/projects` fails closed for File, Cache (default key), and Cache (explicit secret)
               $symFile = $probeSymlink('file', '$H = new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File(); $H->write(str_repeat("a", 32), "x");');
               $symCacheKey = $probeSymlink('cache-key', '$H = new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache(); $H->write(str_repeat("a", 32), "x");');
               $symCacheStore = $probeSymlink('cache-store', '$H = new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache(["secret" => str_repeat("s", 32)]); $H->write(str_repeat("a", 32), "x");');

               $symOk = static fn (array $r): bool => $r['missingError'] !== ''
                  && $r['outsideMissingEntries'] === []
                  && $r['existingError'] !== ''
                  && $r['sessionsEntries'] === ['cache']
                  && $r['cacheEntries'] === [];

               yield assert(
                  assertion: $symOk($symFile) && $symOk($symCacheKey) && $symOk($symCacheStore),
                  description: 'File and Cache session handlers (default and explicit secret) fail closed on symlinked storage/projects without creating files outside (' . var_export([$symFile, $symCacheKey, $symCacheStore], true) . ')'
               );
            }
            finally {
               $Cleanup($freshBase);
            }
         }
         // # 6. Cookie name isolation via Session::resolve(), Context::$root, Request, emit(), regenerate() and Authentication\Session
         $previousName = Session::$name;
         $previousSecure = Session::$secure;
         $tempRoot = (string) Temporaries::reserve('session-root-resolve');
         try {
            Session::$name = 'PHPSID';
            Context::reset();
            $unmountedName = Session::resolve();

            Context::bind($projectA);
            $expectedNameA = 'PHPSID_' . substr(hash('sha256', Context::identify()), 0, 8);
            $resolvedNameA = Session::resolve();

            Context::bind($projectB);
            $expectedNameB = 'PHPSID_' . substr(hash('sha256', Context::identify()), 0, 8);
            $resolvedNameB = Session::resolve();

            Context::bind($projectA, $tempRoot);
            $rootedIdentify = Context::identify();
            $expectedRooted = 'PHPSID_' . substr(hash('sha256', $rootedIdentify), 0, 8);
            $resolvedRooted = Session::resolve();

            Session::$name = 'CUSTOM_SID';
            $customNameB = Session::resolve();
            Session::$name = 'PHPSID';

            // @ Run emit()/regenerate()/detect() cookie assertions in an isolated child process
            //   when shell_exec is available so typed non-nullable HTTP_Server_CLI::$Response
            //   (which PHP cannot unset) never leaks into this runner process.
            $cookieData = null;
            $cookieRaw = '';
            $cookieChecked = false;
            if (function_exists('shell_exec')) {
               $cookieChecked = true;
               $cookieStorage = "{$tempRoot}/storage";
               mkdir($cookieStorage, 0700, true);
               $cookieScript = <<<'PHP'
$root = rtrim($argv[1], '/');
$storageDir = rtrim($argv[2], '/') . '/';
$projectA = $argv[3];
$projectB = $argv[4];
define('BOOTGLY_STORAGE_DIR', $storageDir);
require "{$root}/autoboot.php";

use Bootgly\ABI\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication\Session as AuthSession;

$ResponseProp = new ReflectionProperty(HTTP_Server_CLI::class, 'Response');

Context::bind($projectB);
$resolvedNameB = Session::resolve();

Context::bind($projectA);
$resolvedNameA = Session::resolve();
$CookieHandler = new File();
Handler::$instance = $CookieHandler;
$cookieSessionID = bin2hex(random_bytes(16));
$CookieHandler->write($cookieSessionID, serialize(['identity' => 'alice']));

$buildRequest = static function (string $cookieHeader): Request {
   $Request = new Request();
   $Request->Header->append('Cookie', $cookieHeader);

   return $Request;
};
$ResponseA = new Response();
$ResponseProp->setValue(null, $ResponseA);

$MatchedRequest = $buildRequest("{$resolvedNameA}={$cookieSessionID}");
$MatchedSession = $MatchedRequest->Session;
$matchedLoaded = $MatchedSession instanceof Session
   && $MatchedSession->loaded === true
   && $MatchedSession->id === $cookieSessionID
   && $MatchedSession->get('identity') === 'alice';

$MatchedSession?->set('touch', 1);
$emittedCookies = $ResponseA->Header->Cookies->cookies;

$MatchedSession?->regenerate();
$regeneratedCookies = $ResponseA->Header->Cookies->cookies;

$BareRequest = $buildRequest("PHPSID={$cookieSessionID}");
$BareSession = $BareRequest->Session;
$bareRejected = $BareSession instanceof Session && $BareSession->loaded === false;

$SiblingRequest = $buildRequest("{$resolvedNameB}={$cookieSessionID}");
$SiblingSession = $SiblingRequest->Session;
$siblingRejected = $SiblingSession instanceof Session && $SiblingSession->loaded === false;

$AuthGuard = new AuthSession();
$detectMatched = $AuthGuard->detect($buildRequest("{$resolvedNameA}={$cookieSessionID}"));
$detectBare = $AuthGuard->detect($buildRequest("PHPSID={$cookieSessionID}"));
$detectSibling = $AuthGuard->detect($buildRequest("{$resolvedNameB}={$cookieSessionID}"));

// @ Custom name override flows consistently through emit(), regenerate() and detect()
Session::$name = 'CUSTOM_SID';
$ResponseCustom = new Response();
$ResponseProp->setValue(null, $ResponseCustom);
$CustomSession = new Session(bin2hex(random_bytes(16)));
$CustomSession->set('k', 'v');
$CustomSession->regenerate();
$customCookies = $ResponseCustom->Header->Cookies->cookies;
$detectCustom = $AuthGuard->detect($buildRequest("CUSTOM_SID={$cookieSessionID}"));
$detectResolvedUnderCustom = $AuthGuard->detect($buildRequest("{$resolvedNameA}={$cookieSessionID}"));

echo json_encode([
   'distinctNames' => $resolvedNameA !== $resolvedNameB,
   'matchedLoaded' => $matchedLoaded,
   'bareRejected' => $bareRejected,
   'siblingRejected' => $siblingRejected,
   'emitOk' => isset($emittedCookies[0]) && str_starts_with($emittedCookies[0], "{$resolvedNameA}="),
   'regenOk' => isset($regeneratedCookies[1]) && str_starts_with($regeneratedCookies[1], "{$resolvedNameA}="),
   'detectMatched' => $detectMatched,
   'detectBare' => $detectBare,
   'detectSibling' => $detectSibling,
   'customOk' => isset($customCookies[0], $customCookies[1])
      && str_starts_with($customCookies[0], 'CUSTOM_SID=')
      && str_starts_with($customCookies[1], 'CUSTOM_SID='),
   'detectCustom' => $detectCustom,
   'detectResolvedUnderCustom' => $detectResolvedUnderCustom,
]);
PHP;
               $cookieRaw = trim((string) shell_exec(
                  escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($cookieScript)
                  . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
                  . ' ' . escapeshellarg($cookieStorage)
                  . ' ' . escapeshellarg($projectA)
                  . ' ' . escapeshellarg($projectB)
                  . ' 2>&1'
               ));
               $decoded = json_decode($cookieRaw, true);
               $cookieData = is_array($decoded) ? $decoded : null;
            }

            yield assert(
               assertion: $unmountedName === 'PHPSID'
                  && $resolvedNameA === $expectedNameA
                  && $resolvedNameB === $expectedNameB
                  && $resolvedNameA !== $resolvedNameB
                  && $rootedIdentify === rtrim($tempRoot, '/') . "\0{$projectA}"
                  && $resolvedRooted === $expectedRooted
                  && $resolvedRooted !== $resolvedNameA
                  && $customNameB === 'CUSTOM_SID',
               description: 'Session::resolve() isolates cookie names per project and per Context::$root via Context::identify() while preserving explicit overrides'
            );

            if ($cookieChecked === false) {
               yield (new Assertion(
                  description: 'Request, emit(), regenerate() and Authentication\\Session cookie isolation (skipped — shell_exec unavailable)'
               ))->skip();
            }
            else {
               yield assert(
                  assertion: is_array($cookieData)
                     && ($cookieData['distinctNames'] ?? false) === true
                     && ($cookieData['matchedLoaded'] ?? false) === true
                     && ($cookieData['bareRejected'] ?? false) === true
                     && ($cookieData['siblingRejected'] ?? false) === true
                     && ($cookieData['emitOk'] ?? false) === true
                     && ($cookieData['regenOk'] ?? false) === true
                     && ($cookieData['detectMatched'] ?? false) === true
                     && ($cookieData['detectBare'] ?? true) === false
                     && ($cookieData['detectSibling'] ?? true) === false
                     && ($cookieData['customOk'] ?? false) === true
                     && ($cookieData['detectCustom'] ?? false) === true
                     && ($cookieData['detectResolvedUnderCustom'] ?? true) === false,
                  description: "Session::resolve() flows consistently through Request, emit(), regenerate() and Authentication\\Session ({$cookieRaw})"
               );
            }
         }
         finally {
            Session::$name = $previousName;
            Session::$secure = $previousSecure;
            Handler::$instance = $PreviousHandler;
            $Cleanup($tempRoot);
         }
      }
      finally {
         if ($SharedDriverA instanceof Shared) {
            $SharedDriverA->destroy();
         }
         if ($SharedDriverB instanceof Shared) {
            $SharedDriverB->destroy();
         }
         if ($SharedDriverC instanceof Shared) {
            $SharedDriverC->destroy();
         }
         if ($SharedDriverD instanceof Shared) {
            $SharedDriverD->destroy();
         }

         Handler::$instance = $PreviousHandler;
         $PathProperty->setValue(null, $previousPath);
         $SecretProperty->setValue(null, $previousSecret);
         $SecretPathProperty->setValue(null, $previousSecretPath);
         $ScopedPathProperty->setValue(null, $previousScopedPath);
         $InitializedProperty->setValue(null, $previousInitialized);

         foreach ([$projectA, $projectB, $projectC, $projectD] as $project) {
            Context::bind($project);
            $Cleanup(Context::locate());
         }
         Context::reset();
      }
   }
);
