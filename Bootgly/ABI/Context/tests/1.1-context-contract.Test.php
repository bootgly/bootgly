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
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Context binds, validates, resets and resolves per-project storage, uploads, prefixes and identity tokens',
   test: function () {
      try {
         // # Unmounted default state
         Context::reset();
         $base = rtrim(BOOTGLY_STORAGE_DIR, '/') . '/';
         yield assert(
            assertion: Context::$project === ''
               && Context::locate() === $base
               && Context::locate('pids/') === "{$base}pids/"
               && Context::locate('/files') === "{$base}files"
               && Context::upload() === BOOTGLY_UPLOADS_DIR
               && Context::qualify() === ''
               && Context::qualify('ratelimit:') === 'ratelimit:'
               && Context::identify() === rtrim(BOOTGLY_STORAGE_DIR, '/'),
            description: 'unmounted Context resolves to kit-wide storage, uploads, unchanged prefix and storage root identity'
         );

         // # Binding valid slugs (plain and Projects::encode() percent-encoded)
         Context::bind('Demo~HTTP_Server_CLI');
         yield assert(
            assertion: Context::$project === 'Demo~HTTP_Server_CLI'
               && Context::locate() === "{$base}projects/Demo~HTTP_Server_CLI/"
               && Context::locate('pids/') === "{$base}projects/Demo~HTTP_Server_CLI/pids/"
               && Context::locate('/files') === "{$base}projects/Demo~HTTP_Server_CLI/files"
               && Context::upload() === "{$base}projects/Demo~HTTP_Server_CLI/temp/files/downloaded/",
            description: 'mounted Context isolates locate() and upload() under storage/projects/<scope>/'
         );

         // # qualify() prefixes once and stays idempotent
         yield assert(
            assertion: Context::qualify() === 'Demo~HTTP_Server_CLI:'
               && Context::qualify('jwt_') === 'Demo~HTTP_Server_CLI:jwt_'
               && Context::qualify('Demo~HTTP_Server_CLI:') === 'Demo~HTTP_Server_CLI:'
               && Context::qualify('Demo~HTTP_Server_CLI:jwt_') === 'Demo~HTTP_Server_CLI:jwt_'
               && Context::qualify('Demo~HTTP_Server_CLI_other:') === 'Demo~HTTP_Server_CLI:Demo~HTTP_Server_CLI_other:',
            description: 'qualify() namespaces prefixes with <project>: and is idempotent'
         );

         // # identify() separates projects and mounted vs unmounted cleanly
         $idA = Context::identify();
         Context::bind('Other~API');
         $idB = Context::identify();
         Context::reset();
         $idUnmounted = Context::identify();
         yield assert(
            assertion: $idA === rtrim(BOOTGLY_STORAGE_DIR, '/') . "\0Demo~HTTP_Server_CLI"
               && $idB === rtrim(BOOTGLY_STORAGE_DIR, '/') . "\0Other~API"
               && $idA !== $idB
               && $idA !== $idUnmounted
               && $idB !== $idUnmounted,
            description: 'identify() emits distinct, collision-free tokens per project and unmounted scope'
         );

         // # Percent-encoded slugs emitted by Projects::encode() are accepted
         $encodedSlugs = ['A%7EB', 'A%2EB', 'A%257EB', 'N%C3%A4me~%C3%87', 'app.v1_2-beta'];
         $accepted = 0;
         foreach ($encodedSlugs as $slug) {
            Context::bind($slug);
            if (Context::$project === $slug) {
               $accepted++;
            }
         }
         Context::bind('');
         yield assert(
            assertion: $accepted === count($encodedSlugs) && Context::$project === '',
            description: 'bind() accepts every Projects::encode() slug form and empty string clears the context'
         );

         // # Hostile / malformed slugs are rejected
         $invalid = [
            '.',
            '..',
            '...',
            '../escape',
            'a/b',
            'a\\b',
            'app:foo',
            'app*',
            'app?',
            'app[0]',
            'my app',
            "app\n",
            "app\0",
            'app%',
            'app%2',
            'app%ZZ',
            str_repeat('a', 256),
         ];
         $rejected = 0;
         foreach ($invalid as $slug) {
            try {
               Context::bind($slug);
            }
            catch (InvalidArgumentException) {
               $rejected++;
            }
         }
         yield assert(
            assertion: $rejected === count($invalid) && Context::$project === '',
            description: "bind() rejects all traversal, separator, colon, glob, control, bad-percent and oversized slugs ({$rejected}/" . count($invalid) . ')'
         );

         // # Asymmetric visibility: external writes to Context::$project are refused
         $writeRefused = false;
         try {
            // @phpstan-ignore assign.propertyReadOnly
            Context::$project = 'bypass';
         }
         catch (Error) {
            $writeRefused = true;
         }
         yield assert(
            assertion: $writeRefused === true && Context::$project === '',
            description: 'Context::$project cannot be assigned directly outside Context::bind()'
         );

         // # Unbooted child process (no BOOTGLY_STORAGE_DIR / BOOTGLY_WORKING_DIR)
         $script = 'require $argv[1];'
            . ' $a = [Bootgly\ABI\Context::locate(), Bootgly\ABI\Context::upload(), Bootgly\ABI\Context::identify(), Bootgly\ABI\Context::prepare(), Bootgly\ABI\Context::anchor()];'
            . ' Bootgly\ABI\Context::bind("Solo");'
            . ' $b = [Bootgly\ABI\Context::locate("files"), Bootgly\ABI\Context::upload(), Bootgly\ABI\Context::identify(), Bootgly\ABI\Context::prepare(), Bootgly\ABI\Context::prepare("/tmp/unrelated"), Bootgly\ABI\Context::anchor()];'
            . ' echo json_encode([$a, $b]);';
         $raw = (string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
            . ' ' . escapeshellarg(BOOTGLY_ROOT_DIR . 'Bootgly/ABI/Context.php')
         );
         $unbooted = json_decode(trim($raw), true);
         yield assert(
            assertion: $unbooted === [['', '', '', null, null], ['', '', "\0Solo", null, null, null]],
            description: 'without BOOTGLY_STORAGE_DIR, locate()/upload() return empty string, prepare()/anchor() return null and identify() still separates mounted projects (' . var_export($unbooted, true) . ')'
         );

         // # prepare() contract: fresh kit creation, explicit paths, unsafe dirs/symlinks and UID-0 mode rules
         $reserved = Temporaries::reserve('ctx-prepare');
         $scratch = realpath($reserved) ?: $reserved;
         $contextFile = BOOTGLY_ROOT_DIR . 'Bootgly/ABI/Context.php';
         $expectedScopeMode = posix_geteuid() === 0 ? '755' : '700';

         $run = static function (string $storage, string $body, bool $asRoot = false) use ($contextFile): mixed {
            $script = 'define("BOOTGLY_STORAGE_DIR", $argv[2]);'
               . ' require $argv[1];'
               . ' $storage = rtrim($argv[2], "/");'
               . " {$body}";
            $prefix = $asRoot === true ? 'unshare --user --map-root-user ' : '';
            $command = $prefix
               . escapeshellarg(PHP_BINARY)
               . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
               . ' ' . escapeshellarg($contextFile)
               . ' ' . escapeshellarg(rtrim($storage, '/') . '/');
            $out = trim((string) shell_exec($command));

            return json_decode($out, true);
         };
         $purge = static function (string $path) use (&$purge): void {
            if (is_link($path) === true) {
               @unlink($path);

               return;
            }
            if (is_dir($path) === true) {
               @chmod($path, 0700);
               foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                  $purge("{$path}/{$entry}");
               }
               @rmdir($path);

               return;
            }
            @unlink($path);
         };

         try {
            // @ 1. Truly fresh kit (missing BOOTGLY_STORAGE_DIR), plain 0755 storage, and sticky 01775 storage
            $freshStorage = "{$scratch}/fresh-kit/storage";
            $plainStorage = "{$scratch}/plain";
            $stickyStorage = "{$scratch}/sticky";
            mkdir($plainStorage, 0755, true);
            chmod($plainStorage, 0755);
            mkdir($stickyStorage, 0755, true);
            chmod($stickyStorage, 01775);

            $createProbe = <<<'PHP'
            umask(0077);
            Bootgly\ABI\Context::bind('Alpha');
            $ok = Bootgly\ABI\Context::prepare();
            $maskAfter = decoct(umask());
            $sStat = @lstat($storage);
            $pStat = @lstat("{$storage}/projects");
            $aStat = @lstat("{$storage}/projects/Alpha");
            echo json_encode([
               'ok' => $ok,
               'mask' => $maskAfter,
               'storage' => is_array($sStat) ? decoct($sStat['mode'] & 07777) : null,
               'projects' => is_array($pStat) ? decoct($pStat['mode'] & 07777) : null,
               'alpha' => is_array($aStat) ? decoct($aStat['mode'] & 07777) : null,
            ]);
            PHP;

            $outFresh = $run($freshStorage, $createProbe);
            $outPlain = $run($plainStorage, $createProbe);
            $outSticky = $run($stickyStorage, $createProbe);

            yield assert(
               assertion: $outFresh === ['ok' => true, 'mask' => '77', 'storage' => '755', 'projects' => '755', 'alpha' => $expectedScopeMode]
                  && $outPlain === ['ok' => true, 'mask' => '77', 'storage' => '755', 'projects' => '755', 'alpha' => $expectedScopeMode]
                  && $outSticky === ['ok' => true, 'mask' => '77', 'storage' => '1775', 'projects' => '1775', 'alpha' => $expectedScopeMode],
               description: 'prepare() creates missing fresh-kit storage/ (0755), storage/projects (0755 or sticky 1775), and storage/projects/<scope> (0700 non-root / 0755 root) while restoring umask (' . json_encode([$outFresh, $outPlain, $outSticky]) . ')'
            );

            // @ 2. Explicit $path contract: null outside scope/unbound, true for valid scope/projects, false on traversal/invalid scope
            $explicitStorage = "{$scratch}/explicit";
            mkdir($explicitStorage, 0755, true);
            chmod($explicitStorage, 0755);

            $explicitProbe = <<<'PHP'
            Bootgly\ABI\Context::reset();
            $unboundEmpty = Bootgly\ABI\Context::prepare();
            $outsideTmp = Bootgly\ABI\Context::prepare('/tmp/unrelated/path');
            $outsideOther = Bootgly\ABI\Context::prepare("{$storage}/other");
            $outsideSibling = Bootgly\ABI\Context::prepare("{$storage}/projects-other/Alpha");
            $projectsBefore = is_dir("{$storage}/projects");

            $projectsOnly = Bootgly\ABI\Context::prepare("{$storage}/projects");
            $projectsAfterOnly = is_dir("{$storage}/projects");

            $explicitValid = Bootgly\ABI\Context::prepare("{$storage}/projects/Explicit/files");
            $explicitDoubleSlash = Bootgly\ABI\Context::prepare(BOOTGLY_STORAGE_DIR . '/projects/Explicit/files');
            $explicitDotSegment = Bootgly\ABI\Context::prepare(BOOTGLY_STORAGE_DIR . './projects/Explicit/files');
            $explicitStat = @lstat("{$storage}/projects/Explicit");
            $explicitLeafExists = is_dir("{$storage}/projects/Explicit/files");

            $travUp = Bootgly\ABI\Context::prepare("{$storage}/projects/../outside");
            $travDeep = Bootgly\ABI\Context::prepare("{$storage}/projects/Demo/../../escape");
            $badScope = Bootgly\ABI\Context::prepare("{$storage}/projects/bad:scope/files");
            $dotScope = Bootgly\ABI\Context::prepare("{$storage}/projects/.../files");

            echo json_encode([
               'unboundEmpty' => $unboundEmpty,
               'outsideTmp' => $outsideTmp,
               'outsideOther' => $outsideOther,
               'outsideSibling' => $outsideSibling,
               'projectsBefore' => $projectsBefore,
               'projectsOnly' => $projectsOnly,
               'projectsAfterOnly' => $projectsAfterOnly,
               'explicitValid' => $explicitValid,
               'explicitDoubleSlash' => $explicitDoubleSlash,
               'explicitDotSegment' => $explicitDotSegment,
               'explicitMode' => is_array($explicitStat) ? decoct($explicitStat['mode'] & 07777) : null,
               'explicitLeafExists' => $explicitLeafExists,
               'travUp' => $travUp,
               'travDeep' => $travDeep,
               'badScope' => $badScope,
               'dotScope' => $dotScope,
               'outsideCreated' => is_dir("{$storage}/outside"),
               'escapeCreated' => is_dir(dirname($storage) . '/escape'),
               'badScopeCreated' => is_dir("{$storage}/projects/bad:scope"),
               'dotScopeCreated' => is_dir("{$storage}/projects/..."),
            ]);
            PHP;

            $outExplicit = $run($explicitStorage, $explicitProbe);

            yield assert(
               assertion: $outExplicit === [
                  'unboundEmpty' => null,
                  'outsideTmp' => null,
                  'outsideOther' => null,
                  'outsideSibling' => null,
                  'projectsBefore' => false,
                  'projectsOnly' => true,
                  'projectsAfterOnly' => true,
                  'explicitValid' => true,
                  'explicitDoubleSlash' => true,
                  'explicitDotSegment' => true,
                  'explicitMode' => $expectedScopeMode,
                  'explicitLeafExists' => false,
                  'travUp' => false,
                  'travDeep' => false,
                  'badScope' => false,
                  'dotScope' => false,
                  'outsideCreated' => false,
                  'escapeCreated' => false,
                  'badScopeCreated' => false,
                  'dotScopeCreated' => false,
               ],
               description: 'prepare() returns null for unbound/outside paths, true for storage/projects and valid explicit/normalized paths, and false for traversal or invalid scopes (' . json_encode($outExplicit) . ')'
            );

            // @ 3. Pre-existing unsafe directory modes and symlinks return false without creating children
            $storage1777 = "{$scratch}/unsafe-storage-1777";
            mkdir($storage1777, 0755, true);
            chmod($storage1777, 01777);

            $storage0775 = "{$scratch}/unsafe-storage-0775";
            mkdir($storage0775, 0755, true);
            chmod($storage0775, 0775);

            $projects0777 = "{$scratch}/unsafe-projects-0777";
            mkdir("{$projects0777}/projects", 0755, true);
            chmod($projects0777, 0755);
            chmod("{$projects0777}/projects", 0777);

            $projects0775 = "{$scratch}/unsafe-projects-0775";
            mkdir("{$projects0775}/projects", 0755, true);
            chmod($projects0775, 0755);
            chmod("{$projects0775}/projects", 0775);

            $alpha0775 = "{$scratch}/unsafe-alpha-0775";
            mkdir("{$alpha0775}/projects/Alpha", 0755, true);
            chmod($alpha0775, 0755);
            chmod("{$alpha0775}/projects", 0755);
            chmod("{$alpha0775}/projects/Alpha", 0775);

            $alpha0777 = "{$scratch}/unsafe-alpha-0777";
            mkdir("{$alpha0777}/projects/Alpha", 0755, true);
            chmod($alpha0777, 0755);
            chmod("{$alpha0777}/projects", 0755);
            chmod("{$alpha0777}/projects/Alpha", 0777);

            $symTarget = "{$scratch}/sym-target";
            mkdir($symTarget, 0755, true);
            chmod($symTarget, 0755);

            $symStorage = "{$scratch}/sym-storage";
            symlink($symTarget, $symStorage);

            $symProjects = "{$scratch}/sym-projects";
            mkdir($symProjects, 0755, true);
            chmod($symProjects, 0755);
            symlink($symTarget, "{$symProjects}/projects");

            $symAlpha = "{$scratch}/sym-alpha";
            mkdir("{$symAlpha}/projects", 0755, true);
            chmod($symAlpha, 0755);
            chmod("{$symAlpha}/projects", 0755);
            symlink($symTarget, "{$symAlpha}/projects/Alpha");

            $refusalProbe = <<<'PHP'
            Bootgly\ABI\Context::bind('Alpha');
            echo json_encode(['ok' => Bootgly\ABI\Context::prepare()]);
            PHP;

            $refusals = [
               'storage1777' => $run($storage1777, $refusalProbe),
               'storage0775' => $run($storage0775, $refusalProbe),
               'projects0777' => $run($projects0777, $refusalProbe),
               'projects0775' => $run($projects0775, $refusalProbe),
               'alpha0775' => $run($alpha0775, $refusalProbe),
               'alpha0777' => $run($alpha0777, $refusalProbe),
               'symStorage' => $run($symStorage, $refusalProbe),
               'symProjects' => $run($symProjects, $refusalProbe),
               'symAlpha' => $run($symAlpha, $refusalProbe),
            ];

            yield assert(
               assertion: $refusals === [
                  'storage1777' => ['ok' => false],
                  'storage0775' => ['ok' => false],
                  'projects0777' => ['ok' => false],
                  'projects0775' => ['ok' => false],
                  'alpha0775' => ['ok' => false],
                  'alpha0777' => ['ok' => false],
                  'symStorage' => ['ok' => false],
                  'symProjects' => ['ok' => false],
                  'symAlpha' => ['ok' => false],
               ]
                  && is_dir("{$storage1777}/projects") === false
                  && is_dir("{$storage0775}/projects") === false
                  && is_dir("{$projects0777}/projects/Alpha") === false
                  && is_dir("{$projects0775}/projects/Alpha") === false
                  && is_dir("{$symTarget}/projects") === false
                  && is_dir("{$symTarget}/Alpha") === false,
               description: 'prepare() refuses unsafe pre-existing modes (01777/0775 storage, 0777/0775 projects, 0775/0777 scope) and symlinked storage/projects/scope (' . json_encode($refusals) . ')'
            );

            // @ 3b. Lexical normalization on symlinked storage/projects always returns false (never null)
            $symNormStorage = "{$scratch}/sym-norm/storage";
            mkdir($symNormStorage, 0755, true);
            chmod($symNormStorage, 0755);
            symlink($symTarget, "{$symNormStorage}/projects");

            $symNormProbe = <<<'PHP'
            echo json_encode([
               'doubleSlash' => Bootgly\ABI\Context::prepare(BOOTGLY_STORAGE_DIR . '/projects/Demo/jwt'),
               'dotSegment' => Bootgly\ABI\Context::prepare(BOOTGLY_STORAGE_DIR . './projects/Demo/jwt'),
               'parentTraversal' => Bootgly\ABI\Context::prepare(dirname($storage) . '/other/../storage/projects/Demo/jwt'),
            ]);
            PHP;

            $outSymNorm = $run($symNormStorage, $symNormProbe);

            yield assert(
               assertion: $outSymNorm === [
                  'doubleSlash' => false,
                  'dotSegment' => false,
                  'parentTraversal' => false,
               ]
                  && is_dir("{$symTarget}/Demo") === false,
               description: 'prepare() lexically normalizes //, /./ and .. paths on symlinked storage/projects and strictly returns false (never null) (' . json_encode($outSymNorm) . ')'
            );

            // @ 3c. Relative paths from kit root cwd, enter-then-leave `..` traversal, and BOOTGLY_STORAGE_DIR === '/'
            $relHealthyStorage = "{$scratch}/rel-healthy/storage";
            mkdir($relHealthyStorage, 0755, true);
            chmod($relHealthyStorage, 0755);

            $relSymStorage = "{$scratch}/rel-sym/storage";
            mkdir($relSymStorage, 0755, true);
            chmod($relSymStorage, 0755);
            symlink($symTarget, "{$relSymStorage}/projects");

            $relHealthyProbe = <<<'PHP'
            chdir(dirname($storage));
            $relPlain = Bootgly\ABI\Context::prepare('storage/projects/Alpha/files');
            $relDot = Bootgly\ABI\Context::prepare('./storage/projects/Alpha/queues');
            $enterLeave = Bootgly\ABI\Context::prepare(dirname($storage) . '/other/../storage/projects/Alpha/../../../escape');
            $alphaStat = @lstat("{$storage}/projects/Alpha");
            echo json_encode([
               'relPlain' => $relPlain,
               'relDot' => $relDot,
               'enterLeave' => $enterLeave,
               'alphaMode' => is_array($alphaStat) ? decoct($alphaStat['mode'] & 07777) : null,
               'escapeCreated' => is_dir(dirname($storage) . '/escape'),
            ]);
            PHP;

            $relSymProbe = <<<'PHP'
            chdir(dirname($storage));
            echo json_encode([
               'relPlain' => Bootgly\ABI\Context::prepare('storage/projects/Alpha/files'),
               'relDot' => Bootgly\ABI\Context::prepare('./storage/projects/Alpha/queues'),
               'enterLeave' => Bootgly\ABI\Context::prepare(dirname($storage) . '/other/../storage/projects/Alpha/../../../escape'),
            ]);
            PHP;

            $rootStorageProbe = <<<'PHP'
            echo json_encode([
               'rootProjectsEscape' => Bootgly\ABI\Context::prepare('/projects/../outside'),
               'rootOtherIntoProjects' => Bootgly\ABI\Context::prepare('/other/../projects/Demo/files'),
            ]);
            PHP;

            $outRelHealthy = $run($relHealthyStorage, $relHealthyProbe);
            $outRelSym = $run($relSymStorage, $relSymProbe);
            $outRootStorage = $run('/', $rootStorageProbe);

            yield assert(
               assertion: $outRelHealthy === [
                  'relPlain' => true,
                  'relDot' => true,
                  'enterLeave' => false,
                  'alphaMode' => $expectedScopeMode,
                  'escapeCreated' => false,
               ]
                  && $outRelSym === [
                     'relPlain' => false,
                     'relDot' => false,
                     'enterLeave' => false,
                  ]
                  && $outRootStorage === [
                     'rootProjectsEscape' => false,
                     'rootOtherIntoProjects' => false,
                  ]
                  && is_dir("{$symTarget}/Alpha") === false,
               description: 'prepare() resolves relative paths against cwd, rejects enter-then-leave `..` traversals, and rejects traversals when BOOTGLY_STORAGE_DIR is / (' . json_encode([$outRelHealthy, $outRelSym, $outRootStorage]) . ')'
            );

            // @ 3d. create: false validates existing ancestors without calling mkdir(), and fails closed on unsafe ancestors
            $noCreateFresh = "{$scratch}/no-create-fresh/storage";
            $noCreateNoProjects = "{$scratch}/no-create-storage/storage";
            mkdir($noCreateNoProjects, 0755, true);
            chmod($noCreateNoProjects, 0755);
            $noCreateNoScope = "{$scratch}/no-create-scope/storage";
            mkdir("{$noCreateNoScope}/projects", 0755, true);
            chmod($noCreateNoScope, 0755);
            chmod("{$noCreateNoScope}/projects", 0555);

            $noCreateProbe = <<<'PHP'
            Bootgly\ABI\Context::bind('Alpha');
            echo json_encode([
               'bound' => Bootgly\ABI\Context::prepare('', create: false),
               'explicit' => Bootgly\ABI\Context::prepare("{$storage}/projects/Alpha/files", create: false),
               'outside' => Bootgly\ABI\Context::prepare('/tmp/unrelated/path', create: false),
               'traversal' => Bootgly\ABI\Context::prepare("{$storage}/projects/../outside", create: false),
            ]);
            PHP;

            $outNoCreateFresh = $run($noCreateFresh, $noCreateProbe);
            $outNoCreateNoProjects = $run($noCreateNoProjects, $noCreateProbe);
            $outNoCreateNoScope = $run($noCreateNoScope, $noCreateProbe);
            $noCreateUnsafe = [
               'storage1777' => $run($storage1777, $noCreateProbe),
               'projects0777' => $run($projects0777, $noCreateProbe),
               'alpha0777' => $run($alpha0777, $noCreateProbe),
               'symStorage' => $run($symStorage, $noCreateProbe),
               'symProjects' => $run($symProjects, $noCreateProbe),
               'symAlpha' => $run($symAlpha, $noCreateProbe),
            ];
            $noCreateUnsafeAllRefused = true;
            foreach ($noCreateUnsafe as $entry) {
               if ($entry !== ['bound' => false, 'explicit' => false, 'outside' => null, 'traversal' => false]) {
                  $noCreateUnsafeAllRefused = false;
                  break;
               }
            }

            yield assert(
               assertion: $outNoCreateFresh === ['bound' => true, 'explicit' => true, 'outside' => null, 'traversal' => false]
                  && is_dir($noCreateFresh) === false
                  && $outNoCreateNoProjects === ['bound' => true, 'explicit' => true, 'outside' => null, 'traversal' => false]
                  && is_dir("{$noCreateNoProjects}/projects") === false
                  && $outNoCreateNoScope === ['bound' => true, 'explicit' => true, 'outside' => null, 'traversal' => false]
                  && is_dir("{$noCreateNoScope}/projects/Alpha") === false
                  && $noCreateUnsafeAllRefused === true,
               description: 'prepare(..., create: false) returns true without creating missing storage/projects/<scope> and still returns false on symlinked or 0777 existing ancestors (' . json_encode([$outNoCreateFresh, $outNoCreateNoProjects, $outNoCreateNoScope, $noCreateUnsafe]) . ')'
            );

            // @ 3e. Relative dot-segment BOOTGLY_STORAGE_DIR ('./', '.', './.', '../storage/', './../storage/', '../link-storage/', '')
            $relDotStorage = "{$scratch}/rel-dot/storage";
            $relDotBareStorage = "{$scratch}/rel-dot-bare/storage";
            $relDotDoubleStorage = "{$scratch}/rel-dot-double/storage";
            $relDotOther = "{$scratch}/rel-dot/other";
            mkdir("{$relDotStorage}/projects/UnsafeApp", 0755, true);
            chmod($relDotStorage, 0755);
            chmod("{$relDotStorage}/projects", 0755);
            chmod("{$relDotStorage}/projects/UnsafeApp", 0777);
            mkdir("{$relDotBareStorage}/projects/UnsafeApp", 0755, true);
            chmod($relDotBareStorage, 0755);
            chmod("{$relDotBareStorage}/projects", 0755);
            chmod("{$relDotBareStorage}/projects/UnsafeApp", 0777);
            mkdir("{$relDotDoubleStorage}/projects/SafeApp", 0755, true);
            mkdir("{$relDotDoubleStorage}/projects/UnsafeApp", 0755, true);
            chmod($relDotDoubleStorage, 0755);
            chmod("{$relDotDoubleStorage}/projects", 0755);
            chmod("{$relDotDoubleStorage}/projects/SafeApp", 0700);
            chmod("{$relDotDoubleStorage}/projects/UnsafeApp", 0777);
            mkdir($relDotOther, 0755, true);
            chmod($relDotOther, 0755);

            $relUpStorage = "{$scratch}/rel-up/storage";
            $relUpSub = "{$scratch}/rel-up/sub";
            $relUpOther = "{$scratch}/rel-up/other";
            mkdir("{$relUpStorage}/projects/UnsafeApp", 0755, true);
            chmod($relUpStorage, 0755);
            chmod("{$relUpStorage}/projects", 0755);
            chmod("{$relUpStorage}/projects/UnsafeApp", 0777);
            mkdir($relUpSub, 0755, true);
            chmod($relUpSub, 0755);
            mkdir($relUpOther, 0755, true);
            chmod($relUpOther, 0755);

            $relLinkReal = "{$scratch}/rel-link/real-storage";
            $relLinkSub = "{$scratch}/rel-link/sub";
            mkdir("{$relLinkReal}/projects/SafeApp", 0755, true);
            chmod($relLinkReal, 0755);
            chmod("{$relLinkReal}/projects", 0755);
            chmod("{$relLinkReal}/projects/SafeApp", 0700);
            mkdir($relLinkSub, 0755, true);
            chmod($relLinkSub, 0755);
            symlink($relLinkReal, "{$scratch}/rel-link/link-storage");

            $runRelative = static function (string $cwd, string $storageConst, string $body, array $extra = []) use ($contextFile): mixed {
               $script = 'chdir($argv[2]);'
                  . ' define("BOOTGLY_STORAGE_DIR", $argv[3]);'
                  . ' require $argv[1];'
                  . " {$body}";
               $command = escapeshellarg(PHP_BINARY)
                  . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
                  . ' ' . escapeshellarg($contextFile)
                  . ' ' . escapeshellarg($cwd)
                  . ' ' . escapeshellarg($storageConst);
               foreach ($extra as $arg) {
                  $command .= ' ' . escapeshellarg($arg);
               }
               $out = trim((string) shell_exec($command));

               return json_decode($out, true);
            };

            $relDotProbe = <<<'PHP'
            $absStorage = getcwd();
            $other = $argv[4];
            $dotSafe = Bootgly\ABI\Context::prepare('./projects/SafeApp/ok.txt');
            $plainSafe = Bootgly\ABI\Context::prepare('projects/SafeApp/ok.txt', create: false);
            $absSafe = Bootgly\ABI\Context::prepare("{$absStorage}/projects/SafeApp/ok.txt", create: false);
            $rootOk = Bootgly\ABI\Context::prepare('./ok.txt', create: false);
            $dotOnly = Bootgly\ABI\Context::prepare('.', create: false);
            $dotUnsafe = Bootgly\ABI\Context::prepare('./projects/UnsafeApp/pwned.txt', create: false);
            $absUnsafe = Bootgly\ABI\Context::prepare("{$absStorage}/projects/UnsafeApp/pwned.txt", create: false);
            $trav = Bootgly\ABI\Context::prepare('./projects/../outside', create: false);
            $outside = Bootgly\ABI\Context::prepare("{$other}/projects/ok.txt", create: false);
            Bootgly\ABI\Context::bind('BoundApp');
            $bound = Bootgly\ABI\Context::prepare();
            $safeStat = @lstat("{$absStorage}/projects/SafeApp");
            echo json_encode([
               'dotSafe' => $dotSafe,
               'plainSafe' => $plainSafe,
               'absSafe' => $absSafe,
               'rootOk' => $rootOk,
               'dotOnly' => $dotOnly,
               'dotUnsafe' => $dotUnsafe,
               'absUnsafe' => $absUnsafe,
               'trav' => $trav,
               'outside' => $outside,
               'bound' => $bound,
               'safeMode' => is_array($safeStat) ? decoct($safeStat['mode'] & 07777) : null,
               'boundExists' => is_dir("{$absStorage}/projects/BoundApp"),
            ]);
            PHP;

            $outRelDotSlash = $runRelative($relDotStorage, './', $relDotProbe, [$relDotOther]);
            $outRelDotBare = $runRelative($relDotBareStorage, '.', $relDotProbe, [$relDotOther]);

            $relDotDoubleProbe = <<<'PHP'
            echo json_encode([
               'dotSafe' => Bootgly\ABI\Context::prepare('./projects/SafeApp/ok.txt', create: false),
               'plainSafe' => Bootgly\ABI\Context::prepare('projects/SafeApp/ok.txt', create: false),
               'dotUnsafe' => Bootgly\ABI\Context::prepare('./projects/UnsafeApp/pwned.txt', create: false),
               'trav' => Bootgly\ABI\Context::prepare('./projects/../outside', create: false),
            ]);
            PHP;
            $outRelDotDouble = $runRelative($relDotDoubleStorage, './.', $relDotDoubleProbe);

            $relUpProbe = <<<'PHP'
            $absStorage = realpath('../storage');
            $other = $argv[4];
            $relSafe = Bootgly\ABI\Context::prepare('../storage/projects/SafeApp/ok.txt');
            $absSafe = Bootgly\ABI\Context::prepare("{$absStorage}/projects/SafeApp/ok.txt", create: false);
            $dotUpSafe = Bootgly\ABI\Context::prepare('./../storage/projects/SafeApp/ok.txt', create: false);
            $dotUpDoubleSafe = Bootgly\ABI\Context::prepare('././../storage/projects/SafeApp/ok.txt', create: false);
            $relRootOk = Bootgly\ABI\Context::prepare('../storage/ok.txt', create: false);
            $relRootOnly = Bootgly\ABI\Context::prepare('../storage', create: false);
            $relUnsafe = Bootgly\ABI\Context::prepare('../storage/projects/UnsafeApp/pwned.txt', create: false);
            $dotUpUnsafe = Bootgly\ABI\Context::prepare('./../storage/projects/UnsafeApp/ok.txt', create: false);
            $absUnsafe = Bootgly\ABI\Context::prepare("{$absStorage}/projects/UnsafeApp/pwned.txt", create: false);
            $travProjects = Bootgly\ABI\Context::prepare('../storage/projects/../outside', create: false);
            $dotUpTrav = Bootgly\ABI\Context::prepare('./../storage/projects/../outside', create: false);
            $travScope = Bootgly\ABI\Context::prepare('../storage/projects/SafeApp/../outside', create: false);
            $travDetour = Bootgly\ABI\Context::prepare('../other/../storage/projects/SafeApp/ok.txt', create: false);
            $relOther = Bootgly\ABI\Context::prepare('../other/projects/ok.txt', create: false);
            $absOther = Bootgly\ABI\Context::prepare("{$other}/projects/ok.txt", create: false);
            $safeStat = @lstat("{$absStorage}/projects/SafeApp");
            echo json_encode([
               'relSafe' => $relSafe,
               'absSafe' => $absSafe,
               'dotUpSafe' => $dotUpSafe,
               'dotUpDoubleSafe' => $dotUpDoubleSafe,
               'relRootOk' => $relRootOk,
               'relRootOnly' => $relRootOnly,
               'relUnsafe' => $relUnsafe,
               'dotUpUnsafe' => $dotUpUnsafe,
               'absUnsafe' => $absUnsafe,
               'travProjects' => $travProjects,
               'dotUpTrav' => $dotUpTrav,
               'travScope' => $travScope,
               'travDetour' => $travDetour,
               'relOther' => $relOther,
               'absOther' => $absOther,
               'safeMode' => is_array($safeStat) ? decoct($safeStat['mode'] & 07777) : null,
            ]);
            PHP;

            $outRelUp = $runRelative($relUpSub, '../storage/', $relUpProbe, [$relUpOther]);

            $relDotUpProbe = <<<'PHP'
            echo json_encode([
               'lexicalSafe' => Bootgly\ABI\Context::prepare('../storage/projects/SafeApp/ok.txt', create: false),
               'rawSafe' => Bootgly\ABI\Context::prepare('./../storage/projects/SafeApp/ok.txt', create: false),
               'lexicalUnsafe' => Bootgly\ABI\Context::prepare('../storage/projects/UnsafeApp/pwned.txt', create: false),
               'lexicalTrav' => Bootgly\ABI\Context::prepare('../storage/projects/../outside', create: false),
            ]);
            PHP;
            $outRelDotUp = $runRelative($relUpSub, './../storage/', $relDotUpProbe);

            $emptyStorageProbe = <<<'PHP'
            Bootgly\ABI\Context::reset();
            $anchor = Bootgly\ABI\Context::anchor();
            $explicit = Bootgly\ABI\Context::prepare('projects/UnsafeApp/x.txt', create: false);
            $unbound = Bootgly\ABI\Context::prepare();
            Bootgly\ABI\Context::bind('Alpha');
            $bound = Bootgly\ABI\Context::prepare();
            echo json_encode([
               'anchor' => $anchor,
               'explicit' => $explicit,
               'unbound' => $unbound,
               'bound' => $bound,
            ]);
            PHP;
            $outEmptyStorage = $runRelative($relDotStorage, '', $emptyStorageProbe);

            $relLinkProbe = <<<'PHP'
            Bootgly\ABI\Context::bind('SafeApp');
            echo json_encode([
               'explicit' => Bootgly\ABI\Context::prepare('../link-storage/projects/SafeApp/ok.txt', create: false),
               'bound' => Bootgly\ABI\Context::prepare('', create: false),
            ]);
            PHP;

            $outRelLink = $runRelative($relLinkSub, '../link-storage/', $relLinkProbe);

            $expectedRelDot = [
               'dotSafe' => true,
               'plainSafe' => true,
               'absSafe' => true,
               'rootOk' => null,
               'dotOnly' => null,
               'dotUnsafe' => false,
               'absUnsafe' => false,
               'trav' => false,
               'outside' => null,
               'bound' => true,
               'safeMode' => $expectedScopeMode,
               'boundExists' => true,
            ];
            $expectedRelUp = [
               'relSafe' => true,
               'absSafe' => true,
               'dotUpSafe' => true,
               'dotUpDoubleSafe' => true,
               'relRootOk' => null,
               'relRootOnly' => null,
               'relUnsafe' => false,
               'dotUpUnsafe' => false,
               'absUnsafe' => false,
               'travProjects' => false,
               'dotUpTrav' => false,
               'travScope' => false,
               'travDetour' => false,
               'relOther' => null,
               'absOther' => null,
               'safeMode' => $expectedScopeMode,
            ];

            yield assert(
               assertion: $outRelDotSlash === $expectedRelDot
                  && $outRelDotBare === $expectedRelDot
                  && $outRelDotDouble === ['dotSafe' => true, 'plainSafe' => true, 'dotUnsafe' => false, 'trav' => false]
                  && $outRelUp === $expectedRelUp
                  && $outRelDotUp === ['lexicalSafe' => true, 'rawSafe' => true, 'lexicalUnsafe' => false, 'lexicalTrav' => false]
                  && $outEmptyStorage === ['anchor' => null, 'explicit' => null, 'unbound' => null, 'bound' => null]
                  && $outRelLink === ['explicit' => false, 'bound' => false],
               description: 'prepare() resolves relative dot-segment BOOTGLY_STORAGE_DIR (./, ., ./., ../storage/, ./../storage/, ../link-storage/) lexically against cwd, handles empty constant and ./../storage/... asymmetric paths, prepares healthy scopes, rejects 0777/traversal/symlinked storage, and returns null outside projects (' . json_encode([$outRelDotSlash, $outRelDotBare, $outRelDotDouble, $outRelUp, $outRelDotUp, $outEmptyStorage, $outRelLink]) . ')'
            );

            // @ 3f. Non-leading `..` in BOOTGLY_STORAGE_DIR fails closed and relative BOOTGLY_STORAGE_DIR anchors cwd against chdir() drift
            $nonLeadKit = "{$scratch}/non-lead/kit";
            $nonLeadEvil = "{$scratch}/non-lead/evil";
            mkdir("{$nonLeadKit}/storage/projects/SafeApp", 0755, true);
            mkdir("{$nonLeadEvil}/sub", 0755, true);
            mkdir("{$nonLeadEvil}/storage/projects/SafeApp", 0755, true);
            chmod("{$nonLeadKit}/storage", 0755);
            chmod("{$nonLeadKit}/storage/projects", 0755);
            chmod("{$nonLeadKit}/storage/projects/SafeApp", 0700);
            chmod("{$nonLeadEvil}/storage", 0755);
            chmod("{$nonLeadEvil}/storage/projects", 0755);
            chmod("{$nonLeadEvil}/storage/projects/SafeApp", 0777);
            symlink("{$nonLeadEvil}/sub", "{$nonLeadKit}/link");

            $nonLeadProbe = <<<'PHP'
            $evilStorage = $argv[4];
            Bootgly\ABI\Context::bind('SafeApp');
            echo json_encode([
               'bound' => Bootgly\ABI\Context::prepare('', create: false),
               'rawExplicit' => Bootgly\ABI\Context::prepare(rtrim(BOOTGLY_STORAGE_DIR, '/') . '/projects/SafeApp/ok.txt', create: false),
               'evilExplicit' => Bootgly\ABI\Context::prepare("{$evilStorage}/projects/SafeApp/ok.txt", create: false),
            ]);
            PHP;

            $outNonLeadRel = $runRelative($nonLeadKit, 'link/../storage/', $nonLeadProbe, ["{$nonLeadEvil}/storage"]);
            $outNonLeadAbs = $runRelative($nonLeadKit, "{$nonLeadKit}/link/../storage/", $nonLeadProbe, ["{$nonLeadEvil}/storage"]);

            $nonLeadAnchorProbe = <<<'PHP'
            $evilDir = $argv[4];
            $refused = Bootgly\ABI\Context::prepare('link/../storage/projects/SafeApp/ok.txt', create: false);
            chdir($evilDir);
            echo json_encode([
               'refused' => $refused,
               'anchorAfterChdir' => Bootgly\ABI\Context::anchor(),
            ]);
            PHP;
            $outNonLeadAnchor = $runRelative($nonLeadKit, 'link/../storage/', $nonLeadAnchorProbe, [$nonLeadEvil]);

            $driftKit = "{$scratch}/drift/kit";
            $driftOther = "{$scratch}/drift/other";
            mkdir("{$driftKit}/storage/projects/SafeApp", 0755, true);
            mkdir("{$driftKit}/storage/projects/UnsafeApp", 0755, true);
            mkdir("{$driftOther}/storage/projects/SafeApp", 0755, true);
            chmod("{$driftKit}/storage", 0755);
            chmod("{$driftKit}/storage/projects", 0755);
            chmod("{$driftKit}/storage/projects/SafeApp", 0700);
            chmod("{$driftKit}/storage/projects/UnsafeApp", 0777);
            chmod("{$driftOther}/storage", 0755);
            chmod("{$driftOther}/storage/projects", 0755);
            chmod("{$driftOther}/storage/projects/SafeApp", 0700);

            $driftProbe = <<<'PHP'
            $kitDir = $argv[2];
            $otherDir = $argv[4];
            $beforeSafe = Bootgly\ABI\Context::prepare('storage/projects/SafeApp/ok.txt', create: false);
            chdir($otherDir);
            $anchorAfterChdir = Bootgly\ABI\Context::anchor();
            $afterAbsUnsafe = Bootgly\ABI\Context::prepare("{$kitDir}/storage/projects/UnsafeApp/pwned.txt", create: false);
            $afterAbsSafe = Bootgly\ABI\Context::prepare("{$kitDir}/storage/projects/SafeApp/ok.txt", create: false);
            $afterRelOther = Bootgly\ABI\Context::prepare('storage/projects/SafeApp/ok.txt', create: false);
            $afterRelBack = Bootgly\ABI\Context::prepare('../kit/storage/projects/UnsafeApp/pwned.txt', create: false);
            Bootgly\ABI\Context::bind('UnsafeApp');
            $afterBoundUnsafe = Bootgly\ABI\Context::prepare('', create: false);
            echo json_encode([
               'beforeSafe' => $beforeSafe,
               'anchorAfterChdir' => $anchorAfterChdir,
               'afterAbsUnsafe' => $afterAbsUnsafe,
               'afterAbsSafe' => $afterAbsSafe,
               'afterRelOther' => $afterRelOther,
               'afterRelBack' => $afterRelBack,
               'afterBoundUnsafe' => $afterBoundUnsafe,
            ]);
            PHP;
            $outDrift = $runRelative($driftKit, 'storage/', $driftProbe, [$driftOther]);

            $absAnchorProbe = <<<'PHP'
            $before = Bootgly\ABI\Context::anchor();
            Bootgly\ABI\Context::bind('SafeApp');
            Bootgly\ABI\Context::locate('files');
            echo json_encode([
               'before' => $before,
               'after' => Bootgly\ABI\Context::anchor(),
            ]);
            PHP;
            $outAbsAnchor = $runRelative($driftKit, "{$driftKit}/storage/", $absAnchorProbe);
            $outRootAnchor = $runRelative($driftKit, '/', $absAnchorProbe);

            $eagerBindProbe = <<<'PHP'
            $kitDir = $argv[2];
            $otherDir = $argv[4];
            Bootgly\ABI\Context::bind('UnsafeApp');
            chdir($otherDir);
            $anchorAfterChdir = Bootgly\ABI\Context::anchor();
            Bootgly\ABI\Context::reset();
            $anchorAfterReset = Bootgly\ABI\Context::anchor();
            $prepareUnsafe = Bootgly\ABI\Context::prepare("{$kitDir}/storage/projects/UnsafeApp/ok.txt", create: false);
            echo json_encode([
               'anchorAfterChdir' => $anchorAfterChdir,
               'anchorAfterReset' => $anchorAfterReset,
               'prepareUnsafe' => $prepareUnsafe,
            ]);
            PHP;
            $outEagerBind = $runRelative($driftKit, 'storage/', $eagerBindProbe, [$driftOther]);

            $eagerLocateProbe = <<<'PHP'
            $kitDir = $argv[2];
            $otherDir = $argv[4];
            $located = Bootgly\ABI\Context::locate('files');
            chdir($otherDir);
            $anchorAfterChdir = Bootgly\ABI\Context::anchor();
            Bootgly\ABI\Context::reset();
            $anchorAfterReset = Bootgly\ABI\Context::anchor();
            $prepareUnsafe = Bootgly\ABI\Context::prepare("{$kitDir}/storage/projects/UnsafeApp/ok.txt", create: false);
            echo json_encode([
               'located' => $located,
               'anchorAfterChdir' => $anchorAfterChdir,
               'anchorAfterReset' => $anchorAfterReset,
               'prepareUnsafe' => $prepareUnsafe,
            ]);
            PHP;
            $outEagerLocate = $runRelative($driftKit, 'storage/', $eagerLocateProbe, [$driftOther]);

            yield assert(
               assertion: $outNonLeadRel === ['bound' => false, 'rawExplicit' => false, 'evilExplicit' => false]
                  && $outNonLeadAbs === ['bound' => false, 'rawExplicit' => false, 'evilExplicit' => false]
                  && $outNonLeadAnchor === ['refused' => false, 'anchorAfterChdir' => $nonLeadKit]
                  && $outAbsAnchor === ['before' => null, 'after' => null]
                  && $outRootAnchor === ['before' => null, 'after' => null]
                  && $outEagerBind === [
                     'anchorAfterChdir' => $driftKit,
                     'anchorAfterReset' => $driftKit,
                     'prepareUnsafe' => false,
                  ]
                  && $outEagerLocate === [
                     'located' => 'storage/files',
                     'anchorAfterChdir' => $driftKit,
                     'anchorAfterReset' => $driftKit,
                     'prepareUnsafe' => false,
                  ]
                  && $outDrift === [
                     'beforeSafe' => true,
                     'anchorAfterChdir' => $driftKit,
                     'afterAbsUnsafe' => false,
                     'afterAbsSafe' => true,
                     'afterRelOther' => null,
                     'afterRelBack' => false,
                     'afterBoundUnsafe' => false,
                  ],
               description: 'prepare() fails closed on non-leading .. in relative/absolute BOOTGLY_STORAGE_DIR, Context::anchor() returns null for absolute storage, and bind()/locate()/prepare() eagerly anchor relative storage against chdir() drift and reset() (' . json_encode([$outNonLeadRel, $outNonLeadAbs, $outNonLeadAnchor, $outAbsAnchor, $outRootAnchor, $outEagerBind, $outEagerLocate, $outDrift]) . ')'
            );

            // @ 4. UID-0 mode rules under unshare --user --map-root-user (when available)
            $canUnshare = trim((string) shell_exec(
               'unshare --user --map-root-user ' . escapeshellarg(PHP_BINARY)
               . ' -d opcache.jit=0 -r ' . escapeshellarg('exit((function_exists("posix_geteuid") && posix_geteuid() === 0) ? 0 : 1);')
               . ' >/dev/null 2>&1 && echo ok'
            )) === 'ok';
            if ($canUnshare === true) {
               $rootFresh = "{$scratch}/root-fresh/storage";
               $rootPlain = "{$scratch}/root-plain";
               $rootSticky = "{$scratch}/root-sticky";
               $rootGroup = "{$scratch}/root-group";
               mkdir($rootPlain, 0755, true);
               chmod($rootPlain, 0755);
               mkdir($rootSticky, 0755, true);
               chmod($rootSticky, 01775);
               mkdir($rootGroup, 0755, true);
               chmod($rootGroup, 0775);

               $rootProbe = <<<'PHP'
               umask(0077);
               Bootgly\ABI\Context::bind('RootApp');
               $ok = Bootgly\ABI\Context::prepare();
               $sStat = @lstat($storage);
               $pStat = @lstat("{$storage}/projects");
               $rStat = @lstat("{$storage}/projects/RootApp");
               echo json_encode([
                  'euid' => posix_geteuid(),
                  'ok' => $ok,
                  'storage' => is_array($sStat) ? decoct($sStat['mode'] & 07777) : null,
                  'projects' => is_array($pStat) ? decoct($pStat['mode'] & 07777) : null,
                  'rootApp' => is_array($rStat) ? decoct($rStat['mode'] & 07777) : null,
               ]);
               PHP;

               $outRootFresh = $run($rootFresh, $rootProbe, asRoot: true);
               $outRootPlain = $run($rootPlain, $rootProbe, asRoot: true);
               $outRootSticky = $run($rootSticky, $rootProbe, asRoot: true);
               $outRootGroup = $run($rootGroup, $rootProbe, asRoot: true);

               yield assert(
                  assertion: $outRootFresh === ['euid' => 0, 'ok' => true, 'storage' => '755', 'projects' => '755', 'rootApp' => '755']
                     && $outRootPlain === ['euid' => 0, 'ok' => true, 'storage' => '755', 'projects' => '755', 'rootApp' => '755']
                     && $outRootSticky === ['euid' => 0, 'ok' => true, 'storage' => '1775', 'projects' => '1775', 'rootApp' => '755']
                     && $outRootGroup === ['euid' => 0, 'ok' => false, 'storage' => '775', 'projects' => null, 'rootApp' => null],
                  description: 'as UID 0, prepare() creates 0755 RootApp under fresh/plain 0755 storage, 1775 projects + 0755 RootApp under 1775 storage, and refuses non-sticky 0775 storage (' . json_encode([$outRootFresh, $outRootPlain, $outRootSticky, $outRootGroup]) . ')'
               );
            }

            // @ 4b. Userns trust() contract: unmapped uid_map, mapped nobody (65534), unmapped host-root, dropped CAP_DAC_OVERRIDE, and non-root EUID=1
            $trustRand = bin2hex(random_bytes(8));
            if ($canUnshare === true) {
               $plainTrustScript = <<<'PHP'
               $contextFile = $argv[1];
               $rand = $argv[2];
               $probe = 'define("BOOTGLY_STORAGE_DIR", $argv[2]);'
                  . ' require $argv[1];'
                  . ' Bootgly\ABI\Context::bind("HealthyApp");'
                  . ' echo json_encode(["euid" => posix_geteuid(), "ok" => Bootgly\ABI\Context::prepare("", create: false)]);';
               $usrStorage = "/usr/bootgly-nonexistent-{$rand}/storage/";
               $baseCmd = escapeshellarg(PHP_BINARY)
                  . ' -d opcache.jit=0 -r ' . escapeshellarg($probe)
                  . ' ' . escapeshellarg($contextFile)
                  . ' ' . escapeshellarg($usrStorage);
               $plainUsr = json_decode(trim((string) shell_exec($baseCmd)), true);
               $canDropCap = trim((string) shell_exec('setpriv --inh-caps -dac_override --bounding-set -dac_override true 2>/dev/null && echo ok')) === 'ok';
               $plainUsrNoCap = $canDropCap === true
                  ? json_decode(trim((string) shell_exec("setpriv --inh-caps -dac_override --bounding-set -dac_override {$baseCmd}")), true)
                  : null;
               echo json_encode([
                  'plainUsr' => $plainUsr,
                  'canDropCap' => $canDropCap,
                  'plainUsrNoCap' => $plainUsrNoCap,
               ]);
               PHP;

               $plainTrustCmd = 'unshare --user --map-root-user '
                  . escapeshellarg(PHP_BINARY)
                  . ' -d opcache.jit=0 -r ' . escapeshellarg($plainTrustScript)
                  . ' ' . escapeshellarg($contextFile)
                  . ' ' . escapeshellarg($trustRand);
               $outPlainTrust = json_decode(trim((string) shell_exec($plainTrustCmd)), true);

               yield assert(
                  assertion: is_array($outPlainTrust) === true
                     && $outPlainTrust['plainUsr'] === ['euid' => 0, 'ok' => true]
                     && (
                        $outPlainTrust['canDropCap'] === false
                        || $outPlainTrust['plainUsrNoCap'] === ['euid' => 0, 'ok' => true]
                     ),
                  description: 'under plain unshare --user --map-root-user (unmapped uid_map), prepare("", create: false) accepts unmapped host-root /usr ancestor even without CAP_DAC_OVERRIDE (' . json_encode($outPlainTrust) . ')'
               );
            }

            // ! Guard --map-auto behind plain unshare (on hosts where seccomp denies CLONE_NEWUSER,
            //   util-linux `unshare --map-auto` can orphan its helper child on an eventfd) and
            //   probe real chown(65534)/chown(0) so AppArmor unprivileged_userns skips cleanly.
            $canUnshareAuto = false;
            if ($canUnshare === true) {
               $chownProbe = "{$scratch}/unshare-auto-probe";
               mkdir($chownProbe, 0755, true);
               try {
                  $probeCode = 'exit(('
                     . 'function_exists("posix_geteuid")'
                     . ' && posix_geteuid() === 0'
                     . ' && is_string($m = @file_get_contents("/proc/self/uid_map"))'
                     . ' && str_contains($m, "65536")'
                     . ' && @chown($argv[1], 65534) === true'
                     . ' && @chown($argv[1], 0) === true'
                     . ') ? 0 : 1);';
                  $canUnshareAuto = trim((string) shell_exec(
                     'unshare --user --map-root-user --map-auto ' . escapeshellarg(PHP_BINARY)
                     . ' -d opcache.jit=0 -r ' . escapeshellarg($probeCode)
                     . ' ' . escapeshellarg($chownProbe)
                     . ' >/dev/null 2>&1 && echo ok'
                  )) === 'ok';
               }
               finally {
                  @rmdir($chownProbe);
               }
            }
            if ($canUnshareAuto === true) {
               $nobodyLab = "{$scratch}/userns-nobody";
               mkdir($nobodyLab, 0755, true);
               chmod($nobodyLab, 0755);

               $nobodyScript = <<<'PHP'
               $contextFile = $argv[1];
               $lab = $argv[2];
               $rand = $argv[3];
               $scratchDir = dirname($lab);
               $scratchStat = @lstat($scratchDir);
               $scratchOrigMode = is_array($scratchStat) ? ($scratchStat['mode'] & 07777) : 0700;

               $storageVictim = "{$lab}/victim-scope/storage";
               $storageProjects = "{$lab}/victim-projects/storage";
               $storageRoot = "{$lab}/victim-root/storage";
               $storageParent = "{$lab}/victim-parent/storage";
               $storageStickyParent = "{$lab}/victim-sticky-parent/storage";
               $storageHealthy = "{$lab}/healthy/storage";
               $reuidContext = "{$lab}/Context.php";

               $runChild = static function (
                  string $storagePath,
                  string $scope,
                  bool $create = true,
                  string $prefix = ''
               ) use ($contextFile): mixed {
                  $code = 'define("BOOTGLY_STORAGE_DIR", $argv[2]);'
                     . ' require $argv[1];'
                     . ' Bootgly\ABI\Context::bind($argv[3]);'
                     . ' $create = $argv[4] === "1";'
                     . ' echo json_encode(Bootgly\ABI\Context::prepare("", create: $create));';
                  $cmd = $prefix
                     . escapeshellarg(PHP_BINARY)
                     . ' -d opcache.jit=0 -r ' . escapeshellarg($code)
                     . ' ' . escapeshellarg($contextFile)
                     . ' ' . escapeshellarg(rtrim($storagePath, '/') . '/')
                     . ' ' . escapeshellarg($scope)
                     . ' ' . escapeshellarg($create ? '1' : '0');

                  return json_decode(trim((string) shell_exec($cmd)), true);
               };

               $cleanup = static function (string $path) use (&$cleanup): void {
                  if (is_link($path) === true) {
                     @unlink($path);

                     return;
                  }
                  if (is_dir($path) === true) {
                     @chown($path, 0);
                     @chmod($path, 0700);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $cleanup("{$path}/{$entry}");
                     }
                     @rmdir($path);

                     return;
                  }
                  @chown($path, 0);
                  @unlink($path);
               };

               $chowned = [];
               try {
                  mkdir("{$storageVictim}/projects/VictimApp", 0755, true);
                  chmod($storageVictim, 0755);
                  chmod("{$storageVictim}/projects", 0755);
                  chmod("{$storageVictim}/projects/VictimApp", 0755);
                  chown("{$storageVictim}/projects/VictimApp", 65534);
                  $chowned[] = "{$storageVictim}/projects/VictimApp";

                  mkdir("{$storageProjects}/projects", 0755, true);
                  chmod($storageProjects, 0755);
                  chmod("{$storageProjects}/projects", 0755);
                  chown("{$storageProjects}/projects", 65534);
                  $chowned[] = "{$storageProjects}/projects";

                  mkdir($storageRoot, 0755, true);
                  chmod($storageRoot, 0755);
                  chown($storageRoot, 65534);
                  $chowned[] = $storageRoot;

                  mkdir(dirname($storageParent), 0755, true);
                  chmod(dirname($storageParent), 0755);
                  chown(dirname($storageParent), 65534);
                  $chowned[] = dirname($storageParent);

                  mkdir(dirname($storageStickyParent), 0755, true);
                  chmod(dirname($storageStickyParent), 01777);
                  chown(dirname($storageStickyParent), 65534);
                  $chowned[] = dirname($storageStickyParent);

                  $victimStat = @lstat("{$storageVictim}/projects/VictimApp");
                  $rootStat = @lstat('/');
                  $usrStat = @lstat('/usr');
                  $rootUid = is_array($rootStat) ? (int) $rootStat['uid'] : 0;
                  $usrUid = is_array($usrStat) ? (int) $usrStat['uid'] : null;
                  $usrWritable = is_writable('/usr');

                  $unmappedHostUsr = $runChild("/usr/bootgly-nonexistent-{$rand}/storage", 'HealthyApp', create: false);

                  $canDropCap = trim((string) shell_exec('setpriv --inh-caps -dac_override --bounding-set -dac_override true 2>/dev/null && echo ok')) === 'ok';
                  $capDropTop = null;
                  $capDropParent = null;
                  if ($canDropCap === true) {
                     $capPrefix = 'setpriv --inh-caps -dac_override --bounding-set -dac_override ';
                     $capDropTop = $runChild("/bootgly-nonexistent-top-{$rand}/storage", 'HealthyApp', create: false, prefix: $capPrefix);
                     $capParentCode = 'define("BOOTGLY_STORAGE_DIR", $argv[2]);'
                        . ' require $argv[1];'
                        . ' Bootgly\ABI\Context::bind("VictimApp");'
                        . ' $parent = dirname(rtrim($argv[2], "/"));'
                        . ' clearstatcache(true, $parent);'
                        . ' echo json_encode(["euid" => posix_geteuid(), "parentWritable" => is_writable($parent), "ok" => Bootgly\ABI\Context::prepare("", create: false)]);';
                     $capParentCmd = $capPrefix
                        . escapeshellarg(PHP_BINARY)
                        . ' -d opcache.jit=0 -r ' . escapeshellarg($capParentCode)
                        . ' ' . escapeshellarg($contextFile)
                        . ' ' . escapeshellarg("{$storageParent}/");
                     $capDropParent = json_decode(trim((string) shell_exec($capParentCmd)), true);
                  }

                  $canReuid = trim((string) shell_exec('setpriv --reuid 1 --regid 1 --clear-groups true 2>/dev/null && echo ok')) === 'ok';
                  $reuidTmp = null;
                  $reuidTop = null;
                  $reuidParent = null;
                  $reuidStickyParent = null;
                  if ($canReuid === true) {
                     chmod($scratchDir, 0755);
                     copy($contextFile, $reuidContext);
                     chmod($reuidContext, 0644);
                     $reuidPrefix = 'setpriv --reuid 1 --regid 1 --clear-groups ';
                     $reuidCode = 'define("BOOTGLY_STORAGE_DIR", $argv[2]);'
                        . ' require $argv[1];'
                        . ' Bootgly\ABI\Context::bind($argv[3]);'
                        . ' $parent = dirname(rtrim($argv[2], "/"));'
                        . ' $st = @lstat($parent);'
                        . ' echo json_encode(["euid" => posix_geteuid(), "parentUid" => is_array($st) ? (int) $st["uid"] : null, "ok" => Bootgly\ABI\Context::prepare("", create: false)]);';
                     $runReuid = static function (string $storagePath, string $scope) use ($reuidPrefix, $reuidCode, $reuidContext): mixed {
                        $cmd = $reuidPrefix
                           . escapeshellarg(PHP_BINARY)
                           . ' -d opcache.jit=0 -r ' . escapeshellarg($reuidCode)
                           . ' ' . escapeshellarg($reuidContext)
                           . ' ' . escapeshellarg(rtrim($storagePath, '/') . '/')
                           . ' ' . escapeshellarg($scope);

                        return json_decode(trim((string) shell_exec($cmd)), true);
                     };
                     $reuidTmp = $runReuid("/tmp/bootgly-nonexistent-{$rand}/storage", 'HealthyApp');
                     $reuidTop = $runReuid("/bootgly-nonexistent-top-{$rand}/storage", 'HealthyApp');
                     $reuidParent = $runReuid($storageParent, 'VictimApp');
                     $reuidStickyParent = $runReuid($storageStickyParent, 'VictimApp');
                  }

                  echo json_encode([
                     'victimUid' => is_array($victimStat) ? (int) $victimStat['uid'] : null,
                     'victimScope' => $runChild($storageVictim, 'VictimApp'),
                     'victimProjects' => $runChild($storageProjects, 'VictimApp'),
                     'victimRoot' => $runChild($storageRoot, 'VictimApp'),
                     'victimParent' => $runChild($storageParent, 'VictimApp'),
                     'healthyFresh' => $runChild($storageHealthy, 'HealthyApp'),
                     'rootUid' => $rootUid,
                     'usrUid' => $usrUid,
                     'usrWritable' => $usrWritable,
                     'unmappedHostUsr' => $unmappedHostUsr,
                     'canDropCap' => $canDropCap,
                     'capDropTop' => $capDropTop,
                     'capDropParent' => $capDropParent,
                     'canReuid' => $canReuid,
                     'reuidTmp' => $reuidTmp,
                     'reuidTop' => $reuidTop,
                     'reuidParent' => $reuidParent,
                     'reuidStickyParent' => $reuidStickyParent,
                  ]);
               }
               finally {
                  foreach ($chowned as $dir) {
                     @chown($dir, 0);
                  }
                  $cleanup($lab);
                  @chmod($scratchDir, $scratchOrigMode);
               }
               PHP;

               $nobodyCommand = 'unshare --user --map-root-user --map-auto '
                  . escapeshellarg(PHP_BINARY)
                  . ' -d opcache.jit=0 -r ' . escapeshellarg($nobodyScript)
                  . ' ' . escapeshellarg($contextFile)
                  . ' ' . escapeshellarg($nobodyLab)
                  . ' ' . escapeshellarg($trustRand);
               $outNobody = json_decode(trim((string) shell_exec($nobodyCommand)), true);

               yield assert(
                  assertion: is_array($outNobody) === true
                     && $outNobody['victimUid'] === 65534
                     && $outNobody['victimScope'] === false
                     && $outNobody['victimProjects'] === false
                     && $outNobody['victimRoot'] === false
                     && $outNobody['victimParent'] === false
                     && $outNobody['healthyFresh'] === true
                     && (
                        $outNobody['rootUid'] === 0
                        || ($outNobody['usrUid'] === $outNobody['rootUid'] && $outNobody['usrWritable'] === false)
                     )
                     && $outNobody['unmappedHostUsr'] === true
                     && (
                        $outNobody['canDropCap'] === false
                        || (
                           $outNobody['capDropTop'] === true
                           && $outNobody['capDropParent'] === ['euid' => 0, 'parentWritable' => false, 'ok' => false]
                        )
                     )
                     && (
                        $outNobody['canReuid'] === false
                        || (
                           $outNobody['reuidTmp'] === ['euid' => 1, 'parentUid' => null, 'ok' => true]
                           && $outNobody['reuidTop'] === ['euid' => 1, 'parentUid' => null, 'ok' => true]
                           && $outNobody['reuidParent'] === ['euid' => 1, 'parentUid' => 65534, 'ok' => false]
                           && $outNobody['reuidStickyParent'] === ['euid' => 1, 'parentUid' => 65534, 'ok' => false]
                        )
                     )
                     && is_dir($nobodyLab) === false,
                  description: 'under unshare --user --map-root-user --map-auto, prepare() refuses mapped nobody (65534) across storage ancestors, dropped CAP_DAC_OVERRIDE, and non-root EUID=1 while trusting unmapped host-root /usr, /, and sticky /tmp (' . json_encode($outNobody) . ')'
               );
            }

            // @ 5. Project-local Context::$root precedence, validation, identify(), prepare() ancestors, Context::$reason & chmod +t guidance
            $localKit = "{$scratch}/local-kit/storage";
            $localProj = "{$scratch}/local-proj";
            mkdir($localKit, 0755, true);
            mkdir($localProj, 0755, true);

            $localProbe = <<<PHP
            \$localRoot = '{$localProj}/storage';

            // Reject invalid \$root values and empty slug with non-empty \$root
            \$invalidRoots = ['', '/..', '/a/../b', 'relative/storage', '/', "/bad\\0root", "/bad\\nroot"];
            \$rejected = 0;
            foreach (\$invalidRoots as \$index => \$bad) {
               try {
                  if (\$index === 0) {
                     Bootgly\ABI\Context::bind('', '/valid/storage');
                  }
                  else {
                     Bootgly\ABI\Context::bind('LocalApp', \$bad);
                  }
               }
               catch (InvalidArgumentException) {
                  \$rejected++;
               }
            }

            // Bind with trailing-slash normalization; \$root wins over BOOTGLY_STORAGE_DIR
            Bootgly\ABI\Context::bind('LocalApp', "{\$localRoot}/./");
            \$rootProp = Bootgly\ABI\Context::\$root;
            \$located = Bootgly\ABI\Context::locate('logs/app.log');
            \$locatedRoot = Bootgly\ABI\Context::locate();
            \$identity = Bootgly\ABI\Context::identify();
            \$prepared = Bootgly\ABI\Context::prepare();
            \$reasonAfterOk = Bootgly\ABI\Context::\$reason;
            \$localStat = @lstat(\$localRoot);
            \$localMode = is_array(\$localStat) ? decoct(\$localStat['mode'] & 07777) : null;
            \$kitProjectsExists = is_dir('{$localKit}/projects');

            // prepare() traversal, relative path inside local root, outside path, and create: false
            \$escapeOk = Bootgly\ABI\Context::prepare("{\$localRoot}/../escape");
            \$prevCwd = getcwd();
            @chdir('{$localProj}');
            \$relativeOk = Bootgly\ABI\Context::prepare('storage/files');
            if (is_string(\$prevCwd)) {
               @chdir(\$prevCwd);
            }
            \$outsideOk = Bootgly\ABI\Context::prepare('/outside/path');
            \$absentLocalRoot = '{$localProj}/absent-storage';
            Bootgly\ABI\Context::bind('AbsentLocal', \$absentLocalRoot);
            \$noCreateOk = Bootgly\ABI\Context::prepare('', create: false);
            \$absentStillMissing = is_dir(\$absentLocalRoot) === false;

            // reset() clears project, root and reason
            Bootgly\ABI\Context::reset();
            \$resetOk = Bootgly\ABI\Context::\$project === ''
               && Bootgly\ABI\Context::\$root === ''
               && Bootgly\ABI\Context::\$reason === '';

            // bind('') clears both project and root
            Bootgly\ABI\Context::bind('LocalApp', \$localRoot);
            Bootgly\ABI\Context::bind('');
            \$clearedOk = Bootgly\ABI\Context::\$project === '' && Bootgly\ABI\Context::\$root === '';

            echo json_encode([
               'rejected' => \$rejected,
               'expectedRejected' => count(\$invalidRoots),
               'rootProp' => \$rootProp,
               'located' => \$located,
               'locatedRoot' => \$locatedRoot,
               'identity' => \$identity,
               'prepared' => \$prepared,
               'reasonAfterOk' => \$reasonAfterOk,
               'localMode' => \$localMode,
               'kitProjectsExists' => \$kitProjectsExists,
               'escapeOk' => \$escapeOk,
               'relativeOk' => \$relativeOk,
               'outsideOk' => \$outsideOk,
               'noCreateOk' => \$noCreateOk,
               'absentStillMissing' => \$absentStillMissing,
               'resetOk' => \$resetOk,
               'clearedOk' => \$clearedOk,
            ]);
            PHP;
            $outLocal = $run($localKit, $localProbe);

            yield assert(
               assertion: is_array($outLocal)
                  && $outLocal['rejected'] === $outLocal['expectedRejected']
                  && $outLocal['rootProp'] === "{$localProj}/storage/"
                  && $outLocal['located'] === "{$localProj}/storage/logs/app.log"
                  && $outLocal['locatedRoot'] === "{$localProj}/storage/"
                  && $outLocal['identity'] === "{$localProj}/storage\0LocalApp"
                  && $outLocal['prepared'] === true
                  && $outLocal['reasonAfterOk'] === ''
                  && $outLocal['localMode'] === $expectedScopeMode
                  && $outLocal['kitProjectsExists'] === false
                  && $outLocal['escapeOk'] === false
                  && $outLocal['relativeOk'] === true
                  && $outLocal['outsideOk'] === null
                  && $outLocal['noCreateOk'] === true
                  && $outLocal['absentStillMissing'] === true
                  && $outLocal['resetOk'] === true
                  && $outLocal['clearedOk'] === true,
               description: 'Context::bind() validates and normalizes $root, takes precedence over BOOTGLY_STORAGE_DIR, scopes identify()/prepare(), and reset()/bind("") clear $project/$root/$reason (' . json_encode($outLocal) . ')'
            );

            // @ 5b. Unbooted Context::$root works without BOOTGLY_STORAGE_DIR
            $unbootedRootScript = 'require $argv[1];'
               . ' Bootgly\ABI\Context::bind("Solo", $argv[2]);'
               . ' $ok = Bootgly\ABI\Context::prepare();'
               . ' echo json_encode([Bootgly\ABI\Context::locate("files"), Bootgly\ABI\Context::identify(), $ok, Bootgly\ABI\Context::$reason]);';
            $unbootedLocalRoot = "{$scratch}/unbooted-local/storage";
            $outUnbootedLocal = json_decode(trim((string) shell_exec(
               escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($unbootedRootScript)
               . ' ' . escapeshellarg($contextFile)
               . ' ' . escapeshellarg($unbootedLocalRoot)
            )), true);

            yield assert(
               assertion: $outUnbootedLocal === ["{$unbootedLocalRoot}/files", "{$unbootedLocalRoot}\0Solo", true, ''],
               description: 'without BOOTGLY_STORAGE_DIR, Context::$root still resolves locate(), identify() and prepare() (' . json_encode($outUnbootedLocal) . ')'
            );

            // @ 5c. Context::$reason distinguishes non-sticky group-writable (chmod +t / g-w) vs world-writable (chmod o-w)
            $gwParent = "{$scratch}/local-gw";
            $wwParent = "{$scratch}/local-ww";
            $localSym = "{$scratch}/local-sym";
            mkdir($gwParent, 0755, true);
            mkdir($wwParent, 0755, true);
            mkdir($localSym, 0755, true);
            symlink($localProj, "{$localSym}/storage");
            chmod($gwParent, 0775);
            chmod($wwParent, 0757);

            $reasonProbe = <<<PHP
            Bootgly\ABI\Context::bind('Gw', '{$gwParent}/storage');
            \$gwOk = Bootgly\ABI\Context::prepare();
            \$gwReason = Bootgly\ABI\Context::\$reason;

            Bootgly\ABI\Context::bind('Ww', '{$wwParent}/storage');
            \$wwOk = Bootgly\ABI\Context::prepare();
            \$wwReason = Bootgly\ABI\Context::\$reason;

            Bootgly\ABI\Context::bind('Sym', '{$localSym}/storage');
            \$symOk = Bootgly\ABI\Context::prepare();
            \$symReason = Bootgly\ABI\Context::\$reason;

            // Subsequent successful prepare() clears Context::\$reason
            Bootgly\ABI\Context::bind('Ok', '{$localProj}/storage');
            \$afterOk = Bootgly\ABI\Context::prepare();
            \$clearedReason = Bootgly\ABI\Context::\$reason;

            echo json_encode([
               'gwOk' => \$gwOk,
               'gwReason' => \$gwReason,
               'wwOk' => \$wwOk,
               'wwReason' => \$wwReason,
               'symOk' => \$symOk,
               'symReason' => \$symReason,
               'afterOk' => \$afterOk,
               'clearedReason' => \$clearedReason,
            ]);
            PHP;
            $outReason = $run($localKit, $reasonProbe);
            chmod($gwParent, 0755);
            chmod($wwParent, 0755);

            yield assert(
               assertion: is_array($outReason)
                  && $outReason['gwOk'] === false
                  && str_contains($outReason['gwReason'], "chmod +t {$gwParent}")
                  && str_contains($outReason['gwReason'], '1775')
                  && str_contains($outReason['gwReason'], "chmod g-w {$gwParent}")
                  && $outReason['wwOk'] === false
                  && str_contains($outReason['wwReason'], "chmod o-w {$wwParent}")
                  && str_contains($outReason['wwReason'], 'chmod +t') === false
                  && $outReason['symOk'] === false
                  && str_contains($outReason['symReason'], 'symbolic link')
                  && $outReason['afterOk'] === true
                  && $outReason['clearedReason'] === '',
               description: 'Context::$reason distinguishes non-sticky group-writable (chmod +t / 1775 / chmod g-w) from world-writable (chmod o-w), explains symlink refusal, and clears on entry (' . json_encode($outReason) . ')'
            );

            // @ 5d. Real setfacl -d check (with canary proving FS honors default ACL)
            $aclDir = "{$scratch}/acl-parent";
            mkdir($aclDir, 0755, true);
            $aclSupported = false;
            if (trim((string) shell_exec('command -v setfacl 2>/dev/null')) !== '') {
               $aclOut = [];
               $aclRc = 1;
               @exec('setfacl -d -m u::rwX,g::rwX,o::rX ' . escapeshellarg($aclDir) . ' 2>/dev/null', $aclOut, $aclRc);
               if ($aclRc === 0) {
                  $canaryFile = "{$aclDir}/.acl-canary";
                  $previousMask = umask(0077);
                  try {
                     $canary = @fopen($canaryFile, 'x+b');
                     if (is_resource($canary)) {
                        fclose($canary);
                     }
                  }
                  finally {
                     umask($previousMask);
                  }
                  clearstatcache(true, $canaryFile);
                  $canaryStat = @lstat($canaryFile);
                  $canaryMode = is_array($canaryStat) ? ((int) $canaryStat['mode'] & 0777) : 0;
                  @unlink($canaryFile);
                  $aclSupported = ($canaryMode & 0077) !== 0;
               }
            }
            if ($aclSupported === true) {
               $aclInherited = "{$aclDir}/inherited";
               $previousMask = umask(0077);
               try {
                  mkdir($aclInherited, 0777);
               }
               finally {
                  umask($previousMask);
               }
               clearstatcache(true, $aclInherited);
               $inheritedStat = @lstat($aclInherited);
               $inheritedMode = is_array($inheritedStat) ? ((int) $inheritedStat['mode'] & 07777) : -1;

               $aclProbe = <<<PHP
               umask(0077);
               Bootgly\ABI\Context::bind('AclInherited', '{$aclInherited}');
               \$inheritedOk = Bootgly\ABI\Context::prepare();
               \$inheritedReason = Bootgly\ABI\Context::\$reason;

               Bootgly\ABI\Context::bind('AclLocal', '{$aclDir}/storage');
               \$ok = Bootgly\ABI\Context::prepare();
               \$reason = Bootgly\ABI\Context::\$reason;
               \$stat = @lstat('{$aclDir}/storage');
               \$mode = is_array(\$stat) ? ((int) \$stat['mode'] & 07777) : -1;
               echo json_encode([
                  'inheritedOk' => \$inheritedOk,
                  'inheritedReason' => \$inheritedReason,
                  'ok' => \$ok,
                  'reason' => \$reason,
                  'mode' => \$mode,
               ]);
               PHP;
               $outAcl = $run($localKit, $aclProbe);
               $freshGroupWrite = is_array($outAcl) && (($outAcl['mode'] ?? -1) & 0020) !== 0;
               $expectedIntMode = posix_geteuid() === 0 ? 0755 : 0700;
               yield assert(
                  assertion: is_array($outAcl)
                     && ($inheritedMode & 0020) !== 0
                     && $outAcl['inheritedOk'] === false
                     && str_contains((string) $outAcl['inheritedReason'], 'group-writable')
                     && (
                        $freshGroupWrite === true
                           ? ($outAcl['ok'] === false && str_contains((string) $outAcl['reason'], 'group-writable'))
                           : ($outAcl['ok'] === true && $outAcl['mode'] === $expectedIntMode)
                     ),
                  description: 'under real setfacl -d default ACL (verified by canary), Context::prepare() refuses mkdir()-inherited group-write with group-writable reason and keeps fresh local root restricted or fails closed (' . json_encode(['inheritedMode' => decoct($inheritedMode), 'outAcl' => $outAcl]) . ')'
               );
            }
            else {
               yield (new Assertion(
                  description: 'Default ACL leg: setfacl unavailable or filesystem refused/ignored default ACLs'
               ))->skip();
            }
         }
         finally {
            $purge($scratch);
         }
      }
      finally {
         Context::reset();
      }
   }
);
