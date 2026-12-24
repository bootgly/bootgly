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
use Bootgly\ABI\Resources\Cache as Storage;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Security\JWT;
use Bootgly\API\Security\JWT\Failures;
use Bootgly\API\Security\JWT\Tokens;
use Bootgly\API\Security\JWT\Usage;
use Bootgly\API\Security\JWT\Vault;


/**
 * Default `JWT\Vault` isolates storage directory, default key prefix, derived
 * `.secret` file, token revocations and `jti` replay tracking per mounted
 * project — on both default file and shared injected backends.
 */
return new Test(
   description: 'JWT Vault isolates directories, prefixes, secrets and token state per project',

   test: function () {
      $suffix = bin2hex(random_bytes(8));
      $projectA = "Alpha~JWT_{$suffix}";
      $projectB = "Beta~JWT_{$suffix}";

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

      try {
         // # 1. Default File-backed Vault: separate directories, prefixes,
         //   derived `.secret` files, revocations and `jti` replay records
         Context::bind($projectA);
         $VaultA = new Vault();
         $VaultA->write('revoked:1', 'yes', 60);
         $TokensA = new Tokens($VaultA);
         $IssuedA = $TokensA->mint('user-1', 60);
         $UsageA = new Usage($VaultA, true);
         $signingSecret = str_repeat('a', 32);
         $JWTA = new JWT($signingSecret);
         $JWTA->track($UsageA);
         $token = $JWTA->sign([
            'sub' => 'user-1',
            'jti' => 'shared-jti-id',
            'exp' => time() + 60,
         ]);
         $firstInspectA = $JWTA->inspect($token);
         $replayInspectA = $JWTA->inspect($token);
         $UsageA->block('blocked-jti', 60);

         Context::bind($projectB);
         $VaultB = new Vault();
         $crossRead = $VaultB->read('revoked:1');
         $TokensB = new Tokens($VaultB);
         $crossRefreshValid = $TokensB->check($IssuedA->refresh);
         $VaultB->write('revoked:1', 'project-b', 60);

         $UsageB = new Usage($VaultB, true);
         $JWTB = new JWT($signingSecret);
         $JWTB->track($UsageB);
         $firstInspectB = $JWTB->inspect($token);
         $blockedToken = $JWTB->sign([
            'sub' => 'user-1',
            'jti' => 'blocked-jti',
            'exp' => time() + 60,
         ]);
         $blockedInB = $JWTB->inspect($blockedToken);

         // @ Verify Project A's value was untouched by Project B's write
         $readAAfterB = $VaultA->read('revoked:1');
         $secretFileA = "{$VaultA->path}{$VaultA->prefix}.secret";
         $secretFileB = "{$VaultB->path}{$VaultB->prefix}.secret";
         $secretA = (string) @file_get_contents($secretFileA);
         $secretB = (string) @file_get_contents($secretFileB);
         $dirAState = @lstat($VaultA->path);
         $dirBState = @lstat($VaultB->path);

         yield assert(
            assertion: str_ends_with($VaultA->path, "projects/{$projectA}/security/jwt/")
               && str_ends_with($VaultB->path, "projects/{$projectB}/security/jwt/")
               && $VaultA->path !== $VaultB->path
               && $VaultA->prefix === "{$projectA}:jwt_"
               && $VaultB->prefix === "{$projectB}:jwt_"
               && is_array($dirAState) && ((int) $dirAState['mode'] & 0777) === 0700
               && is_array($dirBState) && ((int) $dirBState['mode'] & 0777) === 0700
               && is_file($secretFileA)
               && is_file($secretFileB)
               && $secretA !== ''
               && $secretB !== ''
               && $secretA !== $secretB
               && $crossRead === null
               && $readAAfterB === 'yes'
               && $crossRefreshValid === false
               && $firstInspectA->valid === true
               && $replayInspectA->valid === false
               && $replayInspectA->failure === Failures::Replay
               && $firstInspectB->valid === true
               && $blockedInB->valid === true,
            description: 'default Vault isolates directory, prefix, derived .secret, refresh tokens, revocations and jti replays per project'
         );

         // # 2. Shared injected backend (simulating shared Redis with one
         //   shared HMAC secret): default prefix still isolates Project A and B
         $SharedStorage = new Storage(['driver' => 'memory']);
         $sharedHMAC = bin2hex(random_bytes(32));

         Context::bind($projectA);
         $SharedVaultA = new Vault($SharedStorage, secret: $sharedHMAC);
         $SharedVaultA->write('key', 'from-A', 60);
         $sharedClaimA = $SharedVaultA->claim('jti-claim', 'claimed-A', 60);
         $SharedUsageA = new Usage($SharedVaultA);
         $SharedUsageA->block('revoked-on-shared', 60);

         Context::bind($projectB);
         $SharedVaultB = new Vault($SharedStorage, secret: $sharedHMAC);
         $sharedReadAByB = $SharedVaultB->read('key');
         $sharedClaimB = $SharedVaultB->claim('jti-claim', 'claimed-B', 60);
         $SharedUsageB = new Usage($SharedVaultB);
         $SharedJWTB = new JWT($signingSecret);
         $SharedJWTB->track($SharedUsageB);
         $sharedToken = $SharedJWTB->sign([
            'sub' => 'user-2',
            'jti' => 'revoked-on-shared',
            'exp' => time() + 60,
         ]);
         $sharedInspectB = $SharedJWTB->inspect($sharedToken);

         // @ Explicit custom prefix remains opt-in for intentional cross-project sharing
         Context::bind($projectA);
         $CustomA = new Vault($SharedStorage, prefix: 'sso_', secret: $sharedHMAC);
         $CustomA->write('sso-key', 'shared-value', 60);
         Context::bind($projectB);
         $CustomB = new Vault($SharedStorage, prefix: 'sso_', secret: $sharedHMAC);
         $customSharedRead = $CustomB->read('sso-key');

         // @ Missing-secret error on redis names the project-scoped derived .secret
         $redisMessage = '';
         try {
            new Vault(new Storage(['driver' => 'redis']));
         }
         catch (InvalidArgumentException $Exception) {
            $redisMessage = $Exception->getMessage();
         }

         yield assert(
            assertion: $SharedVaultA->prefix === "{$projectA}:jwt_"
               && $SharedVaultB->prefix === "{$projectB}:jwt_"
               && $sharedReadAByB === null
               && $sharedClaimA === true
               && $sharedClaimB === true
               && $SharedVaultA->read('jti-claim') === 'claimed-A'
               && $SharedVaultB->read('jti-claim') === 'claimed-B'
               && $sharedInspectB->valid === true
               && $CustomA->prefix === 'sso_'
               && $CustomB->prefix === 'sso_'
               && $customSharedRead === 'shared-value'
               && str_contains($redisMessage, "projects/{$projectB}/security/jwt/{$projectB}:jwt_.secret"),
            description: 'shared injected backend isolates default Vault per project via qualified prefix while preserving explicit custom prefix'
         );

         // # 3. Unmounted process preserves backward-compatible path and `'jwt_'` prefix
         Context::reset();
         $Unmounted = new Vault();
         yield assert(
            assertion: $Unmounted->prefix === 'jwt_'
               && str_ends_with($Unmounted->path, '/security/jwt/')
               && str_contains($Unmounted->path, '/projects/') === false,
            description: 'unmounted Vault preserves backward-compatible storage/security/jwt path and jwt_ prefix'
         );

         // # 4. Fresh kit: Vault::prepare() creates missing `storage/` and
         //   shared `storage/projects` as 0755 (never 0700), and fails closed
         //   when `storage/projects` is a symlink (never creating `.secret` outside)
         if (function_exists('shell_exec')) {
            $freshBase = (string) realpath(Temporaries::reserve('jwt-vault-fresh-kit'));
            $freshStorage = "{$freshBase}/storage";
            mkdir($freshStorage, 0700, true);
            $freshScript = 'define("BOOTGLY_STORAGE_DIR", rtrim($argv[2], "/") . "/");'
               . ' require rtrim($argv[1], "/") . "/autoboot.php";'
               . ' Bootgly\ABI\Context::bind("FreshJWT");'
               . ' $V = new Bootgly\API\Security\JWT\Vault();'
               . ' $s = @lstat(rtrim(BOOTGLY_STORAGE_DIR, "/"));'
               . ' $p = @lstat(rtrim(BOOTGLY_STORAGE_DIR, "/") . "/projects");'
               . ' $d = @lstat($V->path);'
               . ' echo json_encode(["storage" => is_array($s) ? ((int) $s["mode"] & 07777) : -1, "projects" => is_array($p) ? ((int) $p["mode"] & 07777) : -1, "jwt" => is_array($d) ? ((int) $d["mode"] & 07777) : -1]);';
            try {
               $freshOut = trim((string) shell_exec(
                  escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($freshScript)
                  . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
                  . ' ' . escapeshellarg($freshStorage)
                  . ' 2>&1'
               ));
               $freshData = json_decode($freshOut, true);
               yield assert(
                  assertion: is_array($freshData)
                     && ($freshData['projects'] ?? null) === 0755
                     && ($freshData['jwt'] ?? null) === 0700,
                  description: "first Vault creation on a fresh kit creates storage/projects as 0755 (not 0700) and security/jwt as 0700 ({$freshOut})"
               );

               // # 4b. Fresh kit with missing `storage/` creates storage/ (0755) and storage/projects/ (0755)
               $missingStorage = "{$freshBase}/missing-kit/storage";
               $missingOut = trim((string) shell_exec(
                  escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($freshScript)
                  . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
                  . ' ' . escapeshellarg($missingStorage)
                  . ' 2>&1'
               ));
               $missingData = json_decode($missingOut, true);
               yield assert(
                  assertion: is_array($missingData)
                     && ($missingData['storage'] ?? null) === 0755
                     && ($missingData['projects'] ?? null) === 0755
                     && ($missingData['jwt'] ?? null) === 0700,
                  description: "Vault creation on a fresh kit with missing storage/ creates storage/ (0755), storage/projects/ (0755) and security/jwt (0700) ({$missingOut})"
               );

               // # 4c. Symlinked `storage/projects` fails closed (both missing and pre-existing target; no `.secret` outside)
               $symStorage = "{$freshBase}/sym-storage";
               $outsideDir = "{$freshBase}/outside";
               mkdir($symStorage, 0755, true);
               mkdir($outsideDir, 0700, true);
               symlink($outsideDir, "{$symStorage}/projects");

               $symScript = 'define("BOOTGLY_STORAGE_DIR", rtrim($argv[2], "/") . "/");'
                  . ' require rtrim($argv[1], "/") . "/autoboot.php";'
                  . ' Bootgly\ABI\Context::bind("SymJWT");'
                  . ' $err = "";'
                  . ' try { $V = new Bootgly\API\Security\JWT\Vault(); $V->write("k", "v", 60); }'
                  . ' catch (RuntimeException $E) { $err = $E->getMessage(); }'
                  . ' echo json_encode(["error" => $err]);';

               $symMissingOut = trim((string) shell_exec(
                  escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($symScript)
                  . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
                  . ' ' . escapeshellarg($symStorage)
                  . ' 2>&1'
               ));
               $symMissingData = json_decode($symMissingOut, true);
               $outsideAfterMissing = array_values(array_diff((array) @scandir($outsideDir), ['.', '..']));

               // Pre-existing target directory behind symlink must also fail closed with no .secret written
               $outsideLeaf = "{$outsideDir}/SymJWT/security/jwt";
               mkdir($outsideLeaf, 0700, true);
               $symExistingOut = trim((string) shell_exec(
                  escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($symScript)
                  . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
                  . ' ' . escapeshellarg($symStorage)
                  . ' 2>&1'
               ));
               $symExistingData = json_decode($symExistingOut, true);
               $outsideLeafFiles = array_values(array_diff((array) @scandir($outsideLeaf), ['.', '..']));

               yield assert(
                  assertion: is_array($symMissingData)
                     && ($symMissingData['error'] ?? '') !== ''
                     && $outsideAfterMissing === []
                     && is_array($symExistingData)
                     && ($symExistingData['error'] ?? '') !== ''
                     && $outsideLeafFiles === [],
                  description: "Vault fails closed on symlinked storage/projects without creating directories or .secret outside ({$symMissingOut} / {$symExistingOut})"
               );
            }
            finally {
               $Cleanup($freshBase);
            }
         }

         // # 5. A project folder the group can write to: refused, with the command that corrects it
         $looseBase = (string) realpath(Temporaries::reserve('jwt-vault-loose'));
         try {
            mkdir("{$looseBase}/App", 0755);
            chmod("{$looseBase}/App", 0775);
            Context::bind($projectA, "{$looseBase}/App/storage/");
            $looseMessage = '';
            try {
               new Vault();
            }
            catch (RuntimeException $Exception) {
               $looseMessage = $Exception->getMessage();
            }
            yield assert(
               assertion: str_starts_with($looseMessage, 'JWT cache path could not be prepared safely: ')
                  && str_contains($looseMessage, "`chmod g-w {$looseBase}/App`")
                  && is_dir("{$looseBase}/App/storage") === false,
               description: "a refused Vault says which chmod to run ({$looseMessage})"
            );
         }
         finally {
            $Cleanup($looseBase);
         }
      }
      finally {
         foreach ([$projectA, $projectB] as $project) {
            Context::bind($project);
            $Cleanup(Context::locate());
         }
         Context::reset();
      }
   }
);
