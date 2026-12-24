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
use Bootgly\ACI\Logs\Handlers\File as FileHandler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;


return new Test(
   description: 'Multi-project uploads (Decoder_Downloading + Downloads), Demotable (reach/provision/store/qualify), census(), and authenticated AutoTLS delegate()',
   skip: function_exists('shell_exec') === false,
   test: function () {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $suffix = bin2hex(random_bytes(3));
      $slugA = "SrvIsoA~{$suffix}";
      $base = (string) realpath(Temporaries::reserve('multi-project-server-unit'));

      $purge = static function (string $path) use (&$purge): void {
         if (is_link($path)) {
            @unlink($path);
            return;
         }
         if (is_dir($path)) {
            @chmod($path, 0755);
            foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
               $purge("{$path}/{$entry}");
            }
            @rmdir($path);
            return;
         }
         @unlink($path);
      };

      $spawn = static function (
         string $scratchStorage,
         string $code,
         bool $asRoot = false,
         string $unshareFlags = '--user --map-root-user',
         bool $literalStorage = false,
         string $commandPrefix = ''
      ) use ($base): array {
         $id = bin2hex(random_bytes(4));
         $scriptFile = "{$base}/run-{$id}.php";
         $storageDirValue = $literalStorage ? $scratchStorage : rtrim($scratchStorage, '/') . '/';
         $body = "<?php\n"
            . "define('BOOTGLY_STORAGE_BASE', " . var_export(rtrim($scratchStorage, '/'), true) . ");\n"
            . "define('BOOTGLY_STORAGE_DIR', " . var_export($storageDirValue, true) . ");\n"
            . "require " . var_export(BOOTGLY_ROOT_DIR . 'autoboot.php', true) . ";\n"
            . $code;
         file_put_contents($scriptFile, $body);
         $prefix = ($asRoot && $unshareFlags !== '') ? "unshare {$unshareFlags} " : '';
         $prefix .= $commandPrefix;
         $lines = [];
         $exitCode = 0;
         exec(
            $prefix . escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 ' . escapeshellarg($scriptFile) . ' 2>&1',
            $lines,
            $exitCode
         );
         $output = trim(implode("\n", $lines));
         @unlink($scriptFile);
         $decoded = json_decode($output, true);

         return [is_array($decoded) ? $decoded : null, $output, $exitCode];
      };

      $savedSinks = Logger::$Sinks;
      $usedMapAuto = false;

      try {
         // # 1. Real Decoder_Downloading::decode() multipart upload under two mounted projects
         //   in a fresh kit: storage/projects is 0755 (never 0700), files land in Context::upload(),
         //   and Project B's Downloads::sweep(0) preserves Project A's upload while measure() stays scoped
         $uploadStorage = "{$base}/uploads-storage";
         mkdir($uploadStorage, 0700, true);
         $uploadCode = <<<'PHP'
         use const Bootgly\WPI;
         use Bootgly\ABI\Context;
         use Bootgly\WPI\Endpoints\Servers\Decoder\States;
         use Bootgly\WPI\Endpoints\Servers\Packages;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;

         $Server = new HTTP_Server_CLI;
         $WPI = WPI;
         $WPI->Server = $Server;
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         Bodies::$maxWorkerBodySize = 64 * 1024 * 1024;
         Buffers::reset();
         $counter = rtrim(BOOTGLY_STORAGE_DIR, '/') . '/downloads.counter';
         Downloads::init(path: $counter);

         $decodeUpload = static function (string $filename, string $content): array {
            $b = '----BootglyMultiUpload';
            $payload = "--{$b}\r\n"
               . "Content-Disposition: form-data; name=\"doc\"; filename=\"{$filename}\"\r\n"
               . "Content-Type: text/plain\r\n\r\n"
               . "{$content}\r\n"
               . "--{$b}--\r\n";
            $Request = new Request;
            $Request->reset();
            $Request->Body->length = strlen($payload);
            $Request->Body->waiting = true;

            $Decoder = new Decoder_Downloading;
            $Decoder->init("--{$b}");
            $Decoder->Request = $Request;
            $Package = new class extends Packages {
               public function __construct () {}
            };
            $Package->Decoder = $Decoder;

            $State = $Decoder->decode($Package, $payload, strlen($payload));
            $uploaded = $Request->files['doc'] ?? [];
            $tmp = is_array($uploaded) && is_string($uploaded['tmp_name'] ?? null) ? $uploaded['tmp_name'] : '';

            return [$State === States::Complete, $tmp, is_array($uploaded) ? (int) ($uploaded['error'] ?? -1) : -1];
         };

         Context::bind('Alpha');
         $payloadA = str_repeat('A', 2048);
         [$okA, $tmpA, $errA] = $decodeUpload('alpha.txt', $payloadA);
         $projectsStat = @lstat(rtrim(BOOTGLY_STORAGE_DIR, '/') . '/projects');
         $projectsMode = is_array($projectsStat) ? ((int) $projectsStat['mode'] & 07777) : -1;
         $tmpAStat = $tmpA !== '' ? @lstat($tmpA) : false;
         $tmpAMode = is_array($tmpAStat) ? ((int) $tmpAStat['mode'] & 0777) : -1;

         Context::bind('Beta');
         $payloadB = str_repeat('B', 512);
         [$okB, $tmpB, $errB] = $decodeUpload('beta.txt', $payloadB);

         // @ Project B sweeps its own orphans; Project A's uploaded file survives intact
         Downloads::sweep(0);
         $measure = (static fn (): int => self::measure())->bindTo(null, Downloads::class);
         $bytesB = $measure();
         Context::bind('Alpha');
         $bytesA = $measure();

         echo json_encode([
            'okA' => $okA,
            'errA' => $errA,
            'tmpAInScope' => str_starts_with($tmpA, Context::upload()),
            'tmpAMode' => $tmpAMode,
            'projectsMode' => $projectsMode,
            'okB' => $okB,
            'errB' => $errB,
            'tmpBInScope' => str_contains($tmpB, '/projects/Beta/temp/files/downloaded/'),
            'tmpBGone' => $tmpB !== '' && is_file($tmpB) === false,
            'tmpAAlive' => $tmpA !== '' && is_file($tmpA) === true && file_get_contents($tmpA) === $payloadA,
            'bytesA' => $bytesA,
            'bytesB' => $bytesB,
         ]);
         PHP;
         [$upData, $upRaw] = $spawn($uploadStorage, $uploadCode);

         yield assert(
            assertion: is_array($upData)
               && ($upData['okA'] ?? false) === true
               && ($upData['errA'] ?? -1) === 0
               && ($upData['tmpAInScope'] ?? false) === true
               && ($upData['tmpAMode'] ?? -1) === 0600
               && ($upData['projectsMode'] ?? -1) === 0755
               && ($upData['okB'] ?? false) === true
               && ($upData['errB'] ?? -1) === 0
               && ($upData['tmpBInScope'] ?? false) === true
               && ($upData['tmpBGone'] ?? false) === true
               && ($upData['tmpAAlive'] ?? false) === true
               && ($upData['bytesA'] ?? -1) === 2048
               && ($upData['bytesB'] ?? -1) === 0,
            description: "real Decoder_Downloading::decode() creates storage/projects as 0755, stages uploads in Context::upload(), isolates Downloads::sweep(0) and Downloads::measure() ({$upRaw})"
         );

         // @ 1b. Negative case: Decoder_Downloading::decode() fails closed with
         //   UPLOAD_ERR_CANT_WRITE on symlinked storage/projects without writing outside
         $symUploadStorage = "{$base}/sym-upload-storage";
         $symUploadOutside = "{$base}/sym-upload-outside";
         mkdir($symUploadStorage, 0700, true);
         mkdir($symUploadOutside, 0700, true);
         symlink($symUploadOutside, "{$symUploadStorage}/projects");
         $symUploadCode = <<<'PHP'
         use const Bootgly\WPI;
         use Bootgly\ABI\Context;
         use Bootgly\WPI\Endpoints\Servers\Decoder\States;
         use Bootgly\WPI\Endpoints\Servers\Packages;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;

         $Server = new HTTP_Server_CLI;
         $WPI = WPI;
         $WPI->Server = $Server;
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         Bodies::$maxWorkerBodySize = 64 * 1024 * 1024;
         Buffers::reset();
         Downloads::init(path: rtrim(BOOTGLY_STORAGE_DIR, '/') . '/downloads.counter');

         Context::bind('Alpha');
         $b = '----BootglySymUpload';
         $payload = "--{$b}\r\n"
            . "Content-Disposition: form-data; name=\"doc\"; filename=\"blocked.txt\"\r\n"
            . "Content-Type: text/plain\r\n\r\n"
            . "should-not-write\r\n"
            . "--{$b}--\r\n";
         $Request = new Request;
         $Request->reset();
         $Request->Body->length = strlen($payload);
         $Request->Body->waiting = true;

         $Decoder = new Decoder_Downloading;
         $Decoder->init("--{$b}");
         $Decoder->Request = $Request;
         $Package = new class extends Packages {
            public function __construct () {}
         };
         $Package->Decoder = $Decoder;

         $State = $Decoder->decode($Package, $payload, strlen($payload));
         $uploaded = $Request->files['doc'] ?? [];
         echo json_encode([
            'complete' => $State === States::Complete,
            'error' => is_array($uploaded) ? (int) ($uploaded['error'] ?? -1) : -1,
            'tmpName' => is_array($uploaded) ? (string) ($uploaded['tmp_name'] ?? '') : '',
         ]);
         PHP;
         [$symUpData, $symUpRaw] = $spawn($symUploadStorage, $symUploadCode);
         $symUpOutsideEntries = array_values(array_diff((array) @scandir($symUploadOutside), ['.', '..']));

         yield assert(
            assertion: is_array($symUpData)
               && ($symUpData['complete'] ?? false) === true
               && ($symUpData['error'] ?? -1) === UPLOAD_ERR_CANT_WRITE
               && ($symUpData['tmpName'] ?? 'x') === ''
               && $symUpOutsideEntries === [],
            description: "Decoder_Downloading::decode() fails closed with UPLOAD_ERR_CANT_WRITE on symlinked storage/projects without creating files outside ({$symUpRaw})"
         );

         // # 2. Real Demotable::reach() and provision() on a scratch storage root:
         //   non-root storage/projects NEVER recommends `chown -R <user>: .../storage/projects`,
         //   and provision() classifies mounted `sessions` and `cache-{uid}` ancestor warnings accurately
         $demoStorage = "{$base}/demotable-storage";
         mkdir("{$demoStorage}/projects", 0755, true);
         $reachCode = <<<'PHP'
         use Bootgly\ABI\Context;
         use Bootgly\ACI\Logs\Data\Display;
         use Bootgly\ACI\Logs\Data\Record;
         use Bootgly\ACI\Logs\Handler;
         use Bootgly\ACI\Logs\Logger;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

         Display::show(Display::NONE);
         $messages = [];
         Logger::$Tap = new class ($messages) extends Handler {
            /** @var array<int,string> */
            public array $messages;
            /** @param array<int,string> $messages */
            public function __construct (array &$messages)
            {
               parent::__construct();
               $this->messages = &$messages;
            }
            protected function write (string $formatted, Record $Record): bool
            {
               $this->messages[] = $Record->message;

               return true;
            }
         };

         Context::bind('Alpha');
         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new Configs(host: '127.0.0.1', port: 65101, workers: 1, user: 'daemon'));

         $euid = posix_geteuid();
         $otherUID = $euid === 1 ? 2 : 1;
         $reach = (fn (array $parents, string $leaf, int $uid, int $gid): true|null|string => $this->reach($parents, $leaf, $uid, $gid))
            ->bindTo($Server, TCP_Server_CLI::class);
         $res = $reach(['projects', 'Alpha'], 'sessions', $otherUID, $otherUID);

         echo json_encode([
            'result' => $res,
            'messages' => $messages,
            'projectsPath' => rtrim(BOOTGLY_STORAGE_DIR, '/') . '/projects',
            'projectPath' => rtrim(BOOTGLY_STORAGE_DIR, '/') . '/projects/Alpha',
         ]);
         PHP;
         [$reachData, $reachRaw] = $spawn($demoStorage, $reachCode);
         $reachMsg = is_array($reachData) && is_array($reachData['messages'] ?? null)
            ? implode("\n", $reachData['messages'])
            : '';
         $projectsPath = is_array($reachData) ? (string) ($reachData['projectsPath'] ?? '') : '';
         $projectPath = is_array($reachData) ? (string) ($reachData['projectPath'] ?? '') : '';

         yield assert(
            assertion: is_array($reachData)
               && $reachData['result'] === null
               && $reachMsg !== ''
               && str_contains($reachMsg, "chown -R daemon: {$projectsPath}") === false
               && str_contains($reachMsg, "chown root: {$projectsPath}")
               && str_contains($reachMsg, "chmod 755 {$projectsPath}")
               && str_contains($reachMsg, "chmod 1775 {$projectsPath}")
               && str_contains($reachMsg, "keeping `{$projectPath}` root-owned (`0755`)")
               && str_contains($reachMsg, "only storage/projects/Alpha/sessions is made daemon's")
               && str_contains($reachMsg, "(`{$projectPath}` or") === false,
            description: "Demotable::reach() on non-root storage/projects never recommends chowning storage/projects or storage/projects/<scope> to the runtime user ({$reachRaw})"
         );

         // @ 2b. Real Demotable::provision() warning classification for mounted `sessions` and `cache-{uid}`
         $canUnshare = trim((string) shell_exec('unshare --user --map-root-user true >/dev/null 2>&1 && echo yes')) === 'yes';
         if ($canUnshare) {
            $provParent = "{$base}/prov-open";
            $provStorage = "{$provParent}/storage";
            mkdir("{$provStorage}/projects/Alpha/sessions", 0700, true);
            mkdir("{$provStorage}/projects/Alpha/cache-0", 0700, true);
            chmod("{$provStorage}/projects", 0755);
            chmod("{$provStorage}/projects/Alpha", 0755);
            chmod("{$provStorage}/projects/Alpha/sessions", 0700);
            chmod("{$provStorage}/projects/Alpha/cache-0", 0700);
            chmod($provParent, 0775);
            $provCode = <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\ACI\Logs\Data\Record;
            use Bootgly\ACI\Logs\Handler;
            use Bootgly\ACI\Logs\Logger;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $messages = [];
            Logger::$Tap = new class ($messages) extends Handler {
               /** @var array<int,string> */
               public array $messages;
               /** @param array<int,string> $messages */
               public function __construct (array &$messages)
               {
                  parent::__construct();
                  $this->messages = &$messages;
               }
               protected function write (string $formatted, Record $Record): bool
               {
                  $this->messages[] = $Record->message;

                  return true;
               }
            };

            Context::bind('Alpha');
            $Server = new HTTP_Server_CLI(Modes::Test);
            $Server->configure(new Configs(host: '127.0.0.1', port: 65102, workers: 1, user: 'root'));

            $provision = (fn (array $dirs, bool $strict = true): null|string => $this->provision($dirs, $strict))
               ->bindTo($Server, TCP_Server_CLI::class);
            $refusalSessions = $provision(['sessions' => 0o700], true);
            $refusalCache = $provision(['cache-{uid}' => 0o700], false);

            echo json_encode([
               'refusalSessions' => $refusalSessions,
               'refusalCache' => $refusalCache,
               'messages' => $messages,
            ]);
            PHP;
            [$provData, $provRaw] = $spawn($provStorage, $provCode, asRoot: true);
            chmod($provParent, 0755);
            $provJoined = is_array($provData) && is_array($provData['messages'] ?? null)
               ? implode("\n", $provData['messages'])
               : '';

            yield assert(
               assertion: is_array($provData)
                  && $provData['refusalSessions'] === null
                  && $provData['refusalCache'] === null
                  && str_contains($provJoined, 'storage/projects/Alpha/sessions: its ancestor')
                  && str_contains($provJoined, 'the session store refuses such a path, so every session access will fail')
                  && str_contains($provJoined, 'storage/projects/Alpha/cache-0: its ancestor')
                  && str_contains($provJoined, "the workers' caches cannot be kept there and move to a private temporary directory"),
               description: "Demotable::provision() classifies mounted sessions and cache-{uid} ancestor warnings accurately ({$provRaw})"
            );

            // @ 2c. Sticky 01775 storage/ and 01775 storage/projects/ in Demotable::reach():
            //   creates storage/projects as 01775 when absent under 01775 storage/,
            //   descends into existing root-owned 01775 storage/projects without warning,
            //   keeps storage/projects/<scope> 0755, and on unsafe non-sticky 0775 projects/
            //   warns without recommending chowning storage/projects/<scope> to the runtime user
            $stickyStorage = "{$base}/sticky-storage";
            mkdir($stickyStorage, 0755, true);
            chmod($stickyStorage, 01775);
            $stickyCode = <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\ACI\Logs\Data\Record;
            use Bootgly\ACI\Logs\Handler;
            use Bootgly\ACI\Logs\Logger;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $messages = [];
            Logger::$Tap = new class ($messages) extends Handler {
               /** @var array<int,string> */
               public array $messages;
               /** @param array<int,string> $messages */
               public function __construct (array &$messages)
               {
                  parent::__construct();
                  $this->messages = &$messages;
               }
               protected function write (string $formatted, Record $Record): bool
               {
                  $this->messages[] = $Record->message;

                  return true;
               }
            };

            Context::bind('Alpha');
            $Server = new HTTP_Server_CLI(Modes::Test);
            $Server->configure(new Configs(host: '127.0.0.1', port: 65103, workers: 1, user: 'daemon'));

            $reach = (fn (array $parents, string $leaf, int $uid, int $gid): true|null|string => $this->reach($parents, $leaf, $uid, $gid))
               ->bindTo($Server, TCP_Server_CLI::class);
            $decide = (fn (string $name, int $mode, int $uid, int $gid): null|string => $this->decide($name, $mode, $uid, $gid))
               ->bindTo($Server, TCP_Server_CLI::class);

            $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
            @rmdir("{$storage}/projects/Alpha/pids");
            @rmdir("{$storage}/projects/Alpha");
            @rmdir("{$storage}/projects");
            $modeOf = static fn (string $p): int => is_array($s = @lstat($p)) ? ((int) $s['mode'] & 07777) : -1;
            $projectsAbsentBefore = @lstat("{$storage}/projects") === false;

            // 1) Absent storage/projects under 01775 storage/ -> decide() + reach() create
            //   storage/projects as 01775, Alpha as 0755, and Alpha/sessions as 0700
            $decideIssue = $decide('sessions', 0o700, 0, 0);
            $projectsModeCreated = $modeOf("{$storage}/projects");
            $alphaMode = $modeOf("{$storage}/projects/Alpha");
            $sessionsMode = $modeOf("{$storage}/projects/Alpha/sessions");

            // 2) Existing root-owned 01775 storage/projects -> reach() with non-root runtime UID
            //   descends via sticky-projects check, preserves 01775, creates Beta as 0755, zero warnings
            $resExisting = $reach(['projects', 'Beta'], 'sessions', 2, 2);
            $projectsModePreserved = $modeOf("{$storage}/projects");
            $betaMode = $modeOf("{$storage}/projects/Beta");
            $warningsOnSticky = $messages;

            // 3) Unsafe root-owned non-sticky 0775 storage/projects -> refuses to descend and
            //   never recommends chowning storage/projects/Gamma to daemon
            chmod("{$storage}/projects", 0775);
            $messages = [];
            $resUnsafe = $reach(['projects', 'Gamma'], 'sessions', 2, 2);
            $unsafeMessages = $messages;

            echo json_encode([
               'projectsAbsentBefore' => $projectsAbsentBefore,
               'decideIssue' => $decideIssue,
               'projectsModeCreated' => $projectsModeCreated,
               'alphaMode' => $alphaMode,
               'sessionsMode' => $sessionsMode,
               'resExisting' => $resExisting,
               'projectsModePreserved' => $projectsModePreserved,
               'betaMode' => $betaMode,
               'warningsOnSticky' => $warningsOnSticky,
               'resUnsafe' => $resUnsafe,
               'unsafeMessages' => $unsafeMessages,
               'gammaPath' => "{$storage}/projects/Gamma",
            ]);
            PHP;
            [$stickyData, $stickyRaw] = $spawn($stickyStorage, $stickyCode, asRoot: true);
            $unsafeMsg = is_array($stickyData) && is_array($stickyData['unsafeMessages'] ?? null)
               ? implode("\n", $stickyData['unsafeMessages'])
               : '';
            $gammaPath = is_array($stickyData) ? (string) ($stickyData['gammaPath'] ?? '') : '';

            yield assert(
               assertion: is_array($stickyData)
                  && ($stickyData['projectsAbsentBefore'] ?? false) === true
                  && array_key_exists('decideIssue', $stickyData) && $stickyData['decideIssue'] === null
                  && ($stickyData['projectsModeCreated'] ?? -1) === 01775
                  && ($stickyData['alphaMode'] ?? -1) === 0755
                  && ($stickyData['sessionsMode'] ?? -1) === 0700
                  && ($stickyData['resExisting'] ?? null) === true
                  && ($stickyData['projectsModePreserved'] ?? -1) === 01775
                  && ($stickyData['betaMode'] ?? -1) === 0755
                  && ($stickyData['warningsOnSticky'] ?? null) === []
                  && array_key_exists('resUnsafe', $stickyData) && $stickyData['resUnsafe'] === null
                  && str_contains($unsafeMsg, "keeping `{$gammaPath}` root-owned (`0755`)")
                  && str_contains($unsafeMsg, "only storage/projects/Gamma/sessions is made daemon's")
                  && str_contains($unsafeMsg, "(`{$gammaPath}` or") === false,
               description: "Demotable::reach() handles sticky 01775 storage/ and storage/projects/, keeps project roots 0755, and never recommends chowning project roots to runtime user ({$stickyRaw})"
            );

            // @ 2c2. Demotable::reach() under umask(0077) creates storage/projects
            //   and storage/projects/<scope> atomically as 0755, restores umask,
            //   and on an open root-owned storage/projects/<scope> recommends
            //   chmod 755 (never chown -R)
            $umaskStorage = "{$base}/umask-reach-storage";
            mkdir($umaskStorage, 0755, true);
            $umaskCode = <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\ACI\Logs\Data\Record;
            use Bootgly\ACI\Logs\Handler;
            use Bootgly\ACI\Logs\Logger;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $messages = [];
            Logger::$Tap = new class ($messages) extends Handler {
               /** @var array<int,string> */
               public array $messages;
               /** @param array<int,string> $messages */
               public function __construct (array &$messages)
               {
                  parent::__construct();
                  $this->messages = &$messages;
               }
               protected function write (string $formatted, Record $Record): bool
               {
                  $this->messages[] = $Record->message;

                  return true;
               }
            };

            Context::bind('UmaskApp');
            $Server = new HTTP_Server_CLI(Modes::Test);
            $Server->configure(new Configs(host: '127.0.0.1', port: 65103, workers: 1, user: 'daemon'));

            $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
            @rmdir("{$storage}/projects/UmaskApp/pids");
            @rmdir("{$storage}/projects/UmaskApp");
            @rmdir("{$storage}/projects");

            $reach = (fn (array $parents, string $leaf, int $uid, int $gid): true|null|string => $this->reach($parents, $leaf, $uid, $gid))
               ->bindTo($Server, TCP_Server_CLI::class);

            $savedMask = umask(0077);
            $resUmask = $reach(['projects', 'UmaskApp'], 'sessions', 2, 2);
            $maskAfter = umask($savedMask);
            $modeOf = static fn (string $p): int => is_array($s = @lstat($p)) ? ((int) $s['mode'] & 07777) : -1;

            // Open root-owned storage/projects/<scope> (0775)
            mkdir("{$storage}/projects/OpenRoot", 0755, true);
            chmod("{$storage}/projects/OpenRoot", 0775);
            $messages = [];
            $resOpenRoot = $reach(['projects', 'OpenRoot'], 'sessions', 2, 2);

            echo json_encode([
               'resUmask' => $resUmask,
               'maskAfter' => $maskAfter,
               'projectsMode' => $modeOf("{$storage}/projects"),
               'scopeMode' => $modeOf("{$storage}/projects/UmaskApp"),
               'resOpenRoot' => $resOpenRoot,
               'openRootMessages' => $messages,
               'openRootPath' => "{$storage}/projects/OpenRoot",
            ]);
            PHP;
            [$umaskData, $umaskRaw] = $spawn($umaskStorage, $umaskCode, asRoot: true);
            $openRootMsg = is_array($umaskData) && is_array($umaskData['openRootMessages'] ?? null)
               ? implode("\n", $umaskData['openRootMessages'])
               : '';
            $openRootPath = is_array($umaskData) ? (string) ($umaskData['openRootPath'] ?? '') : '';

            yield assert(
               assertion: is_array($umaskData)
                  && ($umaskData['resUmask'] ?? null) === true
                  && ($umaskData['maskAfter'] ?? -1) === 0077
                  && ($umaskData['projectsMode'] ?? -1) === 0755
                  && ($umaskData['scopeMode'] ?? -1) === 0755
                  && array_key_exists('resOpenRoot', $umaskData) && $umaskData['resOpenRoot'] === null
                  && str_contains($openRootMsg, "chmod 755 {$openRootPath}")
                  && str_contains($openRootMsg, "only storage/projects/OpenRoot/sessions is made daemon's by hand")
                  && str_contains($openRootMsg, "chown -R daemon: {$openRootPath}") === false,
               description: "Demotable::reach() under umask(0077) creates storage/projects and project root atomically as 0755, restores umask, and advises chmod 755 on open project roots ({$umaskRaw})"
            );

            // @ 2c2 (concurrent cold boot): two forked root processes calling
            //   Demotable::reach() simultaneously under umask(0077) on plain
            //   0755, sticky+setgid 03775, and setgid 02755 storage/ both
            //   succeed and preserve S_ISGID on storage/projects
            $canMapAutoReach = trim((string) shell_exec('unshare --user --map-root-user --map-auto true >/dev/null 2>&1 && echo yes')) === 'yes';
            if ($canMapAutoReach && function_exists('pcntl_fork')) {
               $usedMapAuto = true;
               chmod($base, 0755);
               $concStorage = "{$base}/concurrent-reach-storage";
               mkdir($concStorage, 0755, true);
               $concCode = <<<'PHP'
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Interfaces\TCP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

               Display::show(Display::NONE);
               $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
               $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65103, workers: 1, user: $runtimeUser));
               $reach = (fn (array $parents, string $leaf, int $uid, int $gid): true|null|string => $this->reach($parents, $leaf, $uid, $gid))
                  ->bindTo($Server, TCP_Server_CLI::class);

               $purgeDir = static function (string $path) use (&$purgeDir): void {
                  if (is_link($path)) {
                     @unlink($path);
                     return;
                  }
                  if (is_dir($path)) {
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $purgeDir("{$path}/{$entry}");
                     }
                     @rmdir($path);
                     return;
                  }
                  @unlink($path);
               };

               $modeOf = static function (string $path): array {
                  clearstatcache(true, $path);
                  $stat = @lstat($path);

                  return is_array($stat)
                     ? ['mode' => (int) $stat['mode'] & 07777, 'uid' => (int) $stat['uid']]
                     : ['mode' => -1, 'uid' => -1];
               };

               $cases = [
                  'plain' => ['storage' => 0755, 'expectedProjects' => 0755, 'expectedScope' => 0755],
                  'stickySetgid' => ['storage' => 03775, 'expectedProjects' => 03775, 'expectedScope' => 02755],
                  'setgid' => ['storage' => 02755, 'expectedProjects' => 02755, 'expectedScope' => 02755],
               ];

               $results = [];
               foreach ($cases as $label => $spec) {
                  $caseOk = true;
                  $lastDetail = [];
                  for ($round = 0; $round < 3; $round++) {
                     $purgeDir("{$storage}/projects");
                     chmod($storage, $spec['storage']);
                     $storageStat = $modeOf($storage);

                     $readyA = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                     $readyB = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                     $go = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                     $outA = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                     $outB = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

                     $pidA = pcntl_fork();
                     if ($pidA === 0) {
                        fclose($readyA[0]);
                        fclose($readyB[0]);
                        fclose($readyB[1]);
                        fclose($go[1]);
                        fclose($outA[0]);
                        fclose($outB[0]);
                        fclose($outB[1]);

                        $savedMask = umask(0077);
                        fwrite($readyA[1], 'R');
                        fclose($readyA[1]);
                        fread($go[0], 1);
                        fclose($go[0]);

                        $res = $reach(['projects', 'AppA'], 'sessions', $runtimeUID, $runtimeUID);
                        $maskAfter = umask($savedMask);

                        fwrite($outA[1], (string) json_encode(['res' => $res, 'mask' => $maskAfter]));
                        fclose($outA[1]);
                        exit(0);
                     }

                     $pidB = pcntl_fork();
                     if ($pidB === 0) {
                        fclose($readyA[0]);
                        fclose($readyA[1]);
                        fclose($readyB[0]);
                        fclose($go[1]);
                        fclose($outA[0]);
                        fclose($outA[1]);
                        fclose($outB[0]);

                        $savedMask = umask(0077);
                        fwrite($readyB[1], 'R');
                        fclose($readyB[1]);
                        fread($go[0], 1);
                        fclose($go[0]);

                        $res = $reach(['projects', 'AppB'], 'sessions', $runtimeUID, $runtimeUID);
                        $maskAfter = umask($savedMask);

                        fwrite($outB[1], (string) json_encode(['res' => $res, 'mask' => $maskAfter]));
                        fclose($outB[1]);
                        exit(0);
                     }

                     fclose($readyA[1]);
                     fclose($readyB[1]);
                     fclose($go[0]);
                     fclose($outA[1]);
                     fclose($outB[1]);

                     fread($readyA[0], 1);
                     fread($readyB[0], 1);
                     fclose($readyA[0]);
                     fclose($readyB[0]);

                     // @ Release both forked root processes simultaneously
                     fclose($go[1]);

                     $rawA = (string) stream_get_contents($outA[0]);
                     $rawB = (string) stream_get_contents($outB[0]);
                     fclose($outA[0]);
                     fclose($outB[0]);

                     $statusA = 0;
                     $statusB = 0;
                     pcntl_waitpid($pidA, $statusA);
                     pcntl_waitpid($pidB, $statusB);

                     $decA = json_decode($rawA, true);
                     $decB = json_decode($rawB, true);
                     $projectsStat = $modeOf("{$storage}/projects");
                     $appAStat = $modeOf("{$storage}/projects/AppA");
                     $appBStat = $modeOf("{$storage}/projects/AppB");

                     $roundOk = pcntl_wifexited($statusA) && pcntl_wexitstatus($statusA) === 0
                        && pcntl_wifexited($statusB) && pcntl_wexitstatus($statusB) === 0
                        && is_array($decA) && ($decA['res'] ?? null) === true && ($decA['mask'] ?? -1) === 0077
                        && is_array($decB) && ($decB['res'] ?? null) === true && ($decB['mask'] ?? -1) === 0077
                        && $storageStat['mode'] === $spec['storage']
                        && $projectsStat === ['mode' => $spec['expectedProjects'], 'uid' => 0]
                        && $appAStat === ['mode' => $spec['expectedScope'], 'uid' => 0]
                        && $appBStat === ['mode' => $spec['expectedScope'], 'uid' => 0];

                     $lastDetail = [
                        'round' => $round,
                        'storage' => decoct($storageStat['mode']),
                        'projects' => ['mode' => decoct($projectsStat['mode']), 'uid' => $projectsStat['uid']],
                        'appA' => ['mode' => decoct($appAStat['mode']), 'uid' => $appAStat['uid']],
                        'appB' => ['mode' => decoct($appBStat['mode']), 'uid' => $appBStat['uid']],
                        'decA' => $decA,
                        'decB' => $decB,
                     ];
                     if ($roundOk === false) {
                        $caseOk = false;
                        break;
                     }
                  }
                  $results[$label] = ['ok' => $caseOk, 'detail' => $lastDetail];
               }

               chmod($storage, 0755);
               echo json_encode($results);
               PHP;
               [$concData, $concRaw] = $spawn(
                  $concStorage,
                  $concCode,
                  asRoot: true,
                  unshareFlags: '--user --map-root-user --map-auto'
               );

               yield assert(
                  assertion: is_array($concData)
                     && ($concData['plain']['ok'] ?? false) === true
                     && ($concData['stickySetgid']['ok'] ?? false) === true
                     && ($concData['setgid']['ok'] ?? false) === true,
                  description: "concurrent cold-boot Demotable::reach() under umask(0077) succeeds for both forked root processes and preserves S_ISGID (0755, 03775, 02755) on storage/projects ({$concRaw})"
               );
            }
            else {
               yield (new Assertion(
                  description: 'Demotable::reach() concurrent cold-boot leg: unshare --user --map-root-user --map-auto or pcntl_fork() unavailable'
               ))->skip();
            }

            // @ 2d. Non-strict provision() failure for files/queues does NOT log "private temporary directory"
            $nonStrictStorage = "{$base}/nonstrict-storage";
            mkdir("{$nonStrictStorage}/projects/Alpha/files", 0755, true);
            mkdir("{$nonStrictStorage}/projects/Alpha/queues", 0755, true);
            mkdir("{$nonStrictStorage}/projects/Alpha/cache-0", 0755, true);
            chmod("{$nonStrictStorage}/projects/Alpha/files", 0777);
            chmod("{$nonStrictStorage}/projects/Alpha/queues", 0777);
            chmod("{$nonStrictStorage}/projects/Alpha/cache-0", 0777);
            $nonStrictCode = <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\ACI\Logs\Data\Record;
            use Bootgly\ACI\Logs\Handler;
            use Bootgly\ACI\Logs\Logger;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $messages = [];
            Logger::$Tap = new class ($messages) extends Handler {
               /** @var array<int,string> */
               public array $messages;
               /** @param array<int,string> $messages */
               public function __construct (array &$messages)
               {
                  parent::__construct();
                  $this->messages = &$messages;
               }
               protected function write (string $formatted, Record $Record): bool
               {
                  $this->messages[] = $Record->message;

                  return true;
               }
            };

            Context::bind('Alpha');
            $Server = new HTTP_Server_CLI(Modes::Test);
            $Server->configure(new Configs(host: '127.0.0.1', port: 65104, workers: 1, user: 'root'));

            $provision = (fn (array $dirs, bool $strict = true): null|string => $this->provision($dirs, $strict))
               ->bindTo($Server, TCP_Server_CLI::class);
            $refusal = $provision([
               'files' => 0o700,
               'queues' => 0o700,
               'cache-{uid}' => 0o700,
            ], false);

            echo json_encode([
               'refusal' => $refusal,
               'messages' => $messages,
            ]);
            PHP;
            [$nsData, $nsRaw] = $spawn($nonStrictStorage, $nonStrictCode, asRoot: true);
            $nsMessages = is_array($nsData) && is_array($nsData['messages'] ?? null)
               ? $nsData['messages']
               : [];
            $filesMsg = '';
            $queuesMsg = '';
            $cacheMsg = '';
            foreach ($nsMessages as $msg) {
               if (str_contains($msg, 'storage/projects/Alpha/files')) {
                  $filesMsg = $msg;
               }
               if (str_contains($msg, 'storage/projects/Alpha/queues')) {
                  $queuesMsg = $msg;
               }
               if (str_contains($msg, 'storage/projects/Alpha/cache-0')) {
                  $cacheMsg = $msg;
               }
            }

            yield assert(
               assertion: is_array($nsData)
                  && $nsData['refusal'] === null
                  && $filesMsg !== ''
                  && str_contains($filesMsg, 'Until then the workers cannot write to storage/projects/Alpha/files.')
                  && str_contains($filesMsg, 'private temporary directory') === false
                  && $queuesMsg !== ''
                  && str_contains($queuesMsg, 'Until then the workers cannot write to storage/projects/Alpha/queues.')
                  && str_contains($queuesMsg, 'private temporary directory') === false
                  && $cacheMsg !== ''
                  && str_contains($cacheMsg, 'Until then the workers keep it in a private temporary directory.'),
               description: "non-strict Demotable::provision() logs truthful fallback for files/queues without mentioning private temporary directory ({$nsRaw})"
            );

            // @ 2e. HTTP_Server_CLI::booting() / purge() with real demotion (unshare --map-auto --ipc):
            //   1) soft-provisions files, queues, schedule, security/jwt as 0700 owned by runtime user
            //      under 0755 storage/projects/<scope> and 01775 storage/projects;
            //   2) deferred RateLimit SysV failure in demoted purge() child propagates via pipe to
            //      master Logger + STDERR with exit(1), NOT the upload-cleanup warning
            $canMapAuto = trim((string) shell_exec('unshare --user --map-root-user --map-auto --ipc true >/dev/null 2>&1 && echo yes')) === 'yes';
            if (
               $canMapAuto
               && extension_loaded('shmop')
               && extension_loaded('sysvsem')
               && is_file('/proc/sysvipc/shm')
               && is_file('/proc/sysvipc/sem')
            ) {
               $usedMapAuto = true;
               chmod($base, 0755);

               $bootSoftStorage = "{$base}/boot-soft-storage";
               mkdir($bootSoftStorage, 0755, true);
               chmod($bootSoftStorage, 01775);
               $bootSoftCode = <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;

               Display::show(Display::NONE);
               $masterPID = posix_getpid();
               $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
               $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

               $purgeTree = static function (string $path) use (&$purgeTree): void {
                  if (is_link($path)) {
                     @unlink($path);
                     return;
                  }
                  if (is_dir($path)) {
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $purgeTree("{$path}/{$entry}");
                     }
                     @rmdir($path);
                     return;
                  }
                  @unlink($path);
               };

               register_shutdown_function(static function () use ($masterPID, $storage, $purgeTree): void {
                  if (posix_getpid() === $masterPID) {
                     Downloads::destroy();
                     $purgeTree($storage);
                  }
               });

               Context::bind('BootSoft');
               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65105, workers: 1, user: $runtimeUser));

               $Limit = new RateLimit(limit: 5, window: 60, scope: 'boot-soft-ok');
               $deferredBefore = RateLimit::$deferred;

               $booting = new ReflectionMethod(HTTP_Server_CLI::class, 'booting');
               $booting->invoke($Server);

               $statOf = static function (string $p): array {
                  $s = @lstat($p);

                  return is_array($s)
                     ? ['mode' => (int) $s['mode'] & 07777, 'uid' => (int) $s['uid']]
                     : ['mode' => -1, 'uid' => -1];
               };

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'deferredBefore' => $deferredBefore,
                  'projects' => $statOf("{$storage}/projects"),
                  'scope' => $statOf("{$storage}/projects/BootSoft"),
                  'files' => $statOf("{$storage}/projects/BootSoft/files"),
                  'queues' => $statOf("{$storage}/projects/BootSoft/queues"),
                  'schedule' => $statOf("{$storage}/projects/BootSoft/schedule"),
                  'security' => $statOf("{$storage}/projects/BootSoft/security"),
                  'jwt' => $statOf("{$storage}/projects/BootSoft/security/jwt"),
               ]);
               PHP;
               [$softData, $softRaw, $softCode] = $spawn(
                  $bootSoftStorage,
                  $bootSoftCode,
                  asRoot: true,
                  unshareFlags: '--user --map-root-user --map-auto --ipc'
               );
               $softUID = is_array($softData) ? (int) ($softData['runtimeUID'] ?? -1) : -1;

               yield assert(
                  assertion: $softCode === 0
                     && is_array($softData)
                     && $softUID > 0
                     && ($softData['deferredBefore'] ?? 0) === 1
                     && ($softData['projects'] ?? null) === ['mode' => 01775, 'uid' => 0]
                     && ($softData['scope'] ?? null) === ['mode' => 0755, 'uid' => 0]
                     && ($softData['files'] ?? null) === ['mode' => 0700, 'uid' => $softUID]
                     && ($softData['queues'] ?? null) === ['mode' => 0700, 'uid' => $softUID]
                     && ($softData['schedule'] ?? null) === ['mode' => 0700, 'uid' => $softUID]
                     && ($softData['security'] ?? null) === ['mode' => 0755, 'uid' => 0]
                     && ($softData['jwt'] ?? null) === ['mode' => 0700, 'uid' => $softUID],
                  description: "HTTP_Server_CLI::booting() soft-provisions files, queues, schedule and security/jwt (0700 runtime-owned under 0755 scope and 01775 projects) and verifies deferred RateLimit ({$softRaw})"
               );

               // Part 2: Deferred RateLimit SysV failure inside demoted purge() child propagates via pipe
               $bootFailStorage = "{$base}/boot-fail-storage";
               $bootFailLog = "{$base}/boot-fail-tap.log";
               mkdir($bootFailStorage, 0755, true);
               $bootFailCode = "define('BOOTGLY_TEST_TAP_FILE', " . var_export($bootFailLog, true) . ");\n" . <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ABI\Resources\Cache\Drivers\Shared;
               use Bootgly\ABI\Resources\Cache\Drivers\Shared\Segment;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\ACI\Logs\Data\Record;
               use Bootgly\ACI\Logs\Handler;
               use Bootgly\ACI\Logs\Logger;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;

               Display::show(Display::NONE);
               $masterPID = posix_getpid();
               $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $tapFile = BOOTGLY_TEST_TAP_FILE;
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
               $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

               Logger::$Tap = new class ($tapFile, $masterPID) extends Handler {
                  public string $tapFile;
                  public int $masterPID;
                  public function __construct (string $tapFile, int $masterPID)
                  {
                     parent::__construct();
                     $this->tapFile = $tapFile;
                     $this->masterPID = $masterPID;
                  }
                  protected function write (string $formatted, Record $Record): bool
                  {
                     if (posix_getpid() === $this->masterPID) {
                        @file_put_contents($this->tapFile, $Record->message . "\n", FILE_APPEND);
                     }

                     return true;
                  }
               };

               $purgeTree = static function (string $path) use (&$purgeTree): void {
                  if (is_link($path)) {
                     @unlink($path);
                     return;
                  }
                  if (is_dir($path)) {
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $purgeTree("{$path}/{$entry}");
                     }
                     @rmdir($path);
                     return;
                  }
                  @unlink($path);
               };

               register_shutdown_function(static function () use ($masterPID, $storage, $purgeTree): void {
                  if (posix_getpid() === $masterPID) {
                     Downloads::destroy();
                     $purgeTree($storage);
                  }
               });

               Context::bind('BootFail');
               // Pre-create a colliding 0666 SysV segment for the exact key the demoted child derives
               $sharedFile = (string) (new ReflectionClass(Shared::class))->getFileName();
               $format = Segment::FORMAT;
               $scope = Context::identify();
               $key = crc32("bootgly.shared\0{$scope}\0{$runtimeUID}\0{$sharedFile}\0{$format}") & 0x7fffffff;
               $key = $key > 0 ? $key : 1;
               shmop_open($key, 'c', 0666, 262_144);
               sem_get($key, 1, 0666, true);

               $Server = new HTTP_Server_CLI(Modes::Daemon);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65106, workers: 1, user: $runtimeUser));

               $Limit = new RateLimit(limit: 5, window: 60, scope: 'boot-fail-rl');

               $booting = new ReflectionMethod(HTTP_Server_CLI::class, 'booting');
               $booting->invoke($Server);
               PHP;
               [, $failRaw, $failCode] = $spawn(
                  $bootFailStorage,
                  $bootFailCode,
                  asRoot: true,
                  unshareFlags: '--user --map-root-user --map-auto --ipc'
               );
               $failTapped = is_file($bootFailLog) ? (string) file_get_contents($bootFailLog) : '';
               @unlink($bootFailLog);

               yield assert(
                  assertion: $failCode === 1
                     && str_contains($failTapped, 'Server not started:')
                     && str_contains($failTapped, 'Refusing SysV ')
                     && str_contains($failTapped, 'unexpected owner or permissions')
                     && str_contains($failTapped, 'Startup upload orphan cleanup was not completed by the demoted child.') === false
                     && str_contains($failRaw, 'Server not started:')
                     && str_contains($failRaw, 'Refusing SysV '),
                  description: "HTTP_Server_CLI::booting()/purge() aborts with exit 1 and propagates deferred RateLimit SysV failure via pipe to master Logger and STDERR without upload-cleanup warning (code={$failCode}, tap={$failTapped}, stderr={$failRaw})"
               );

               // Part 3: Daemon-mode closed STDERR + open daemonReady socketpair
               //   writes `fail!Server not started: ...` and exits 1 cleanly without TypeError
               $daemonFailStorage = "{$base}/daemon-closed-stderr-storage";
               $daemonReadyFile = "{$base}/daemon-ready-verdict.json";
               mkdir($daemonFailStorage, 0755, true);
               $daemonFailCode = "define('BOOTGLY_TEST_READY_FILE', " . var_export($daemonReadyFile, true) . ");\n" . <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ABI\Resources\Cache\Drivers\Shared;
               use Bootgly\ABI\Resources\Cache\Drivers\Shared\Segment;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Interfaces\TCP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;

               Display::show(Display::NONE);
               $masterPID = posix_getpid();
               $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $readyFile = BOOTGLY_TEST_READY_FILE;
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
               $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

               $purgeTree = static function (string $path) use (&$purgeTree): void {
                  if (is_link($path)) {
                     @unlink($path);
                     return;
                  }
                  if (is_dir($path)) {
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $purgeTree("{$path}/{$entry}");
                     }
                     @rmdir($path);
                     return;
                  }
                  @unlink($path);
               };

               Context::bind('DaemonClosedStderr');
               $sharedFile = (string) (new ReflectionClass(Shared::class))->getFileName();
               $format = Segment::FORMAT;
               $scope = Context::identify();
               $key = crc32("bootgly.shared\0{$scope}\0{$runtimeUID}\0{$sharedFile}\0{$format}") & 0x7fffffff;
               $key = $key > 0 ? $key : 1;
               shmop_open($key, 'c', 0666, 262_144);
               sem_get($key, 1, 0666, true);

               $Server = new HTTP_Server_CLI(Modes::Daemon);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65107, workers: 1, user: $runtimeUser));

               $readyPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $daemonReadyProp = new ReflectionProperty(TCP_Server_CLI::class, 'daemonReady');
               $daemonReadyProp->setValue($Server, $readyPair[1]);

               register_shutdown_function(static function () use ($masterPID, $storage, $purgeTree, $readyPair, $readyFile, $daemonReadyProp, $Server): void {
                  if (posix_getpid() === $masterPID) {
                     stream_set_blocking($readyPair[0], false);
                     $verdict = (string) @stream_get_contents($readyPair[0], 2048);
                     @fclose($readyPair[0]);
                     @file_put_contents($readyFile, json_encode([
                        'verdict' => $verdict,
                        'cleared' => $daemonReadyProp->getValue($Server) === null,
                     ]));
                     Downloads::destroy();
                     $purgeTree($storage);
                  }
               });

               $Limit = new RateLimit(limit: 5, window: 60, scope: 'daemon-closed-stderr');
               fclose(STDERR);

               $booting = new ReflectionMethod(HTTP_Server_CLI::class, 'booting');
               $booting->invoke($Server);
               PHP;
               [, $daemonRaw, $daemonCode] = $spawn(
                  $daemonFailStorage,
                  $daemonFailCode,
                  asRoot: true,
                  unshareFlags: '--user --map-root-user --map-auto --ipc'
               );
               $daemonReadyData = is_file($daemonReadyFile)
                  ? json_decode((string) file_get_contents($daemonReadyFile), true)
                  : null;
               @unlink($daemonReadyFile);
               $daemonVerdict = is_array($daemonReadyData) ? (string) ($daemonReadyData['verdict'] ?? '') : '';

               yield assert(
                  assertion: $daemonCode === 1
                     && str_contains($daemonRaw, 'TypeError') === false
                     && is_array($daemonReadyData)
                     && ($daemonReadyData['cleared'] ?? false) === true
                     && str_starts_with($daemonVerdict, 'fail!Server not started: ')
                     && str_contains($daemonVerdict, 'Refusing SysV '),
                  description: "Daemon-mode closed STDERR with open daemonReady socketpair ships fail!Server not started to launcher and exits 1 cleanly without TypeError (code={$daemonCode}, verdict={$daemonVerdict}, raw={$daemonRaw})"
               );

               // Part 4: purge() fails closed (exit 1) when RateLimit::$deferred > 0 and
               //   the demoted child dies by signal without sending "OK"
               $killedStorage = "{$base}/purge-killed-storage";
               $killedReadyFile = "{$base}/purge-killed-ready.json";
               mkdir($killedStorage, 0755, true);
               $killedCode = "define('BOOTGLY_TEST_READY_FILE', " . var_export($killedReadyFile, true) . ");\n" . <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Interfaces\TCP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;

               Display::show(Display::NONE);
               $masterPID = posix_getpid();
               $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $readyFile = BOOTGLY_TEST_READY_FILE;
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';

               $purgeTree = static function (string $path) use (&$purgeTree): void {
                  if (is_link($path)) {
                     @unlink($path);
                     return;
                  }
                  if (is_dir($path)) {
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $purgeTree("{$path}/{$entry}");
                     }
                     @rmdir($path);
                     return;
                  }
                  @unlink($path);
               };

               Context::bind('PurgeKilled');
               $Server = new HTTP_Server_CLI(Modes::Daemon);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65108, workers: 1, user: $runtimeUser));

               $readyPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $daemonReadyProp = new ReflectionProperty(TCP_Server_CLI::class, 'daemonReady');
               $daemonReadyProp->setValue($Server, $readyPair[1]);

               register_shutdown_function(static function () use ($masterPID, $storage, $purgeTree, $readyPair, $readyFile): void {
                  if (posix_getpid() === $masterPID) {
                     stream_set_blocking($readyPair[0], false);
                     $verdict = (string) @stream_get_contents($readyPair[0], 2048);
                     @fclose($readyPair[0]);
                     @file_put_contents($readyFile, json_encode(['verdict' => $verdict]));
                     Downloads::destroy();
                     $purgeTree($storage);
                  }
               });

               // Child dies by SIGKILL inside RateLimit::verify() before writing "OK"
               $Limit = new class (limit: 5, window: 60, scope: 'purge-killed-rl') extends RateLimit {
                  public function probe (): void
                  {
                     posix_kill(posix_getpid(), SIGKILL);
                  }
               };

               $booting = new ReflectionMethod(HTTP_Server_CLI::class, 'booting');
               $booting->invoke($Server);
               PHP;
               [, $killedRaw, $killedExit] = $spawn(
                  $killedStorage,
                  $killedCode,
                  asRoot: true,
                  unshareFlags: '--user --map-root-user --map-auto --ipc'
               );
               $killedReadyData = is_file($killedReadyFile)
                  ? json_decode((string) file_get_contents($killedReadyFile), true)
                  : null;
               @unlink($killedReadyFile);
               $killedVerdict = is_array($killedReadyData) ? (string) ($killedReadyData['verdict'] ?? '') : '';

               yield assert(
                  assertion: $killedExit === 1
                     && str_contains($killedVerdict, 'fail!Server not started: Deferred RateLimit verification did not complete in the demoted child.')
                     && str_contains($killedRaw, 'Deferred RateLimit verification did not complete in the demoted child.'),
                  description: "purge() fails closed with exit 1 when RateLimit::\$deferred > 0 and demoted child dies without sending OK (code={$killedExit}, verdict={$killedVerdict}, raw={$killedRaw})"
               );

               // @ 2f. Foreign-owned storage/projects/<scope> in Demotable::reach():
               //   advises root ownership + 0755 on storage/projects/<scope> and NEVER
               //   recommends `chown -R <user>: .../storage/projects/<scope>`
               $foreignRootStorage = "{$base}/foreign-root-storage";
               mkdir($foreignRootStorage, 0755, true);
               $foreignRootCode = <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\ACI\Logs\Data\Record;
               use Bootgly\ACI\Logs\Handler;
               use Bootgly\ACI\Logs\Logger;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Interfaces\TCP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

               Display::show(Display::NONE);
               $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $purgeTree = static function (string $path) use (&$purgeTree): void {
                  if (is_link($path)) {
                     @unlink($path);
                     return;
                  }
                  if (is_dir($path)) {
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $purgeTree("{$path}/{$entry}");
                     }
                     @rmdir($path);
                     return;
                  }
                  @unlink($path);
               };
               register_shutdown_function(static function () use ($storage, $purgeTree): void {
                  $purgeTree($storage);
               });

               $runtimeInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($runtimeInfo) ? (string) $runtimeInfo['name'] : 'daemon';
               $runtimeUID = is_array($runtimeInfo) ? (int) $runtimeInfo['uid'] : 2;
               $foreignUID = $runtimeUID === 1 ? 2 : 1;

               mkdir("{$storage}/projects/ForeignRoot", 0755, true);
               chmod("{$storage}/projects", 0755);
               chmod("{$storage}/projects/ForeignRoot", 0755);

               $messages = [];
               Logger::$Tap = new class ($messages) extends Handler {
                  /** @var array<int,string> */
                  public array $messages;
                  /** @param array<int,string> $messages */
                  public function __construct (array &$messages)
                  {
                     parent::__construct();
                     $this->messages = &$messages;
                  }
                  protected function write (string $formatted, Record $Record): bool
                  {
                     $this->messages[] = $Record->message;

                     return true;
                  }
               };

               Context::bind('ForeignRoot');
               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65109, workers: 1, user: $runtimeUser));
               chown("{$storage}/projects/ForeignRoot", $foreignUID);

               $reach = (fn (array $parents, string $leaf, int $uid, int $gid): true|null|string => $this->reach($parents, $leaf, $uid, $gid))
                  ->bindTo($Server, TCP_Server_CLI::class);
               $res = $reach(['projects', 'ForeignRoot'], 'sessions', $runtimeUID, $runtimeUID);
               $ancestorsProp = new ReflectionProperty(TCP_Server_CLI::class, 'ancestors');
               $ancestors = $ancestorsProp->getValue($Server);

               echo json_encode([
                  'result' => $res,
                  'runtimeUser' => $runtimeUser,
                  'messages' => $messages,
                  'foreignPath' => "{$storage}/projects/ForeignRoot",
                  'ancestors' => $ancestors,
               ]);
               PHP;
               [$frData, $frRaw] = $spawn(
                  $foreignRootStorage,
                  $foreignRootCode,
                  asRoot: true,
                  unshareFlags: '--user --map-root-user --map-auto'
               );
               $frMsg = is_array($frData) && is_array($frData['messages'] ?? null)
                  ? implode("\n", $frData['messages'])
                  : '';
               $frPath = is_array($frData) ? (string) ($frData['foreignPath'] ?? '') : '';
               $frUser = is_array($frData) ? (string) ($frData['runtimeUser'] ?? 'daemon') : 'daemon';
               $frAncestors = is_array($frData) && is_array($frData['ancestors'] ?? null)
                  ? $frData['ancestors']
                  : [];

               yield assert(
                  assertion: is_array($frData)
                     && array_key_exists('result', $frData) && $frData['result'] === null
                     && str_contains($frMsg, "chown root: {$frPath}")
                     && str_contains($frMsg, "chmod 755 {$frPath}")
                     && str_contains($frMsg, "only storage/projects/ForeignRoot/sessions is made {$frUser}'s")
                     && str_contains($frMsg, "chown -R {$frUser}: {$frPath}") === false
                     && ($frAncestors["projects/ForeignRoot/sessions:{$frPath}"] ?? null) === false,
                  description: "Demotable::reach() on foreign-owned storage/projects/<scope> recommends root-owned 0755 and never chown -R <user> ({$frRaw})"
               );
            }
            else {
               yield (new Assertion(
                  description: 'HTTP_Server_CLI::booting()/purge() demotion legs: unshare --user --map-root-user --map-auto --ipc or System V IPC unavailable'
               ))->skip();
            }
         }
         else {
            yield (new Assertion(
               description: 'Demotable::provision()/reach() and HTTP_Server_CLI::booting()/purge() root legs: unshare --user --map-root-user unavailable'
            ))->skip();
         }

         // # 3. Demotable::store() Daemon fallback and Demotable::qualify() idempotency
         Logger::$Sinks = null;
         Context::bind($slugA);
         $ServerA = new HTTP_Server_CLI(Modes::Daemon);
         (function (): void {
            $this->store();
         })->call($ServerA);
         $sinksA = Logger::$Sinks?->Handlers ?? [];
         $fallbackA = $sinksA[0] ?? null;

         yield assert(
            assertion: $fallbackA instanceof FileHandler
               && $fallbackA->path === "{$storage}/projects/{$slugA}/logs/{channel}.log",
            description: 'Demotable::store() scopes Daemon fallback logs to storage/projects/<scope>/logs/{channel}.log when mounted'
         );

         $qualify = (fn (string $name): string => $this->qualify($name))->bindTo($ServerA, TCP_Server_CLI::class);
         $scopedSessions = $qualify('sessions');
         $idempotent = $qualify($scopedSessions);
         Context::reset();
         $unmountedSessions = $qualify('sessions');

         yield assert(
            assertion: $scopedSessions === "projects/{$slugA}/sessions"
               && $idempotent === "projects/{$slugA}/sessions"
               && $unmountedSessions === 'sessions',
            description: 'Demotable::qualify() prefixes relative storage dirs when mounted (idempotently) and leaves unmounted paths untouched'
         );

         // # 4. Real HTTP_Server_CLI::census() and authenticated HTTP_Server_CLI::delegate()
         //   under mounted Context: forged sibling JSONs (missing lock, unheld lock, wrong helper
         //   cmdline, or cross-project on isolated spool) are rejected; authentic shared-spool lease passes
         $srvStorage = "{$base}/server-storage";
         mkdir($srvStorage, 0700, true);
         $sharedSpool = "{$base}/shared-challenges";
         mkdir($sharedSpool, 0700, true);
         $srvCode = <<<'PHP'
         use Bootgly\ABI\Context;
         use Bootgly\ACI\Logs\Data\Display;
         use Bootgly\ACI\Process\State;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

         Display::show(Display::NONE);
         $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
         $sharedSpool = dirname($storage) . '/shared-challenges/';

         // @ 4a. census() under mounted Alpha creates projects/ (0755) + observability/<instance>/ (0700)
         Context::bind('Alpha');
         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new Configs(host: '127.0.0.1', port: 65110, workers: 1));
         HTTP_Server_CLI::$metrics = '/metrics';
         $censusMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'census');
         $censusMethod->invoke($Server);
         $projectsStat = @lstat("{$storage}/projects");
         $obsDir = "{$storage}/projects/Alpha/observability/" . basename($Server->Process->State->pidFile, '.json');
         $obsStat = @lstat($obsDir);

         // @ 4b. delegate() authentication checks
         $delegateMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'delegate');
         $validatorProp = new ReflectionProperty(HTTP_Server_CLI::class, 'validator');
         $helperReadyProp = new ReflectionProperty(HTTP_Server_CLI::class, 'helperReady');

         $AutoTLSShared = new AutoTLS(
            domains: ['localhost'],
            email: 'ops@example.com',
            path: "{$storage}/projects/Alpha/security/tls",
            challenges: $sharedSpool,
            port: 5002,
            options: ['verify_peer' => false]
         );
         $AutoTLSIsolated = new AutoTLS(
            domains: ['localhost'],
            email: 'ops@example.com',
            port: 5002,
            options: ['verify_peer' => false]
         );

         $spawnHelper = static function (string $title): array {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();
            if ($pid === 0) {
               fclose($pair[0]);
               if ($title !== '') {
                  cli_set_process_title($title);
               }
               fwrite($pair[1], 'ok');
               fread($pair[1], 1);
               fclose($pair[1]);
               exit(0);
            }
            fclose($pair[1]);
            fread($pair[0], 2);

            return [$pid, $pair[0]];
         };
         $stopHelper = static function (int $pid, mixed $sock): void {
            if (is_resource($sock)) {
               fclose($sock);
            }
            if ($pid > 0) {
               @posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $status);
            }
         };

         $master = posix_getpid();
         $plainPID = 0;
         $plainSock = null;
         $acmePID = 0;
         $acmeSock = null;
         $otherMasterPID = 0;
         $otherMasterSock = null;
         $otherAcmePID = 0;
         $zombiePID = 0;
         $BetaState = null;
         $GlobalBetaState = null;
         $GlobalAlphaState = null;

         try {
            [$plainPID, $plainSock] = $spawnHelper('unrelated-worker-process');
            [$acmePID, $acmeSock] = $spawnHelper('Bootgly: ACME helper');

            // Spawn a separate live master with its own live `: ACME helper` child
            // so we can independently pin authenticate($master) and helper PPid checks
            $otherPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $otherMasterPID = pcntl_fork();
            if ($otherMasterPID === 0) {
               fclose($otherPair[0]);
               $childPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $childPID = pcntl_fork();
               if ($childPID === 0) {
                  fclose($otherPair[1]);
                  fclose($childPair[0]);
                  cli_set_process_title('Bootgly: ACME helper');
                  fwrite($childPair[1], 'ok');
                  fread($childPair[1], 1);
                  fclose($childPair[1]);
                  exit(0);
               }
               fclose($childPair[1]);
               fread($childPair[0], 2);
               fwrite($otherPair[1], (string) $childPID . "\n");
               fread($otherPair[1], 1);
               fclose($childPair[0]);
               @posix_kill($childPID, SIGKILL);
               pcntl_waitpid($childPID, $st);
               fclose($otherPair[1]);
               exit(0);
            }
            fclose($otherPair[1]);
            $otherMasterSock = $otherPair[0];
            $otherAcmePID = (int) trim((string) fgets($otherMasterSock, 64));

            // Spawn a direct child titled `: ACME helper` that exits immediately
            // without being reaped yet, leaving a real zombie (State: Z)
            $zombiePair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $zombiePID = pcntl_fork();
            if ($zombiePID === 0) {
               fclose($zombiePair[0]);
               cli_set_process_title('Bootgly: ACME helper');
               fwrite($zombiePair[1], 'z');
               fclose($zombiePair[1]);
               exit(0);
            }
            fclose($zombiePair[1]);
            fread($zombiePair[0], 1);
            fclose($zombiePair[0]);
            $zombieReady = false;
            for ($w = 0; $w < 100; $w++) {
               $zStatus = @file_get_contents("/proc/{$zombiePID}/status");
               if (is_string($zStatus) && preg_match('/^State:\s+Z/m', $zStatus) === 1) {
                  $zombieReady = true;
                  break;
               }
               usleep(5_000);
            }

            // Case 1: Forged sibling JSON in Beta with NO .lock file -> rejected
            $betaPids = "{$storage}/projects/Beta/pids";
            mkdir($betaPids, 0755, true);
            chmod("{$storage}/projects/Beta", 0700);
            $forgedJson = "{$betaPids}/Beta.8443.json";
            $leasePayload = static function (int $helper, string $spool, null|int $owner = null, null|string $project = null) use ($master): string {
               $payload = [
                  'master' => $owner ?? $master,
                  'workers' => [],
                  'started' => time(),
                  'type' => 'WPI',
                  'host' => '127.0.0.1',
                  'port' => 8443,
                  'AutoTLS' => [
                     'validation' => 5002,
                     'challenges' => $spool,
                     'ready' => true,
                     'helper' => $helper,
                  ],
               ];
               if ($project !== null) {
                  $payload['project'] = $project;
               }

               return (string) json_encode($payload);
            };
            file_put_contents($forgedJson, $leasePayload($acmePID, $sharedSpool));
            $noLockAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSShared);

            // Case 2: Forged sibling JSON with UNHELD 0600 .lock file -> rejected
            $forgedLock = "{$betaPids}/Beta.8443.lock";
            file_put_contents($forgedLock, '');
            chmod($forgedLock, 0600);
            $unheldLockAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSShared);
            @unlink($forgedJson);
            @unlink($forgedLock);

            // Case 3: Real held .lock in Beta, live child WITHOUT ': ACME helper' title -> rejected
            Context::bind('Beta');
            $BetaState = new State('Beta', '8443');
            $betaLocked = $BetaState->lock(LOCK_EX | LOCK_NB);
            $BetaState->save(json_decode($leasePayload($plainPID, $sharedSpool), true));
            Context::bind('Alpha');
            $wrongTitleAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSShared);

            // Case 3b: Held .lock, valid live master + its live `: ACME helper` child,
            //   but `'master'` is NOT the lock holder -> pins State::authenticate($master)
            $BetaState->save(json_decode($leasePayload($otherAcmePID, $sharedSpool, $otherMasterPID), true));
            $wrongMasterAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSShared);

            // Case 3c: Held .lock + authentic lock-holder master, but `'helper'` is a live
            //   `: ACME helper` belonging to a different parent -> pins PPid check
            $BetaState->save(json_decode($leasePayload($otherAcmePID, $sharedSpool, $master), true));
            $nonChildHelperAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSShared);

            // Case 3d: Held .lock + authentic lock-holder master, but `'helper'` direct child
            //   exited without being reaped (State: Z zombie) -> pins zombie rejection
            $BetaState->save(json_decode($leasePayload($zombiePID, $sharedSpool, $master), true));
            $zombieHelperAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSShared);

            // Case 4: Real held .lock + real ': ACME helper' in Beta, but Alpha uses isolated spool -> rejected
            $BetaState->save(json_decode($leasePayload($acmePID, $AutoTLSIsolated->challenges), true));
            $isolatedCrossAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSIsolated);

            // Case 5: Real held .lock + real ': ACME helper' in Beta with explicit shared spool -> accepted
            $BetaState->save(json_decode($leasePayload($acmePID, $sharedSpool), true));
            $validSharedAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSShared);
            $validator = (int) $validatorProp->getValue($Server);
            $helperReady = (bool) $helperReadyProp->getValue($Server);

            // Global storage/pids/ delegate() isolation under isolated AutoTLS spool
            $BetaState->clean();
            $BetaState = null;
            if (is_dir("{$storage}/pids") === false) {
               mkdir("{$storage}/pids", 0700, true);
            }
            $GlobalBetaState = new State('Beta', '8443', project: '');
            $globalBetaLocked = $GlobalBetaState->lock(LOCK_EX | LOCK_NB);
            $GlobalBetaState->save(json_decode($leasePayload($acmePID, $AutoTLSIsolated->challenges, project: 'Beta'), true));
            $globalBetaAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSIsolated);
            $GlobalBetaState->clean();
            $GlobalBetaState = null;

            $GlobalAlphaState = new State('Alpha', '8443', project: '');
            $globalAlphaLocked = $GlobalAlphaState->lock(LOCK_EX | LOCK_NB);
            // Forged/prefix-colliding Alpha.8443 whose decoded 'project' is 'Beta' -> rejected
            $GlobalAlphaState->save(json_decode($leasePayload($acmePID, $AutoTLSIsolated->challenges, project: 'Beta'), true));
            $globalWrongProjectAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSIsolated);
            // Missing 'project' -> rejected
            $GlobalAlphaState->save(json_decode($leasePayload($acmePID, $AutoTLSIsolated->challenges), true));
            $globalMissingProjectAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSIsolated);
            // Matching 'project' => 'Alpha' -> accepted
            $GlobalAlphaState->save(json_decode($leasePayload($acmePID, $AutoTLSIsolated->challenges, project: 'Alpha'), true));
            $globalMatchAccepted = (bool) $delegateMethod->invoke($Server, $AutoTLSIsolated);
            $globalValidatorMatches = (int) $validatorProp->getValue($Server) === $master;
            $globalHelperReady = (bool) $helperReadyProp->getValue($Server);

            echo json_encode([
               'projectsMode' => is_array($projectsStat) ? ((int) $projectsStat['mode'] & 07777) : -1,
               'obsExists' => is_array($obsStat) && (((int) $obsStat['mode'] & 0777) === 0700),
               'betaLocked' => $betaLocked,
               'noLockAccepted' => $noLockAccepted,
               'unheldLockAccepted' => $unheldLockAccepted,
               'wrongTitleAccepted' => $wrongTitleAccepted,
               'otherMasterReady' => $otherMasterPID > 0 && $otherAcmePID > 0,
               'wrongMasterAccepted' => $wrongMasterAccepted,
               'nonChildHelperAccepted' => $nonChildHelperAccepted,
               'zombieReady' => $zombieReady,
               'zombieHelperAccepted' => $zombieHelperAccepted,
               'isolatedCrossAccepted' => $isolatedCrossAccepted,
               'validSharedAccepted' => $validSharedAccepted,
               'validatorMatches' => $validator === $master,
               'helperReady' => $helperReady,
               'globalBetaLocked' => $globalBetaLocked,
               'globalBetaAccepted' => $globalBetaAccepted,
               'globalAlphaLocked' => $globalAlphaLocked,
               'globalWrongProjectAccepted' => $globalWrongProjectAccepted,
               'globalMissingProjectAccepted' => $globalMissingProjectAccepted,
               'globalMatchAccepted' => $globalMatchAccepted,
               'globalValidatorMatches' => $globalValidatorMatches,
               'globalHelperReady' => $globalHelperReady,
            ]);
         }
         finally {
            $BetaState?->clean();
            $GlobalBetaState?->clean();
            $GlobalAlphaState?->clean();
            $stopHelper($plainPID, $plainSock);
            $stopHelper($acmePID, $acmeSock);
            $stopHelper($otherMasterPID, $otherMasterSock);
            if ($zombiePID > 0) {
               pcntl_waitpid($zombiePID, $zSt);
            }
            $AutoTLSShared->retire();
            $AutoTLSIsolated->retire();
         }
         PHP;
         [$srvData, $srvRaw] = $spawn($srvStorage, $srvCode);

         yield assert(
            assertion: is_array($srvData)
               && ($srvData['projectsMode'] ?? -1) === 0755
               && ($srvData['obsExists'] ?? false) === true
               && ($srvData['betaLocked'] ?? false) === true
               && ($srvData['noLockAccepted'] ?? true) === false
               && ($srvData['unheldLockAccepted'] ?? true) === false
               && ($srvData['wrongTitleAccepted'] ?? true) === false
               && ($srvData['otherMasterReady'] ?? false) === true
               && ($srvData['wrongMasterAccepted'] ?? true) === false
               && ($srvData['nonChildHelperAccepted'] ?? true) === false
               && ($srvData['zombieReady'] ?? false) === true
               && ($srvData['zombieHelperAccepted'] ?? true) === false
               && ($srvData['isolatedCrossAccepted'] ?? true) === false
               && ($srvData['validSharedAccepted'] ?? false) === true
               && ($srvData['validatorMatches'] ?? false) === true
               && ($srvData['helperReady'] ?? false) === true
               && ($srvData['globalBetaLocked'] ?? false) === true
               && ($srvData['globalBetaAccepted'] ?? true) === false
               && ($srvData['globalAlphaLocked'] ?? false) === true
               && ($srvData['globalWrongProjectAccepted'] ?? true) === false
               && ($srvData['globalMissingProjectAccepted'] ?? true) === false
               && ($srvData['globalMatchAccepted'] ?? false) === true
               && ($srvData['globalValidatorMatches'] ?? false) === true
               && ($srvData['globalHelperReady'] ?? false) === true,
            description: "census() isolates mounted observability dirs (0700) and delegate() rejects forged/unheld/wrong-cmdline/non-holder-master/non-child-helper/zombie-helper/cross-project-isolated and global storage/pids/ cross-project or missing-project leases while accepting authentic shared-spool and matching global-project leases ({$srvRaw})"
         );

         // @ 4c. Negative case: HTTP_Server_CLI::census() fails closed on symlinked
         //   storage/projects without creating directories outside storage
         $symCensusStorage = "{$base}/sym-census-storage";
         $symCensusOutside = "{$base}/sym-census-outside";
         mkdir($symCensusStorage, 0700, true);
         mkdir($symCensusOutside, 0700, true);
         $symCensusCode = "define('BOOTGLY_TEST_OUTSIDE', " . var_export($symCensusOutside, true) . ");\n" . <<<'PHP'
         use Bootgly\ABI\Context;
         use Bootgly\ACI\Logs\Data\Display;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

         Display::show(Display::NONE);
         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new Configs(host: '127.0.0.1', port: 65111, workers: 1));
         symlink(BOOTGLY_TEST_OUTSIDE, rtrim(BOOTGLY_STORAGE_DIR, '/') . '/projects');
         Context::bind('Alpha');
         HTTP_Server_CLI::$metrics = '/metrics';
         $censusMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'census');
         $censusMethod->invoke($Server);
         PHP;
         [, $symCensusRaw, $symCensusExit] = $spawn($symCensusStorage, $symCensusCode);
         $symCensusOutsideEntries = array_values(array_diff((array) @scandir($symCensusOutside), ['.', '..']));

         yield assert(
            assertion: $symCensusExit === 1
               && str_contains($symCensusRaw, 'Server not started:')
               && str_contains($symCensusRaw, 'could not be prepared safely')
               && $symCensusOutsideEntries === [],
            description: "HTTP_Server_CLI::census() fails closed on symlinked storage/projects without creating outside dirs (code={$symCensusExit}, out={$symCensusRaw})"
         );

         // # 5. Pre-existing ACME/AutoTLS leaves under 0777 storage/projects/<scope> fail closed
         //   across Challenges, AutoTLS, Account, Certificates, Swaps, and HTTP_Server_CLI::prime(),
         //   and Session\Handlers\Cache fails closed on symlinked BOOTGLY_STORAGE_DIR (with and
         //   without explicit secret) and on 01777 storage/projects/<scope> in establish() and import()
         $acmeUnsafeStorage = "{$base}/acme-unsafe-storage";
         mkdir($acmeUnsafeStorage, 0700, true);
         $acmeUnsafeCode = <<<'PHP'
         use Bootgly\ABI\Context;
         use Bootgly\ACI\Logs\Data\Display;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Account;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Certificates;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Challenges;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Swaps;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

         Display::show(Display::NONE);
         $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
         $alphaDir = "{$storage}/projects/Alpha";
         Context::bind('Alpha');

         // @ 1) Pre-populate legitimate AutoTLS / ACME state while storage/projects/Alpha is safe
         $AutoTLS = new AutoTLS(
            domains: ['localhost'],
            email: 'ops@example.com',
            port: 5002,
            options: ['verify_peer' => false]
         );
         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new Configs(
            host: '127.0.0.1',
            port: 65112,
            workers: 1,
            user: posix_getuid() === 0 ? 'daemon' : null,
            AutoTLS: $AutoTLS
         ));

         $Snapshot = $AutoTLS->snapshot();
         $safeContext = $AutoTLS->context;
         $safeCertSnapshot = $AutoTLS->Certificates->snapshot();
         $seededDropToken = Challenges::save('tok-drop-123', 'tok-drop-123.thumbprint', $AutoTLS->challenges);
         Challenges::charter('test-alpha-unsafe', $AutoTLS->challenges);
         $safeChallengeLoaded = Challenges::load('tok-drop-123');
         $_ = $AutoTLS->Account->Key;
         $AutoTLS->Account->save('https://acme.example/acct/1');
         $AutoTLS->Account->update('ops@example.com');
         chmod("{$AutoTLS->Account->path}key.pem", 0644);
         $AccountFresh = new Account($AutoTLS->Account->path, $AutoTLS->bits);

         $swapsNonRoot = posix_geteuid() !== 0;
         $seededAttempt = null;
         $seededFetch = null;
         $seededResolve = null;
         $seededCollect = [];
         $oldGeneration = str_repeat('a', 32);
         $oldAttempt = str_repeat('b', 32);
         $blockedGeneration = str_repeat('c', 32);
         $RetiredSwaps = null;
         $SwapsReader = null;
         $legacySwapRequest = '';
         $seededLegacyRequest = false;
         if ($swapsNonRoot && $Snapshot !== null) {
            $seededAttempt = $AutoTLS->Swaps->request($Snapshot);
            if (is_string($seededAttempt)) {
               $AutoTLS->Swaps->acknowledge(
                  $seededAttempt,
                  $Snapshot->generation,
                  posix_getpid(),
                  true,
                  $Snapshot->certificateHash,
                  $Snapshot->keyHash
               );
               $AutoTLS->Swaps->complete($Snapshot, $seededAttempt);
               $AutoTLS->Swaps->acknowledge(
                  $oldAttempt,
                  $oldGeneration,
                  posix_getpid(),
                  true,
                  $Snapshot->certificateHash,
                  $Snapshot->keyHash
               );
               $seededFetch = $AutoTLS->Swaps->fetch();
               $seededResolve = $AutoTLS->Swaps->resolve();
               $seededCollect = $AutoTLS->Swaps->collect($Snapshot->generation, $seededAttempt);
            }
            $RetiredSwaps = new Swaps($AutoTLS->Swaps->base, bin2hex(random_bytes(8)));
            $RetiredSwaps->request($Snapshot);
            $RetiredSwaps->release();
            $SwapsReader = new Swaps($AutoTLS->Swaps->base, $AutoTLS->Swaps->instance);
            $legacySwapRequest = "{$AutoTLS->Swaps->base}request.json";
            file_put_contents($legacySwapRequest, '{"legacy":true}');
            chmod($legacySwapRequest, 0600);
            $seededLegacyRequest = is_file($legacySwapRequest);
         }
         $SwapsFresh = new Swaps($AutoTLS->Swaps->base, bin2hex(random_bytes(8)));

         $catchMessage = static function (callable $fn): string {
            try {
               $fn();

               return '';
            }
            catch (RuntimeException $Error) {
               return $Error->getMessage();
            }
         };

         try {
            // @ 2) Tamper storage/projects/Alpha to 0777 with all leaf dirs & files pre-existing
            chmod($alphaDir, 0777);

            // Challenges::save(), Challenges::drop(), and Challenges::load()
            $saveBlocked = Challenges::save('tok-unsafe-123', 'tok-unsafe-123.thumbprint', $AutoTLS->challenges) === false
               && is_file("{$AutoTLS->challenges}tok-unsafe-123") === false;
            $dropBlocked = Challenges::drop('tok-drop-123', $AutoTLS->challenges) === false
               && is_file("{$AutoTLS->challenges}tok-drop-123") === true;
            $loadBlocked = Challenges::load('tok-drop-123') === null;

            // Read entrypoints fail closed under 0777 storage/projects/Alpha
            $AccountUnsafe = new Account($AutoTLS->Account->path, $AutoTLS->bits);
            $accountReadBlocked = $AccountUnsafe->URL === null && $AccountUnsafe->contact === null;
            $autoTLSSnapshotBlocked = $AutoTLS->snapshot() === null;
            $unsafeContext = $AutoTLS->context;
            $autoTLSContextBlocked = array_key_exists('local_cert', $unsafeContext) === false
               && array_key_exists('local_pk', $unsafeContext) === false;
            $certSnapshotBlocked = $AutoTLS->Certificates->snapshot() === null
               && $AutoTLS->Certificates->certificate === null
               && $AutoTLS->Certificates->key === null;

            // AutoTLS::forge() (even with valid pre-existing bootstrap cert) & AutoTLS::renew()
            $forgeErr = $catchMessage(static fn () => $AutoTLS->forge());
            $renewErr = $catchMessage(static fn () => $AutoTLS->renew());
            $renewLockAbsent = is_file("{$AutoTLS->path}renew.lock") === false;

            // Account::generate() (pre-existing key.pem untouched), persist(), reset()
            $generateErr = $catchMessage(static function () use ($AccountFresh): void {
               $_ = $AccountFresh->Key;
            });
            clearstatcache(true, "{$AccountFresh->path}key.pem");
            $keyStat = @lstat("{$AccountFresh->path}key.pem");
            $keyUntouched = is_array($keyStat) && (((int) $keyStat['mode'] & 0777) === 0644);

            $persistErr = $catchMessage(static fn () => $AccountFresh->save('https://acme.example/acct/2'));
            $urlUntouched = trim((string) @file_get_contents("{$AccountFresh->path}url")) === 'https://acme.example/acct/1';

            $resetErr = $catchMessage(static fn () => $AccountFresh->reset());
            $resetUntouched = is_file("{$AccountFresh->path}url") === true
               && is_file("{$AccountFresh->path}contact") === true
               && $AccountFresh->URL === 'https://acme.example/acct/1'
               && $AccountFresh->contact === 'ops@example.com';

            // Certificates::prepare() on pre-existing certificate store directory
            $prepareMethod = new ReflectionMethod(Certificates::class, 'prepare');
            $certPrepareErr = $catchMessage(static fn () => $prepareMethod->invoke($AutoTLS->Certificates, $AutoTLS->Certificates->path));

            // Swaps::claim() on fresh instance, Swaps::write() on already-leased instance,
            // and Swaps read/coordination entrypoints (fetch, resolve, collect, sweep, prune)
            $claimMethod = new ReflectionMethod(Swaps::class, 'claim');
            $claimBlocked = $claimMethod->invoke($SwapsFresh) === false
               && is_file("{$AutoTLS->Swaps->base}{$SwapsFresh->instance}.owner.lock") === false
               && is_dir("{$AutoTLS->Swaps->base}{$SwapsFresh->instance}") === false;
            $writeBlocked = $Snapshot !== null
               && $AutoTLS->Swaps->acknowledge(
                  bin2hex(random_bytes(16)),
                  $blockedGeneration,
                  posix_getpid(),
                  true,
                  $Snapshot->certificateHash,
                  $Snapshot->keyHash
               ) === false
               && is_dir("{$AutoTLS->Swaps->path}{$blockedGeneration}") === false;

            $swapsFetchBlocked = true;
            $swapsResolveBlocked = true;
            $swapsCollectBlocked = true;
            $swapsSweepBlocked = true;
            $swapsPruneBlocked = true;
            $swapsStateIntact = true;
            if ($swapsNonRoot && $Snapshot !== null && is_string($seededAttempt)) {
               $swapsFetchBlocked = $AutoTLS->Swaps->fetch() === null
                  && ($SwapsReader === null || $SwapsReader->fetch() === null);
               $swapsResolveBlocked = $AutoTLS->Swaps->resolve() === null
                  && ($SwapsReader === null || $SwapsReader->resolve() === null);
               $swapsCollectBlocked = $AutoTLS->Swaps->collect($Snapshot->generation, $seededAttempt) === []
                  && ($SwapsReader === null || $SwapsReader->collect($Snapshot->generation, $seededAttempt) === []);

               $AutoTLS->Swaps->sweep();
               $SwapsReader?->sweep();
               $swapsSweepBlocked = $RetiredSwaps !== null
                  && is_dir(rtrim($RetiredSwaps->path, '/')) === true
                  && is_file("{$AutoTLS->Swaps->base}{$RetiredSwaps->instance}.owner.lock") === true
                  && is_file($legacySwapRequest) === true;

               $AutoTLS->Swaps->prune($Snapshot->generation, $seededAttempt);
               $SwapsReader?->prune($Snapshot->generation, $seededAttempt);
               $swapsPruneBlocked = is_dir("{$AutoTLS->Swaps->path}{$oldGeneration}/{$oldAttempt}") === true
                  && is_file("{$AutoTLS->Swaps->path}{$oldGeneration}/{$oldAttempt}/" . posix_getpid() . '.json') === true;

               $swapsStateIntact = is_file("{$AutoTLS->Swaps->path}request.json") === true
                  && is_file("{$AutoTLS->Swaps->path}applied.json") === true
                  && is_dir("{$AutoTLS->Swaps->path}{$Snapshot->generation}/{$seededAttempt}") === true;
            }

            // HTTP_Server_CLI::prime() refuses before $this->own($AutoTLS->path)
            $primeMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'prime');
            $primeErr = $catchMessage(static fn () => $primeMethod->invoke($Server));
            // — and before the challenges, when only they are in the refused storage
            $elsewhere = dirname($storage) . '/acme-elsewhere/';
            mkdir($elsewhere, 0700);
            $Property = new ReflectionProperty(HTTP_Server_CLI::class, 'AutoTLS');
            $Property->setValue($Server, new AutoTLS(
               domains: ['localhost'], email: 'ops@example.com', port: 5002, path: $elsewhere, challenges: $AutoTLS->challenges
            ));
            $challengesErr = $catchMessage(static fn () => $primeMethod->invoke($Server));
            $Property->setValue($Server, $AutoTLS);

            echo json_encode([
               'seeded' => $Snapshot !== null
                  && is_string($safeContext['local_cert'] ?? null)
                  && $safeCertSnapshot !== null
                  && $safeChallengeLoaded === 'tok-drop-123.thumbprint'
                  && $seededDropToken === true
                  && (
                     $swapsNonRoot === false
                     || (
                        is_string($seededAttempt)
                        && is_array($seededFetch) && ($seededFetch['attempt'] ?? null) === $seededAttempt
                        && $seededResolve === $Snapshot->generation
                        && array_key_exists(posix_getpid(), $seededCollect)
                        && $seededLegacyRequest === true
                     )
                  ),
               'saveBlocked' => $saveBlocked,
               'dropBlocked' => $dropBlocked,
               'loadBlocked' => $loadBlocked,
               'accountReadBlocked' => $accountReadBlocked,
               'autoTLSSnapshotBlocked' => $autoTLSSnapshotBlocked,
               'autoTLSContextBlocked' => $autoTLSContextBlocked,
               'certSnapshotBlocked' => $certSnapshotBlocked,
               'forgeErr' => $forgeErr,
               'renewErr' => $renewErr,
               'renewLockAbsent' => $renewLockAbsent,
               'generateErr' => $generateErr,
               'keyUntouched' => $keyUntouched,
               'persistErr' => $persistErr,
               'urlUntouched' => $urlUntouched,
               'resetErr' => $resetErr,
               'resetUntouched' => $resetUntouched,
               'certPrepareErr' => $certPrepareErr,
               'claimBlocked' => $claimBlocked,
               'writeBlocked' => $writeBlocked,
               'swapsFetchBlocked' => $swapsFetchBlocked,
               'swapsResolveBlocked' => $swapsResolveBlocked,
               'swapsCollectBlocked' => $swapsCollectBlocked,
               'swapsSweepBlocked' => $swapsSweepBlocked,
               'swapsPruneBlocked' => $swapsPruneBlocked,
               'swapsStateIntact' => $swapsStateIntact,
               'primeErr' => $primeErr,
               'challengesErr' => $challengesErr,
            ]);
         }
         finally {
            Challenges::release('test-alpha-unsafe');
            @chmod($alphaDir, 0700);
            $SwapsReader?->release();
            $RetiredSwaps?->release();
            $SwapsFresh->release();
            $AutoTLS->retire();
         }
         PHP;
         [$acmeUnsafeData, $acmeUnsafeRaw] = $spawn($acmeUnsafeStorage, $acmeUnsafeCode);
         // ! Refused, with the reason and the command that corrects it
         $remedied = static fn (mixed $message): bool
            => preg_match('/could not be prepared safely: .+ run `chmod /', (string) $message) === 1;

         yield assert(
            assertion: is_array($acmeUnsafeData)
               && ($acmeUnsafeData['seeded'] ?? false) === true
               && ($acmeUnsafeData['saveBlocked'] ?? false) === true
               && ($acmeUnsafeData['dropBlocked'] ?? false) === true
               && $remedied($acmeUnsafeData['forgeErr'] ?? '')
               && $remedied($acmeUnsafeData['renewErr'] ?? '')
               && ($acmeUnsafeData['renewLockAbsent'] ?? false) === true
               && $remedied($acmeUnsafeData['generateErr'] ?? '')
               && ($acmeUnsafeData['keyUntouched'] ?? false) === true
               && $remedied($acmeUnsafeData['persistErr'] ?? '')
               && ($acmeUnsafeData['urlUntouched'] ?? false) === true
               && $remedied($acmeUnsafeData['resetErr'] ?? '')
               && ($acmeUnsafeData['resetUntouched'] ?? false) === true
               && $remedied($acmeUnsafeData['certPrepareErr'] ?? '')
               && ($acmeUnsafeData['claimBlocked'] ?? false) === true
               && ($acmeUnsafeData['writeBlocked'] ?? false) === true
               && $remedied($acmeUnsafeData['primeErr'] ?? '')
               && $remedied($acmeUnsafeData['challengesErr'] ?? '')
               && str_starts_with((string) $acmeUnsafeData['challengesErr'], 'Auto-TLS challenge directory '),
            description: "pre-existing ACME/AutoTLS leaves under 0777 storage/projects/<scope> fail closed in Challenges::save()/drop(), AutoTLS::forge()/renew(), Account::generate()/persist()/reset(), Certificates::prepare(), Swaps::claim()/write(), and HTTP_Server_CLI::prime() ({$acmeUnsafeRaw})"
         );

         yield assert(
            assertion: is_array($acmeUnsafeData)
               && ($acmeUnsafeData['seeded'] ?? false) === true
               && ($acmeUnsafeData['loadBlocked'] ?? false) === true
               && ($acmeUnsafeData['accountReadBlocked'] ?? false) === true
               && ($acmeUnsafeData['autoTLSSnapshotBlocked'] ?? false) === true
               && ($acmeUnsafeData['autoTLSContextBlocked'] ?? false) === true
               && ($acmeUnsafeData['certSnapshotBlocked'] ?? false) === true
               && ($acmeUnsafeData['swapsFetchBlocked'] ?? false) === true
               && ($acmeUnsafeData['swapsResolveBlocked'] ?? false) === true
               && ($acmeUnsafeData['swapsCollectBlocked'] ?? false) === true
               && ($acmeUnsafeData['swapsSweepBlocked'] ?? false) === true
               && ($acmeUnsafeData['swapsPruneBlocked'] ?? false) === true
               && ($acmeUnsafeData['swapsStateIntact'] ?? false) === true,
            description: "pre-existing ACME/AutoTLS read and coordination entrypoints under 0777 storage/projects/<scope> fail closed in Challenges::load(), Account::__construct(), AutoTLS::snapshot()/context, Certificates::snapshot(), and Swaps::fetch()/resolve()/collect()/sweep()/prune() leaving request.json and generation dirs intact ({$acmeUnsafeRaw})"
         );

         $symSessOutside = "{$base}/sym-session-outside";
         $symSessStorage = "{$base}/sym-session-storage";
         mkdir($symSessOutside, 0700, true);
         symlink($symSessOutside, $symSessStorage);
         $symSessCode = <<<'PHP'
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;

         $error = '';
         try {
            new Cache(['secret' => str_repeat('s', 32)]);
         }
         catch (RuntimeException $Error) {
            $error = $Error->getMessage();
         }
         echo json_encode(['error' => $error]);
         PHP;
         [$symSessData, $symSessRaw] = $spawn($symSessStorage, $symSessCode);

         yield assert(
            assertion: is_array($symSessData)
               && str_contains((string) ($symSessData['error'] ?? ''), 'symbolic link ancestor')
               && is_dir("{$symSessOutside}/sessions") === false,
            description: "unmounted Session\\Handlers\\Cache::store() refuses symlinked BOOTGLY_STORAGE_DIR before mkdir() without creating outside sessions dir ({$symSessRaw})"
         );

         // @ 5b. Unmounted default new Session\Handlers\Cache() (NO explicit secret)
         //   on symlinked BOOTGLY_STORAGE_DIR refuses before mkdir() without creating /outside/sessions
         $symDefOutside = "{$base}/sym-session-default-outside";
         $symDefStorage = "{$base}/sym-session-default-storage";
         mkdir($symDefOutside, 0700, true);
         symlink($symDefOutside, $symDefStorage);
         $symDefCode = <<<'PHP'
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;

         $error = '';
         try {
            new Cache();
         }
         catch (RuntimeException $Error) {
            $error = $Error->getMessage();
         }
         echo json_encode(['error' => $error]);
         PHP;
         [$symDefData, $symDefRaw] = $spawn($symDefStorage, $symDefCode);

         yield assert(
            assertion: is_array($symDefData)
               && str_contains((string) ($symDefData['error'] ?? ''), 'symbolic link ancestor')
               && is_dir("{$symDefOutside}/sessions") === false,
            description: "unmounted default Session\\Handlers\\Cache() (no explicit secret) refuses symlinked BOOTGLY_STORAGE_DIR without creating outside sessions dir ({$symDefRaw})"
         );

         // @ 5c. Mounted Context::bind('Alpha') with pre-existing sessions/ under 01777
         //   storage/projects/Alpha using CacheResource(memory) fails closed in both establish() and import()
         $stickySessStorage = "{$base}/sticky-unsafe-session-storage";
         mkdir("{$stickySessStorage}/projects/Alpha/sessions", 0700, true);
         chmod("{$stickySessStorage}/projects", 0755);
         chmod("{$stickySessStorage}/projects/Alpha", 01777);
         chmod("{$stickySessStorage}/projects/Alpha/sessions", 0700);
         $stickySessCode = <<<'PHP'
         use Bootgly\ABI\Context;
         use Bootgly\ABI\Resources\Cache as CacheResource;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;

         $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
         $alphaDir = "{$storage}/projects/Alpha";
         $keyFile = "{$alphaDir}/sessions/.cache.key";
         Context::bind('Alpha');

         try {
            // 1) establish(): pre-existing sessions/ under 01777 Alpha with no key yet -> fails closed
            $establishError = '';
            try {
               new Cache(new CacheResource(['driver' => 'memory']));
            }
            catch (RuntimeException $Error) {
               $establishError = $Error->getMessage();
            }
            $keyCreatedOnUnsafe = is_file($keyFile);

            // 2) Seed genuine key on safe 0700 Alpha, then re-tamper to 01777 -> import() fails closed
            chmod($alphaDir, 0700);
            new Cache(new CacheResource(['driver' => 'memory']));
            $keySeededOnSafe = is_file($keyFile);

            chmod($alphaDir, 01777);
            $importError = '';
            try {
               new Cache(new CacheResource(['driver' => 'memory']));
            }
            catch (RuntimeException $Error) {
               $importError = $Error->getMessage();
            }

            echo json_encode([
               'establishError' => $establishError,
               'keyCreatedOnUnsafe' => $keyCreatedOnUnsafe,
               'keySeededOnSafe' => $keySeededOnSafe,
               'importError' => $importError,
            ]);
         }
         finally {
            @chmod($alphaDir, 0700);
         }
         PHP;
         [$stickySessData, $stickySessRaw] = $spawn($stickySessStorage, $stickySessCode);

         yield assert(
            assertion: is_array($stickySessData)
               && str_starts_with($stickySessData['establishError'] ?? '', 'Failed to prepare the Session Cache key directory: ')
               && str_contains($stickySessData['establishError'] ?? '', 'run `chmod ')
               && ($stickySessData['keyCreatedOnUnsafe'] ?? true) === false
               && ($stickySessData['keySeededOnSafe'] ?? false) === true
               && str_starts_with($stickySessData['importError'] ?? '', 'Session Cache key path ancestor is unsafe: '),
            description: "mounted Session\\Handlers\\Cache with CacheResource(memory) and pre-existing sessions/ under 01777 storage/projects/Alpha fails closed in both establish() and import() ({$stickySessRaw})"
         );

         // @ 5d. Session\Handlers\Cache with relative, double-slash, outside-symlinked,
         //   ..-over-symlink, non-sticky 0777 custom parent, and ..-over-0777 popped dir
         //   secret_path fails closed BEFORE mkdir() without creating any directories
         $nonCanonKit = "{$base}/sym-session-noncanon-kit";
         $nonCanonOutside = "{$base}/sym-session-noncanon-outside";
         $nonCanonOutsideLink = "{$base}/sym-session-noncanon-outside-link";
         $wideParent = "{$base}/sym-session-noncanon-wide";
         $safePopBase = "{$base}/sym-session-pop-safe";
         $evilPopDir = "{$safePopBase}/evil";
         mkdir($nonCanonKit, 0700, true);
         mkdir($nonCanonOutside, 0700, true);
         mkdir($wideParent, 0700, true);
         chmod($wideParent, 0777);
         mkdir($evilPopDir, 0700, true);
         chmod($evilPopDir, 0777);
         symlink($nonCanonOutside, "{$nonCanonKit}/storage");
         symlink($nonCanonOutside, $nonCanonOutsideLink);
         $nonCanonCode = "define('BOOTGLY_TEST_KIT', " . var_export($nonCanonKit, true) . ");\n"
            . "define('BOOTGLY_TEST_OUTSIDE_LINK', " . var_export($nonCanonOutsideLink, true) . ");\n"
            . "define('BOOTGLY_TEST_WIDE_PARENT', " . var_export($wideParent, true) . ");\n"
            . "define('BOOTGLY_TEST_EVIL_POP', " . var_export($evilPopDir, true) . ");\n"
            . <<<'PHP'
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;

         chdir(BOOTGLY_TEST_KIT);
         $run = static function (string $secretPath): string {
            try {
               new Cache([
                  'driver' => 'memory',
                  'secret_path' => $secretPath,
               ]);

               return '';
            }
            catch (RuntimeException $Error) {
               return $Error->getMessage();
            }
         };

         echo json_encode([
            'relativeErr' => $run('storage/rel_sessions/.cache.key'),
            'doubleSlashErr' => $run(BOOTGLY_TEST_KIT . '//storage/ds_sessions/.cache.key'),
            'outsideLinkErr' => $run(BOOTGLY_TEST_OUTSIDE_LINK . '/ext_sessions/deep/.cache.key'),
            'popLinkErr' => $run(BOOTGLY_TEST_OUTSIDE_LINK . '/../escaped_pop/.cache.key'),
            'wideParentErr' => $run(BOOTGLY_TEST_WIDE_PARENT . '/new_sub/.cache.key'),
            'evilPopErr' => $run(BOOTGLY_TEST_EVIL_POP . '/../created-before-throw/.cache.key'),
         ]);
         PHP;
         [$nonCanonData, $nonCanonRaw] = $spawn("{$nonCanonKit}/storage", $nonCanonCode);
         $nonCanonOutsideEntries = array_values(array_diff((array) @scandir($nonCanonOutside), ['.', '..']));
         chmod($wideParent, 0700);
         chmod($evilPopDir, 0700);

         yield assert(
            assertion: is_array($nonCanonData)
               && str_contains((string) ($nonCanonData['relativeErr'] ?? ''), 'symbolic link ancestor')
               && str_contains((string) ($nonCanonData['doubleSlashErr'] ?? ''), 'symbolic link ancestor')
               && str_contains((string) ($nonCanonData['outsideLinkErr'] ?? ''), 'symbolic link ancestor')
               && str_contains((string) ($nonCanonData['popLinkErr'] ?? ''), 'symbolic link ancestor')
               && str_contains((string) ($nonCanonData['wideParentErr'] ?? ''), 'ancestor is replaceable')
               && str_contains((string) ($nonCanonData['evilPopErr'] ?? ''), 'ancestor is replaceable')
               && $nonCanonOutsideEntries === []
               && is_dir("{$base}/escaped_pop") === false
               && is_dir("{$wideParent}/new_sub") === false
               && is_dir("{$safePopBase}/created-before-throw") === false,
            description: "Session\\Handlers\\Cache refuses relative, double-slash, outside-symlinked, ..-over-symlink, non-sticky 0777 parent, and ..-over-0777 popped dir secret_path before mkdir() with zero directories created ({$nonCanonRaw})"
         );

         // @ 5e. Session\Handlers\Cache with BOOTGLY_STORAGE_DIR beneath a symlinked
         //   or 0777 ancestor and mounted AppA fails closed before creating storage/projects/AppA
         $ancLab = "{$base}/session-storage-ancestor-lab";
         $ancRealSym = "{$ancLab}/real-sym";
         $ancWide = "{$ancLab}/wide";
         mkdir("{$ancRealSym}/storage", 0700, true);
         symlink($ancRealSym, "{$ancLab}/sym");
         mkdir("{$ancWide}/storage", 0700, true);
         chmod($ancWide, 0777);
         $ancCode = <<<'PHP'
         use Bootgly\ABI\Context;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;

         Context::bind('AppA');
         $error = '';
         try {
            new Cache(['driver' => 'memory']);
         }
         catch (RuntimeException $Error) {
            $error = $Error->getMessage();
         }

         echo json_encode(['error' => $error]);
         PHP;
         [$ancSymData, $ancSymRaw] = $spawn("{$ancLab}/sym/storage", $ancCode);
         [$ancWideData, $ancWideRaw] = $spawn("{$ancWide}/storage", $ancCode);
         chmod($ancWide, 0700);

         yield assert(
            assertion: is_array($ancSymData)
               && str_contains((string) ($ancSymData['error'] ?? ''), 'symbolic link ancestor')
               && is_dir("{$ancLab}/sym/storage/projects/AppA") === false
               && is_dir("{$ancRealSym}/storage/projects") === false
               && is_array($ancWideData)
               && str_contains((string) ($ancWideData['error'] ?? ''), 'ancestor is replaceable')
               && is_dir("{$ancWide}/storage/projects/AppA") === false
               && is_dir("{$ancWide}/storage/projects") === false,
            description: "Session\\Handlers\\Cache with BOOTGLY_STORAGE_DIR beneath symlinked or 0777 ancestor and mounted AppA throws without creating storage/projects/AppA (sym={$ancSymRaw}, wide={$ancWideRaw})"
         );

         // @ 5f. Session\Handlers\Cache with relative secret_path on existing key
         //   beneath a 0777 ancestor above cwd fails closed in import()/secure()
         $relLab = "{$base}/session-rel-import-lab";
         $relWide = "{$relLab}/wide";
         $relSub = "{$relWide}/sub";
         $relStorage = "{$relLab}/storage";
         mkdir("{$relSub}/keys", 0700, true);
         mkdir($relStorage, 0700, true);
         $relCode = "define('BOOTGLY_TEST_REL_WIDE', " . var_export($relWide, true) . ");\n"
            . "define('BOOTGLY_TEST_REL_SUB', " . var_export($relSub, true) . ");\n"
            . <<<'PHP'
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;

         chdir(BOOTGLY_TEST_REL_SUB);
         $seededKeys = false;
         $seededDot = false;
         $importKeysErr = '';
         $importDotErr = '';
         $importParentErr = '';
         try {
            new Cache(['driver' => 'memory', 'secret_path' => 'keys/.cache.key']);
            $seededKeys = is_file('keys/.cache.key');
            new Cache(['driver' => 'memory', 'secret_path' => '.cache.key']);
            $seededDot = is_file('.cache.key');

            chmod(BOOTGLY_TEST_REL_WIDE, 0777);

            foreach ([
               'keys/.cache.key' => &$importKeysErr,
               '.cache.key' => &$importDotErr,
               '../sub/keys/.cache.key' => &$importParentErr,
            ] as $candidate => &$slot) {
               try {
                  new Cache(['driver' => 'memory', 'secret_path' => $candidate]);
               }
               catch (RuntimeException $Error) {
                  $slot = $Error->getMessage();
               }
            }
            unset($slot);
         }
         finally {
            @chmod(BOOTGLY_TEST_REL_WIDE, 0700);
         }

         echo json_encode([
            'seededKeys' => $seededKeys,
            'seededDot' => $seededDot,
            'importKeysErr' => $importKeysErr,
            'importDotErr' => $importDotErr,
            'importParentErr' => $importParentErr,
         ]);
         PHP;
         [$relData, $relRaw] = $spawn($relStorage, $relCode);

         yield assert(
            assertion: is_array($relData)
               && ($relData['seededKeys'] ?? false) === true
               && ($relData['seededDot'] ?? false) === true
               && str_contains((string) ($relData['importKeysErr'] ?? ''), 'ancestor is replaceable')
               && str_contains((string) ($relData['importDotErr'] ?? ''), 'ancestor is replaceable')
               && str_contains((string) ($relData['importParentErr'] ?? ''), 'ancestor is replaceable'),
            description: "Session\\Handlers\\Cache with relative secret_path on existing key beneath 0777 ancestor above cwd fails closed in import()/secure() ({$relRaw})"
         );

         // # 6. Unmounted root launch: HTTP_Server_CLI::own() caps ancestor handoff at
         //   storage/projects/<scope> (never chowning storage/projects or storage/projects/<scope>),
         //   keeps sibling projects' Context::prepare() healthy, and refuses direct own() on
         //   storage/projects and storage/projects/<scope>
         $ownRootFlags = null;
         $chownProbe = "{$base}/own-chown-probe";
         mkdir($chownProbe, 0755);
         if (posix_geteuid() === 0) {
            $probeOut = [];
            $probeExit = 1;
            exec(
               'sh -c ' . escapeshellarg('chown 1 "$0" && chown 0 "$0"') . ' ' . escapeshellarg($chownProbe) . ' >/dev/null 2>&1',
               $probeOut,
               $probeExit
            );
            if ($probeExit === 0) {
               $ownRootFlags = '';
            }
         }
         elseif ($canUnshare && trim((string) shell_exec('unshare --user --map-root-user --map-auto sh -c ' . escapeshellarg('chown 1 "$0" && chown 0 "$0"') . ' ' . escapeshellarg($chownProbe) . ' >/dev/null 2>&1 && echo yes')) === 'yes') {
            $ownRootFlags = '--user --map-root-user --map-auto';
         }
         @rmdir($chownProbe);
         if ($ownRootFlags !== null) {
            $ownAsRoot = $ownRootFlags !== '';
            if ($ownAsRoot) {
               $usedMapAuto = true;
            }
            chmod($base, 0755);
            $ownKit = "{$base}/own-unmounted-kit";
            $ownStorage = "{$ownKit}/storage";
            mkdir($ownStorage, 0755, true);
            $ownCode = "define('BOOTGLY_TEST_OWN_KIT', " . var_export($ownKit, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;
            $foreignUID = $runtimeUID === 1 ? 2 : 1;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               // @ Unmounted root process
               Context::reset();

               mkdir("{$storage}/projects/AppA/security/tls", 0700, true);
               chmod("{$storage}/projects", 0755);
               chmod("{$storage}/projects/AppA", 0755);
               chmod("{$storage}/projects/AppA/security", 0700);
               chmod("{$storage}/projects/AppA/security/tls", 0700);
               file_put_contents("{$storage}/projects/AppA/security/tls/bootstrap.pem", 'placeholder');
               chmod("{$storage}/projects/AppA/security/tls/bootstrap.pem", 0600);

               mkdir("{$storage}/projects/AppA/shared/tls", 0700, true);
               chmod("{$storage}/projects/AppA/shared", 0775);
               chmod("{$storage}/projects/AppA/shared/tls", 0700);
               file_put_contents("{$storage}/projects/AppA/shared/tls/cert.pem", 'placeholder');
               chmod("{$storage}/projects/AppA/shared/tls/cert.pem", 0600);

               mkdir("{$storage}/projects/AppA/foreign/tls", 0700, true);
               chmod("{$storage}/projects/AppA/foreign", 0700);
               chmod("{$storage}/projects/AppA/foreign/tls", 0700);
               file_put_contents("{$storage}/projects/AppA/foreign/tls/cert.pem", 'placeholder');
               chmod("{$storage}/projects/AppA/foreign/tls/cert.pem", 0600);
               lchown("{$storage}/projects/AppA/foreign", $foreignUID);

               mkdir("{$storage}/projects/AppA/mixed/a/tls", 0700, true);
               chmod("{$storage}/projects/AppA/mixed", 0700);
               chmod("{$storage}/projects/AppA/mixed/a", 0700);
               chmod("{$storage}/projects/AppA/mixed/a/tls", 0700);
               file_put_contents("{$storage}/projects/AppA/mixed/a/tls/cert.pem", 'placeholder');
               chmod("{$storage}/projects/AppA/mixed/a/tls/cert.pem", 0600);
               lchown("{$storage}/projects/AppA/mixed", $runtimeUID);

               mkdir("{$storage}/projects/AppA/direct/tls", 0700, true);
               chmod("{$storage}/projects/AppA/direct", 0700);
               chmod("{$storage}/projects/AppA/direct/tls", 0700);
               file_put_contents("{$storage}/projects/AppA/direct/tls/cert.pem", 'placeholder');
               chmod("{$storage}/projects/AppA/direct/tls/cert.pem", 0600);
               lchown("{$storage}/projects/AppA/direct", $runtimeUID);

               mkdir("{$storage}/projects/AppA/foreignTarget", 0700, true);
               chmod("{$storage}/projects/AppA/foreignTarget", 0700);
               file_put_contents("{$storage}/projects/AppA/foreignTarget/secret.pem", 'foreign');
               chmod("{$storage}/projects/AppA/foreignTarget/secret.pem", 0600);
               lchown("{$storage}/projects/AppA/foreignTarget", $foreignUID);
               lchown("{$storage}/projects/AppA/foreignTarget/secret.pem", $foreignUID);

               mkdir("{$storage}/projects/AppA/foreignSub/child", 0700, true);
               chmod("{$storage}/projects/AppA/foreignSub", 0700);
               chmod("{$storage}/projects/AppA/foreignSub/child", 0700);
               lchown("{$storage}/projects/AppA/foreignSub/child", $foreignUID);

               mkdir("{$storage}/projects/AppA/foreignFile", 0700, true);
               chmod("{$storage}/projects/AppA/foreignFile", 0700);
               file_put_contents("{$storage}/projects/AppA/foreignFile/secret.pem", 'foreign-file');
               chmod("{$storage}/projects/AppA/foreignFile/secret.pem", 0600);
               lchown("{$storage}/projects/AppA/foreignFile/secret.pem", $foreignUID);

               mkdir("{$storage}/projects/AppA/numeric/tls", 0700, true);
               chmod("{$storage}/projects/AppA/numeric", 0700);
               chmod("{$storage}/projects/AppA/numeric/tls", 0700);
               file_put_contents("{$storage}/projects/AppA/numeric/tls/cert.pem", 'numeric-user');
               chmod("{$storage}/projects/AppA/numeric/tls/cert.pem", 0600);

               $kitRoot = BOOTGLY_TEST_OWN_KIT;
               mkdir("{$kitRoot}/customWide/tls", 0700, true);
               chmod("{$kitRoot}/customWide", 0777);
               chmod("{$kitRoot}/customWide/tls", 0700);
               file_put_contents("{$kitRoot}/customWide/tls/cert.pem", 'custom-wide');
               chmod("{$kitRoot}/customWide/tls/cert.pem", 0600);

               mkdir("{$kitRoot}/customForeign/tls", 0700, true);
               chmod("{$kitRoot}/customForeign", 0755);
               chmod("{$kitRoot}/customForeign/tls", 0700);
               file_put_contents("{$kitRoot}/customForeign/tls/cert.pem", 'custom-foreign');
               chmod("{$kitRoot}/customForeign/tls/cert.pem", 0600);
               lchown("{$kitRoot}/customForeign", $foreignUID);

               mkdir("{$kitRoot}/wideGrand/safeParent/tls", 0700, true);
               chmod("{$kitRoot}/wideGrand", 0777);
               chmod("{$kitRoot}/wideGrand/safeParent", 0755);
               chmod("{$kitRoot}/wideGrand/safeParent/tls", 0700);
               file_put_contents("{$kitRoot}/wideGrand/safeParent/tls/cert.pem", 'wide-grand');
               chmod("{$kitRoot}/wideGrand/safeParent/tls/cert.pem", 0600);

               mkdir("{$kitRoot}/foreignGrand/safeParent/tls", 0700, true);
               chmod("{$kitRoot}/foreignGrand", 0755);
               chmod("{$kitRoot}/foreignGrand/safeParent", 0755);
               chmod("{$kitRoot}/foreignGrand/safeParent/tls", 0700);
               file_put_contents("{$kitRoot}/foreignGrand/safeParent/tls/cert.pem", 'foreign-grand');
               chmod("{$kitRoot}/foreignGrand/safeParent/tls/cert.pem", 0600);
               lchown("{$kitRoot}/foreignGrand", $foreignUID);

               mkdir("{$kitRoot}/runtimeGrand/safeParent/tls", 0700, true);
               chmod("{$kitRoot}/runtimeGrand", 0755);
               chmod("{$kitRoot}/runtimeGrand/safeParent", 0755);
               chmod("{$kitRoot}/runtimeGrand/safeParent/tls", 0700);
               file_put_contents("{$kitRoot}/runtimeGrand/safeParent/tls/cert.pem", 'runtime-grand');
               chmod("{$kitRoot}/runtimeGrand/safeParent/tls/cert.pem", 0600);
               lchown("{$kitRoot}/runtimeGrand", $runtimeUID);

               mkdir("{$kitRoot}/stickyRuntimeGrand/rtParent/tls", 0700, true);
               chmod("{$kitRoot}/stickyRuntimeGrand", 01777);
               chmod("{$kitRoot}/stickyRuntimeGrand/rtParent", 0755);
               chmod("{$kitRoot}/stickyRuntimeGrand/rtParent/tls", 0700);
               file_put_contents("{$kitRoot}/stickyRuntimeGrand/rtParent/tls/cert.pem", 'sticky-runtime-grand');
               chmod("{$kitRoot}/stickyRuntimeGrand/rtParent/tls/cert.pem", 0600);
               lchown("{$kitRoot}/stickyRuntimeGrand", $runtimeUID);
               lchown("{$kitRoot}/stickyRuntimeGrand/rtParent", $runtimeUID);

               mkdir("{$storage}/projects/AppB/data", 0700, true);
               chmod("{$storage}/projects/AppB", 0755);
               chmod("{$storage}/projects/AppB/data", 0700);
               file_put_contents("{$storage}/projects/AppB/data/secret.txt", 'root-only');
               chmod("{$storage}/projects/AppB/data/secret.txt", 0600);

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65115, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               chdir(BOOTGLY_TEST_OWN_KIT);
               $refusedStorage = $own->invoke($Server, $storage) === false;
               $refusedKit = $own->invoke($Server, BOOTGLY_TEST_OWN_KIT) === false;
               $refusedRoot = $own->invoke($Server, '/') === false;
               $refusedProjects = $own->invoke($Server, "{$storage}/projects") === false;
               $refusedProjectsSlash = $own->invoke($Server, "{$storage}/projects/") === false;
               $refusedScope = $own->invoke($Server, "{$storage}/projects/AppA") === false;
               $refusedScopeSlash = $own->invoke($Server, "{$storage}/projects/AppA/") === false;
               $refusedNonCanonScope = $own->invoke($Server, "{$storage}//projects/./AppA") === false;
               $refusedRelScope = $own->invoke($Server, 'storage/projects/AppA') === false;
               $refusedTraversal = $own->invoke($Server, "{$storage}/projects/AppA/security/..") === false;
               $refusedDeepTraversal = $own->invoke($Server, "{$storage}/projects/AppA/security/tls/../tls") === false;
               $refusedGroupWritable = $own->invoke($Server, "{$storage}/projects/AppA/shared/tls") === false;
               $refusedForeignAncestor = $own->invoke($Server, "{$storage}/projects/AppA/foreign/tls") === false;
               $refusedForeignTarget = $own->invoke($Server, "{$storage}/projects/AppA/foreignTarget") === false;
               $refusedForeignSub = $own->invoke($Server, "{$storage}/projects/AppA/foreignSub") === false;
               $refusedForeignFile = $own->invoke($Server, "{$storage}/projects/AppA/foreignFile") === false;
               $refusedNonMonotonicChain = $own->invoke($Server, "{$storage}/projects/AppA/mixed/a/tls") === false;
               $handedDirectRootLeaf = $own->invoke($Server, "{$storage}/projects/AppA/direct/tls") === true;
               $refusedCustomWide = $own->invoke($Server, "{$kitRoot}/customWide/tls") === false;
               $refusedCustomForeign = $own->invoke($Server, "{$kitRoot}/customForeign/tls") === false;
               $refusedWideGrand = $own->invoke($Server, "{$kitRoot}/wideGrand/safeParent/tls") === false;
               $refusedForeignGrand = $own->invoke($Server, "{$kitRoot}/foreignGrand/safeParent/tls") === false;
               $refusedRuntimeGrand = $own->invoke($Server, "{$kitRoot}/runtimeGrand/safeParent/tls") === false;
               $refusedStickyRuntimeGrand = $own->invoke($Server, "{$kitRoot}/stickyRuntimeGrand/rtParent/tls") === false;

               $NumericServer = new HTTP_Server_CLI(Modes::Test);
               $NumericServer->configure(new Configs(host: '127.0.0.1', port: 65119, workers: 1, user: (string) $runtimeUID));
               $numericWarnings = [];
               set_error_handler(static function (int $severity, string $message) use (&$numericWarnings): bool {
                  $numericWarnings[] = $message;

                  return true;
               });
               $handedNumericUser = $own->invoke($NumericServer, "{$storage}/projects/AppA/numeric/tls") === true;
               restore_error_handler();

               $handedTls = $own->invoke($Server, "{$storage}/projects/AppA/security/tls") === true;
               $rehandedTls = $own->invoke($Server, "{$storage}/projects/AppA/security/tls") === true;
               $storageUID = $uidOf($storage);
               $projectsUID = $uidOf("{$storage}/projects");
               $appAUID = $uidOf("{$storage}/projects/AppA");
               $securityUID = $uidOf("{$storage}/projects/AppA/security");
               $tlsUID = $uidOf("{$storage}/projects/AppA/security/tls");
               $certUID = $uidOf("{$storage}/projects/AppA/security/tls/bootstrap.pem");
               $sharedUID = $uidOf("{$storage}/projects/AppA/shared");
               $sharedTlsUID = $uidOf("{$storage}/projects/AppA/shared/tls");
               $sharedCertUID = $uidOf("{$storage}/projects/AppA/shared/tls/cert.pem");
               $foreignAncestorUID = $uidOf("{$storage}/projects/AppA/foreign");
               $foreignTlsUID = $uidOf("{$storage}/projects/AppA/foreign/tls");
               $foreignCertUID = $uidOf("{$storage}/projects/AppA/foreign/tls/cert.pem");
               $foreignTargetUID = $uidOf("{$storage}/projects/AppA/foreignTarget");
               $foreignTargetSecretUID = $uidOf("{$storage}/projects/AppA/foreignTarget/secret.pem");
               $foreignSubUID = $uidOf("{$storage}/projects/AppA/foreignSub");
               $foreignSubChildUID = $uidOf("{$storage}/projects/AppA/foreignSub/child");
               $foreignFileDirUID = $uidOf("{$storage}/projects/AppA/foreignFile");
               $foreignFileSecretUID = $uidOf("{$storage}/projects/AppA/foreignFile/secret.pem");
               $mixedUID = $uidOf("{$storage}/projects/AppA/mixed");
               $mixedAUID = $uidOf("{$storage}/projects/AppA/mixed/a");
               $mixedTlsUID = $uidOf("{$storage}/projects/AppA/mixed/a/tls");
               $mixedCertUID = $uidOf("{$storage}/projects/AppA/mixed/a/tls/cert.pem");
               $directUID = $uidOf("{$storage}/projects/AppA/direct");
               $directTlsUID = $uidOf("{$storage}/projects/AppA/direct/tls");
               $directCertUID = $uidOf("{$storage}/projects/AppA/direct/tls/cert.pem");
               $numericParentUID = $uidOf("{$storage}/projects/AppA/numeric");
               $numericTlsUID = $uidOf("{$storage}/projects/AppA/numeric/tls");
               $numericCertUID = $uidOf("{$storage}/projects/AppA/numeric/tls/cert.pem");
               $customWideTlsUID = $uidOf("{$kitRoot}/customWide/tls");
               $customWideCertUID = $uidOf("{$kitRoot}/customWide/tls/cert.pem");
               $customForeignParentUID = $uidOf("{$kitRoot}/customForeign");
               $customForeignTlsUID = $uidOf("{$kitRoot}/customForeign/tls");
               $customForeignCertUID = $uidOf("{$kitRoot}/customForeign/tls/cert.pem");
               $wideGrandTlsUID = $uidOf("{$kitRoot}/wideGrand/safeParent/tls");
               $wideGrandCertUID = $uidOf("{$kitRoot}/wideGrand/safeParent/tls/cert.pem");
               $foreignGrandUID = $uidOf("{$kitRoot}/foreignGrand");
               $foreignGrandTlsUID = $uidOf("{$kitRoot}/foreignGrand/safeParent/tls");
               $foreignGrandCertUID = $uidOf("{$kitRoot}/foreignGrand/safeParent/tls/cert.pem");
               $runtimeGrandUID = $uidOf("{$kitRoot}/runtimeGrand");
               $runtimeGrandTlsUID = $uidOf("{$kitRoot}/runtimeGrand/safeParent/tls");
               $runtimeGrandCertUID = $uidOf("{$kitRoot}/runtimeGrand/safeParent/tls/cert.pem");
               $stickyRuntimeGrandUID = $uidOf("{$kitRoot}/stickyRuntimeGrand");
               $stickyRuntimeGrandTlsUID = $uidOf("{$kitRoot}/stickyRuntimeGrand/rtParent/tls");
               $stickyRuntimeGrandCertUID = $uidOf("{$kitRoot}/stickyRuntimeGrand/rtParent/tls/cert.pem");

               $siblingPrepared = Context::prepare("{$storage}/projects/AppB/sessions") === true;
               $appBUID = $uidOf("{$storage}/projects/AppB");
               $appBSecretUID = $uidOf("{$storage}/projects/AppB/data/secret.txt");

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'foreignUID' => $foreignUID,
                  'refusedStorage' => $refusedStorage,
                  'refusedKit' => $refusedKit,
                  'refusedRoot' => $refusedRoot,
                  'refusedProjects' => $refusedProjects,
                  'refusedProjectsSlash' => $refusedProjectsSlash,
                  'refusedScope' => $refusedScope,
                  'refusedScopeSlash' => $refusedScopeSlash,
                  'refusedNonCanonScope' => $refusedNonCanonScope,
                  'refusedRelScope' => $refusedRelScope,
                  'refusedTraversal' => $refusedTraversal,
                  'refusedDeepTraversal' => $refusedDeepTraversal,
                  'refusedGroupWritable' => $refusedGroupWritable,
                  'refusedForeignAncestor' => $refusedForeignAncestor,
                  'refusedForeignTarget' => $refusedForeignTarget,
                  'refusedForeignSub' => $refusedForeignSub,
                  'refusedForeignFile' => $refusedForeignFile,
                  'refusedNonMonotonicChain' => $refusedNonMonotonicChain,
                  'handedDirectRootLeaf' => $handedDirectRootLeaf,
                  'refusedCustomWide' => $refusedCustomWide,
                  'refusedCustomForeign' => $refusedCustomForeign,
                  'refusedWideGrand' => $refusedWideGrand,
                  'refusedForeignGrand' => $refusedForeignGrand,
                  'refusedRuntimeGrand' => $refusedRuntimeGrand,
                  'refusedStickyRuntimeGrand' => $refusedStickyRuntimeGrand,
                  'handedNumericUser' => $handedNumericUser,
                  'numericWarnings' => $numericWarnings,
                  'handedTls' => $handedTls,
                  'rehandedTls' => $rehandedTls,
                  'storageUID' => $storageUID,
                  'projectsUID' => $projectsUID,
                  'appAUID' => $appAUID,
                  'securityUID' => $securityUID,
                  'tlsUID' => $tlsUID,
                  'certUID' => $certUID,
                  'sharedUID' => $sharedUID,
                  'sharedTlsUID' => $sharedTlsUID,
                  'sharedCertUID' => $sharedCertUID,
                  'foreignAncestorUID' => $foreignAncestorUID,
                  'foreignTlsUID' => $foreignTlsUID,
                  'foreignCertUID' => $foreignCertUID,
                  'foreignTargetUID' => $foreignTargetUID,
                  'foreignTargetSecretUID' => $foreignTargetSecretUID,
                  'foreignSubUID' => $foreignSubUID,
                  'foreignSubChildUID' => $foreignSubChildUID,
                  'foreignFileDirUID' => $foreignFileDirUID,
                  'foreignFileSecretUID' => $foreignFileSecretUID,
                  'mixedUID' => $mixedUID,
                  'mixedAUID' => $mixedAUID,
                  'mixedTlsUID' => $mixedTlsUID,
                  'mixedCertUID' => $mixedCertUID,
                  'directUID' => $directUID,
                  'directTlsUID' => $directTlsUID,
                  'directCertUID' => $directCertUID,
                  'numericParentUID' => $numericParentUID,
                  'numericTlsUID' => $numericTlsUID,
                  'numericCertUID' => $numericCertUID,
                  'customWideTlsUID' => $customWideTlsUID,
                  'customWideCertUID' => $customWideCertUID,
                  'customForeignParentUID' => $customForeignParentUID,
                  'customForeignTlsUID' => $customForeignTlsUID,
                  'customForeignCertUID' => $customForeignCertUID,
                  'wideGrandTlsUID' => $wideGrandTlsUID,
                  'wideGrandCertUID' => $wideGrandCertUID,
                  'foreignGrandUID' => $foreignGrandUID,
                  'foreignGrandTlsUID' => $foreignGrandTlsUID,
                  'foreignGrandCertUID' => $foreignGrandCertUID,
                  'runtimeGrandUID' => $runtimeGrandUID,
                  'runtimeGrandTlsUID' => $runtimeGrandTlsUID,
                  'runtimeGrandCertUID' => $runtimeGrandCertUID,
                  'stickyRuntimeGrandUID' => $stickyRuntimeGrandUID,
                  'stickyRuntimeGrandTlsUID' => $stickyRuntimeGrandTlsUID,
                  'stickyRuntimeGrandCertUID' => $stickyRuntimeGrandCertUID,
                  'siblingPrepared' => $siblingPrepared,
                  'appBUID' => $appBUID,
                  'appBSecretUID' => $appBSecretUID,
               ]);
            }
            finally {
               $restoreRoot(BOOTGLY_TEST_OWN_KIT);
               $purgeDir("{$storage}/projects");
               $purgeDir(BOOTGLY_TEST_OWN_KIT . '/customWide');
               $purgeDir(BOOTGLY_TEST_OWN_KIT . '/customForeign');
               $purgeDir(BOOTGLY_TEST_OWN_KIT . '/wideGrand');
               $purgeDir(BOOTGLY_TEST_OWN_KIT . '/foreignGrand');
               $purgeDir(BOOTGLY_TEST_OWN_KIT . '/runtimeGrand');
               $purgeDir(BOOTGLY_TEST_OWN_KIT . '/stickyRuntimeGrand');
            }
            PHP;
            [$ownData, $ownRaw] = $spawn(
               $ownStorage,
               $ownCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($ownData)
                  && ($ownData['refusedStorage'] ?? false) === true
                  && ($ownData['refusedKit'] ?? false) === true
                  && ($ownData['refusedRoot'] ?? false) === true
                  && ($ownData['refusedProjects'] ?? false) === true
                  && ($ownData['refusedProjectsSlash'] ?? false) === true
                  && ($ownData['refusedScope'] ?? false) === true
                  && ($ownData['refusedScopeSlash'] ?? false) === true
                  && ($ownData['refusedNonCanonScope'] ?? false) === true
                  && ($ownData['refusedRelScope'] ?? false) === true
                  && ($ownData['refusedTraversal'] ?? false) === true
                  && ($ownData['refusedDeepTraversal'] ?? false) === true
                  && ($ownData['refusedGroupWritable'] ?? false) === true
                  && ($ownData['refusedForeignAncestor'] ?? false) === true
                  && ($ownData['refusedForeignTarget'] ?? false) === true
                  && ($ownData['refusedForeignSub'] ?? false) === true
                  && ($ownData['refusedForeignFile'] ?? false) === true
                  && ($ownData['refusedNonMonotonicChain'] ?? false) === true
                  && ($ownData['handedDirectRootLeaf'] ?? false) === true
                  && ($ownData['refusedCustomWide'] ?? false) === true
                  && ($ownData['refusedCustomForeign'] ?? false) === true
                  && ($ownData['refusedWideGrand'] ?? false) === true
                  && ($ownData['refusedForeignGrand'] ?? false) === true
                  && ($ownData['refusedRuntimeGrand'] ?? false) === true
                  && ($ownData['refusedStickyRuntimeGrand'] ?? false) === true
                  && ($ownData['handedNumericUser'] ?? false) === true
                  && ($ownData['numericWarnings'] ?? null) === []
                  && ($ownData['handedTls'] ?? false) === true
                  && ($ownData['rehandedTls'] ?? false) === true
                  && ($ownData['storageUID'] ?? -1) === 0
                  && ($ownData['projectsUID'] ?? -1) === 0
                  && ($ownData['appAUID'] ?? -1) === 0
                  && ($ownData['securityUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['tlsUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['certUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['sharedUID'] ?? -1) === 0
                  && ($ownData['sharedTlsUID'] ?? -1) === 0
                  && ($ownData['sharedCertUID'] ?? -1) === 0
                  && ($ownData['foreignAncestorUID'] ?? -1) === ($ownData['foreignUID'] ?? -2)
                  && ($ownData['foreignTlsUID'] ?? -1) === 0
                  && ($ownData['foreignCertUID'] ?? -1) === 0
                  && ($ownData['foreignTargetUID'] ?? -1) === ($ownData['foreignUID'] ?? -2)
                  && ($ownData['foreignTargetSecretUID'] ?? -1) === ($ownData['foreignUID'] ?? -2)
                  && ($ownData['foreignSubUID'] ?? -1) === 0
                  && ($ownData['foreignSubChildUID'] ?? -1) === ($ownData['foreignUID'] ?? -2)
                  && ($ownData['foreignFileDirUID'] ?? -1) === 0
                  && ($ownData['foreignFileSecretUID'] ?? -1) === ($ownData['foreignUID'] ?? -2)
                  && ($ownData['mixedUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['mixedAUID'] ?? -1) === 0
                  && ($ownData['mixedTlsUID'] ?? -1) === 0
                  && ($ownData['mixedCertUID'] ?? -1) === 0
                  && ($ownData['directUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['directTlsUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['directCertUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['numericParentUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['numericTlsUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['numericCertUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['customWideTlsUID'] ?? -1) === 0
                  && ($ownData['customWideCertUID'] ?? -1) === 0
                  && ($ownData['customForeignParentUID'] ?? -1) === ($ownData['foreignUID'] ?? -2)
                  && ($ownData['customForeignTlsUID'] ?? -1) === 0
                  && ($ownData['customForeignCertUID'] ?? -1) === 0
                  && ($ownData['wideGrandTlsUID'] ?? -1) === 0
                  && ($ownData['wideGrandCertUID'] ?? -1) === 0
                  && ($ownData['foreignGrandUID'] ?? -1) === ($ownData['foreignUID'] ?? -2)
                  && ($ownData['foreignGrandTlsUID'] ?? -1) === 0
                  && ($ownData['foreignGrandCertUID'] ?? -1) === 0
                  && ($ownData['runtimeGrandUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['runtimeGrandTlsUID'] ?? -1) === 0
                  && ($ownData['runtimeGrandCertUID'] ?? -1) === 0
                  && ($ownData['stickyRuntimeGrandUID'] ?? -1) === ($ownData['runtimeUID'] ?? -2)
                  && ($ownData['stickyRuntimeGrandTlsUID'] ?? -1) === 0
                  && ($ownData['stickyRuntimeGrandCertUID'] ?? -1) === 0
                  && ($ownData['siblingPrepared'] ?? false) === true
                  && ($ownData['appBUID'] ?? -1) === 0
                  && ($ownData['appBSecretUID'] ?? -1) === 0,
               description: "unmounted root HTTP_Server_CLI::own() enforces storage/project caps, refuses foreign-owned targets/subdirectories/ancestors, non-monotonic intermediate chains, and unsafe custom parents/grandparents, hands over direct root leaves under runtime parents and numeric-string users without warnings, and preserves sibling files and Context::prepare() ({$ownRaw})"
            );

            // @ 6a. Storage cap validation, mounted kit-level path handling, chain->cap
            //   monotonicity, and outside-ancestor ($above) kit-root hardening
            $badKit = "{$base}/bad_kit";
            $badStorage = "{$badKit}/storage";
            mkdir($badStorage, 0755, true);
            $capCode = "define('BOOTGLY_TEST_BAD_KIT', " . var_export($badKit, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
            $badKit = BOOTGLY_TEST_BAD_KIT;
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;
            $runtimeGID = is_array($userInfo) ? (int) $userInfo['gid'] : $runtimeUID;
            $foreignUID = $runtimeUID === 1 ? 2 : 1;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               Context::reset();
               mkdir("{$storage}/security/tls", 0700, true);
               chmod("{$storage}/security", 0700);
               chmod("{$storage}/security/tls", 0700);
               file_put_contents("{$storage}/security/tls/cert.pem", 'cap-test');
               chmod("{$storage}/security/tls/cert.pem", 0600);

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65120, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               // 1) Foreign-owned + 0777 storage root -> refused
               lchown($storage, $foreignUID);
               chmod($storage, 0777);
               $refusedForeignWide = $own->invoke($Server, "{$storage}/security/tls") === false;
               $certAfterForeignWide = $uidOf("{$storage}/security/tls/cert.pem");

               // 2) Foreign-owned + 0755 storage root -> refused
               chmod($storage, 0755);
               $refusedForeign = $own->invoke($Server, "{$storage}/security/tls") === false;
               $certAfterForeign = $uidOf("{$storage}/security/tls/cert.pem");

               // 3) Root-owned + 0777 storage root -> refused
               lchown($storage, 0);
               chmod($storage, 0777);
               $refusedRootWide = $own->invoke($Server, "{$storage}/security/tls") === false;
               $certAfterRootWide = $uidOf("{$storage}/security/tls/cert.pem");

               // 4) Root-owned + non-sticky 0775 storage root -> refused
               chmod($storage, 0775);
               $refusedNonSticky = $own->invoke($Server, "{$storage}/security/tls") === false;
               $certAfterNonSticky = $uidOf("{$storage}/security/tls/cert.pem");

               // 5) Shared sticky 01775 root-owned storage root -> succeeds
               chmod($storage, 01775);
               $handedStickyStorage = $own->invoke($Server, "{$storage}/security/tls") === true;
               $stickyStorageUID = $uidOf($storage);
               $stickySecurityUID = $uidOf("{$storage}/security");
               $stickyTlsUID = $uidOf("{$storage}/security/tls");
               $stickyCertUID = $uidOf("{$storage}/security/tls/cert.pem");

               // 6) Shared sticky 01775 root-owned storage/projects with 0755 AppA -> succeeds,
               //    while sticky 01775 project root AppSticky -> refused
               mkdir("{$storage}/projects/AppA/security/tls", 0700, true);
               chmod("{$storage}/projects", 01775);
               chmod("{$storage}/projects/AppA", 0755);
               chmod("{$storage}/projects/AppA/security", 0700);
               chmod("{$storage}/projects/AppA/security/tls", 0700);
               file_put_contents("{$storage}/projects/AppA/security/tls/cert.pem", 'sticky-project');
               chmod("{$storage}/projects/AppA/security/tls/cert.pem", 0600);

               mkdir("{$storage}/projects/AppSticky/security/tls", 0700, true);
               chmod("{$storage}/projects/AppSticky", 01775);
               chmod("{$storage}/projects/AppSticky/security", 0700);
               chmod("{$storage}/projects/AppSticky/security/tls", 0700);
               file_put_contents("{$storage}/projects/AppSticky/security/tls/cert.pem", 'sticky-scope');
               chmod("{$storage}/projects/AppSticky/security/tls/cert.pem", 0600);

               $handedStickyProjects = $own->invoke($Server, "{$storage}/projects/AppA/security/tls") === true;
               $refusedStickyScope = $own->invoke($Server, "{$storage}/projects/AppSticky/security/tls") === false;

               // 7) Mounted project (Context::bind('AppA')) with kit-level targets:
               //    sticky 01775 root-owned storage succeeds, unsafe non-sticky 0775 fails,
               //    and safe 0755 hands intermediate kit-level ancestors over to $runtimeUID
               Context::bind('AppA');
               chmod($storage, 01775);
               mkdir("{$storage}/challenges", 0700, true);
               chmod("{$storage}/challenges", 0700);
               file_put_contents("{$storage}/challenges/tok.txt", 'chal-sticky');
               chmod("{$storage}/challenges/tok.txt", 0600);
               $mountedStickyChal = $own->invoke($Server, "{$storage}/challenges") === true;
               $mountedStickyStorageUID = $uidOf($storage);
               $mountedStickyChalUID = $uidOf("{$storage}/challenges");
               $mountedStickyTokUID = $uidOf("{$storage}/challenges/tok.txt");

               lchown("{$storage}/security", 0);
               lchown("{$storage}/security/tls", 0);
               mkdir("{$storage}/security/tls/challenges", 0700, true);
               chmod("{$storage}/security/tls/challenges", 0700);
               file_put_contents("{$storage}/security/tls/challenges/tok.txt", 'chal-unsafe');
               chmod("{$storage}/security/tls/challenges/tok.txt", 0600);
               chmod($storage, 0775);
               $mountedRefusedUnsafeKit = $own->invoke($Server, "{$storage}/security/tls/challenges") === false;
               $mountedUnsafeChalUID = $uidOf("{$storage}/security/tls/challenges");
               $mountedUnsafeTokUID = $uidOf("{$storage}/security/tls/challenges/tok.txt");

               chmod($storage, 0755);
               mkdir("{$storage}/sec2/tls/chal", 0700, true);
               chmod("{$storage}/sec2", 0700);
               chmod("{$storage}/sec2/tls", 0700);
               chmod("{$storage}/sec2/tls/chal", 0700);
               file_put_contents("{$storage}/sec2/tls/chal/tok.txt", 'chal-safe');
               chmod("{$storage}/sec2/tls/chal/tok.txt", 0600);
               $mountedHandedKitChain = $own->invoke($Server, "{$storage}/sec2/tls/chal") === true;
               $mountedSec2StorageUID = $uidOf($storage);
               $mountedSec2UID = $uidOf("{$storage}/sec2");
               $mountedSec2TlsUID = $uidOf("{$storage}/sec2/tls");
               $mountedSec2ChalUID = $uidOf("{$storage}/sec2/tls/chal");
               $mountedSec2TokUID = $uidOf("{$storage}/sec2/tls/chal/tok.txt");
               Context::reset();

               // 8) Chain -> cap monotonicity & runtime-owned sticky 01775 storage root
               chmod($storage, 0755);
               chmod("{$storage}/projects", 0755);
               mkdir("{$storage}/projects/AppMono/security/tls", 0700, true);
               chmod("{$storage}/projects/AppMono", 0755);
               chmod("{$storage}/projects/AppMono/security", 0700);
               chmod("{$storage}/projects/AppMono/security/tls", 0700);
               file_put_contents("{$storage}/projects/AppMono/security/tls/cert.pem", 'mono');
               chmod("{$storage}/projects/AppMono/security/tls/cert.pem", 0600);
               lchown("{$storage}/projects/AppMono", $runtimeUID);
               $refusedCapMono = $own->invoke($Server, "{$storage}/projects/AppMono/security/tls") === false;
               $appMonoUID = $uidOf("{$storage}/projects/AppMono");
               $appMonoSecUID = $uidOf("{$storage}/projects/AppMono/security");
               $appMonoTlsUID = $uidOf("{$storage}/projects/AppMono/security/tls");
               $appMonoCertUID = $uidOf("{$storage}/projects/AppMono/security/tls/cert.pem");

               mkdir("{$storage}/stickyRuntime/tls", 0700, true);
               chmod("{$storage}/stickyRuntime", 0700);
               chmod("{$storage}/stickyRuntime/tls", 0700);
               file_put_contents("{$storage}/stickyRuntime/tls/cert.pem", 'sticky-runtime');
               chmod("{$storage}/stickyRuntime/tls/cert.pem", 0600);
               lchown($storage, $runtimeUID);
               chmod($storage, 01775);
               $refusedRuntimeStickyCap = $own->invoke($Server, "{$storage}/stickyRuntime/tls") === false;
               $stickyRuntimeSecUID = $uidOf("{$storage}/stickyRuntime");
               $stickyRuntimeTlsUID = $uidOf("{$storage}/stickyRuntime/tls");
               $stickyRuntimeCertUID = $uidOf("{$storage}/stickyRuntime/tls/cert.pem");
               lchown($storage, 0);
               chmod($storage, 0755);

               // 9) Outside-ancestor ($above) kit-root checks above root-owned storage
               mkdir("{$storage}/aboveCheck/tls", 0700, true);
               chmod("{$storage}/aboveCheck", 0700);
               chmod("{$storage}/aboveCheck/tls", 0700);
               file_put_contents("{$storage}/aboveCheck/tls/cert.pem", 'above-check');
               chmod("{$storage}/aboveCheck/tls/cert.pem", 0600);

               lchown($badKit, 0);
               lchgrp($badKit, $runtimeGID);
               chmod($badKit, 0775);
               $refusedKitGroupWritable = $own->invoke($Server, "{$storage}/aboveCheck/tls") === false;
               $certAfterKitGroupWritable = $uidOf("{$storage}/aboveCheck/tls/cert.pem");

               lchown($badKit, $runtimeUID);
               lchgrp($badKit, $runtimeGID);
               chmod($badKit, 0755);
               $refusedKitRuntimeOwned = $own->invoke($Server, "{$storage}/aboveCheck/tls") === false;
               $certAfterKitRuntimeOwned = $uidOf("{$storage}/aboveCheck/tls/cert.pem");

               chmod($badKit, 01777);
               $refusedKitRuntimeSticky = $own->invoke($Server, "{$storage}/aboveCheck/tls") === false;
               $certAfterKitRuntimeSticky = $uidOf("{$storage}/aboveCheck/tls/cert.pem");

               $nobodyMapped = @lchown($badKit, 65534) && $uidOf($badKit) === 65534;
               $refusedKitNobody = true;
               $certAfterKitNobody = 0;
               $refusedKitNobodySticky = true;
               $certAfterKitNobodySticky = 0;
               if ($nobodyMapped) {
                  chmod($badKit, 0755);
                  $refusedKitNobody = $own->invoke($Server, "{$storage}/aboveCheck/tls") === false;
                  $certAfterKitNobody = $uidOf("{$storage}/aboveCheck/tls/cert.pem");

                  chmod($badKit, 01777);
                  $refusedKitNobodySticky = $own->invoke($Server, "{$storage}/aboveCheck/tls") === false;
                  $certAfterKitNobodySticky = $uidOf("{$storage}/aboveCheck/tls/cert.pem");
               }

               lchown($badKit, 0);
               lchgrp($badKit, 0);
               chmod($badKit, 0755);

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'refusedForeignWide' => $refusedForeignWide,
                  'certAfterForeignWide' => $certAfterForeignWide,
                  'refusedForeign' => $refusedForeign,
                  'certAfterForeign' => $certAfterForeign,
                  'refusedRootWide' => $refusedRootWide,
                  'certAfterRootWide' => $certAfterRootWide,
                  'refusedNonSticky' => $refusedNonSticky,
                  'certAfterNonSticky' => $certAfterNonSticky,
                  'handedStickyStorage' => $handedStickyStorage,
                  'stickyStorageUID' => $stickyStorageUID,
                  'stickySecurityUID' => $stickySecurityUID,
                  'stickyTlsUID' => $stickyTlsUID,
                  'stickyCertUID' => $stickyCertUID,
                  'handedStickyProjects' => $handedStickyProjects,
                  'projectsUID' => $uidOf("{$storage}/projects"),
                  'appAUID' => $uidOf("{$storage}/projects/AppA"),
                  'appACertUID' => $uidOf("{$storage}/projects/AppA/security/tls/cert.pem"),
                  'refusedStickyScope' => $refusedStickyScope,
                  'stickyScopeCertUID' => $uidOf("{$storage}/projects/AppSticky/security/tls/cert.pem"),
                  'mountedStickyChal' => $mountedStickyChal,
                  'mountedStickyStorageUID' => $mountedStickyStorageUID,
                  'mountedStickyChalUID' => $mountedStickyChalUID,
                  'mountedStickyTokUID' => $mountedStickyTokUID,
                  'mountedRefusedUnsafeKit' => $mountedRefusedUnsafeKit,
                  'mountedUnsafeChalUID' => $mountedUnsafeChalUID,
                  'mountedUnsafeTokUID' => $mountedUnsafeTokUID,
                  'mountedHandedKitChain' => $mountedHandedKitChain,
                  'mountedSec2StorageUID' => $mountedSec2StorageUID,
                  'mountedSec2UID' => $mountedSec2UID,
                  'mountedSec2TlsUID' => $mountedSec2TlsUID,
                  'mountedSec2ChalUID' => $mountedSec2ChalUID,
                  'mountedSec2TokUID' => $mountedSec2TokUID,
                  'refusedCapMono' => $refusedCapMono,
                  'appMonoUID' => $appMonoUID,
                  'appMonoSecUID' => $appMonoSecUID,
                  'appMonoTlsUID' => $appMonoTlsUID,
                  'appMonoCertUID' => $appMonoCertUID,
                  'refusedRuntimeStickyCap' => $refusedRuntimeStickyCap,
                  'stickyRuntimeSecUID' => $stickyRuntimeSecUID,
                  'stickyRuntimeTlsUID' => $stickyRuntimeTlsUID,
                  'stickyRuntimeCertUID' => $stickyRuntimeCertUID,
                  'refusedKitGroupWritable' => $refusedKitGroupWritable,
                  'certAfterKitGroupWritable' => $certAfterKitGroupWritable,
                  'refusedKitRuntimeOwned' => $refusedKitRuntimeOwned,
                  'certAfterKitRuntimeOwned' => $certAfterKitRuntimeOwned,
                  'refusedKitRuntimeSticky' => $refusedKitRuntimeSticky,
                  'certAfterKitRuntimeSticky' => $certAfterKitRuntimeSticky,
                  'nobodyMapped' => $nobodyMapped,
                  'refusedKitNobody' => $refusedKitNobody,
                  'certAfterKitNobody' => $certAfterKitNobody,
                  'refusedKitNobodySticky' => $refusedKitNobodySticky,
                  'certAfterKitNobodySticky' => $certAfterKitNobodySticky,
               ]);
            }
            finally {
               $restoreRoot(BOOTGLY_TEST_BAD_KIT);
               $purgeDir("{$storage}/security");
               $purgeDir("{$storage}/projects");
               $purgeDir("{$storage}/challenges");
               $purgeDir("{$storage}/sec2");
               $purgeDir("{$storage}/stickyRuntime");
               $purgeDir("{$storage}/aboveCheck");
            }
            PHP;
            [$capData, $capRaw] = $spawn(
               $badStorage,
               $capCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($capData)
                  && ($capData['refusedForeignWide'] ?? false) === true
                  && ($capData['certAfterForeignWide'] ?? -1) === 0
                  && ($capData['refusedForeign'] ?? false) === true
                  && ($capData['certAfterForeign'] ?? -1) === 0
                  && ($capData['refusedRootWide'] ?? false) === true
                  && ($capData['certAfterRootWide'] ?? -1) === 0
                  && ($capData['refusedNonSticky'] ?? false) === true
                  && ($capData['certAfterNonSticky'] ?? -1) === 0
                  && ($capData['handedStickyStorage'] ?? false) === true
                  && ($capData['stickyStorageUID'] ?? -1) === 0
                  && ($capData['stickySecurityUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['stickyTlsUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['stickyCertUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['handedStickyProjects'] ?? false) === true
                  && ($capData['projectsUID'] ?? -1) === 0
                  && ($capData['appAUID'] ?? -1) === 0
                  && ($capData['appACertUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['refusedStickyScope'] ?? false) === true
                  && ($capData['stickyScopeCertUID'] ?? -1) === 0,
               description: "HTTP_Server_CLI::own() validates the storage cap boundary: refuses foreign-owned, 0777, non-sticky 0775 storage roots and sticky 01775 project roots while accepting shared sticky 01775 root-owned storage/ and storage/projects/ ({$capRaw})"
            );

            yield assert(
               assertion: is_array($capData)
                  && ($capData['mountedStickyChal'] ?? false) === true
                  && ($capData['mountedStickyStorageUID'] ?? -1) === 0
                  && ($capData['mountedStickyChalUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['mountedStickyTokUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['mountedRefusedUnsafeKit'] ?? false) === true
                  && ($capData['mountedUnsafeChalUID'] ?? -1) === 0
                  && ($capData['mountedUnsafeTokUID'] ?? -1) === 0
                  && ($capData['mountedHandedKitChain'] ?? false) === true
                  && ($capData['mountedSec2StorageUID'] ?? -1) === 0
                  && ($capData['mountedSec2UID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['mountedSec2TlsUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['mountedSec2ChalUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['mountedSec2TokUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['refusedCapMono'] ?? false) === true
                  && ($capData['appMonoUID'] ?? -1) === ($capData['runtimeUID'] ?? -2)
                  && ($capData['appMonoSecUID'] ?? -1) === 0
                  && ($capData['appMonoTlsUID'] ?? -1) === 0
                  && ($capData['appMonoCertUID'] ?? -1) === 0
                  && ($capData['refusedRuntimeStickyCap'] ?? false) === true
                  && ($capData['stickyRuntimeSecUID'] ?? -1) === 0
                  && ($capData['stickyRuntimeTlsUID'] ?? -1) === 0
                  && ($capData['stickyRuntimeCertUID'] ?? -1) === 0
                  && ($capData['refusedKitGroupWritable'] ?? false) === true
                  && ($capData['certAfterKitGroupWritable'] ?? -1) === 0
                  && ($capData['refusedKitRuntimeOwned'] ?? false) === true
                  && ($capData['certAfterKitRuntimeOwned'] ?? -1) === 0
                  && ($capData['refusedKitRuntimeSticky'] ?? false) === true
                  && ($capData['certAfterKitRuntimeSticky'] ?? -1) === 0
                  && (($capData['nobodyMapped'] ?? false) === false
                     || (($capData['refusedKitNobody'] ?? false) === true
                        && ($capData['certAfterKitNobody'] ?? -1) === 0
                        && ($capData['refusedKitNobodySticky'] ?? false) === true
                        && ($capData['certAfterKitNobodySticky'] ?? -1) === 0)),
               description: "HTTP_Server_CLI::own() keeps kit-level paths in storage cap under mounted Context::bind(), enforces chain->cap and kit-root monotonicity, rejects runtime-owned sticky 01775 storage roots, and rejects non-sticky 0775, runtime-owned, sticky runtime-owned, and mapped nobody (0755 and 01777) kit-root ancestors ({$capRaw})"
            );

            // @ 6a2. With CAP_DAC_OVERRIDE dropped inside a userns where nobody (65534) is mapped,
            //   HTTP_Server_CLI::own() still succeeds on a healthy container-UID-0 kit under /tmp
            //   while failing closed on a mapped nobody-owned kit root (0755 and 01777) instead of
            //   mistaking is_writable() === false for unmapped host root
            $setprivProbePrefix = ($ownAsRoot && $ownRootFlags !== '') ? "unshare {$ownRootFlags} " : '';
            $canDropDac = ($capData['nobodyMapped'] ?? false) === true
               && trim((string) shell_exec($setprivProbePrefix . 'setpriv --inh-caps -dac_override --bounding-set -dac_override true >/dev/null 2>&1 && echo yes')) === 'yes';
            if ($canDropDac) {
               $noDacTmpBase = null;
               if (
                  is_dir('/tmp')
                  && is_link('/tmp') === false
                  && is_writable('/tmp')
                  && realpath('/tmp') === '/tmp'
               ) {
                  $noDacTmpBase = '/tmp/bootgly-nodac-' . bin2hex(random_bytes(6));
                  mkdir($noDacTmpBase, 0755, true);
                  chmod($noDacTmpBase, 0755);
               }
               $noDacKit = ($noDacTmpBase ?? $base) . '/nodac_kit';
               $noDacStorage = "{$noDacKit}/storage";
               $noDacUnderTmp = str_starts_with($noDacKit, '/tmp/');
               try {
                  mkdir($noDacStorage, 0755, true);
                  chmod($noDacKit, 0755);
                  $noDacCode = "define('BOOTGLY_TEST_NODAC_KIT', " . var_export($noDacKit, true) . ");\n"
                     . <<<'PHP'
                  use Bootgly\ABI\Context;
                  use Bootgly\ACI\Logs\Data\Display;
                  use Bootgly\API\Endpoints\Server\Modes;
                  use Bootgly\WPI\Nodes\HTTP_Server_CLI;
                  use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

                  Display::show(Display::NONE);
                  $kit = BOOTGLY_TEST_NODAC_KIT;
                  $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
                  $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
                  $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
                  $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

                  $uidOf = static function (string $path): int {
                     clearstatcache(true, $path);
                     $stat = @lstat($path);

                     return is_array($stat) ? (int) $stat['uid'] : -1;
                  };

                  $restoreRoot = static function (string $path) use (&$restoreRoot): void {
                     if (is_link($path)) {
                        @lchown($path, 0);
                        @lchgrp($path, 0);
                        return;
                     }
                     if (is_dir($path)) {
                        @lchown($path, 0);
                        @lchgrp($path, 0);
                        @chmod($path, 0755);
                        foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                           $restoreRoot("{$path}/{$entry}");
                        }
                        return;
                     }
                     if (file_exists($path)) {
                        @lchown($path, 0);
                        @lchgrp($path, 0);
                     }
                  };

                  $purgeDir = static function (string $path) use (&$purgeDir): void {
                     if (is_link($path)) {
                        @unlink($path);
                        return;
                     }
                     if (is_dir($path)) {
                        @chmod($path, 0755);
                        foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                           $purgeDir("{$path}/{$entry}");
                        }
                        @rmdir($path);
                        return;
                     }
                     @unlink($path);
                  };

                  try {
                     Context::reset();
                     $procStatus = @file_get_contents('/proc/self/status');
                     $hasDacOverride = is_string($procStatus)
                        && preg_match('/^CapEff:\s*([0-9a-fA-F]+)/m', $procStatus, $capMatch) === 1
                        && (((int) hexdec(substr($capMatch[1], -1))) & 0x2) !== 0;

                     $Server = new HTTP_Server_CLI(Modes::Test);
                     $Server->configure(new Configs(host: '127.0.0.1', port: 65122, workers: 1, user: $runtimeUser));
                     $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

                     // Positive control: healthy container-UID-0 kit under /tmp succeeds with CAP_DAC_OVERRIDE dropped
                     mkdir("{$storage}/healthyCheck/tls", 0700, true);
                     chmod("{$storage}/healthyCheck", 0700);
                     chmod("{$storage}/healthyCheck/tls", 0700);
                     file_put_contents("{$storage}/healthyCheck/tls/cert.pem", 'healthy-nodac');
                     chmod("{$storage}/healthyCheck/tls/cert.pem", 0600);
                     $handedHealthyNoDac = $own->invoke($Server, "{$storage}/healthyCheck/tls") === true;
                     $healthyStorageUID = $uidOf($storage);
                     $healthySecUID = $uidOf("{$storage}/healthyCheck");
                     $healthyTlsUID = $uidOf("{$storage}/healthyCheck/tls");
                     $healthyCertUID = $uidOf("{$storage}/healthyCheck/tls/cert.pem");

                     // Negative controls: mapped nobody (65534) kit root (0755 and 01777) refused
                     mkdir("{$storage}/aboveCheck/tls", 0700, true);
                     chmod("{$storage}/aboveCheck", 0700);
                     chmod("{$storage}/aboveCheck/tls", 0700);
                     file_put_contents("{$storage}/aboveCheck/tls/cert.pem", 'nodac-check');
                     chmod("{$storage}/aboveCheck/tls/cert.pem", 0600);

                     $nobodyMapped = @lchown($kit, 65534) && $uidOf($kit) === 65534;
                     chmod($kit, 0755);
                     clearstatcache(true, $kit);
                     $kitWritable = is_writable($kit);
                     $refusedNoDac0755 = $own->invoke($Server, "{$storage}/aboveCheck/tls") === false;
                     $certAfter0755 = $uidOf("{$storage}/aboveCheck/tls/cert.pem");

                     chmod($kit, 01777);
                     $refusedNoDac1777 = $own->invoke($Server, "{$storage}/aboveCheck/tls") === false;
                     $certAfter1777 = $uidOf("{$storage}/aboveCheck/tls/cert.pem");

                     echo json_encode([
                        'runtimeUID' => $runtimeUID,
                        'hasDacOverride' => $hasDacOverride,
                        'handedHealthyNoDac' => $handedHealthyNoDac,
                        'healthyStorageUID' => $healthyStorageUID,
                        'healthySecUID' => $healthySecUID,
                        'healthyTlsUID' => $healthyTlsUID,
                        'healthyCertUID' => $healthyCertUID,
                        'nobodyMapped' => $nobodyMapped,
                        'kitWritable' => $kitWritable,
                        'refusedNoDac0755' => $refusedNoDac0755,
                        'certAfter0755' => $certAfter0755,
                        'refusedNoDac1777' => $refusedNoDac1777,
                        'certAfter1777' => $certAfter1777,
                     ]);
                  }
                  finally {
                     $restoreRoot($kit);
                     $purgeDir("{$storage}/healthyCheck");
                     $purgeDir("{$storage}/aboveCheck");
                  }
                  PHP;
                  [$noDacData, $noDacRaw] = $spawn(
                     $noDacStorage,
                     $noDacCode,
                     asRoot: $ownAsRoot,
                     unshareFlags: $ownRootFlags,
                     commandPrefix: 'setpriv --inh-caps -dac_override --bounding-set -dac_override '
                  );

                  yield assert(
                     assertion: is_array($noDacData)
                        && ($noDacData['hasDacOverride'] ?? true) === false
                        && ($noDacUnderTmp === false
                           || (($noDacData['handedHealthyNoDac'] ?? false) === true
                              && ($noDacData['healthyStorageUID'] ?? -1) === 0
                              && ($noDacData['healthySecUID'] ?? -1) === ($noDacData['runtimeUID'] ?? -2)
                              && ($noDacData['healthyTlsUID'] ?? -1) === ($noDacData['runtimeUID'] ?? -2)
                              && ($noDacData['healthyCertUID'] ?? -1) === ($noDacData['runtimeUID'] ?? -2)))
                        && ($noDacData['nobodyMapped'] ?? false) === true
                        && ($noDacData['kitWritable'] ?? true) === false
                        && ($noDacData['refusedNoDac0755'] ?? false) === true
                        && ($noDacData['certAfter0755'] ?? -1) === 0
                        && ($noDacData['refusedNoDac1777'] ?? false) === true
                        && ($noDacData['certAfter1777'] ?? -1) === 0,
                     description: "HTTP_Server_CLI::own() with CAP_DAC_OVERRIDE dropped succeeds on a healthy container-UID-0 kit under /tmp while failing closed on a mapped nobody (65534) kit root (0755 and 01777) ({$noDacRaw})"
                  );
               }
               finally {
                  if ($noDacTmpBase !== null && is_dir($noDacTmpBase)) {
                     if ($usedMapAuto) {
                        $restoreNoDacCmd = escapeshellarg('chown -hR 0:0 "$0" 2>/dev/null || chown -R 0 "$0" 2>/dev/null || true');
                        $escapedNoDacBase = escapeshellarg($noDacTmpBase);
                        @exec("unshare --user --map-root-user --map-auto sh -c {$restoreNoDacCmd} {$escapedNoDacBase} >/dev/null 2>&1");
                     }
                     $purge($noDacTmpBase);
                  }
               }
            }

            // @ 6a3. Mapped nobody (65534) 01777 bind-mounted directly under `/` (e.g. /mnt)
            //   must never be mistaken for a sticky system temp root (/tmp, /var/tmp, /dev/shm)
            $mntProbeDir = "{$base}/mnt-bind-probe";
            mkdir($mntProbeDir, 0755, true);
            $canBindMnt = is_dir('/mnt')
               && str_starts_with($base, '/mnt/') === false
               && str_starts_with((string) realpath($base), '/mnt/') === false
               && str_starts_with(BOOTGLY_ROOT_DIR, '/mnt/') === false
               && str_starts_with((string) realpath(BOOTGLY_ROOT_DIR), '/mnt/') === false
               && str_starts_with(PHP_BINARY, '/mnt/') === false
               && str_starts_with((string) realpath(PHP_BINARY), '/mnt/') === false
               && trim((string) shell_exec(
                  'unshare --user --map-root-user --map-auto --mount sh -c '
                  . escapeshellarg('[ "$(stat -c %u /)" = 65534 ] && chown 65534:65534 "$1" && chmod 01777 "$1" && mount --bind "$1" /mnt && umount /mnt && chown 0:0 "$1" && chmod 0755 "$1" && echo yes')
                  . ' _ ' . escapeshellarg($mntProbeDir) . ' 2>/dev/null'
               )) === 'yes';
            @rmdir($mntProbeDir);
            if ($canBindMnt) {
               $usedMapAuto = true;
               $mntSrc = "{$base}/mnt-nobody-sticky";
               mkdir($mntSrc, 0755, true);
               $mntCode = <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

               Display::show(Display::NONE);
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';

               $uidOf = static function (string $path): int {
                  clearstatcache(true, $path);
                  $stat = @lstat($path);

                  return is_array($stat) ? (int) $stat['uid'] : -1;
               };

               $purgeDir = static function (string $path) use (&$purgeDir): void {
                  if (is_link($path)) {
                     @unlink($path);
                     return;
                  }
                  if (is_dir($path)) {
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $purgeDir("{$path}/{$entry}");
                     }
                     @rmdir($path);
                     return;
                  }
                  @unlink($path);
               };

               try {
                  Context::reset();
                  clearstatcache(true, '/mnt');
                  $mntStat = @lstat('/mnt');
                  $rootStat = @lstat('/');
                  $mntUID = is_array($mntStat) ? (int) $mntStat['uid'] : -1;
                  $mntMode = is_array($mntStat) ? ((int) $mntStat['mode'] & 07777) : -1;
                  $rootUID = is_array($rootStat) ? (int) $rootStat['uid'] : -1;

                  mkdir('/mnt/kit/storage/projects/AppA/security/tls', 0700, true);
                  chmod('/mnt/kit', 0755);
                  chmod('/mnt/kit/storage', 0755);
                  chmod('/mnt/kit/storage/projects', 0755);
                  chmod('/mnt/kit/storage/projects/AppA', 0755);
                  chmod('/mnt/kit/storage/projects/AppA/security', 0700);
                  chmod('/mnt/kit/storage/projects/AppA/security/tls', 0700);
                  file_put_contents('/mnt/kit/storage/projects/AppA/security/tls/cert.pem', 'mnt-sticky');
                  chmod('/mnt/kit/storage/projects/AppA/security/tls/cert.pem', 0600);

                  $Server = new HTTP_Server_CLI(Modes::Test);
                  $Server->configure(new Configs(host: '127.0.0.1', port: 65125, workers: 1, user: $runtimeUser));
                  $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

                  $refusedMntNobodySticky = $own->invoke($Server, '/mnt/kit/storage/projects/AppA/security/tls') === false;
                  $certUID = $uidOf('/mnt/kit/storage/projects/AppA/security/tls/cert.pem');

                  echo json_encode([
                     'mntUID' => $mntUID,
                     'mntMode' => $mntMode,
                     'rootUID' => $rootUID,
                     'refusedMntNobodySticky' => $refusedMntNobodySticky,
                     'certUID' => $certUID,
                  ]);
               }
               finally {
                  $purgeDir('/mnt/kit');
                  @lchown('/mnt', 0);
                  @lchgrp('/mnt', 0);
                  @chmod('/mnt', 0755);
               }
               PHP;
               [$mntData, $mntRaw] = $spawn(
                  '/mnt/kit/storage',
                  $mntCode,
                  asRoot: true,
                  unshareFlags: '--user --map-root-user --map-auto --mount',
                  commandPrefix: 'sh -c '
                     . escapeshellarg('chown 65534:65534 "$1" && chmod 01777 "$1" && mount --bind "$1" /mnt && shift && exec "$@"')
                     . ' _ ' . escapeshellarg($mntSrc) . ' '
               );

               yield assert(
                  assertion: is_array($mntData)
                     && ($mntData['mntUID'] ?? -1) === 65534
                     && ($mntData['mntMode'] ?? -1) === 01777
                     && ($mntData['rootUID'] ?? -1) === 65534
                     && ($mntData['refusedMntNobodySticky'] ?? false) === true
                     && ($mntData['certUID'] ?? -1) === 0,
                  description: "HTTP_Server_CLI::own() refuses a mapped nobody (65534) 01777 directory bind-mounted at /mnt instead of treating it as a sticky system temp root ({$mntRaw})"
               );

               if ($canDropDac) {
                  $mntRootSrc = "{$base}/mnt-root-nodac";
                  mkdir($mntRootSrc, 0755, true);
                  $mntNoDacCode = <<<'PHP'
                  use Bootgly\ABI\Context;
                  use Bootgly\ACI\Logs\Data\Display;
                  use Bootgly\API\Endpoints\Server\Modes;
                  use Bootgly\WPI\Nodes\HTTP_Server_CLI;
                  use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

                  Display::show(Display::NONE);
                  $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
                  $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
                  $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

                  $uidOf = static function (string $path): int {
                     clearstatcache(true, $path);
                     $stat = @lstat($path);

                     return is_array($stat) ? (int) $stat['uid'] : -1;
                  };

                  $restoreRoot = static function (string $path) use (&$restoreRoot): void {
                     if (is_link($path)) {
                        @lchown($path, 0);
                        @lchgrp($path, 0);
                        return;
                     }
                     if (is_dir($path)) {
                        @lchown($path, 0);
                        @lchgrp($path, 0);
                        @chmod($path, 0755);
                        foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                           $restoreRoot("{$path}/{$entry}");
                        }
                        return;
                     }
                     if (file_exists($path)) {
                        @lchown($path, 0);
                        @lchgrp($path, 0);
                     }
                  };

                  $purgeDir = static function (string $path) use (&$purgeDir): void {
                     if (is_link($path)) {
                        @unlink($path);
                        return;
                     }
                     if (is_dir($path)) {
                        @chmod($path, 0755);
                        foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                           $purgeDir("{$path}/{$entry}");
                        }
                        @rmdir($path);
                        return;
                     }
                     @unlink($path);
                  };

                  try {
                     Context::reset();
                     $procStatus = @file_get_contents('/proc/self/status');
                     $hasDacOverride = is_string($procStatus)
                        && preg_match('/^CapEff:\s*([0-9a-fA-F]+)/m', $procStatus, $capMatch) === 1
                        && (((int) hexdec(substr($capMatch[1], -1))) & 0x2) !== 0;

                     clearstatcache(true, '/mnt');
                     clearstatcache(true, '/');
                     $mntStat = @lstat('/mnt');
                     $rootStat = @lstat('/');
                     $mntUID = is_array($mntStat) ? (int) $mntStat['uid'] : -1;
                     $rootUID = is_array($rootStat) ? (int) $rootStat['uid'] : -1;

                     mkdir('/mnt/kit/storage/projects/AppA/security/tls', 0700, true);
                     chmod('/mnt/kit', 0755);
                     chmod('/mnt/kit/storage', 0755);
                     chmod('/mnt/kit/storage/projects', 0755);
                     chmod('/mnt/kit/storage/projects/AppA', 0755);
                     chmod('/mnt/kit/storage/projects/AppA/security', 0700);
                     chmod('/mnt/kit/storage/projects/AppA/security/tls', 0700);
                     file_put_contents('/mnt/kit/storage/projects/AppA/security/tls/cert.pem', 'mnt-nodac');
                     chmod('/mnt/kit/storage/projects/AppA/security/tls/cert.pem', 0600);

                     $Server = new HTTP_Server_CLI(Modes::Test);
                     $Server->configure(new Configs(host: '127.0.0.1', port: 65126, workers: 1, user: $runtimeUser));
                     $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

                     $handedMntNoDac = $own->invoke($Server, '/mnt/kit/storage/projects/AppA/security/tls') === true;

                     echo json_encode([
                        'runtimeUID' => $runtimeUID,
                        'hasDacOverride' => $hasDacOverride,
                        'rootUID' => $rootUID,
                        'mntUID' => $mntUID,
                        'handedMntNoDac' => $handedMntNoDac,
                        'storageUID' => $uidOf('/mnt/kit/storage'),
                        'appAUID' => $uidOf('/mnt/kit/storage/projects/AppA'),
                        'securityUID' => $uidOf('/mnt/kit/storage/projects/AppA/security'),
                        'tlsUID' => $uidOf('/mnt/kit/storage/projects/AppA/security/tls'),
                        'certUID' => $uidOf('/mnt/kit/storage/projects/AppA/security/tls/cert.pem'),
                     ]);
                  }
                  finally {
                     $restoreRoot('/mnt/kit');
                     $purgeDir('/mnt/kit');
                  }
                  PHP;
                  [$mntNoDacData, $mntNoDacRaw] = $spawn(
                     '/mnt/kit/storage',
                     $mntNoDacCode,
                     asRoot: true,
                     unshareFlags: '--user --map-root-user --map-auto --mount',
                     commandPrefix: 'sh -c '
                        . escapeshellarg('chown 0:0 "$1" && chmod 0755 "$1" && mount --bind "$1" /mnt && shift && exec setpriv --inh-caps -dac_override --bounding-set -dac_override "$@"')
                        . ' _ ' . escapeshellarg($mntRootSrc) . ' '
                  );

                  yield assert(
                     assertion: is_array($mntNoDacData)
                        && ($mntNoDacData['hasDacOverride'] ?? true) === false
                        && ($mntNoDacData['rootUID'] ?? -1) === 65534
                        && ($mntNoDacData['mntUID'] ?? -1) === 0
                        && ($mntNoDacData['handedMntNoDac'] ?? false) === true
                        && ($mntNoDacData['storageUID'] ?? -1) === 0
                        && ($mntNoDacData['appAUID'] ?? -1) === 0
                        && ($mntNoDacData['securityUID'] ?? -1) === ($mntNoDacData['runtimeUID'] ?? -2)
                        && ($mntNoDacData['tlsUID'] ?? -1) === ($mntNoDacData['runtimeUID'] ?? -2)
                        && ($mntNoDacData['certUID'] ?? -1) === ($mntNoDacData['runtimeUID'] ?? -2),
                     description: "HTTP_Server_CLI::own() succeeds when climbing directly to / under CAP_DAC_OVERRIDE dropped with container-UID-0 0755 /mnt ({$mntNoDacRaw})"
                  );
               }

               $canMountVar = is_dir('/var')
                  && str_starts_with($base, '/var/') === false
                  && str_starts_with((string) realpath($base), '/var/') === false
                  && str_starts_with(BOOTGLY_ROOT_DIR, '/var/') === false
                  && str_starts_with((string) realpath(BOOTGLY_ROOT_DIR), '/var/') === false
                  && str_starts_with(PHP_BINARY, '/var/') === false
                  && str_starts_with((string) realpath(PHP_BINARY), '/var/') === false
                  && trim((string) shell_exec(
                     'unshare --user --map-root-user --map-auto --mount sh -c '
                     . escapeshellarg('mount -t tmpfs tmpfs /var && umount /var && echo yes')
                     . ' 2>/dev/null'
                  )) === 'yes';
               if ($canMountVar) {
                  $varCode = <<<'PHP'
                  use Bootgly\ABI\Context;
                  use Bootgly\ACI\Logs\Data\Display;
                  use Bootgly\API\Endpoints\Server\Modes;
                  use Bootgly\WPI\Nodes\HTTP_Server_CLI;
                  use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

                  Display::show(Display::NONE);
                  $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
                  $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
                  $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

                  $uidOf = static function (string $path): int {
                     clearstatcache(true, $path);
                     $stat = @lstat($path);

                     return is_array($stat) ? (int) $stat['uid'] : -1;
                  };

                  $restoreRoot = static function (string $path) use (&$restoreRoot): void {
                     if (is_link($path)) {
                        @lchown($path, 0);
                        @lchgrp($path, 0);
                        return;
                     }
                     if (is_dir($path)) {
                        @lchown($path, 0);
                        @lchgrp($path, 0);
                        @chmod($path, 0755);
                        foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                           $restoreRoot("{$path}/{$entry}");
                        }
                        return;
                     }
                     if (file_exists($path)) {
                        @lchown($path, 0);
                        @lchgrp($path, 0);
                     }
                  };

                  $purgeDir = static function (string $path) use (&$purgeDir): void {
                     if (is_link($path)) {
                        @unlink($path);
                        return;
                     }
                     if (is_dir($path)) {
                        @chmod($path, 0755);
                        foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                           $purgeDir("{$path}/{$entry}");
                        }
                        @rmdir($path);
                        return;
                     }
                     @unlink($path);
                  };

                  try {
                     Context::reset();
                     $procStatus = @file_get_contents('/proc/self/status');
                     $hasDacOverride = is_string($procStatus)
                        && preg_match('/^CapEff:\s*([0-9a-fA-F]+)/m', $procStatus, $capMatch) === 1
                        && (((int) hexdec(substr($capMatch[1], -1))) & 0x2) !== 0;

                     clearstatcache(true, '/');
                     clearstatcache(true, '/var');
                     clearstatcache(true, '/var/tmp');
                     $rootStat = @lstat('/');
                     $varStat = @lstat('/var');
                     $varTmpStat = @lstat('/var/tmp');
                     $rootUID = is_array($rootStat) ? (int) $rootStat['uid'] : -1;
                     $varNobodyUID = is_array($varStat) ? (int) $varStat['uid'] : -1;
                     $varTmpUID = is_array($varTmpStat) ? (int) $varTmpStat['uid'] : -1;
                     $varTmpMode = is_array($varTmpStat) ? ((int) $varTmpStat['mode'] & 07777) : -1;
                     $varNobodyWritable = is_writable('/var');

                     mkdir('/var/tmp/kit/storage/projects/AppA/security/tls', 0700, true);
                     chmod('/var/tmp/kit', 0755);
                     chmod('/var/tmp/kit/storage', 0755);
                     chmod('/var/tmp/kit/storage/projects', 0755);
                     chmod('/var/tmp/kit/storage/projects/AppA', 0755);
                     chmod('/var/tmp/kit/storage/projects/AppA/security', 0700);
                     chmod('/var/tmp/kit/storage/projects/AppA/security/tls', 0700);
                     file_put_contents('/var/tmp/kit/storage/projects/AppA/security/tls/cert.pem', 'var-tmp-check');
                     chmod('/var/tmp/kit/storage/projects/AppA/security/tls/cert.pem', 0600);

                     $Server = new HTTP_Server_CLI(Modes::Test);
                     $Server->configure(new Configs(host: '127.0.0.1', port: 65127, workers: 1, user: $runtimeUser));
                     $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

                     // Negative: forged mapped nobody (65534) 0755 /var above sticky 01777 /var/tmp
                     $refusedNobodyVar = $own->invoke($Server, '/var/tmp/kit/storage/projects/AppA/security/tls') === false;
                     $certAfterNobodyVar = $uidOf('/var/tmp/kit/storage/projects/AppA/security/tls/cert.pem');

                     // Positive multi-hop climb: container-UID-0 0755 /var -> / above sticky 01777 /var/tmp
                     lchown('/var', 0);
                     lchgrp('/var', 0);
                     chmod('/var', 0755);
                     $varRootUID = $uidOf('/var');
                     $handedRootVar = $own->invoke($Server, '/var/tmp/kit/storage/projects/AppA/security/tls') === true;
                     $certAfterRootVar = $uidOf('/var/tmp/kit/storage/projects/AppA/security/tls/cert.pem');

                     echo json_encode([
                        'runtimeUID' => $runtimeUID,
                        'hasDacOverride' => $hasDacOverride,
                        'rootUID' => $rootUID,
                        'varNobodyUID' => $varNobodyUID,
                        'varTmpUID' => $varTmpUID,
                        'varTmpMode' => $varTmpMode,
                        'varNobodyWritable' => $varNobodyWritable,
                        'refusedNobodyVar' => $refusedNobodyVar,
                        'certAfterNobodyVar' => $certAfterNobodyVar,
                        'varRootUID' => $varRootUID,
                        'handedRootVar' => $handedRootVar,
                        'certAfterRootVar' => $certAfterRootVar,
                     ]);
                  }
                  finally {
                     $restoreRoot('/var/tmp/kit');
                     $purgeDir('/var/tmp/kit');
                  }
                  PHP;

                  [$varData, $varRaw] = $spawn(
                     '/var/tmp/kit/storage',
                     $varCode,
                     asRoot: true,
                     unshareFlags: '--user --map-root-user --map-auto --mount',
                     commandPrefix: 'sh -c '
                        . escapeshellarg('mount -t tmpfs tmpfs /var && chown 65534:65534 /var && chmod 0755 /var && mkdir -p /var/tmp && chown 65534:65534 /var/tmp && chmod 01777 /var/tmp && exec "$@"')
                        . ' _ '
                  );

                  yield assert(
                     assertion: is_array($varData)
                        && ($varData['hasDacOverride'] ?? false) === true
                        && ($varData['rootUID'] ?? -1) === 65534
                        && ($varData['varNobodyUID'] ?? -1) === 65534
                        && ($varData['varTmpUID'] ?? -1) === 65534
                        && ($varData['varTmpMode'] ?? -1) === 01777
                        && ($varData['varNobodyWritable'] ?? false) === true
                        && ($varData['refusedNobodyVar'] ?? false) === true
                        && ($varData['certAfterNobodyVar'] ?? -1) === 0
                        && ($varData['varRootUID'] ?? -1) === 0
                        && ($varData['handedRootVar'] ?? false) === true
                        && ($varData['certAfterRootVar'] ?? -1) === ($varData['runtimeUID'] ?? -2),
                     description: "HTTP_Server_CLI::own() refuses forged mapped-nobody /var above sticky /var/tmp and succeeds on multi-hop container-UID-0 /var -> / climb with CAP_DAC_OVERRIDE intact ({$varRaw})"
                  );

                  if ($canDropDac) {
                     [$varNoDacData, $varNoDacRaw] = $spawn(
                        '/var/tmp/kit/storage',
                        $varCode,
                        asRoot: true,
                        unshareFlags: '--user --map-root-user --map-auto --mount',
                        commandPrefix: 'sh -c '
                           . escapeshellarg('mount -t tmpfs tmpfs /var && chown 65534:65534 /var && chmod 0755 /var && mkdir -p /var/tmp && chown 65534:65534 /var/tmp && chmod 01777 /var/tmp && exec setpriv --inh-caps -dac_override --bounding-set -dac_override "$@"')
                           . ' _ '
                     );

                     yield assert(
                        assertion: is_array($varNoDacData)
                           && ($varNoDacData['hasDacOverride'] ?? true) === false
                           && ($varNoDacData['rootUID'] ?? -1) === 65534
                           && ($varNoDacData['varNobodyUID'] ?? -1) === 65534
                           && ($varNoDacData['varTmpUID'] ?? -1) === 65534
                           && ($varNoDacData['varTmpMode'] ?? -1) === 01777
                           && ($varNoDacData['varNobodyWritable'] ?? true) === false
                           && ($varNoDacData['refusedNobodyVar'] ?? false) === true
                           && ($varNoDacData['certAfterNobodyVar'] ?? -1) === 0
                           && ($varNoDacData['varRootUID'] ?? -1) === 0
                           && ($varNoDacData['handedRootVar'] ?? false) === true
                           && ($varNoDacData['certAfterRootVar'] ?? -1) === ($varNoDacData['runtimeUID'] ?? -2),
                        description: "HTTP_Server_CLI::own() fails closed on non-/ mapped-nobody /var above sticky /var/tmp when CAP_DAC_OVERRIDE is dropped while still climbing container-UID-0 /var -> / ({$varNoDacRaw})"
                     );
                  }
               }
            }

            // Real unmapped host-root /var + bind-mounted 01777 /var/tmp (without overmounting /var):
            // succeeds when CAP_DAC_OVERRIDE is intact (is_writable('/var') === false proves host root)
            // and fails closed when CAP_DAC_OVERRIDE is dropped (non-/ host-root UID is ambiguous)
            $varTmpProbeDir = "{$base}/vartmp-bind-probe";
            mkdir($varTmpProbeDir, 0755, true);
            $canBindVarTmp = is_dir('/var/tmp')
               && str_starts_with($base, '/var/tmp/') === false
               && str_starts_with((string) realpath($base), '/var/tmp/') === false
               && str_starts_with(BOOTGLY_ROOT_DIR, '/var/tmp/') === false
               && str_starts_with((string) realpath(BOOTGLY_ROOT_DIR), '/var/tmp/') === false
               && str_starts_with(PHP_BINARY, '/var/tmp/') === false
               && str_starts_with((string) realpath(PHP_BINARY), '/var/tmp/') === false
               && trim((string) shell_exec(
                  'unshare --user --map-root-user --map-auto --mount sh -c '
                  . escapeshellarg('[ ! -L /var ] && [ ! -L /var/tmp ] && [ "$(stat -c %u /)" = 65534 ] && [ "$(stat -c %u /var)" = 65534 ] && [ "$(stat -c %a /var)" = 755 ] && chown 65534:65534 "$1" && chmod 01777 "$1" && if mount --bind "$1" /var/tmp; then umount /var/tmp; ok=yes; fi; chown 0:0 "$1"; chmod 0755 "$1"; [ "$ok" = yes ] && echo yes')
                  . ' _ ' . escapeshellarg($varTmpProbeDir) . ' 2>/dev/null'
               )) === 'yes';
            @rmdir($varTmpProbeDir);
            if ($canBindVarTmp) {
               $usedMapAuto = true;
               $varTmpHostSrc = "{$base}/vartmp-host-var";
               mkdir($varTmpHostSrc, 0755, true);
               $varTmpHostCode = <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

               Display::show(Display::NONE);
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
               $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

               $uidOf = static function (string $path): int {
                  clearstatcache(true, $path);
                  $stat = @lstat($path);

                  return is_array($stat) ? (int) $stat['uid'] : -1;
               };

               $restoreRoot = static function (string $path) use (&$restoreRoot): void {
                  if (is_link($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                     return;
                  }
                  if (is_dir($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $restoreRoot("{$path}/{$entry}");
                     }
                     return;
                  }
                  if (file_exists($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                  }
               };

               $purgeDir = static function (string $path) use (&$purgeDir): void {
                  if (is_link($path)) {
                     @unlink($path);
                     return;
                  }
                  if (is_dir($path)) {
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $purgeDir("{$path}/{$entry}");
                     }
                     @rmdir($path);
                     return;
                  }
                  @unlink($path);
               };

               try {
                  Context::reset();
                  $procStatus = @file_get_contents('/proc/self/status');
                  $hasDacOverride = is_string($procStatus)
                     && preg_match('/^CapEff:\s*([0-9a-fA-F]+)/m', $procStatus, $capMatch) === 1
                     && (((int) hexdec(substr($capMatch[1], -1))) & 0x2) !== 0;

                  clearstatcache(true, '/');
                  clearstatcache(true, '/var');
                  clearstatcache(true, '/var/tmp');
                  $rootStat = @lstat('/');
                  $varStat = @lstat('/var');
                  $varTmpStat = @lstat('/var/tmp');
                  $rootUID = is_array($rootStat) ? (int) $rootStat['uid'] : -1;
                  $varUID = is_array($varStat) ? (int) $varStat['uid'] : -1;
                  $varMode = is_array($varStat) ? ((int) $varStat['mode'] & 07777) : -1;
                  $varWritable = is_writable('/var');
                  $varTmpUID = is_array($varTmpStat) ? (int) $varTmpStat['uid'] : -1;
                  $varTmpMode = is_array($varTmpStat) ? ((int) $varTmpStat['mode'] & 07777) : -1;

                  mkdir('/var/tmp/kit/storage/projects/AppA/security/tls', 0700, true);
                  chmod('/var/tmp/kit', 0755);
                  chmod('/var/tmp/kit/storage', 0755);
                  chmod('/var/tmp/kit/storage/projects', 0755);
                  chmod('/var/tmp/kit/storage/projects/AppA', 0755);
                  chmod('/var/tmp/kit/storage/projects/AppA/security', 0700);
                  chmod('/var/tmp/kit/storage/projects/AppA/security/tls', 0700);
                  file_put_contents('/var/tmp/kit/storage/projects/AppA/security/tls/cert.pem', 'host-var-check');
                  chmod('/var/tmp/kit/storage/projects/AppA/security/tls/cert.pem', 0600);

                  $Server = new HTTP_Server_CLI(Modes::Test);
                  $Server->configure(new Configs(host: '127.0.0.1', port: 65129, workers: 1, user: $runtimeUser));
                  $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

                  $handed = $own->invoke($Server, '/var/tmp/kit/storage/projects/AppA/security/tls') === true;

                  echo json_encode([
                     'runtimeUID' => $runtimeUID,
                     'hasDacOverride' => $hasDacOverride,
                     'rootUID' => $rootUID,
                     'varUID' => $varUID,
                     'varMode' => $varMode,
                     'varWritable' => $varWritable,
                     'varTmpUID' => $varTmpUID,
                     'varTmpMode' => $varTmpMode,
                     'handed' => $handed,
                     'storageUID' => $uidOf('/var/tmp/kit/storage'),
                     'appAUID' => $uidOf('/var/tmp/kit/storage/projects/AppA'),
                     'securityUID' => $uidOf('/var/tmp/kit/storage/projects/AppA/security'),
                     'tlsUID' => $uidOf('/var/tmp/kit/storage/projects/AppA/security/tls'),
                     'certUID' => $uidOf('/var/tmp/kit/storage/projects/AppA/security/tls/cert.pem'),
                  ]);
               }
               finally {
                  $restoreRoot('/var/tmp/kit');
                  $purgeDir('/var/tmp/kit');
                  @lchown('/var/tmp', 0);
                  @lchgrp('/var/tmp', 0);
                  @chmod('/var/tmp', 0755);
               }
               PHP;

               [$varTmpHostData, $varTmpHostRaw] = $spawn(
                  '/var/tmp/kit/storage',
                  $varTmpHostCode,
                  asRoot: true,
                  unshareFlags: '--user --map-root-user --map-auto --mount',
                  commandPrefix: 'sh -c '
                     . escapeshellarg('chown 65534:65534 "$1" && chmod 01777 "$1" && mount --bind "$1" /var/tmp && shift && exec "$@"')
                     . ' _ ' . escapeshellarg($varTmpHostSrc) . ' '
               );

               yield assert(
                  assertion: is_array($varTmpHostData)
                     && ($varTmpHostData['hasDacOverride'] ?? false) === true
                     && ($varTmpHostData['rootUID'] ?? -1) === 65534
                     && ($varTmpHostData['varUID'] ?? -1) === 65534
                     && ($varTmpHostData['varMode'] ?? -1) === 0755
                     && ($varTmpHostData['varWritable'] ?? true) === false
                     && ($varTmpHostData['varTmpUID'] ?? -1) === 65534
                     && ($varTmpHostData['varTmpMode'] ?? -1) === 01777
                     && ($varTmpHostData['handed'] ?? false) === true
                     && ($varTmpHostData['storageUID'] ?? -1) === 0
                     && ($varTmpHostData['appAUID'] ?? -1) === 0
                     && ($varTmpHostData['securityUID'] ?? -1) === ($varTmpHostData['runtimeUID'] ?? -2)
                     && ($varTmpHostData['tlsUID'] ?? -1) === ($varTmpHostData['runtimeUID'] ?? -2)
                     && ($varTmpHostData['certUID'] ?? -1) === ($varTmpHostData['runtimeUID'] ?? -2),
                  description: "HTTP_Server_CLI::own() succeeds under real unmapped host-root /var + sticky /var/tmp when CAP_DAC_OVERRIDE is intact ({$varTmpHostRaw})"
               );

               if ($canDropDac) {
                  $varTmpHostNoDacSrc = "{$base}/vartmp-host-var-nodac";
                  mkdir($varTmpHostNoDacSrc, 0755, true);
                  [$varTmpHostNoDacData, $varTmpHostNoDacRaw] = $spawn(
                     '/var/tmp/kit/storage',
                     $varTmpHostCode,
                     asRoot: true,
                     unshareFlags: '--user --map-root-user --map-auto --mount',
                     commandPrefix: 'sh -c '
                        . escapeshellarg('chown 65534:65534 "$1" && chmod 01777 "$1" && mount --bind "$1" /var/tmp && shift && exec setpriv --inh-caps -dac_override --bounding-set -dac_override "$@"')
                        . ' _ ' . escapeshellarg($varTmpHostNoDacSrc) . ' '
                  );

                  yield assert(
                     assertion: is_array($varTmpHostNoDacData)
                        && ($varTmpHostNoDacData['hasDacOverride'] ?? true) === false
                        && ($varTmpHostNoDacData['rootUID'] ?? -1) === 65534
                        && ($varTmpHostNoDacData['varUID'] ?? -1) === 65534
                        && ($varTmpHostNoDacData['varMode'] ?? -1) === 0755
                        && ($varTmpHostNoDacData['varWritable'] ?? true) === false
                        && ($varTmpHostNoDacData['varTmpUID'] ?? -1) === 65534
                        && ($varTmpHostNoDacData['varTmpMode'] ?? -1) === 01777
                        && ($varTmpHostNoDacData['handed'] ?? true) === false
                        && ($varTmpHostNoDacData['storageUID'] ?? -1) === 0
                        && ($varTmpHostNoDacData['appAUID'] ?? -1) === 0
                        && ($varTmpHostNoDacData['securityUID'] ?? -1) === 0
                        && ($varTmpHostNoDacData['tlsUID'] ?? -1) === 0
                        && ($varTmpHostNoDacData['certUID'] ?? -1) === 0,
                     description: "HTTP_Server_CLI::own() fails closed under real unmapped host-root /var + sticky /var/tmp when CAP_DAC_OVERRIDE is dropped ({$varTmpHostNoDacRaw})"
                  );
               }
            }

            // @ 6b. Non-canonical BOOTGLY_STORAGE_DIR (`$kit//storage/`) still hands
            //   root-owned intermediate `security/` to runtime UID; realpath-aliased
            //   BOOTGLY_STORAGE_DIR refuses kit/storage/projects/<scope> (even before
            //   storage/ exists on disk), caps project handoff, and hands unmounted
            //   canonical Auto-TLS intermediate ancestors to runtime UID
            $ownNonCanonKit = "{$base}/own-noncanon-kit";
            mkdir("{$ownNonCanonKit}/storage", 0755, true);
            $ownNonCanonCode = "define('BOOTGLY_TEST_NC_KIT', " . var_export($ownNonCanonKit, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $kit = BOOTGLY_TEST_NC_KIT;
            $realStorage = "{$kit}/storage";
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               Context::reset();
               mkdir("{$realStorage}/security/tls", 0700, true);
               chmod("{$realStorage}/security", 0700);
               chmod("{$realStorage}/security/tls", 0700);
               file_put_contents("{$realStorage}/security/tls/cert.pem", 'placeholder');
               chmod("{$realStorage}/security/tls/cert.pem", 0600);

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65116, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               $handedUnmounted = $own->invoke($Server, "{$realStorage}/security/tls") === true;

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'handedUnmounted' => $handedUnmounted,
                  'storageUID' => $uidOf($realStorage),
                  'securityUID' => $uidOf("{$realStorage}/security"),
                  'tlsUID' => $uidOf("{$realStorage}/security/tls"),
                  'certUID' => $uidOf("{$realStorage}/security/tls/cert.pem"),
               ]);
            }
            finally {
               $restoreRoot($kit);
               $purgeDir("{$realStorage}/security");
            }
            PHP;
            [$ownNCData, $ownNCRaw] = $spawn(
               "{$ownNonCanonKit}//storage",
               $ownNonCanonCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            $ownRealKit = "{$base}/own-real-kit";
            $ownAliasKit = "{$base}/own-alias-kit";
            mkdir("{$ownRealKit}/storage", 0755, true);
            symlink($ownRealKit, $ownAliasKit);
            $ownAliasCode = "define('BOOTGLY_TEST_REAL_KIT', " . var_export($ownRealKit, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $realKit = BOOTGLY_TEST_REAL_KIT;
            $realStorage = "{$realKit}/storage";
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               Context::reset();
               mkdir("{$realStorage}/projects/AppA/security/tls", 0700, true);
               chmod("{$realStorage}/projects", 0755);
               chmod("{$realStorage}/projects/AppA", 0755);
               chmod("{$realStorage}/projects/AppA/security", 0700);
               chmod("{$realStorage}/projects/AppA/security/tls", 0700);
               file_put_contents("{$realStorage}/projects/AppA/security/tls/cert.pem", 'placeholder');
               chmod("{$realStorage}/projects/AppA/security/tls/cert.pem", 0600);

               mkdir("{$realStorage}/security/tls", 0700, true);
               chmod("{$realStorage}/security", 0700);
               chmod("{$realStorage}/security/tls", 0700);
               file_put_contents("{$realStorage}/security/tls/cert.pem", 'placeholder');
               chmod("{$realStorage}/security/tls/cert.pem", 0600);

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65117, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               $refusedRealKit = $own->invoke($Server, $realKit) === false;
               $refusedRealStorage = $own->invoke($Server, $realStorage) === false;
               $refusedRealProjects = $own->invoke($Server, "{$realStorage}/projects") === false;
               $refusedRealScope = $own->invoke($Server, "{$realStorage}/projects/AppA") === false;
               $handedRealTls = $own->invoke($Server, "{$realStorage}/projects/AppA/security/tls") === true;
               $handedRealUnmountedTls = $own->invoke($Server, "{$realStorage}/security/tls") === true;

               // Canonical $realKit lexical `..` traversal guards under symlinked storage
               mkdir("{$realStorage}/projects/AppB/security/tls", 0700, true);
               chmod("{$realStorage}/projects/AppB", 0755);
               chmod("{$realStorage}/projects/AppB/security", 0700);
               chmod("{$realStorage}/projects/AppB/security/tls", 0700);
               file_put_contents("{$realStorage}/projects/AppB/security/tls/cert.pem", 'app-b-cert');
               chmod("{$realStorage}/projects/AppB/security/tls/cert.pem", 0600);

               mkdir("{$realKit}/outside", 0700, true);
               chmod("{$realKit}/outside", 0700);
               file_put_contents("{$realKit}/outside/secret.txt", 'outside-secret');
               chmod("{$realKit}/outside/secret.txt", 0600);

               $refusedAliasCrossProject = $own->invoke($Server, "{$realStorage}/projects/AppA/../AppB/security/tls") === false;
               $aliasCrossProjectCertUID = $uidOf("{$realStorage}/projects/AppB/security/tls/cert.pem");
               $refusedAliasEscapeOutside = $own->invoke($Server, "{$realStorage}/projects/AppA/../../../outside") === false;
               $aliasEscapeOutsideUID = $uidOf("{$realKit}/outside");
               $aliasEscapeOutsideSecretUID = $uidOf("{$realKit}/outside/secret.txt");

               // Canonical $effectiveKit / $effectiveProjects cap checks under symlinked storage
               mkdir("{$realStorage}/projects/AppNonSticky/security/tls", 0700, true);
               chmod("{$realStorage}/projects/AppNonSticky", 0755);
               chmod("{$realStorage}/projects/AppNonSticky/security", 0700);
               chmod("{$realStorage}/projects/AppNonSticky/security/tls", 0700);
               file_put_contents("{$realStorage}/projects/AppNonSticky/security/tls/cert.pem", 'non-sticky');
               chmod("{$realStorage}/projects/AppNonSticky/security/tls/cert.pem", 0600);

               chmod("{$realStorage}/projects", 0775);
               $refusedAliasNonStickyProjects = $own->invoke($Server, "{$realStorage}/projects/AppNonSticky/security/tls") === false;
               $aliasNonStickyCertUID = $uidOf("{$realStorage}/projects/AppNonSticky/security/tls/cert.pem");

               mkdir("{$realStorage}/stickyKit/tls", 0700, true);
               chmod("{$realStorage}/stickyKit", 0700);
               chmod("{$realStorage}/stickyKit/tls", 0700);
               file_put_contents("{$realStorage}/stickyKit/tls/cert.pem", 'sticky-kit');
               chmod("{$realStorage}/stickyKit/tls/cert.pem", 0600);

               mkdir("{$realStorage}/projects/AppStickyOk/security/tls", 0700, true);
               chmod("{$realStorage}/projects/AppStickyOk", 0755);
               chmod("{$realStorage}/projects/AppStickyOk/security", 0700);
               chmod("{$realStorage}/projects/AppStickyOk/security/tls", 0700);
               file_put_contents("{$realStorage}/projects/AppStickyOk/security/tls/cert.pem", 'sticky-ok');
               chmod("{$realStorage}/projects/AppStickyOk/security/tls/cert.pem", 0600);

               chmod($realStorage, 01775);
               chmod("{$realStorage}/projects", 01775);
               $handedAliasStickyKit = $own->invoke($Server, "{$realStorage}/stickyKit/tls") === true;
               $handedAliasStickyProjects = $own->invoke($Server, "{$realStorage}/projects/AppStickyOk/security/tls") === true;

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'refusedRealKit' => $refusedRealKit,
                  'refusedRealStorage' => $refusedRealStorage,
                  'refusedRealProjects' => $refusedRealProjects,
                  'refusedRealScope' => $refusedRealScope,
                  'handedRealTls' => $handedRealTls,
                  'handedRealUnmountedTls' => $handedRealUnmountedTls,
                  'realStorageUID' => $uidOf($realStorage),
                  'projectsUID' => $uidOf("{$realStorage}/projects"),
                  'appAUID' => $uidOf("{$realStorage}/projects/AppA"),
                  'securityUID' => $uidOf("{$realStorage}/projects/AppA/security"),
                  'tlsUID' => $uidOf("{$realStorage}/projects/AppA/security/tls"),
                  'unmountedSecurityUID' => $uidOf("{$realStorage}/security"),
                  'unmountedTlsUID' => $uidOf("{$realStorage}/security/tls"),
                  'unmountedCertUID' => $uidOf("{$realStorage}/security/tls/cert.pem"),
                  'refusedAliasNonStickyProjects' => $refusedAliasNonStickyProjects,
                  'aliasNonStickyCertUID' => $aliasNonStickyCertUID,
                  'handedAliasStickyKit' => $handedAliasStickyKit,
                  'aliasStickyKitUID' => $uidOf("{$realStorage}/stickyKit"),
                  'aliasStickyKitTlsUID' => $uidOf("{$realStorage}/stickyKit/tls"),
                  'aliasStickyKitCertUID' => $uidOf("{$realStorage}/stickyKit/tls/cert.pem"),
                  'handedAliasStickyProjects' => $handedAliasStickyProjects,
                  'aliasStickyOkUID' => $uidOf("{$realStorage}/projects/AppStickyOk"),
                  'aliasStickyOkSecUID' => $uidOf("{$realStorage}/projects/AppStickyOk/security"),
                  'aliasStickyOkCertUID' => $uidOf("{$realStorage}/projects/AppStickyOk/security/tls/cert.pem"),
                  'refusedAliasCrossProject' => $refusedAliasCrossProject,
                  'aliasCrossProjectCertUID' => $aliasCrossProjectCertUID,
                  'refusedAliasEscapeOutside' => $refusedAliasEscapeOutside,
                  'aliasEscapeOutsideUID' => $aliasEscapeOutsideUID,
                  'aliasEscapeOutsideSecretUID' => $aliasEscapeOutsideSecretUID,
               ]);
            }
            finally {
               $restoreRoot($realKit);
               $purgeDir("{$realStorage}/projects");
               $purgeDir("{$realStorage}/security");
               $purgeDir("{$realStorage}/stickyKit");
               $purgeDir("{$realKit}/outside");
            }
            PHP;
            [$ownAliasData, $ownAliasRaw] = $spawn(
               "{$ownAliasKit}/storage",
               $ownAliasCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            $ownMissingRealKit = "{$base}/own-missing-real-kit";
            $ownMissingAliasKit = "{$base}/own-missing-alias-kit";
            mkdir($ownMissingRealKit, 0755, true);
            file_put_contents("{$ownMissingRealKit}/sentinel.txt", 'root-only');
            chmod("{$ownMissingRealKit}/sentinel.txt", 0600);
            symlink($ownMissingRealKit, $ownMissingAliasKit);
            $ownMissingCode = "define('BOOTGLY_TEST_MISSING_REAL_KIT', " . var_export($ownMissingRealKit, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $realKit = BOOTGLY_TEST_MISSING_REAL_KIT;
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               Context::reset();
               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65118, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               if (is_dir("{$realKit}/storage")) {
                  $purgeDir("{$realKit}/storage");
               }
               clearstatcache(true);
               $storageAbsentBefore = is_dir("{$realKit}/storage") === false
                  && realpath(rtrim(BOOTGLY_STORAGE_DIR, '/')) === false;
               $refusedMissingRealKit = $own->invoke($Server, $realKit) === false;

               echo json_encode([
                  'storageAbsentBefore' => $storageAbsentBefore,
                  'refusedMissingRealKit' => $refusedMissingRealKit,
                  'realKitUID' => $uidOf($realKit),
                  'sentinelUID' => $uidOf("{$realKit}/sentinel.txt"),
               ]);
            }
            finally {
               $restoreRoot($realKit);
            }
            PHP;
            [$ownMissingData, $ownMissingRaw] = $spawn(
               "{$ownMissingAliasKit}/storage",
               $ownMissingCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($ownNCData)
                  && ($ownNCData['handedUnmounted'] ?? false) === true
                  && ($ownNCData['storageUID'] ?? -1) === 0
                  && ($ownNCData['securityUID'] ?? -1) === ($ownNCData['runtimeUID'] ?? -2)
                  && ($ownNCData['tlsUID'] ?? -1) === ($ownNCData['runtimeUID'] ?? -2)
                  && ($ownNCData['certUID'] ?? -1) === ($ownNCData['runtimeUID'] ?? -2)
                  && is_array($ownAliasData)
                  && ($ownAliasData['refusedRealKit'] ?? false) === true
                  && ($ownAliasData['refusedRealStorage'] ?? false) === true
                  && ($ownAliasData['refusedRealProjects'] ?? false) === true
                  && ($ownAliasData['refusedRealScope'] ?? false) === true
                  && ($ownAliasData['handedRealTls'] ?? false) === true
                  && ($ownAliasData['handedRealUnmountedTls'] ?? false) === true
                  && ($ownAliasData['realStorageUID'] ?? -1) === 0
                  && ($ownAliasData['projectsUID'] ?? -1) === 0
                  && ($ownAliasData['appAUID'] ?? -1) === 0
                  && ($ownAliasData['securityUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['tlsUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['unmountedSecurityUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['unmountedTlsUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['unmountedCertUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['refusedAliasNonStickyProjects'] ?? false) === true
                  && ($ownAliasData['aliasNonStickyCertUID'] ?? -1) === 0
                  && ($ownAliasData['handedAliasStickyKit'] ?? false) === true
                  && ($ownAliasData['aliasStickyKitUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['aliasStickyKitTlsUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['aliasStickyKitCertUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['handedAliasStickyProjects'] ?? false) === true
                  && ($ownAliasData['aliasStickyOkUID'] ?? -1) === 0
                  && ($ownAliasData['aliasStickyOkSecUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['aliasStickyOkCertUID'] ?? -1) === ($ownAliasData['runtimeUID'] ?? -2)
                  && ($ownAliasData['refusedAliasCrossProject'] ?? false) === true
                  && ($ownAliasData['aliasCrossProjectCertUID'] ?? -1) === 0
                  && ($ownAliasData['refusedAliasEscapeOutside'] ?? false) === true
                  && ($ownAliasData['aliasEscapeOutsideUID'] ?? -1) === 0
                  && ($ownAliasData['aliasEscapeOutsideSecretUID'] ?? -1) === 0
                  && is_array($ownMissingData)
                  && ($ownMissingData['storageAbsentBefore'] ?? false) === true
                  && ($ownMissingData['refusedMissingRealKit'] ?? false) === true
                  && ($ownMissingData['realKitUID'] ?? -1) === 0
                  && ($ownMissingData['sentinelUID'] ?? -1) === 0,
               description: "HTTP_Server_CLI::own() normalizes non-canonical BOOTGLY_STORAGE_DIR for ancestor handoff, enforces realpath boundaries and sticky/non-sticky canonical caps even before storage/ exists on disk, and hands unmounted canonical Auto-TLS intermediate ancestors to runtime UID (nonCanon={$ownNCRaw}, alias={$ownAliasRaw}, missing={$ownMissingRaw})"
            );

            // Root-owned storage/projects symlinks (single-hop, direct-parent, and sub/../target)
            // are never followed: external targets are never promoted into storage-cap ancestor
            // handoff or DoSed, while kit-local storage/security/ still hands over and 01777
            // storage/ caps are still enforced
            $ownProjectsLinkKit = "{$base}/own-projects-link-kit";
            $ownProjectsLinkExternal = "{$base}/own-projects-link-external";
            mkdir("{$ownProjectsLinkKit}/storage", 0755, true);
            mkdir($ownProjectsLinkExternal, 0755, true);
            chmod($ownProjectsLinkKit, 0755);
            chmod($ownProjectsLinkExternal, 0755);
            $ownProjectsLinkCode = "define('BOOTGLY_TEST_PROJLNK_KIT', " . var_export($ownProjectsLinkKit, true) . ");\n"
               . "define('BOOTGLY_TEST_PROJLNK_EXT', " . var_export($ownProjectsLinkExternal, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $kit = BOOTGLY_TEST_PROJLNK_KIT;
            $kitStorage = "{$kit}/storage";
            $externalRoot = BOOTGLY_TEST_PROJLNK_EXT;
            $externalName = basename($externalRoot);
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               Context::reset();
               chmod($kit, 0755);
               chmod($kitStorage, 0755);
               chmod($externalRoot, 0755);

               mkdir("{$externalRoot}/certs/app/tls", 0700, true);
               chmod("{$externalRoot}/certs", 0700);
               chmod("{$externalRoot}/certs/app", 0700);
               chmod("{$externalRoot}/certs/app/tls", 0700);
               file_put_contents("{$externalRoot}/certs/app/tls/cert.pem", 'root-lnk-1');
               chmod("{$externalRoot}/certs/app/tls/cert.pem", 0600);

               mkdir("{$externalRoot}/certs/app/tls2", 0700, true);
               chmod("{$externalRoot}/certs/app/tls2", 0700);
               file_put_contents("{$externalRoot}/certs/app/tls2/cert.pem", 'root-lnk-2');
               chmod("{$externalRoot}/certs/app/tls2/cert.pem", 0600);

               mkdir("{$externalRoot}/certs/app2/tls", 0700, true);
               chmod("{$externalRoot}/certs/app2", 0700);
               chmod("{$externalRoot}/certs/app2/tls", 0700);
               file_put_contents("{$externalRoot}/certs/app2/tls/cert.pem", 'root-lnk-3');
               chmod("{$externalRoot}/certs/app2/tls/cert.pem", 0600);

               mkdir("{$kitStorage}/security/tls", 0700, true);
               chmod("{$kitStorage}/security", 0700);
               chmod("{$kitStorage}/security/tls", 0700);
               file_put_contents("{$kitStorage}/security/tls/cert.pem", 'local-sec');
               chmod("{$kitStorage}/security/tls/cert.pem", 0600);

               mkdir("{$kitStorage}/sec2/tls", 0700, true);
               chmod("{$kitStorage}/sec2", 0700);
               chmod("{$kitStorage}/sec2/tls", 0700);
               file_put_contents("{$kitStorage}/sec2/tls/cert.pem", 'local-sec2');
               chmod("{$kitStorage}/sec2/tls/cert.pem", 0600);

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65128, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               // 1) Root-owned single-hop symlink storage/projects -> $externalRoot
               symlink($externalRoot, "{$kitStorage}/projects");
               $singleHopResolved = realpath("{$kitStorage}/projects") === $externalRoot;
               $handedSingleHop = $own->invoke($Server, "{$externalRoot}/certs/app/tls") === true;
               $singleHopCertsUID = $uidOf("{$externalRoot}/certs");
               $singleHopAppUID = $uidOf("{$externalRoot}/certs/app");
               $singleHopTlsUID = $uidOf("{$externalRoot}/certs/app/tls");
               $singleHopCertUID = $uidOf("{$externalRoot}/certs/app/tls/cert.pem");

               // 2) Root-owned symlink storage/projects -> $externalRoot/certs/app must not DoS tls2
               unlink("{$kitStorage}/projects");
               symlink("{$externalRoot}/certs/app", "{$kitStorage}/projects");
               $handedDirectParent = $own->invoke($Server, "{$externalRoot}/certs/app/tls2") === true;
               $directParentAppUID = $uidOf("{$externalRoot}/certs/app");
               $directParentTls2UID = $uidOf("{$externalRoot}/certs/app/tls2");
               $directParentCert2UID = $uidOf("{$externalRoot}/certs/app/tls2/cert.pem");

               // 3) Root-owned `sub/../target` symlink hop at storage/projects
               unlink("{$kitStorage}/projects");
               symlink($externalRoot, "{$kitStorage}/sub");
               symlink("sub/../{$externalName}", "{$kitStorage}/projects");
               $subDotDotResolved = realpath("{$kitStorage}/projects") === $externalRoot;
               $handedSubDotDot = $own->invoke($Server, "{$externalRoot}/certs/app2/tls") === true;
               $subDotDotCertsUID = $uidOf("{$externalRoot}/certs");
               $subDotDotApp2UID = $uidOf("{$externalRoot}/certs/app2");
               $subDotDotTlsUID = $uidOf("{$externalRoot}/certs/app2/tls");
               $subDotDotCertUID = $uidOf("{$externalRoot}/certs/app2/tls/cert.pem");

               // 4) Kit-local storage/security/tls still hands over cleanly and 01777 storage/ still refuses
               $handedLocalSec = $own->invoke($Server, "{$kitStorage}/security/tls") === true;
               $localStorageUID = $uidOf($kitStorage);
               $localSecUID = $uidOf("{$kitStorage}/security");
               $localTlsUID = $uidOf("{$kitStorage}/security/tls");
               $localCertUID = $uidOf("{$kitStorage}/security/tls/cert.pem");

               chmod($kitStorage, 01777);
               $refusedLocal1777 = $own->invoke($Server, "{$kitStorage}/sec2/tls") === false;
               $localSec2UID = $uidOf("{$kitStorage}/sec2");
               $localSec2TlsUID = $uidOf("{$kitStorage}/sec2/tls");
               $localSec2CertUID = $uidOf("{$kitStorage}/sec2/tls/cert.pem");
               chmod($kitStorage, 0755);

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'singleHopResolved' => $singleHopResolved,
                  'handedSingleHop' => $handedSingleHop,
                  'singleHopCertsUID' => $singleHopCertsUID,
                  'singleHopAppUID' => $singleHopAppUID,
                  'singleHopTlsUID' => $singleHopTlsUID,
                  'singleHopCertUID' => $singleHopCertUID,
                  'handedDirectParent' => $handedDirectParent,
                  'directParentAppUID' => $directParentAppUID,
                  'directParentTls2UID' => $directParentTls2UID,
                  'directParentCert2UID' => $directParentCert2UID,
                  'subDotDotResolved' => $subDotDotResolved,
                  'handedSubDotDot' => $handedSubDotDot,
                  'subDotDotCertsUID' => $subDotDotCertsUID,
                  'subDotDotApp2UID' => $subDotDotApp2UID,
                  'subDotDotTlsUID' => $subDotDotTlsUID,
                  'subDotDotCertUID' => $subDotDotCertUID,
                  'handedLocalSec' => $handedLocalSec,
                  'localStorageUID' => $localStorageUID,
                  'localSecUID' => $localSecUID,
                  'localTlsUID' => $localTlsUID,
                  'localCertUID' => $localCertUID,
                  'refusedLocal1777' => $refusedLocal1777,
                  'localSec2UID' => $localSec2UID,
                  'localSec2TlsUID' => $localSec2TlsUID,
                  'localSec2CertUID' => $localSec2CertUID,
               ]);
            }
            finally {
               $restoreRoot($kit);
               $restoreRoot($externalRoot);
               @unlink("{$kitStorage}/projects");
               @unlink("{$kitStorage}/sub");
               $purgeDir("{$kitStorage}/security");
               $purgeDir("{$kitStorage}/sec2");
               $purgeDir("{$externalRoot}/certs");
            }
            PHP;
            [$ownProjectsLinkData, $ownProjectsLinkRaw] = $spawn(
               "{$ownProjectsLinkKit}/storage",
               $ownProjectsLinkCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($ownProjectsLinkData)
                  && ($ownProjectsLinkData['singleHopResolved'] ?? false) === true
                  && ($ownProjectsLinkData['handedSingleHop'] ?? false) === true
                  && ($ownProjectsLinkData['singleHopCertsUID'] ?? -1) === 0
                  && ($ownProjectsLinkData['singleHopAppUID'] ?? -1) === 0
                  && ($ownProjectsLinkData['singleHopTlsUID'] ?? -1) === ($ownProjectsLinkData['runtimeUID'] ?? -2)
                  && ($ownProjectsLinkData['singleHopCertUID'] ?? -1) === ($ownProjectsLinkData['runtimeUID'] ?? -2)
                  && ($ownProjectsLinkData['handedDirectParent'] ?? false) === true
                  && ($ownProjectsLinkData['directParentAppUID'] ?? -1) === 0
                  && ($ownProjectsLinkData['directParentTls2UID'] ?? -1) === ($ownProjectsLinkData['runtimeUID'] ?? -2)
                  && ($ownProjectsLinkData['directParentCert2UID'] ?? -1) === ($ownProjectsLinkData['runtimeUID'] ?? -2)
                  && ($ownProjectsLinkData['subDotDotResolved'] ?? false) === true
                  && ($ownProjectsLinkData['handedSubDotDot'] ?? false) === true
                  && ($ownProjectsLinkData['subDotDotCertsUID'] ?? -1) === 0
                  && ($ownProjectsLinkData['subDotDotApp2UID'] ?? -1) === 0
                  && ($ownProjectsLinkData['subDotDotTlsUID'] ?? -1) === ($ownProjectsLinkData['runtimeUID'] ?? -2)
                  && ($ownProjectsLinkData['subDotDotCertUID'] ?? -1) === ($ownProjectsLinkData['runtimeUID'] ?? -2)
                  && ($ownProjectsLinkData['handedLocalSec'] ?? false) === true
                  && ($ownProjectsLinkData['localStorageUID'] ?? -1) === 0
                  && ($ownProjectsLinkData['localSecUID'] ?? -1) === ($ownProjectsLinkData['runtimeUID'] ?? -2)
                  && ($ownProjectsLinkData['localTlsUID'] ?? -1) === ($ownProjectsLinkData['runtimeUID'] ?? -2)
                  && ($ownProjectsLinkData['localCertUID'] ?? -1) === ($ownProjectsLinkData['runtimeUID'] ?? -2)
                  && ($ownProjectsLinkData['refusedLocal1777'] ?? false) === true
                  && ($ownProjectsLinkData['localSec2UID'] ?? -1) === 0
                  && ($ownProjectsLinkData['localSec2TlsUID'] ?? -1) === 0
                  && ($ownProjectsLinkData['localSec2CertUID'] ?? -1) === 0,
               description: "HTTP_Server_CLI::own() never follows root-owned storage/projects symlinks (single-hop, direct-parent, or sub/../target), never promotes or DoSes external targets, and still enforces kit-local handover and 01777 storage/ caps ({$ownProjectsLinkRaw})"
            );

            // Untrusted runtime-owned storage/projects symlinks must never promote an external path
            // into storage-cap ancestor handoff or DoS handover of an external target
            $untrustedProjKit = "{$base}/own-untrusted-projlnk-kit";
            $untrustedProjStorage = "{$untrustedProjKit}/storage";
            $untrustedExternal = "{$base}/own-untrusted-external";
            mkdir($untrustedProjStorage, 0755, true);
            mkdir($untrustedExternal, 0755, true);
            chmod($untrustedProjKit, 0755);
            $untrustedProjCode = "define('BOOTGLY_TEST_UNTRUSTED_KIT', " . var_export($untrustedProjKit, true) . ");\n"
               . "define('BOOTGLY_TEST_UNTRUSTED_EXT', " . var_export($untrustedExternal, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $kit = BOOTGLY_TEST_UNTRUSTED_KIT;
            $storage = "{$kit}/storage";
            $externalRoot = BOOTGLY_TEST_UNTRUSTED_EXT;
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;
            $runtimeGID = is_array($userInfo) ? (int) $userInfo['gid'] : $runtimeUID;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               Context::reset();
               chmod($kit, 0755);
               chmod($externalRoot, 0755);

               mkdir("{$externalRoot}/certs/app/tls", 0700, true);
               chmod("{$externalRoot}/certs", 0700);
               chmod("{$externalRoot}/certs/app", 0700);
               chmod("{$externalRoot}/certs/app/tls", 0700);
               file_put_contents("{$externalRoot}/certs/app/tls/cert.pem", 'ext-1');
               chmod("{$externalRoot}/certs/app/tls/cert.pem", 0600);

               mkdir("{$externalRoot}/certs/app/tls2", 0700, true);
               chmod("{$externalRoot}/certs/app/tls2", 0700);
               file_put_contents("{$externalRoot}/certs/app/tls2/cert.pem", 'ext-2');
               chmod("{$externalRoot}/certs/app/tls2/cert.pem", 0600);

               mkdir("{$externalRoot}/certs/app3/tls", 0700, true);
               chmod("{$externalRoot}/certs/app3", 0700);
               chmod("{$externalRoot}/certs/app3/tls", 0700);
               file_put_contents("{$externalRoot}/certs/app3/tls/cert.pem", 'ext-3');
               chmod("{$externalRoot}/certs/app3/tls/cert.pem", 0600);

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65130, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               // 1) Runtime-owned storage/ + runtime-owned symlink storage/projects -> $externalRoot
               lchown($storage, $runtimeUID);
               lchgrp($storage, $runtimeGID);
               chmod($storage, 0755);
               symlink($externalRoot, "{$storage}/projects");
               lchown("{$storage}/projects", $runtimeUID);
               lchgrp("{$storage}/projects", $runtimeGID);

               $handedExternal = $own->invoke($Server, "{$externalRoot}/certs/app/tls") === true;
               $externalCertsUID = $uidOf("{$externalRoot}/certs");
               $externalAppUID = $uidOf("{$externalRoot}/certs/app");
               $externalTlsUID = $uidOf("{$externalRoot}/certs/app/tls");
               $externalCertUID = $uidOf("{$externalRoot}/certs/app/tls/cert.pem");

               // 2) Runtime-owned symlink storage/projects -> $externalRoot/certs/app must not DoS tls handover
               unlink("{$storage}/projects");
               symlink("{$externalRoot}/certs/app", "{$storage}/projects");
               lchown("{$storage}/projects", $runtimeUID);
               lchgrp("{$storage}/projects", $runtimeGID);

               $handedNoDos = $own->invoke($Server, "{$externalRoot}/certs/app/tls") === true;
               $handedNoDosFresh = $own->invoke($Server, "{$externalRoot}/certs/app/tls2") === true;
               $noDosAppUID = $uidOf("{$externalRoot}/certs/app");
               $noDosTls2UID = $uidOf("{$externalRoot}/certs/app/tls2");
               $noDosCert2UID = $uidOf("{$externalRoot}/certs/app/tls2/cert.pem");

               // 3) Root-owned sticky 01775 storage/ + runtime-owned symlink hop must also stay untrusted
               unlink("{$storage}/projects");
               lchown($storage, 0);
               lchgrp($storage, $runtimeGID);
               chmod($storage, 01775);
               symlink($externalRoot, "{$storage}/projects");
               lchown("{$storage}/projects", $runtimeUID);
               lchgrp("{$storage}/projects", $runtimeGID);

               $handedStickyHop = $own->invoke($Server, "{$externalRoot}/certs/app3/tls") === true;
               $stickyHopApp3UID = $uidOf("{$externalRoot}/certs/app3");
               $stickyHopTlsUID = $uidOf("{$externalRoot}/certs/app3/tls");
               $stickyHopCertUID = $uidOf("{$externalRoot}/certs/app3/tls/cert.pem");

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'handedExternal' => $handedExternal,
                  'externalCertsUID' => $externalCertsUID,
                  'externalAppUID' => $externalAppUID,
                  'externalTlsUID' => $externalTlsUID,
                  'externalCertUID' => $externalCertUID,
                  'handedNoDos' => $handedNoDos,
                  'handedNoDosFresh' => $handedNoDosFresh,
                  'noDosAppUID' => $noDosAppUID,
                  'noDosTls2UID' => $noDosTls2UID,
                  'noDosCert2UID' => $noDosCert2UID,
                  'handedStickyHop' => $handedStickyHop,
                  'stickyHopApp3UID' => $stickyHopApp3UID,
                  'stickyHopTlsUID' => $stickyHopTlsUID,
                  'stickyHopCertUID' => $stickyHopCertUID,
               ]);
            }
            finally {
               $restoreRoot($kit);
               $restoreRoot($externalRoot);
               @unlink("{$storage}/projects");
               $purgeDir("{$externalRoot}/certs");
            }
            PHP;
            [$untrustedProjData, $untrustedProjRaw] = $spawn(
               $untrustedProjStorage,
               $untrustedProjCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($untrustedProjData)
                  && ($untrustedProjData['handedExternal'] ?? false) === true
                  && ($untrustedProjData['externalCertsUID'] ?? -1) === 0
                  && ($untrustedProjData['externalAppUID'] ?? -1) === 0
                  && ($untrustedProjData['externalTlsUID'] ?? -1) === ($untrustedProjData['runtimeUID'] ?? -2)
                  && ($untrustedProjData['externalCertUID'] ?? -1) === ($untrustedProjData['runtimeUID'] ?? -2)
                  && ($untrustedProjData['handedNoDos'] ?? false) === true
                  && ($untrustedProjData['handedNoDosFresh'] ?? false) === true
                  && ($untrustedProjData['noDosAppUID'] ?? -1) === 0
                  && ($untrustedProjData['noDosTls2UID'] ?? -1) === ($untrustedProjData['runtimeUID'] ?? -2)
                  && ($untrustedProjData['noDosCert2UID'] ?? -1) === ($untrustedProjData['runtimeUID'] ?? -2)
                  && ($untrustedProjData['handedStickyHop'] ?? false) === true
                  && ($untrustedProjData['stickyHopApp3UID'] ?? -1) === 0
                  && ($untrustedProjData['stickyHopTlsUID'] ?? -1) === ($untrustedProjData['runtimeUID'] ?? -2)
                  && ($untrustedProjData['stickyHopCertUID'] ?? -1) === ($untrustedProjData['runtimeUID'] ?? -2),
               description: "HTTP_Server_CLI::own() ignores untrusted storage/projects symlinks (runtime-owned storage or runtime-owned link hop) without promoting external ancestors or DoSing external handover ({$untrustedProjRaw})"
            );

            // Degenerate storage/projects -> / must fall back to kit storage/projects so intermediate
            // ancestors under storage/ are handed over and unsafe 01777 storage/ caps are still enforced
            $rootLinkKit = "{$base}/own-root-projlnk-kit";
            $rootLinkStorage = "{$rootLinkKit}/storage";
            mkdir($rootLinkStorage, 0755, true);
            chmod($rootLinkKit, 0755);
            symlink('/', "{$rootLinkStorage}/projects");
            $rootLinkCode = "define('BOOTGLY_TEST_ROOTLNK_KIT', " . var_export($rootLinkKit, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $kit = BOOTGLY_TEST_ROOTLNK_KIT;
            $storage = "{$kit}/storage";
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               Context::reset();
               chmod($kit, 0755);
               chmod($storage, 0755);

               mkdir("{$storage}/security/tls", 0700, true);
               chmod("{$storage}/security", 0700);
               chmod("{$storage}/security/tls", 0700);
               file_put_contents("{$storage}/security/tls/cert.pem", 'root-link-1');
               chmod("{$storage}/security/tls/cert.pem", 0600);

               mkdir("{$storage}/sec2/tls", 0700, true);
               chmod("{$storage}/sec2", 0700);
               chmod("{$storage}/sec2/tls", 0700);
               file_put_contents("{$storage}/sec2/tls/cert.pem", 'root-link-2');
               chmod("{$storage}/sec2/tls/cert.pem", 0600);

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65131, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               $handedRootLink = $own->invoke($Server, "{$storage}/security/tls") === true;
               $storageUID = $uidOf($storage);
               $securityUID = $uidOf("{$storage}/security");
               $tlsUID = $uidOf("{$storage}/security/tls");
               $certUID = $uidOf("{$storage}/security/tls/cert.pem");

               chmod($storage, 01777);
               $refused1777 = $own->invoke($Server, "{$storage}/sec2/tls") === false;
               $sec2UID = $uidOf("{$storage}/sec2");
               $sec2TlsUID = $uidOf("{$storage}/sec2/tls");
               $sec2CertUID = $uidOf("{$storage}/sec2/tls/cert.pem");
               chmod($storage, 0755);

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'linkToRoot' => realpath("{$storage}/projects") === '/',
                  'handedRootLink' => $handedRootLink,
                  'storageUID' => $storageUID,
                  'securityUID' => $securityUID,
                  'tlsUID' => $tlsUID,
                  'certUID' => $certUID,
                  'refused1777' => $refused1777,
                  'sec2UID' => $sec2UID,
                  'sec2TlsUID' => $sec2TlsUID,
                  'sec2CertUID' => $sec2CertUID,
               ]);
            }
            finally {
               $restoreRoot($kit);
               $purgeDir("{$storage}/security");
               $purgeDir("{$storage}/sec2");
            }
            PHP;
            [$rootLinkData, $rootLinkRaw] = $spawn(
               $rootLinkStorage,
               $rootLinkCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($rootLinkData)
                  && ($rootLinkData['linkToRoot'] ?? false) === true
                  && ($rootLinkData['handedRootLink'] ?? false) === true
                  && ($rootLinkData['storageUID'] ?? -1) === 0
                  && ($rootLinkData['securityUID'] ?? -1) === ($rootLinkData['runtimeUID'] ?? -2)
                  && ($rootLinkData['tlsUID'] ?? -1) === ($rootLinkData['runtimeUID'] ?? -2)
                  && ($rootLinkData['certUID'] ?? -1) === ($rootLinkData['runtimeUID'] ?? -2)
                  && ($rootLinkData['refused1777'] ?? false) === true
                  && ($rootLinkData['sec2UID'] ?? -1) === 0
                  && ($rootLinkData['sec2TlsUID'] ?? -1) === 0
                  && ($rootLinkData['sec2CertUID'] ?? -1) === 0,
               description: "HTTP_Server_CLI::own() falls back safely when storage/projects symlinks to `/`: hands over intermediate storage/security/ and still refuses 01777 storage/ caps ({$rootLinkRaw})"
            );

            // Degenerate root-owned storage/projects -> $outer (ancestor of $realKit) and
            // storage/projects -> . ($realKit) must never widen $storage above BOOTGLY_STORAGE_DIR
            // or strand intermediate storage/security/ directories
            $degenOuter = "{$base}/own-degen-outer";
            $degenKit = "{$degenOuter}/kit";
            $degenStorage = "{$degenKit}/storage";
            mkdir($degenStorage, 0755, true);
            chmod($degenOuter, 0755);
            chmod($degenKit, 0755);
            $degenCode = "define('BOOTGLY_TEST_DEGEN_OUTER', " . var_export($degenOuter, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $outer = BOOTGLY_TEST_DEGEN_OUTER;
            $kit = "{$outer}/kit";
            $storage = "{$kit}/storage";
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               Context::reset();
               chmod($outer, 0755);
               chmod($kit, 0755);
               chmod($storage, 0755);

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65132, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               // 1) storage/projects -> $outer (strict ancestor of $realKit)
               symlink($outer, "{$storage}/projects");
               $linkToOuter = realpath("{$storage}/projects") === $outer;
               mkdir("{$storage}/security/tls", 0700, true);
               chmod("{$storage}/security", 0700);
               chmod("{$storage}/security/tls", 0700);
               file_put_contents("{$storage}/security/tls/cert.pem", 'outer-cert');
               chmod("{$storage}/security/tls/cert.pem", 0600);

               $handedOuter = $own->invoke($Server, "{$storage}/security/tls") === true;
               $outerUID = $uidOf($outer);
               $outerKitUID = $uidOf($kit);
               $outerStorageUID = $uidOf($storage);
               $outerSecurityUID = $uidOf("{$storage}/security");
               $outerTlsUID = $uidOf("{$storage}/security/tls");
               $outerCertUID = $uidOf("{$storage}/security/tls/cert.pem");

               // 2) storage/projects -> . ($realKit)
               unlink("{$storage}/projects");
               symlink('.', "{$storage}/projects");
               $linkToKit = realpath("{$storage}/projects") === $storage;
               mkdir("{$storage}/securityDot/tls", 0700, true);
               chmod("{$storage}/securityDot", 0700);
               chmod("{$storage}/securityDot/tls", 0700);
               file_put_contents("{$storage}/securityDot/tls/cert.pem", 'dot-cert');
               chmod("{$storage}/securityDot/tls/cert.pem", 0600);

               $handedDot = $own->invoke($Server, "{$storage}/securityDot/tls") === true;
               $dotKitUID = $uidOf($kit);
               $dotStorageUID = $uidOf($storage);
               $dotSecurityUID = $uidOf("{$storage}/securityDot");
               $dotTlsUID = $uidOf("{$storage}/securityDot/tls");
               $dotCertUID = $uidOf("{$storage}/securityDot/tls/cert.pem");

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'linkToOuter' => $linkToOuter,
                  'handedOuter' => $handedOuter,
                  'outerUID' => $outerUID,
                  'outerKitUID' => $outerKitUID,
                  'outerStorageUID' => $outerStorageUID,
                  'outerSecurityUID' => $outerSecurityUID,
                  'outerTlsUID' => $outerTlsUID,
                  'outerCertUID' => $outerCertUID,
                  'linkToKit' => $linkToKit,
                  'handedDot' => $handedDot,
                  'dotKitUID' => $dotKitUID,
                  'dotStorageUID' => $dotStorageUID,
                  'dotSecurityUID' => $dotSecurityUID,
                  'dotTlsUID' => $dotTlsUID,
                  'dotCertUID' => $dotCertUID,
               ]);
            }
            finally {
               $restoreRoot($outer);
               @unlink("{$storage}/projects");
               $purgeDir("{$storage}/security");
               $purgeDir("{$storage}/securityDot");
            }
            PHP;
            [$degenData, $degenRaw] = $spawn(
               $degenStorage,
               $degenCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($degenData)
                  && ($degenData['linkToOuter'] ?? false) === true
                  && ($degenData['handedOuter'] ?? false) === true
                  && ($degenData['outerUID'] ?? -1) === 0
                  && ($degenData['outerKitUID'] ?? -1) === 0
                  && ($degenData['outerStorageUID'] ?? -1) === 0
                  && ($degenData['outerSecurityUID'] ?? -1) === ($degenData['runtimeUID'] ?? -2)
                  && ($degenData['outerTlsUID'] ?? -1) === ($degenData['runtimeUID'] ?? -2)
                  && ($degenData['outerCertUID'] ?? -1) === ($degenData['runtimeUID'] ?? -2)
                  && ($degenData['linkToKit'] ?? false) === true
                  && ($degenData['handedDot'] ?? false) === true
                  && ($degenData['dotKitUID'] ?? -1) === 0
                  && ($degenData['dotStorageUID'] ?? -1) === 0
                  && ($degenData['dotSecurityUID'] ?? -1) === ($degenData['runtimeUID'] ?? -2)
                  && ($degenData['dotTlsUID'] ?? -1) === ($degenData['runtimeUID'] ?? -2)
                  && ($degenData['dotCertUID'] ?? -1) === ($degenData['runtimeUID'] ?? -2),
               description: "HTTP_Server_CLI::own() falls back safely when storage/projects symlinks to an ancestor of BOOTGLY_STORAGE_DIR or to `.`: keeps kit and storage root-owned while handing over security/ and tls/ ({$degenRaw})"
            );

            // Unauthenticated symlink ancestors in BOOTGLY_STORAGE_DIR (runtime-owned kit
            // dir, runtime-owned alias symlink, non-sticky writable root parent, dangling
            // symlink, or > 16 symlink hops) must never resolve `$realKit` to promote
            // external root-owned intermediate ancestors into storage-cap handoff
            $unauthKit = "{$base}/own-unauth-ancestor-kit";
            $unauthExternal = "{$base}/own-unauth-ancestor-external";
            mkdir($unauthKit, 0755, true);
            mkdir("{$unauthExternal}/storage", 0755, true);
            chmod($unauthKit, 0755);
            chmod($unauthExternal, 0755);
            symlink($unauthExternal, "{$unauthKit}/alias");
            $unauthCode = "define('BOOTGLY_TEST_UNAUTH_KIT', " . var_export($unauthKit, true) . ");\n"
               . "define('BOOTGLY_TEST_UNAUTH_EXT', " . var_export($unauthExternal, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $kit = BOOTGLY_TEST_UNAUTH_KIT;
            $external = BOOTGLY_TEST_UNAUTH_EXT;
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;
            $runtimeGID = is_array($userInfo) ? (int) $userInfo['gid'] : $runtimeUID;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            $modeOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? ((int) $stat['mode'] & 07777) : -1;
            };

            $seedTarget = static function (string $name) use ($external): void {
               $baseDir = "{$external}/storage/{$name}";
               $appDir = "{$baseDir}/app";
               $tlsDir = "{$appDir}/tls";
               mkdir($tlsDir, 0700, true);
               chmod($baseDir, 0700);
               chmod($appDir, 0700);
               chmod($tlsDir, 0700);
               file_put_contents("{$tlsDir}/cert.pem", "unauth-{$name}");
               chmod("{$tlsDir}/cert.pem", 0600);
            };

            $rootStatus = @lstat('/');
            $hostRootUID = is_array($rootStatus) ? (int) $rootStatus['uid'] : 0;
            $hostRootMapped = true;
            $hasDacOverride = false;
            if ($hostRootUID !== 0) {
               $uidMap = @file_get_contents('/proc/self/uid_map');
               if (is_string($uidMap)) {
                  $parsedMap = false;
                  $mapped = false;
                  foreach (explode("\n", $uidMap) as $line) {
                     if (preg_match('/^\s*(\d+)\s+\d+\s+(\d+)/', $line, $matches) !== 1) {
                        continue;
                     }
                     $parsedMap = true;
                     $insideStart = (int) $matches[1];
                     $rangeLength = (int) $matches[2];
                     if ($hostRootUID >= $insideStart && ($hostRootUID - $insideStart) < $rangeLength) {
                        $mapped = true;

                        break;
                     }
                  }
                  if ($parsedMap) {
                     $hostRootMapped = $mapped;
                  }
               }
               if ($hostRootMapped) {
                  $procStatus = @file_get_contents('/proc/self/status');
                  if (
                     is_string($procStatus)
                     && preg_match('/^CapEff:\s*([0-9a-fA-F]+)/m', $procStatus, $matches) === 1
                  ) {
                     $hasDacOverride = (((int) hexdec(substr($matches[1], -1))) & 0x2) !== 0;
                  }
               }
            }

            try {
               Context::reset();
               chmod($external, 0755);
               chmod("{$external}/storage", 0755);

               foreach (['certs', 'certs2', 'certs3', 'certs4a', 'certs4b', 'certs5a', 'certs5b'] as $targetName) {
                  $seedTarget($targetName);
               }

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65133, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');
               $canonicalize = new ReflectionMethod(HTTP_Server_CLI::class, 'canonicalize');

               // 1) Runtime-owned kit ancestor (0755) + runtime-owned symlink alias -> $external
               lchown($kit, $runtimeUID);
               lchgrp($kit, $runtimeGID);
               chmod($kit, 0755);
               lchown("{$kit}/alias", $runtimeUID);
               lchgrp("{$kit}/alias", $runtimeGID);

               $resolvedCase1 = realpath("{$kit}/alias/storage") === "{$external}/storage";
               $handedCase1 = $own->invoke($Server, "{$external}/storage/certs/app/tls") === true;
               $case1CertsUID = $uidOf("{$external}/storage/certs");
               $case1AppUID = $uidOf("{$external}/storage/certs/app");
               $case1TlsUID = $uidOf("{$external}/storage/certs/app/tls");
               $case1CertUID = $uidOf("{$external}/storage/certs/app/tls/cert.pem");

               // 2) Root-owned kit ancestor (0755) + runtime-owned symlink alias -> $external
               lchown($kit, 0);
               lchgrp($kit, 0);
               chmod($kit, 0755);
               lchown("{$kit}/alias", $runtimeUID);
               lchgrp("{$kit}/alias", $runtimeGID);

               $resolvedCase2 = realpath("{$kit}/alias/storage") === "{$external}/storage";
               $handedCase2 = $own->invoke($Server, "{$external}/storage/certs2/app/tls") === true;
               $case2CertsUID = $uidOf("{$external}/storage/certs2");
               $case2AppUID = $uidOf("{$external}/storage/certs2/app");
               $case2TlsUID = $uidOf("{$external}/storage/certs2/app/tls");
               $case2CertUID = $uidOf("{$external}/storage/certs2/app/tls/cert.pem");

               // 3) Runtime-owned kit ancestor (0755) + root-owned symlink alias -> $external
               //    Isolates parent-directory authentication from symlink ownership.
               lchown($kit, $runtimeUID);
               lchgrp($kit, $runtimeGID);
               chmod($kit, 0755);
               lchown("{$kit}/alias", 0);
               lchgrp("{$kit}/alias", 0);

               $case3KitUID = $uidOf($kit);
               $case3AliasUID = $uidOf("{$kit}/alias");
               $resolvedCase3 = realpath("{$kit}/alias/storage") === "{$external}/storage";
               $case3CanonNull = $canonicalize->invoke(
                  null,
                  "{$kit}/alias/storage",
                  $runtimeUID,
                  $hostRootUID,
                  $hostRootMapped,
                  $hasDacOverride
               ) === null;
               $handedCase3 = $own->invoke($Server, "{$external}/storage/certs3/app/tls") === true;
               $case3CertsUID = $uidOf("{$external}/storage/certs3");
               $case3AppUID = $uidOf("{$external}/storage/certs3/app");
               $case3TlsUID = $uidOf("{$external}/storage/certs3/app/tls");
               $case3CertUID = $uidOf("{$external}/storage/certs3/app/tls/cert.pem");

               // 4) Non-sticky writable root-owned parent (0775 and 0777) + root-owned symlink alias -> $external
               lchown($kit, 0);
               lchgrp($kit, 0);
               chmod($kit, 0775);

               $case4aKitMode = $modeOf($kit);
               $resolvedCase4a = realpath("{$kit}/alias/storage") === "{$external}/storage";
               $case4aCanonNull = $canonicalize->invoke(
                  null,
                  "{$kit}/alias/storage",
                  $runtimeUID,
                  $hostRootUID,
                  $hostRootMapped,
                  $hasDacOverride
               ) === null;
               $handedCase4a = $own->invoke($Server, "{$external}/storage/certs4a/app/tls") === true;
               $case4aCertsUID = $uidOf("{$external}/storage/certs4a");
               $case4aAppUID = $uidOf("{$external}/storage/certs4a/app");
               $case4aTlsUID = $uidOf("{$external}/storage/certs4a/app/tls");
               $case4aCertUID = $uidOf("{$external}/storage/certs4a/app/tls/cert.pem");

               chmod($kit, 0777);

               $case4bKitMode = $modeOf($kit);
               $resolvedCase4b = realpath("{$kit}/alias/storage") === "{$external}/storage";
               $case4bCanonNull = $canonicalize->invoke(
                  null,
                  "{$kit}/alias/storage",
                  $runtimeUID,
                  $hostRootUID,
                  $hostRootMapped,
                  $hasDacOverride
               ) === null;
               $handedCase4b = $own->invoke($Server, "{$external}/storage/certs4b/app/tls") === true;
               $case4bCertsUID = $uidOf("{$external}/storage/certs4b");
               $case4bAppUID = $uidOf("{$external}/storage/certs4b/app");
               $case4bTlsUID = $uidOf("{$external}/storage/certs4b/app/tls");
               $case4bCertUID = $uidOf("{$external}/storage/certs4b/app/tls/cert.pem");

               // 5) Dangling symlink and > 16 symlink hop chain in BOOTGLY_STORAGE_DIR
               chmod($kit, 0755);
               $trustedCanonControl = $canonicalize->invoke(
                  null,
                  "{$kit}/alias/storage",
                  $runtimeUID,
                  $hostRootUID,
                  $hostRootMapped,
                  $hasDacOverride
               ) === "{$external}/storage";

               // 5a) Dangling root-owned symlink alias -> /nonexistent-bootgly-target
               unlink("{$kit}/alias");
               symlink('/nonexistent-bootgly-target', "{$kit}/alias");

               $case5aDangling = is_link("{$kit}/alias") && realpath("{$kit}/alias/storage") === false;
               $case5aCanonNull = $canonicalize->invoke(
                  null,
                  "{$kit}/alias/storage",
                  $runtimeUID,
                  $hostRootUID,
                  $hostRootMapped,
                  $hasDacOverride
               ) === null;
               $handedCase5a = $own->invoke($Server, "{$external}/storage/certs5a/app/tls") === true;
               $case5aCertsUID = $uidOf("{$external}/storage/certs5a");
               $case5aAppUID = $uidOf("{$external}/storage/certs5a/app");
               $case5aTlsUID = $uidOf("{$external}/storage/certs5a/app/tls");
               $case5aCertUID = $uidOf("{$external}/storage/certs5a/app/tls/cert.pem");

               // 5b) > 16 symlink hop chain (h0 -> h1 -> ... -> h17 -> $external)
               mkdir("{$kit}/hops", 0755);
               chmod("{$kit}/hops", 0755);
               for ($i = 0; $i < 17; $i++) {
                  $nextHop = $i + 1;
                  symlink("{$kit}/hops/h{$nextHop}", "{$kit}/hops/h{$i}");
               }
               symlink($external, "{$kit}/hops/h17");
               unlink("{$kit}/alias");
               symlink("{$kit}/hops/h0", "{$kit}/alias");

               $resolvedCase5b = realpath("{$kit}/alias/storage") === "{$external}/storage";
               $case5bCanon16Ok = $canonicalize->invoke(
                  null,
                  "{$kit}/hops/h2/storage",
                  $runtimeUID,
                  $hostRootUID,
                  $hostRootMapped,
                  $hasDacOverride
               ) === "{$external}/storage";
               $case5bCanon17Null = $canonicalize->invoke(
                  null,
                  "{$kit}/hops/h1/storage",
                  $runtimeUID,
                  $hostRootUID,
                  $hostRootMapped,
                  $hasDacOverride
               ) === null;
               $case5bCanonChainNull = $canonicalize->invoke(
                  null,
                  "{$kit}/alias/storage",
                  $runtimeUID,
                  $hostRootUID,
                  $hostRootMapped,
                  $hasDacOverride
               ) === null;
               $handedCase5b = $own->invoke($Server, "{$external}/storage/certs5b/app/tls") === true;
               $case5bCertsUID = $uidOf("{$external}/storage/certs5b");
               $case5bAppUID = $uidOf("{$external}/storage/certs5b/app");
               $case5bTlsUID = $uidOf("{$external}/storage/certs5b/app/tls");
               $case5bCertUID = $uidOf("{$external}/storage/certs5b/app/tls/cert.pem");

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'resolvedCase1' => $resolvedCase1,
                  'handedCase1' => $handedCase1,
                  'case1CertsUID' => $case1CertsUID,
                  'case1AppUID' => $case1AppUID,
                  'case1TlsUID' => $case1TlsUID,
                  'case1CertUID' => $case1CertUID,
                  'resolvedCase2' => $resolvedCase2,
                  'handedCase2' => $handedCase2,
                  'case2CertsUID' => $case2CertsUID,
                  'case2AppUID' => $case2AppUID,
                  'case2TlsUID' => $case2TlsUID,
                  'case2CertUID' => $case2CertUID,
                  'case3KitUID' => $case3KitUID,
                  'case3AliasUID' => $case3AliasUID,
                  'resolvedCase3' => $resolvedCase3,
                  'case3CanonNull' => $case3CanonNull,
                  'handedCase3' => $handedCase3,
                  'case3CertsUID' => $case3CertsUID,
                  'case3AppUID' => $case3AppUID,
                  'case3TlsUID' => $case3TlsUID,
                  'case3CertUID' => $case3CertUID,
                  'case4aKitMode' => $case4aKitMode,
                  'resolvedCase4a' => $resolvedCase4a,
                  'case4aCanonNull' => $case4aCanonNull,
                  'handedCase4a' => $handedCase4a,
                  'case4aCertsUID' => $case4aCertsUID,
                  'case4aAppUID' => $case4aAppUID,
                  'case4aTlsUID' => $case4aTlsUID,
                  'case4aCertUID' => $case4aCertUID,
                  'case4bKitMode' => $case4bKitMode,
                  'resolvedCase4b' => $resolvedCase4b,
                  'case4bCanonNull' => $case4bCanonNull,
                  'handedCase4b' => $handedCase4b,
                  'case4bCertsUID' => $case4bCertsUID,
                  'case4bAppUID' => $case4bAppUID,
                  'case4bTlsUID' => $case4bTlsUID,
                  'case4bCertUID' => $case4bCertUID,
                  'trustedCanonControl' => $trustedCanonControl,
                  'case5aDangling' => $case5aDangling,
                  'case5aCanonNull' => $case5aCanonNull,
                  'handedCase5a' => $handedCase5a,
                  'case5aCertsUID' => $case5aCertsUID,
                  'case5aAppUID' => $case5aAppUID,
                  'case5aTlsUID' => $case5aTlsUID,
                  'case5aCertUID' => $case5aCertUID,
                  'resolvedCase5b' => $resolvedCase5b,
                  'case5bCanon16Ok' => $case5bCanon16Ok,
                  'case5bCanon17Null' => $case5bCanon17Null,
                  'case5bCanonChainNull' => $case5bCanonChainNull,
                  'handedCase5b' => $handedCase5b,
                  'case5bCertsUID' => $case5bCertsUID,
                  'case5bAppUID' => $case5bAppUID,
                  'case5bTlsUID' => $case5bTlsUID,
                  'case5bCertUID' => $case5bCertUID,
               ]);
            }
            finally {
               $restoreRoot($kit);
               $restoreRoot($external);
               $purgeDir($kit);
               $purgeDir($external);
            }
            PHP;
            [$unauthData, $unauthRaw] = $spawn(
               "{$unauthKit}/alias/storage",
               $unauthCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($unauthData)
                  && ($unauthData['resolvedCase1'] ?? false) === true
                  && ($unauthData['handedCase1'] ?? false) === true
                  && ($unauthData['case1CertsUID'] ?? -1) === 0
                  && ($unauthData['case1AppUID'] ?? -1) === 0
                  && ($unauthData['case1TlsUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case1CertUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['resolvedCase2'] ?? false) === true
                  && ($unauthData['handedCase2'] ?? false) === true
                  && ($unauthData['case2CertsUID'] ?? -1) === 0
                  && ($unauthData['case2AppUID'] ?? -1) === 0
                  && ($unauthData['case2TlsUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case2CertUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case3KitUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case3AliasUID'] ?? -1) === 0
                  && ($unauthData['resolvedCase3'] ?? false) === true
                  && ($unauthData['case3CanonNull'] ?? false) === true
                  && ($unauthData['handedCase3'] ?? false) === true
                  && ($unauthData['case3CertsUID'] ?? -1) === 0
                  && ($unauthData['case3AppUID'] ?? -1) === 0
                  && ($unauthData['case3TlsUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case3CertUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case4aKitMode'] ?? -1) === 0775
                  && ($unauthData['resolvedCase4a'] ?? false) === true
                  && ($unauthData['case4aCanonNull'] ?? false) === true
                  && ($unauthData['handedCase4a'] ?? false) === true
                  && ($unauthData['case4aCertsUID'] ?? -1) === 0
                  && ($unauthData['case4aAppUID'] ?? -1) === 0
                  && ($unauthData['case4aTlsUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case4aCertUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case4bKitMode'] ?? -1) === 0777
                  && ($unauthData['resolvedCase4b'] ?? false) === true
                  && ($unauthData['case4bCanonNull'] ?? false) === true
                  && ($unauthData['handedCase4b'] ?? false) === true
                  && ($unauthData['case4bCertsUID'] ?? -1) === 0
                  && ($unauthData['case4bAppUID'] ?? -1) === 0
                  && ($unauthData['case4bTlsUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case4bCertUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['trustedCanonControl'] ?? false) === true
                  && ($unauthData['case5aDangling'] ?? false) === true
                  && ($unauthData['case5aCanonNull'] ?? false) === true
                  && ($unauthData['handedCase5a'] ?? false) === true
                  && ($unauthData['case5aCertsUID'] ?? -1) === 0
                  && ($unauthData['case5aAppUID'] ?? -1) === 0
                  && ($unauthData['case5aTlsUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case5aCertUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['resolvedCase5b'] ?? false) === true
                  && ($unauthData['case5bCanon16Ok'] ?? false) === true
                  && ($unauthData['case5bCanon17Null'] ?? false) === true
                  && ($unauthData['case5bCanonChainNull'] ?? false) === true
                  && ($unauthData['handedCase5b'] ?? false) === true
                  && ($unauthData['case5bCertsUID'] ?? -1) === 0
                  && ($unauthData['case5bAppUID'] ?? -1) === 0
                  && ($unauthData['case5bTlsUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2)
                  && ($unauthData['case5bCertUID'] ?? -1) === ($unauthData['runtimeUID'] ?? -2),
               description: "HTTP_Server_CLI::own() refuses to follow unauthenticated symlink ancestors in BOOTGLY_STORAGE_DIR (runtime-owned parent with runtime or root symlink, runtime-owned symlink, non-sticky 0775/0777 root parent, dangling symlink, or > 16 hop chain) so external intermediate ancestors stay root-owned ({$unauthRaw})"
            );

            // Real runtime-owned (0755) directory under a root-owned symlink prefix in
            // BOOTGLY_STORAGE_DIR must still resolve `$realKit` so canonical project-root,
            // cross-project traversal, outside traversal, and storage/projects calls are refused
            $rtPrefixRoot = "{$base}/own-runtime-prefix";
            $rtPrefixReal = "{$rtPrefixRoot}/real";
            $rtPrefixAlias = "{$rtPrefixRoot}/alias";
            mkdir("{$rtPrefixReal}/app/storage", 0755, true);
            chmod($rtPrefixRoot, 0755);
            chmod($rtPrefixReal, 0755);
            chmod("{$rtPrefixReal}/app", 0755);
            chmod("{$rtPrefixReal}/app/storage", 0755);
            symlink($rtPrefixReal, $rtPrefixAlias);
            $rtPrefixCode = "define('BOOTGLY_TEST_RT_PREFIX_ROOT', " . var_export($rtPrefixRoot, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $root = BOOTGLY_TEST_RT_PREFIX_ROOT;
            $real = "{$root}/real";
            $alias = "{$root}/alias";
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;
            $runtimeGID = is_array($userInfo) ? (int) $userInfo['gid'] : $runtimeUID;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            try {
               Context::reset();
               chmod($root, 0755);
               chmod($real, 0755);

               mkdir("{$real}/app/storage/projects/AppA", 0700, true);
               mkdir("{$real}/app/storage/projects/AppB/security/tls", 0700, true);
               mkdir("{$real}/app/outside", 0700, true);

               // ! Built while the storage root is still root's: a root launch
               //   refuses one that another user already owns
               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65134, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               foreach ([
                  "{$real}/app",
                  "{$real}/app/storage",
                  "{$real}/app/storage/projects",
                  "{$real}/app/storage/projects/AppB",
                  "{$real}/app/storage/projects/AppB/security",
               ] as $rtDir) {
                  lchown($rtDir, $runtimeUID);
                  lchgrp($rtDir, $runtimeGID);
                  chmod($rtDir, 0755);
               }

               chmod("{$real}/app/storage/projects/AppA", 0700);
               file_put_contents("{$real}/app/storage/projects/AppA/data.txt", 'rt-prefix-app-a');
               chmod("{$real}/app/storage/projects/AppA/data.txt", 0600);

               chmod("{$real}/app/storage/projects/AppB/security/tls", 0700);
               file_put_contents("{$real}/app/storage/projects/AppB/security/tls/cert.pem", 'rt-prefix-app-b');
               chmod("{$real}/app/storage/projects/AppB/security/tls/cert.pem", 0600);

               chmod("{$real}/app/outside", 0700);
               file_put_contents("{$real}/app/outside/secret.txt", 'rt-prefix-outside');
               chmod("{$real}/app/outside/secret.txt", 0600);

               $resolvedStorage = realpath("{$alias}/app/storage") === "{$real}/app/storage";
               $outsideResolved = is_dir("{$real}/app/outside")
                  && realpath("{$real}/app/storage/projects/AppA/../../../outside") === "{$real}/app/outside";
               $aliasUID = $uidOf($alias);
               $appUID = $uidOf("{$real}/app");

               $refusedAppA = $own->invoke($Server, "{$real}/app/storage/projects/AppA") === false;
               $appAUID = $uidOf("{$real}/app/storage/projects/AppA");
               $dataUID = $uidOf("{$real}/app/storage/projects/AppA/data.txt");

               $refusedCross = $own->invoke($Server, "{$real}/app/storage/projects/AppA/../AppB/security/tls") === false;
               $appBTlsUID = $uidOf("{$real}/app/storage/projects/AppB/security/tls");
               $appBCertUID = $uidOf("{$real}/app/storage/projects/AppB/security/tls/cert.pem");

               $refusedOutside = $own->invoke($Server, "{$real}/app/storage/projects/AppA/../../../outside") === false;
               $outsideUID = $uidOf("{$real}/app/outside");
               $secretUID = $uidOf("{$real}/app/outside/secret.txt");

               lchown("{$real}/app/storage/projects", 0);
               lchgrp("{$real}/app/storage/projects", 0);
               chmod("{$real}/app/storage/projects", 0700);
               $refusedProjects = $own->invoke($Server, "{$real}/app/storage/projects") === false;
               $projectsUID = $uidOf("{$real}/app/storage/projects");
               $dataAfterProjectsUID = $uidOf("{$real}/app/storage/projects/AppA/data.txt");
               $certAfterProjectsUID = $uidOf("{$real}/app/storage/projects/AppB/security/tls/cert.pem");

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'resolvedStorage' => $resolvedStorage,
                  'outsideResolved' => $outsideResolved,
                  'aliasUID' => $aliasUID,
                  'appUID' => $appUID,
                  'refusedAppA' => $refusedAppA,
                  'appAUID' => $appAUID,
                  'dataUID' => $dataUID,
                  'refusedCross' => $refusedCross,
                  'appBTlsUID' => $appBTlsUID,
                  'appBCertUID' => $appBCertUID,
                  'refusedOutside' => $refusedOutside,
                  'outsideUID' => $outsideUID,
                  'secretUID' => $secretUID,
                  'refusedProjects' => $refusedProjects,
                  'projectsUID' => $projectsUID,
                  'dataAfterProjectsUID' => $dataAfterProjectsUID,
                  'certAfterProjectsUID' => $certAfterProjectsUID,
               ]);
            }
            finally {
               $restoreRoot($root);
               $purgeDir($root);
            }
            PHP;
            [$rtPrefixData, $rtPrefixRaw] = $spawn(
               "{$rtPrefixAlias}/app/storage",
               $rtPrefixCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($rtPrefixData)
                  && ($rtPrefixData['resolvedStorage'] ?? false) === true
                  && ($rtPrefixData['outsideResolved'] ?? false) === true
                  && ($rtPrefixData['aliasUID'] ?? -1) === 0
                  && ($rtPrefixData['appUID'] ?? -1) === ($rtPrefixData['runtimeUID'] ?? -2)
                  && ($rtPrefixData['refusedAppA'] ?? false) === true
                  && ($rtPrefixData['appAUID'] ?? -1) === 0
                  && ($rtPrefixData['dataUID'] ?? -1) === 0
                  && ($rtPrefixData['refusedCross'] ?? false) === true
                  && ($rtPrefixData['appBTlsUID'] ?? -1) === 0
                  && ($rtPrefixData['appBCertUID'] ?? -1) === 0
                  && ($rtPrefixData['refusedOutside'] ?? false) === true
                  && ($rtPrefixData['outsideUID'] ?? -1) === 0
                  && ($rtPrefixData['secretUID'] ?? -1) === 0
                  && ($rtPrefixData['refusedProjects'] ?? false) === true
                  && ($rtPrefixData['projectsUID'] ?? -1) === 0
                  && ($rtPrefixData['dataAfterProjectsUID'] ?? -1) === 0
                  && ($rtPrefixData['certAfterProjectsUID'] ?? -1) === 0,
               description: "HTTP_Server_CLI::own() canonicalizes BOOTGLY_STORAGE_DIR across a real runtime-owned 0755 directory under a root-owned symlink prefix so canonical project-root, cross-project, outside-traversal, and storage/projects calls are refused ({$rtPrefixRaw})"
            );

            // Root-owned sticky (01777) non-/tmp ancestor behind a root-owned symlink prefix
            // in BOOTGLY_STORAGE_DIR must still resolve `$realKit` so canonical project
            // boundaries and storage-cap checks hold while legitimate intermediate dirs hand over
            $stickyPrefixRoot = "{$base}/own-sticky-prefix";
            $stickyPrefixReal = "{$stickyPrefixRoot}/real";
            $stickyPrefixAlias = "{$stickyPrefixRoot}/alias";
            mkdir("{$stickyPrefixReal}/sticky/kit/storage", 0755, true);
            chmod($stickyPrefixRoot, 0755);
            chmod($stickyPrefixReal, 0755);
            chmod("{$stickyPrefixReal}/sticky", 0755);
            chmod("{$stickyPrefixReal}/sticky/kit", 0755);
            chmod("{$stickyPrefixReal}/sticky/kit/storage", 0755);
            symlink($stickyPrefixReal, $stickyPrefixAlias);
            $stickyPrefixCode = "define('BOOTGLY_TEST_STICKY_PREFIX_ROOT', " . var_export($stickyPrefixRoot, true) . ");\n"
               . <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $root = BOOTGLY_TEST_STICKY_PREFIX_ROOT;
            $real = "{$root}/real";
            $alias = "{$root}/alias";
            $kitStorage = "{$real}/sticky/kit/storage";
            $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
            $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

            $restoreRoot = static function (string $path) use (&$restoreRoot): void {
               if (is_link($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  return;
               }
               if (is_dir($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $restoreRoot("{$path}/{$entry}");
                  }
                  return;
               }
               if (file_exists($path)) {
                  @lchown($path, 0);
                  @lchgrp($path, 0);
               }
            };

            $purgeDir = static function (string $path) use (&$purgeDir): void {
               if (is_link($path)) {
                  @unlink($path);
                  return;
               }
               if (is_dir($path)) {
                  @chmod($path, 0755);
                  foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                     $purgeDir("{$path}/{$entry}");
                  }
                  @rmdir($path);
                  return;
               }
               @unlink($path);
            };

            $uidOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? (int) $stat['uid'] : -1;
            };

            $modeOf = static function (string $path): int {
               clearstatcache(true, $path);
               $stat = @lstat($path);

               return is_array($stat) ? ((int) $stat['mode'] & 07777) : -1;
            };

            try {
               Context::reset();
               chmod($root, 0755);
               chmod($real, 0755);
               lchown("{$real}/sticky", 0);
               lchgrp("{$real}/sticky", 0);
               chmod("{$real}/sticky", 01777);
               chmod("{$real}/sticky/kit", 0755);
               chmod($kitStorage, 0755);

               mkdir("{$kitStorage}/projects/AppA", 0700, true);
               mkdir("{$kitStorage}/projects/AppB/security/tls", 0700, true);
               mkdir("{$kitStorage}/legit/tls", 0700, true);
               mkdir("{$kitStorage}/security/tls", 0700, true);

               chmod("{$kitStorage}/projects", 0755);
               chmod("{$kitStorage}/projects/AppA", 0700);
               file_put_contents("{$kitStorage}/projects/AppA/data.txt", 'sticky-app-a');
               chmod("{$kitStorage}/projects/AppA/data.txt", 0600);

               chmod("{$kitStorage}/projects/AppB", 0755);
               chmod("{$kitStorage}/projects/AppB/security", 0755);
               chmod("{$kitStorage}/projects/AppB/security/tls", 0700);
               file_put_contents("{$kitStorage}/projects/AppB/security/tls/cert.pem", 'sticky-app-b');
               chmod("{$kitStorage}/projects/AppB/security/tls/cert.pem", 0600);

               chmod("{$kitStorage}/legit", 0700);
               chmod("{$kitStorage}/legit/tls", 0700);
               file_put_contents("{$kitStorage}/legit/tls/cert.pem", 'sticky-legit');
               chmod("{$kitStorage}/legit/tls/cert.pem", 0600);

               chmod("{$kitStorage}/security", 0700);
               chmod("{$kitStorage}/security/tls", 0700);
               file_put_contents("{$kitStorage}/security/tls/cert.pem", 'sticky-cap');
               chmod("{$kitStorage}/security/tls/cert.pem", 0600);

               $resolvedStorage = realpath("{$alias}/sticky/kit/storage") === $kitStorage;
               $stickyUID = $uidOf("{$real}/sticky");
               $stickyMode = $modeOf("{$real}/sticky");

               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65135, workers: 1, user: $runtimeUser));
               $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               $refusedAppA = $own->invoke($Server, "{$kitStorage}/projects/AppA") === false;
               $appAUID = $uidOf("{$kitStorage}/projects/AppA");
               $dataUID = $uidOf("{$kitStorage}/projects/AppA/data.txt");

               $refusedCross = $own->invoke($Server, "{$kitStorage}/projects/AppA/../AppB/security/tls") === false;
               $appBTlsUID = $uidOf("{$kitStorage}/projects/AppB/security/tls");
               $appBCertUID = $uidOf("{$kitStorage}/projects/AppB/security/tls/cert.pem");

               $handedLegit = $own->invoke($Server, "{$kitStorage}/legit/tls") === true;
               $storageUID = $uidOf($kitStorage);
               $legitUID = $uidOf("{$kitStorage}/legit");
               $legitTlsUID = $uidOf("{$kitStorage}/legit/tls");
               $legitCertUID = $uidOf("{$kitStorage}/legit/tls/cert.pem");

               chmod($kitStorage, 01777);
               $storage1777Mode = $modeOf($kitStorage);
               $refusedCap1777 = $own->invoke($Server, "{$kitStorage}/security/tls") === false;
               $secUID = $uidOf("{$kitStorage}/security");
               $secTlsUID = $uidOf("{$kitStorage}/security/tls");
               $secCertUID = $uidOf("{$kitStorage}/security/tls/cert.pem");

               echo json_encode([
                  'runtimeUID' => $runtimeUID,
                  'resolvedStorage' => $resolvedStorage,
                  'stickyUID' => $stickyUID,
                  'stickyMode' => $stickyMode,
                  'refusedAppA' => $refusedAppA,
                  'appAUID' => $appAUID,
                  'dataUID' => $dataUID,
                  'refusedCross' => $refusedCross,
                  'appBTlsUID' => $appBTlsUID,
                  'appBCertUID' => $appBCertUID,
                  'handedLegit' => $handedLegit,
                  'storageUID' => $storageUID,
                  'legitUID' => $legitUID,
                  'legitTlsUID' => $legitTlsUID,
                  'legitCertUID' => $legitCertUID,
                  'storage1777Mode' => $storage1777Mode,
                  'refusedCap1777' => $refusedCap1777,
                  'secUID' => $secUID,
                  'secTlsUID' => $secTlsUID,
                  'secCertUID' => $secCertUID,
               ]);
            }
            finally {
               $restoreRoot($root);
               $purgeDir($root);
            }
            PHP;
            [$stickyPrefixData, $stickyPrefixRaw] = $spawn(
               "{$stickyPrefixAlias}/sticky/kit/storage",
               $stickyPrefixCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($stickyPrefixData)
                  && ($stickyPrefixData['resolvedStorage'] ?? false) === true
                  && ($stickyPrefixData['stickyUID'] ?? -1) === 0
                  && ($stickyPrefixData['stickyMode'] ?? -1) === 01777
                  && ($stickyPrefixData['refusedAppA'] ?? false) === true
                  && ($stickyPrefixData['appAUID'] ?? -1) === 0
                  && ($stickyPrefixData['dataUID'] ?? -1) === 0
                  && ($stickyPrefixData['refusedCross'] ?? false) === true
                  && ($stickyPrefixData['appBTlsUID'] ?? -1) === 0
                  && ($stickyPrefixData['appBCertUID'] ?? -1) === 0
                  && ($stickyPrefixData['handedLegit'] ?? false) === true
                  && ($stickyPrefixData['storageUID'] ?? -1) === 0
                  && ($stickyPrefixData['legitUID'] ?? -1) === ($stickyPrefixData['runtimeUID'] ?? -2)
                  && ($stickyPrefixData['legitTlsUID'] ?? -1) === ($stickyPrefixData['runtimeUID'] ?? -2)
                  && ($stickyPrefixData['legitCertUID'] ?? -1) === ($stickyPrefixData['runtimeUID'] ?? -2)
                  && ($stickyPrefixData['storage1777Mode'] ?? -1) === 01777
                  && ($stickyPrefixData['refusedCap1777'] ?? false) === true
                  && ($stickyPrefixData['secUID'] ?? -1) === 0
                  && ($stickyPrefixData['secTlsUID'] ?? -1) === 0
                  && ($stickyPrefixData['secCertUID'] ?? -1) === 0,
               description: "HTTP_Server_CLI::own() canonicalizes BOOTGLY_STORAGE_DIR through a root-owned sticky 01777 non-/tmp ancestor behind a root-owned symlink prefix: enforces project/traversal boundaries, hands over legitimate intermediate dirs, and still rejects 01777 storage caps ({$stickyPrefixRaw})"
            );

            // @ 6c. Live TOCTOU race immunity: concurrent runtime-user rename/symlink
            //   swaps inside a runtime-owned parent (`direct/`) cannot divert inode-pinned
            //   HTTP_Server_CLI::own() onto an external root-owned CANARY, and CWD is preserved
            if (function_exists('pcntl_fork')) {
               $raceKit = "{$base}/own-race-kit";
               $raceStorage = "{$raceKit}/storage";
               mkdir($raceStorage, 0755, true);
               chmod($raceKit, 0755);
               $raceCode = "define('BOOTGLY_TEST_RACE_KIT', " . var_export($raceKit, true) . ");\n"
                  . <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

               Display::show(Display::NONE);
               $kit = BOOTGLY_TEST_RACE_KIT;
               $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
               $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;
               $runtimeGID = is_array($userInfo) ? (int) $userInfo['gid'] : $runtimeUID;

               $restoreRoot = static function (string $path) use (&$restoreRoot): void {
                  if (is_link($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                     return;
                  }
                  if (is_dir($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $restoreRoot("{$path}/{$entry}");
                     }
                     return;
                  }
                  if (file_exists($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                  }
               };

               $purgeDir = static function (string $path) use (&$purgeDir): void {
                  if (is_link($path)) {
                     @unlink($path);
                     return;
                  }
                  if (is_dir($path)) {
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $purgeDir("{$path}/{$entry}");
                     }
                     @rmdir($path);
                     return;
                  }
                  @unlink($path);
               };

               $uidOf = static function (string $path): int {
                  clearstatcache(true, $path);
                  $stat = @lstat($path);

                  return is_array($stat) ? (int) $stat['uid'] : -1;
               };

               $canary = "{$kit}/CANARY";
               $direct = "{$storage}/projects/AppA/direct";
               $tls = "{$direct}/tls";
               $stash = "{$direct}/tls.stash";
               $stopFlag = "{$kit}/stop.flag";
               $childPid = -1;
               $report = null;

               $matchNames = [];
               for ($i = 0; $i < 40; $i++) {
                  $matchNames[] = sprintf('f%02d.pem', $i);
               }

               try {
                  Context::reset();
                  mkdir($canary, 0700, true);
                  chmod($canary, 0700);
                  file_put_contents("{$canary}/shadow", 'root-secret');
                  file_put_contents("{$canary}/sudoers", 'root-policy');
                  chmod("{$canary}/shadow", 0600);
                  chmod("{$canary}/sudoers", 0600);
                  foreach ($matchNames as $name) {
                     file_put_contents("{$canary}/{$name}", "canary-{$name}");
                     chmod("{$canary}/{$name}", 0600);
                  }

                  mkdir($tls, 0700, true);
                  chmod("{$storage}/projects", 0755);
                  chmod("{$storage}/projects/AppA", 0755);
                  chmod($direct, 0755);
                  chmod($tls, 0700);
                  file_put_contents("{$tls}/shadow", 'race-shadow');
                  file_put_contents("{$tls}/sudoers", 'race-sudoers');
                  chmod("{$tls}/shadow", 0600);
                  chmod("{$tls}/sudoers", 0600);
                  foreach ($matchNames as $name) {
                     file_put_contents("{$tls}/{$name}", "tls-{$name}");
                     chmod("{$tls}/{$name}", 0600);
                  }
                  $tlsStat = @lstat($tls);
                  $tlsIno = is_array($tlsStat) ? (int) $tlsStat['ino'] : -1;

                  lchown($direct, $runtimeUID);
                  lchgrp($direct, $runtimeGID);

                  $Server = new HTTP_Server_CLI(Modes::Test);
                  $Server->configure(new Configs(host: '127.0.0.1', port: 65121, workers: 1, user: $runtimeUser));
                  $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');
                  $descend = new ReflectionMethod(HTTP_Server_CLI::class, 'descend');

                  $ready = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  $report = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  $childPid = pcntl_fork();
                  if ($childPid === 0) {
                     fclose($ready[0]);
                     fclose($report[0]);
                     posix_setgid($runtimeGID);
                     posix_setuid($runtimeUID);
                     fwrite($ready[1], 'R');
                     fclose($ready[1]);
                     $swaps = 0;
                     $hardStop = microtime(true) + 5.0;
                     while (microtime(true) < $hardStop) {
                        clearstatcache(true, $stopFlag);
                        if (is_file($stopFlag)) {
                           break;
                        }
                        if (@rename($tls, $stash) && @symlink($canary, $tls)) {
                           $swaps++;
                        }
                        usleep(50);
                        @unlink($tls);
                        @rename($stash, $tls);
                        usleep(250);
                     }
                     fwrite($report[1], (string) $swaps);
                     fclose($report[1]);
                     exit(0);
                  }

                  fclose($ready[1]);
                  fclose($report[1]);
                  fread($ready[0], 1);
                  fclose($ready[0]);

                  chdir($kit);
                  $cwdBefore = getcwd();
                  $cwdPreserved = true;
                  $calls = 0;
                  $succeeded = 0;
                  $deadline = microtime(true) + 0.25;
                  while (microtime(true) < $deadline) {
                     clearstatcache(true);
                     $st = @lstat($tls);
                     if (
                        is_array($st)
                        && ((int) $st['mode'] & 0170000) === 0040000
                        && (int) $st['ino'] === $tlsIno
                        && (int) $st['uid'] !== 0
                     ) {
                        if (@chdir($tls)) {
                           clearstatcache(true);
                           $pin = @lstat('.');
                           if (is_array($pin) && (int) $pin['ino'] === $tlsIno) {
                              @lchown('.', 0);
                              @lchown('shadow', 0);
                              @lchown('sudoers', 0);
                              foreach ($matchNames as $name) {
                                 @lchown($name, 0);
                              }
                           }
                           @chdir($cwdBefore);
                        }
                     }
                     if ($own->invoke($Server, $tls) === true) {
                        $succeeded++;
                     }
                     $calls++;
                     if (getcwd() !== $cwdBefore) {
                        $cwdPreserved = false;
                     }
                  }

                  touch($stopFlag);
                  $waitStatus = 0;
                  $reaped = 0;
                  for ($w = 0; $w < 100; $w++) {
                     $reaped = pcntl_waitpid($childPid, $waitStatus, WNOHANG);
                     if ($reaped === $childPid) {
                        break;
                     }
                     usleep(5000);
                  }
                  if ($reaped !== $childPid) {
                     @posix_kill($childPid, SIGKILL);
                     pcntl_waitpid($childPid, $waitStatus);
                  }
                  $childPid = -1;

                  $swaps = (int) trim((string) stream_get_contents($report[0]));
                  fclose($report[0]);
                  $report = null;

                  $canaryEscalated = 0;
                  foreach (array_merge(['shadow', 'sudoers'], $matchNames) as $name) {
                     if ($uidOf("{$canary}/{$name}") !== 0) {
                        $canaryEscalated++;
                     }
                  }

                  // Also verify CWD preservation on quiet refusal after race stops
                  $refusalOk = $own->invoke($Server, $storage) === false;
                  if (getcwd() !== $cwdBefore) {
                     $cwdPreserved = false;
                  }

                  // Post-descend() refusal CWD test: descend() succeeds into root-owned
                  // target dir, walk() hits inner symlink and fails, finally restores CWD
                  $innerTarget = "{$storage}/projects/AppA/innerRefusal";
                  mkdir("{$innerTarget}/inner", 0700, true);
                  chmod($innerTarget, 0700);
                  chmod("{$innerTarget}/inner", 0700);
                  symlink($canary, "{$innerTarget}/inner/link");

                  chdir($kit);
                  $origCwd = getcwd();
                  $postDescendRefused = $own->invoke($Server, $innerTarget) === false;
                  $postDescendCwdOk = getcwd() === $origCwd;
                  $postDescendTargetUID = $uidOf($innerTarget);
                  $postDescendInnerUID = $uidOf("{$innerTarget}/inner");

                  // Deterministic descend() check: symlinked segment returns false,
                  // real directory pins CWD, and CWD restoration holds
                  $symSeg = "{$storage}/projects/AppA/symSeg";
                  mkdir("{$canary}/sub", 0700, true);
                  symlink($canary, $symSeg);
                  chdir($kit);
                  $descendOrigCwd = getcwd();
                  $descendRefusedSymSeg = $descend->invoke($Server, "{$symSeg}/sub") === false;
                  $descendRefusedSymLeaf = $descend->invoke($Server, $symSeg) === false;
                  $descendOkReal = $descend->invoke($Server, $innerTarget) === true
                     && getcwd() === $innerTarget;
                  chdir($descendOrigCwd);
                  $descendCwdRestored = getcwd() === $descendOrigCwd;
                  $ownRefusedSymSeg = $own->invoke($Server, "{$symSeg}/sub") === false;
                  $ownSymSegCwdOk = getcwd() === $descendOrigCwd;

                  echo json_encode([
                     'calls' => $calls,
                     'succeeded' => $succeeded,
                     'swaps' => $swaps,
                     'canaryUID' => $uidOf($canary),
                     'shadowUID' => $uidOf("{$canary}/shadow"),
                     'sudoersUID' => $uidOf("{$canary}/sudoers"),
                     'canaryEscalated' => $canaryEscalated,
                     'cwdPreserved' => $cwdPreserved,
                     'refusalOk' => $refusalOk,
                     'postDescendRefused' => $postDescendRefused,
                     'postDescendCwdOk' => $postDescendCwdOk,
                     'postDescendTargetUID' => $postDescendTargetUID,
                     'postDescendInnerUID' => $postDescendInnerUID,
                     'descendRefusedSymSeg' => $descendRefusedSymSeg,
                     'descendRefusedSymLeaf' => $descendRefusedSymLeaf,
                     'descendOkReal' => $descendOkReal,
                     'descendCwdRestored' => $descendCwdRestored,
                     'ownRefusedSymSeg' => $ownRefusedSymSeg,
                     'ownSymSegCwdOk' => $ownSymSegCwdOk,
                  ]);
               }
               finally {
                  if (is_array($report) && is_resource($report[0] ?? null)) {
                     @fclose($report[0]);
                  }
                  if ($childPid > 0) {
                     @touch($stopFlag);
                     @posix_kill($childPid, SIGKILL);
                     $ws = 0;
                     @pcntl_waitpid($childPid, $ws);
                  }
                  $restoreRoot($kit);
                  $purgeDir($canary);
                  $purgeDir("{$storage}/projects");
                  @unlink($stopFlag);
               }
               PHP;
               [$raceData, $raceRaw] = $spawn(
                  $raceStorage,
                  $raceCode,
                  asRoot: $ownAsRoot,
                  unshareFlags: $ownRootFlags
               );

               yield assert(
                  assertion: is_array($raceData)
                     && ($raceData['calls'] ?? 0) > 0
                     && ($raceData['succeeded'] ?? 0) > 0
                     && ($raceData['swaps'] ?? 0) > 0
                     && ($raceData['canaryUID'] ?? -1) === 0
                     && ($raceData['shadowUID'] ?? -1) === 0
                     && ($raceData['sudoersUID'] ?? -1) === 0
                     && ($raceData['canaryEscalated'] ?? -1) === 0
                     && ($raceData['cwdPreserved'] ?? false) === true
                     && ($raceData['refusalOk'] ?? false) === true
                     && ($raceData['postDescendRefused'] ?? false) === true
                     && ($raceData['postDescendCwdOk'] ?? false) === true
                     && ($raceData['postDescendTargetUID'] ?? -1) === 0
                     && ($raceData['postDescendInnerUID'] ?? -1) === 0
                     && ($raceData['descendRefusedSymSeg'] ?? false) === true
                     && ($raceData['descendRefusedSymLeaf'] ?? false) === true
                     && ($raceData['descendOkReal'] ?? false) === true
                     && ($raceData['descendCwdRestored'] ?? false) === true
                     && ($raceData['ownRefusedSymSeg'] ?? false) === true
                     && ($raceData['ownSymSegCwdOk'] ?? false) === true,
                  description: "inode-pinned HTTP_Server_CLI::own() resists concurrent rename/symlink swaps across 40 matching files with zero CANARY escalation, restores CWD on post-descend() walk() refusal, and rejects symlinked segments in descend() ({$raceRaw})"
               );
            }

            // @ 6d. Relative and non-leading `..` BOOTGLY_STORAGE_DIR parity in
            //   HTTP_Server_CLI::own() (`./`, `.`, `storage/`, `../storage/`, `./../storage/`,
            //   `link/../storage/`, absolute `$root/link/../storage/`, plus cross-component chdir() drift)
            $relCases = [
               'dotSlash' => [
                  'literal' => './',
                  'cwdSub' => 'storage',
                  'refusals' => ['./projects', './projects/AppA', './', '.', './projects/../../outside'],
                  'target' => './projects/AppA/security/tls',
                  'expectHanded' => true,
               ],
               'dot' => [
                  'literal' => '.',
                  'cwdSub' => 'storage',
                  'refusals' => ['./projects', './projects/AppA', './', '.', './projects/../../outside'],
                  'target' => './projects/AppA/security/tls',
                  'expectHanded' => true,
               ],
               'relStorage' => [
                  'literal' => 'storage/',
                  'cwdSub' => '',
                  'refusals' => ['storage/projects', 'storage/projects/AppA', 'storage/', 'storage/projects/AppA/../../../outside'],
                  'target' => 'storage/projects/AppA/security/tls',
                  'expectHanded' => true,
               ],
               'parentStorage' => [
                  'literal' => '../storage/',
                  'cwdSub' => 'sub',
                  'refusals' => ['../storage/projects', '../storage/projects/AppA', '../storage/', '../storage/projects/../../outside'],
                  'target' => '../storage/projects/AppA/security/tls',
                  'expectHanded' => true,
               ],
               'dotParentStorage' => [
                  'literal' => './../storage/',
                  'cwdSub' => 'sub',
                  'refusals' => ['../storage/projects', '../storage/projects/AppA', './../storage/projects', './../storage/projects/AppA', '../storage/projects/../../outside'],
                  'target' => '../storage/projects/AppA/security/tls',
                  'expectHanded' => true,
               ],
               'dotParentTarget' => [
                  'literal' => '../storage/',
                  'cwdSub' => 'sub',
                  'refusals' => ['./../storage/projects', './../storage/projects/AppA', './../storage/', './../storage/projects/../../outside'],
                  'target' => './../storage/projects/AppA/security/tls',
                  'expectHanded' => true,
               ],
               'dotDoubleParentTarget' => [
                  'literal' => '../storage/',
                  'cwdSub' => 'sub',
                  'refusals' => ['./../storage/projects/AppA', '././../storage/projects', '././../storage/projects/AppA', '././../storage/', '././../storage/projects/../../outside'],
                  'target' => '././../storage/projects/AppA/security/tls',
                  'expectHanded' => true,
               ],
               'nonLeadingDotDot' => [
                  'literal' => 'link/../storage/',
                  'cwdSub' => '',
                  'refusals' => ['link/../storage/projects/AppA/security/tls', '__ABS_TLS__'],
                  'target' => 'link/../storage/projects/AppA/security/tls',
                  'expectHanded' => false,
               ],
               'absNonLeadingDotDot' => [
                  'literal' => '__ABS_NONLEADING__',
                  'cwdSub' => '',
                  'refusals' => ['__ABS_NONLEADING_TLS__', '__ABS_TLS__'],
                  'target' => '__ABS_TLS__',
                  'expectHanded' => false,
               ],
            ];
            $relResults = [];
            $relRaws = [];
            foreach ($relCases as $caseKey => $spec) {
               $caseRoot = "{$base}/own-rel-{$caseKey}";
               $caseStorage = "{$caseRoot}/storage";
               mkdir("{$caseStorage}/projects/AppA/security/tls", 0700, true);
               mkdir("{$caseRoot}/sub", 0755, true);
               mkdir("{$caseRoot}/link", 0755, true);
               mkdir("{$caseRoot}/outside", 0700, true);
               chmod($caseRoot, 0755);
               chmod($caseStorage, 0755);
               $caseCwd = $spec['cwdSub'] === '' ? $caseRoot : "{$caseRoot}/{$spec['cwdSub']}";
               $resolvePlaceholder = static fn (string $p): string => match ($p) {
                  '__ABS_TLS__' => "{$caseStorage}/projects/AppA/security/tls",
                  '__ABS_NONLEADING__' => "{$caseRoot}/link/../storage/",
                  '__ABS_NONLEADING_TLS__' => "{$caseRoot}/link/../storage/projects/AppA/security/tls",
                  default => $p,
               };
               $caseLiteral = $resolvePlaceholder($spec['literal']);
               $caseRefusals = array_map($resolvePlaceholder, $spec['refusals']);
               $caseTarget = $resolvePlaceholder($spec['target']);
               $relCode = "define('BOOTGLY_TEST_REL_ROOT', " . var_export($caseRoot, true) . ");\n"
                  . "define('BOOTGLY_TEST_REL_CWD', " . var_export($caseCwd, true) . ");\n"
                  . "define('BOOTGLY_TEST_REL_REFUSALS', " . var_export($caseRefusals, true) . ");\n"
                  . "define('BOOTGLY_TEST_REL_TARGET', " . var_export($caseTarget, true) . ");\n"
                  . <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

               Display::show(Display::NONE);
               $root = BOOTGLY_TEST_REL_ROOT;
               $storage = "{$root}/storage";
               $outside = "{$root}/outside";
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
               $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

               $restoreRoot = static function (string $path) use (&$restoreRoot): void {
                  if (is_link($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                     return;
                  }
                  if (is_dir($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $restoreRoot("{$path}/{$entry}");
                     }
                     return;
                  }
                  if (file_exists($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                  }
               };

               $uidOf = static function (string $path): int {
                  clearstatcache(true, $path);
                  $stat = @lstat($path);

                  return is_array($stat) ? (int) $stat['uid'] : -1;
               };

               try {
                  Context::reset();
                  chmod("{$storage}/projects", 0755);
                  chmod("{$storage}/projects/AppA", 0755);
                  chmod("{$storage}/projects/AppA/security", 0700);
                  chmod("{$storage}/projects/AppA/security/tls", 0700);
                  file_put_contents("{$storage}/projects/AppA/security/tls/cert.pem", 'rel-cert');
                  chmod("{$storage}/projects/AppA/security/tls/cert.pem", 0600);
                  chmod($outside, 0700);
                  file_put_contents("{$outside}/secret.txt", 'outside-secret');
                  chmod("{$outside}/secret.txt", 0600);

                  chdir(BOOTGLY_TEST_REL_CWD);
                  $Server = new HTTP_Server_CLI(Modes::Test);
                  $Server->configure(new Configs(host: '127.0.0.1', port: 65123, workers: 1, user: $runtimeUser));
                  $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

                  $allRefused = true;
                  $refusalMap = [];
                  foreach (BOOTGLY_TEST_REL_REFUSALS as $refusalPath) {
                     $res = $own->invoke($Server, $refusalPath);
                     $refusalMap[$refusalPath] = $res;
                     if ($res !== false) {
                        $allRefused = false;
                     }
                  }

                  $targetResult = $own->invoke($Server, BOOTGLY_TEST_REL_TARGET);

                  echo json_encode([
                     'runtimeUID' => $runtimeUID,
                     'allRefused' => $allRefused,
                     'refusalMap' => $refusalMap,
                     'targetResult' => $targetResult,
                     'storageUID' => $uidOf($storage),
                     'projectsUID' => $uidOf("{$storage}/projects"),
                     'appAUID' => $uidOf("{$storage}/projects/AppA"),
                     'securityUID' => $uidOf("{$storage}/projects/AppA/security"),
                     'tlsUID' => $uidOf("{$storage}/projects/AppA/security/tls"),
                     'certUID' => $uidOf("{$storage}/projects/AppA/security/tls/cert.pem"),
                     'outsideUID' => $uidOf($outside),
                     'outsideSecretUID' => $uidOf("{$outside}/secret.txt"),
                  ]);
               }
               finally {
                  $restoreRoot($root);
               }
               PHP;
               [$relData, $relRaw] = $spawn(
                  $caseLiteral,
                  $relCode,
                  asRoot: $ownAsRoot,
                  unshareFlags: $ownRootFlags,
                  literalStorage: true
               );
               $relResults[$caseKey] = $relData;
               $relRaws[$caseKey] = $relRaw;
            }

            $relAllOk = true;
            foreach ($relCases as $caseKey => $spec) {
               $d = $relResults[$caseKey] ?? null;
               if (is_array($d) === false) {
                  $relAllOk = false;
                  break;
               }
               $expectedTargetUID = $spec['expectHanded'] ? ($d['runtimeUID'] ?? -2) : 0;
               if (
                  ($d['allRefused'] ?? false) !== true
                  || ($d['targetResult'] ?? null) !== $spec['expectHanded']
                  || ($d['storageUID'] ?? -1) !== 0
                  || ($d['projectsUID'] ?? -1) !== 0
                  || ($d['appAUID'] ?? -1) !== 0
                  || ($d['securityUID'] ?? -1) !== $expectedTargetUID
                  || ($d['tlsUID'] ?? -1) !== $expectedTargetUID
                  || ($d['certUID'] ?? -1) !== $expectedTargetUID
                  || ($d['outsideUID'] ?? -1) !== 0
                  || ($d['outsideSecretUID'] ?? -1) !== 0
               ) {
                  $relAllOk = false;
                  break;
               }
            }

            yield assert(
               assertion: $relAllOk,
               description: 'HTTP_Server_CLI::own() enforces storage/project boundaries, lexical traversal guards, intermediate ancestor handoff, leading `./` stripping, and non-leading `..` rejection for relative and absolute BOOTGLY_STORAGE_DIR (`./`, `.`, `storage/`, `../storage/`, `./../storage/`, `link/../storage/`, `$root/link/../storage/`) (' . json_encode($relRaws) . ')'
            );

            // @ 6d2. Cross-component chdir() drift pins: shared Context::anchor() primed by
            //   Context::prepare() OR eagerly by HTTP_Server_CLI::__construct() survives chdir($outside),
            //   keeps kit storage/projects boundaries intact, and refuses to rewrite post-drift relative
            //   targets inside $outside onto the anchored kit storage root
            $driftModes = ['contextPrepare', 'serverConstruct'];
            $driftResults = [];
            $driftRaws = [];
            foreach ($driftModes as $driftMode) {
               $driftRoot = "{$base}/own-rel-drift-{$driftMode}";
               $driftStorage = "{$driftRoot}/storage";
               $driftOutside = "{$driftRoot}/outside";
               mkdir("{$driftStorage}/projects/AppA/security/tls", 0700, true);
               mkdir("{$driftOutside}/storage/projects/AppA", 0700, true);
               chmod($driftRoot, 0755);
               chmod($driftStorage, 0755);
               chmod($driftOutside, 0755);
               $driftCode = "define('BOOTGLY_TEST_DRIFT_ROOT', " . var_export($driftRoot, true) . ");\n"
                  . "define('BOOTGLY_TEST_DRIFT_MODE', " . var_export($driftMode, true) . ");\n"
                  . <<<'PHP'
               use Bootgly\ABI\Context;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

               Display::show(Display::NONE);
               $root = BOOTGLY_TEST_DRIFT_ROOT;
               $storage = "{$root}/storage";
               $outside = "{$root}/outside";
               $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               $runtimeUser = is_array($userInfo) ? (string) $userInfo['name'] : 'daemon';
               $runtimeUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;

               $restoreRoot = static function (string $path) use (&$restoreRoot): void {
                  if (is_link($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                     return;
                  }
                  if (is_dir($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                     @chmod($path, 0755);
                     foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                        $restoreRoot("{$path}/{$entry}");
                     }
                     return;
                  }
                  if (file_exists($path)) {
                     @lchown($path, 0);
                     @lchgrp($path, 0);
                  }
               };

               $uidOf = static function (string $path): int {
                  clearstatcache(true, $path);
                  $stat = @lstat($path);

                  return is_array($stat) ? (int) $stat['uid'] : -1;
               };

               try {
                  Context::reset();
                  chmod("{$storage}/projects", 0755);
                  chmod("{$storage}/projects/AppA", 0755);
                  chmod("{$storage}/projects/AppA/security", 0700);
                  chmod("{$storage}/projects/AppA/security/tls", 0700);
                  file_put_contents("{$storage}/projects/AppA/security/tls/cert.pem", 'drift-cert');
                  chmod("{$storage}/projects/AppA/security/tls/cert.pem", 0600);

                  chmod("{$outside}/storage", 0755);
                  chmod("{$outside}/storage/projects", 0755);
                  chmod("{$outside}/storage/projects/AppA", 0700);
                  file_put_contents("{$outside}/storage/projects/AppA/marker.txt", 'outside-marker');
                  chmod("{$outside}/storage/projects/AppA/marker.txt", 0600);

                  chdir($root);
                  $primedOk = false;
                  $Server = null;
                  if (BOOTGLY_TEST_DRIFT_MODE === 'contextPrepare') {
                     $primedOk = Context::prepare('storage/projects/AppA/security/tls', create: false) === true;
                     chdir($outside);
                     $Server = new HTTP_Server_CLI(Modes::Test);
                  }
                  else {
                     $Server = new HTTP_Server_CLI(Modes::Test);
                     chdir($outside);
                     $primedOk = Context::anchor() === $root;
                  }
                  $Server->configure(new Configs(host: '127.0.0.1', port: 65124, workers: 1, user: $runtimeUser));
                  $own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

                  $refusedAppA = $own->invoke($Server, "{$storage}/projects/AppA") === false;
                  $refusedProjects = $own->invoke($Server, "{$storage}/projects") === false;
                  $handedTls = $own->invoke($Server, "{$storage}/projects/AppA/security/tls") === true;
                  // Relative target inside $outside must resolve against $outside, never rewrite to $storage
                  $outsideRelHanded = $own->invoke($Server, 'storage/projects/AppA') === true;

                  echo json_encode([
                     'runtimeUID' => $runtimeUID,
                     'primedOk' => $primedOk,
                     'refusedAppA' => $refusedAppA,
                     'refusedProjects' => $refusedProjects,
                     'handedTls' => $handedTls,
                     'outsideRelHanded' => $outsideRelHanded,
                     'storageUID' => $uidOf($storage),
                     'projectsUID' => $uidOf("{$storage}/projects"),
                     'appAUID' => $uidOf("{$storage}/projects/AppA"),
                     'securityUID' => $uidOf("{$storage}/projects/AppA/security"),
                     'tlsUID' => $uidOf("{$storage}/projects/AppA/security/tls"),
                     'certUID' => $uidOf("{$storage}/projects/AppA/security/tls/cert.pem"),
                     'outsideAppAUID' => $uidOf("{$outside}/storage/projects/AppA"),
                     'outsideMarkerUID' => $uidOf("{$outside}/storage/projects/AppA/marker.txt"),
                  ]);
               }
               finally {
                  $restoreRoot($root);
               }
               PHP;
               [$driftData, $driftRaw] = $spawn(
                  'storage/',
                  $driftCode,
                  asRoot: $ownAsRoot,
                  unshareFlags: $ownRootFlags,
                  literalStorage: true
               );
               $driftResults[$driftMode] = $driftData;
               $driftRaws[$driftMode] = $driftRaw;
            }

            $driftAllOk = true;
            foreach ($driftModes as $driftMode) {
               $d = $driftResults[$driftMode] ?? null;
               if (
                  is_array($d) === false
                  || ($d['primedOk'] ?? false) !== true
                  || ($d['refusedAppA'] ?? false) !== true
                  || ($d['refusedProjects'] ?? false) !== true
                  || ($d['handedTls'] ?? false) !== true
                  || ($d['outsideRelHanded'] ?? false) !== true
                  || ($d['storageUID'] ?? -1) !== 0
                  || ($d['projectsUID'] ?? -1) !== 0
                  || ($d['appAUID'] ?? -1) !== 0
                  || ($d['securityUID'] ?? -1) !== ($d['runtimeUID'] ?? -2)
                  || ($d['tlsUID'] ?? -1) !== ($d['runtimeUID'] ?? -2)
                  || ($d['certUID'] ?? -1) !== ($d['runtimeUID'] ?? -2)
                  || ($d['outsideAppAUID'] ?? -1) !== ($d['runtimeUID'] ?? -2)
                  || ($d['outsideMarkerUID'] ?? -1) !== ($d['runtimeUID'] ?? -2)
               ) {
                  $driftAllOk = false;
                  break;
               }
            }

            yield assert(
               assertion: $driftAllOk,
               description: 'HTTP_Server_CLI::own() shares Context::anchor() across chdir() drift (primed by Context::prepare() or HTTP_Server_CLI::__construct()), enforces anchored storage/project caps, and does not rewrite post-drift relative paths inside $outside onto kit storage (' . json_encode($driftRaws) . ')'
            );
         }
         else {
            yield (new Assertion(
               description: 'HTTP_Server_CLI::own() unmounted root launch legs: root chown capability unavailable'
            ))->skip();
         }

         // # 5. Demotable with Context::$root, chmod +t guidance, and real setfacl -d check for Downloads::open()
         $localProj = "{$base}/local-proj";
         $localStorage = "{$localProj}/storage";
         mkdir($localStorage, 0755, true);
         $localCode = <<<PHP
         use Bootgly\ABI\Context;
         use Bootgly\ACI\Logs\Data\Display;
         use Bootgly\ACI\Logs\Data\Record;
         use Bootgly\ACI\Logs\Handler;
         use Bootgly\ACI\Logs\Logger;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

         Display::show(Display::NONE);
         \$messages = [];
         Logger::\$Tap = new class (\$messages) extends Handler {
            /** @var array<int,string> */
            public array \$messages;
            /** @param array<int,string> \$messages */
            public function __construct (array &\$messages)
            {
               parent::__construct();
               \$this->messages = &\$messages;
            }
            protected function write (string \$formatted, Record \$Record): bool
            {
               \$this->messages[] = \$Record->message;

               return true;
            }
         };

         Context::bind('LocalApp', '{$localStorage}/');
         \$Server = new HTTP_Server_CLI(Modes::Daemon);
         (function (): void {
            \$this->store();
         })->call(\$Server);
         \$fallback = Logger::\$Sinks?->Handlers[0] ?? null;
         \$qualify = (fn (string \$name): string => \$this->qualify(\$name))->bindTo(\$Server, TCP_Server_CLI::class);
         \$decide = (fn (string \$name, int \$mode, int \$uid, int \$gid): null|string => \$this->decide(\$name, \$mode, \$uid, \$gid))
            ->bindTo(\$Server, TCP_Server_CLI::class);
         \$inspect = (fn (string \$path, int \$uid, bool \$links = false): null|array => \$this->inspect(\$path, \$uid, \$links))
            ->bindTo(\$Server, TCP_Server_CLI::class);

         // Group-writable non-sticky ancestor guidance (0775) vs world-writable (0757)
         \$gwDir = '{$base}/demo-gw';
         \$wwDir = '{$base}/demo-ww';
         @mkdir(\$gwDir . '/leaf', 0755, true);
         @mkdir(\$wwDir . '/leaf', 0755, true);
         chmod(\$gwDir, 0775);
         chmod(\$wwDir, 0757);
         \$gwInspect = \$inspect(\$gwDir . '/leaf', posix_geteuid());
         \$wwInspect = \$inspect(\$wwDir . '/leaf', posix_geteuid());
         \$decideMissing = \$decide('missing/sub', 0700, 99999, 99999);
         chmod(\$gwDir, 0755);
         chmod(\$wwDir, 0755);

         echo json_encode([
            'fallbackPath' => \$fallback?->path ?? null,
            'qualified' => \$qualify('sessions'),
            'gwInspect' => \$gwInspect,
            'wwInspect' => \$wwInspect,
            'decideMissing' => \$decideMissing,
         ]);
         PHP;
         [$localData, $localRaw] = $spawn("{$base}/unused-kit-storage", $localCode);

         // Real provision() warning text check for chmod +t on non-sticky 0775 ancestor
         // and fresh mounted project Demotable::provision() creating missing storage/
         $gwProvWarning = '';
         $gwProvRefusal = null;
         $gwProvChecked = false;
         $freshProvData = null;
         $freshProvRaw = '';
         $kitGwWarn = '';
         $kitGwRefusal = null;
         if (trim((string) shell_exec('unshare --user --map-root-user true >/dev/null 2>&1 && echo yes')) === 'yes') {
            $gwProvChecked = true;
            $gwProj = "{$base}/gw-prov-proj";
            $gwStorage = "{$gwProj}/storage";
            mkdir("{$gwStorage}/sessions", 0700, true);
            chmod($gwProj, 0775);
            $freshProj = "{$base}/fresh-local-proj";
            $freshStorage = "{$freshProj}/storage";
            mkdir($freshProj, 0755, true);
            $gwFreshProj = "{$base}/gw-fresh-local-proj";
            $gwFreshStorage = "{$gwFreshProj}/storage";
            mkdir($gwFreshProj, 0755, true);
            chmod($gwFreshProj, 0775);
            $symFreshParent = "{$base}/sym-fresh-local";
            $symFreshStorage = "{$symFreshParent}/storage";
            mkdir($symFreshParent, 0755, true);
            symlink("{$base}/dangling-nonexistent-target", $symFreshStorage);
            $symLiveParent = "{$base}/sym-live-local";
            $symLiveTarget = "{$base}/sym-live-target";
            $symLiveStorage = "{$symLiveParent}/storage";
            mkdir($symLiveParent, 0755, true);
            mkdir($symLiveTarget, 0755, true);
            chmod($symLiveTarget, 0755);
            symlink($symLiveTarget, $symLiveStorage);
            $openLocalProj = "{$base}/open-local-proj";
            $openLocalStorage = "{$openLocalProj}/storage";
            mkdir($openLocalStorage, 0755, true);
            chmod($openLocalProj, 0755);
            chmod($openLocalStorage, 0775);

            $kitGwParent = "{$base}/kit-gw-parent";
            $kitGwStorage = "{$kitGwParent}/storage";
            mkdir("{$kitGwStorage}/sessions", 0700, true);
            chmod($kitGwParent, 0775);

            $gwProvCode = <<<PHP
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\ACI\Logs\Data\Record;
            use Bootgly\ACI\Logs\Handler;
            use Bootgly\ACI\Logs\Logger;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            \$messages = [];
            Logger::\$Tap = new class (\$messages) extends Handler {
               /** @var array<int,string> */
               public array \$messages;
               /** @param array<int,string> \$messages */
               public function __construct (array &\$messages)
               {
                  parent::__construct();
                  \$this->messages = &\$messages;
               }
               protected function write (string \$formatted, Record \$Record): bool
               {
                  \$this->messages[] = \$Record->message;

                  return true;
               }
            };

            // Existing local storage/ under 0775 parent refused with chmod +t / 1775 / chmod g-w
            Context::bind('LocalGw', '{$gwStorage}/');
            \$Server = new HTTP_Server_CLI(Modes::Test);
            \$Server->configure(new Configs(host: '127.0.0.1', port: 65109, workers: 1, user: 'root'));
            \$provision = (fn (array \$dirs, bool \$strict = true): null|string => \$this->provision(\$dirs, \$strict))
               ->bindTo(\$Server, TCP_Server_CLI::class);
            \$refusal = \$provision(['sessions' => 0o700], true);

            // Fresh missing local storage/ created safely (0755 root) with sessions (0700)
            Context::bind('FreshLocal', '{$freshStorage}/');
            \$freshRefusal = \$provision(['sessions' => 0o700], true);
            \$freshStat = @lstat('{$freshStorage}');
            \$freshSessionsStat = @lstat('{$freshStorage}/sessions');

            // Fresh missing local storage/ under 0775 parent refused with Context::\$reason
            Context::bind('GwFreshLocal', '{$gwFreshStorage}/');
            \$gwFreshRefusal = \$provision(['sessions' => 0o700], true);

            // Dangling symlink local storage/ refused with Context::\$reason
            Context::bind('SymFreshLocal', '{$symFreshStorage}/');
            \$symFreshRefusal = \$provision(['sessions' => 0o700], true);

            echo json_encode([
               'refusal' => \$refusal,
               'messages' => \$messages,
               'freshRefusal' => \$freshRefusal,
               'freshMode' => is_array(\$freshStat) ? ((int) \$freshStat['mode'] & 0o7777) : -1,
               'freshSessionsMode' => is_array(\$freshSessionsStat) ? ((int) \$freshSessionsStat['mode'] & 0o7777) : -1,
               'gwFreshRefusal' => \$gwFreshRefusal,
               'gwFreshExists' => is_dir('{$gwFreshStorage}'),
               'symFreshRefusal' => \$symFreshRefusal,
            ]);
            PHP;
            [$gwProvData, $freshProvRaw] = $spawn("{$base}/unused-kit-storage", $gwProvCode, asRoot: true);

            // Kit-level ($local === false) non-sticky 0775 ancestor still emits chmod +t warning without refusal
            $kitGwCode = <<<'PHP'
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\ACI\Logs\Data\Record;
            use Bootgly\ACI\Logs\Handler;
            use Bootgly\ACI\Logs\Logger;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            $messages = [];
            Logger::$Tap = new class ($messages) extends Handler {
               /** @var array<int,string> */
               public array $messages;
               /** @param array<int,string> $messages */
               public function __construct (array &$messages)
               {
                  parent::__construct();
                  $this->messages = &$messages;
               }
               protected function write (string $formatted, Record $Record): bool
               {
                  $this->messages[] = $Record->message;

                  return true;
               }
            };

            Context::reset();
            $Server = new HTTP_Server_CLI(Modes::Test);
            $Server->configure(new Configs(host: '127.0.0.1', port: 65110, workers: 1, user: 'root'));
            $provision = (fn (array $dirs, bool $strict = true): null|string => $this->provision($dirs, $strict))
               ->bindTo($Server, TCP_Server_CLI::class);
            $refusal = $provision(['sessions' => 0o700], true);

            echo json_encode([
               'refusal' => $refusal,
               'messages' => $messages,
            ]);
            PHP;
            [$kitGwData] = $spawn($kitGwStorage, $kitGwCode, asRoot: true);
            $kitGwRefusal = is_array($kitGwData) && array_key_exists('refusal', $kitGwData) ? $kitGwData['refusal'] : 'missing';
            $kitGwWarn = is_array($kitGwData) && is_array($kitGwData['messages'] ?? null)
               ? implode("\n", $kitGwData['messages'])
               : '';

            chmod($gwProj, 0755);
            chmod($gwFreshProj, 0755);
            chmod($openLocalStorage, 0755);
            chmod($kitGwParent, 0755);
            $freshProvData = $gwProvData;
            $gwProvRefusal = is_array($gwProvData) ? ($gwProvData['refusal'] ?? null) : null;
            $gwProvWarning = is_array($gwProvData) && is_array($gwProvData['messages'] ?? null)
               ? implode("\n", $gwProvData['messages'])
               : '';
         }

         yield assert(
            assertion: is_array($localData)
               && ($localData['fallbackPath'] ?? null) === "{$localStorage}/logs/{channel}.log"
               && ($localData['qualified'] ?? null) === 'sessions'
               && ($localData['gwInspect'] ?? null) === ["{$base}/demo-gw", 'group']
               && ($localData['wwInspect'] ?? null) === ["{$base}/demo-ww", 'world']
               && is_string($localData['decideMissing'] ?? null)
               && (
                  (
                     posix_geteuid() !== 0
                     && str_starts_with($localData['decideMissing'], "{$localStorage}/missing/sub could not be created safely (")
                     && str_contains($localData['decideMissing'], 'is owned by uid ')
                  )
                  || (
                     posix_geteuid() === 0
                     && str_starts_with($localData['decideMissing'], "{$localStorage}/missing/sub was not handed to ")
                     && str_ends_with($localData['decideMissing'], 'could not be entered as decided.')
                  )
               ),
            description: "Demotable resolves Context::\$root without projects/<slug>/ prefix, reports decideMissing refusal, and distinguishes group-writable (chmod +t / 1775 / g-w) vs world-writable ancestors ({$localRaw})"
         );

         if ($gwProvChecked === true) {
            yield assert(
               assertion: is_array($freshProvData)
                  && is_string($gwProvRefusal)
                  && str_contains($gwProvRefusal, "{$gwStorage}/sessions")
                  && str_contains($gwProvRefusal, 'chmod +t')
                  && str_contains($gwProvRefusal, '1775')
                  && str_contains($gwProvRefusal, 'chmod g-w')
                  && $kitGwRefusal === null
                  && str_contains($kitGwWarn, 'storage/sessions')
                  && str_contains($kitGwWarn, 'chmod +t')
                  && str_contains($kitGwWarn, '1775')
                  && str_contains($kitGwWarn, 'chmod g-w')
                  && array_key_exists('freshRefusal', $freshProvData)
                  && $freshProvData['freshRefusal'] === null
                  && ($freshProvData['freshMode'] ?? -1) === 0o755
                  && ($freshProvData['freshSessionsMode'] ?? -1) === 0o700
                  && is_string($freshProvData['gwFreshRefusal'] ?? null)
                  && str_contains($freshProvData['gwFreshRefusal'], "{$gwFreshStorage}/sessions")
                  && str_contains($freshProvData['gwFreshRefusal'], 'group-writable')
                  && str_contains($freshProvData['gwFreshRefusal'], 'chmod +t')
                  && ($freshProvData['gwFreshExists'] ?? true) === false
                  && is_string($freshProvData['symFreshRefusal'] ?? null)
                  && str_contains($freshProvData['symFreshRefusal'], 'symbolic link'),
               description: "Demotable::provision() refuses non-sticky 0775 ancestor under Context::\$root, keeps chmod +t warning on kit-level 0775 ancestor, creates missing fresh local storage/ (0755) + sessions (0700), and refuses unsafe/symlinked missing local storage/ ({$freshProvRaw}; warn={$gwProvWarning}; kitWarn={$kitGwWarn})"
            );
         }
         else {
            yield (new Assertion(
               description: 'Demotable::provision() Context::$root root leg: unshare --user --map-root-user unavailable'
            ))->skip();
         }

         if ($ownRootFlags !== null) {
            $localOwnAsRoot = $ownRootFlags !== '';
            $symLiveParent = "{$base}/sym-live-local";
            $symLiveTarget = "{$base}/sym-live-target";
            $symLiveStorage = "{$symLiveParent}/storage";
            if (is_dir($symLiveParent) === false) {
               mkdir($symLiveParent, 0755, true);
               mkdir($symLiveTarget, 0755, true);
               chmod($symLiveTarget, 0755);
               symlink($symLiveTarget, $symLiveStorage);
            }
            $openLocalProj = "{$base}/open-local-proj";
            $openLocalStorage = "{$openLocalProj}/storage";
            if (is_dir($openLocalStorage) === false) {
               mkdir($openLocalStorage, 0755, true);
               chmod($openLocalProj, 0755);
            }
            chmod($openLocalProj, 0775);
            chmod($openLocalStorage, 0775);

            $rtParent = "{$base}/rt-local-proj";
            $rtRoot = "{$rtParent}/storage";
            $rtOutside = "{$base}/rt-local-outside";
            $pinParent = "{$base}/pin-local-proj";
            $pinRoot = "{$pinParent}/storage";
            $otherOwnerParent = "{$base}/other-owner-proj";
            $otherOwnerRoot = "{$otherOwnerParent}/storage";
            mkdir("{$rtRoot}/sessions", 0700, true);
            mkdir("{$rtRoot}/foreign-leaf", 0755, true);
            mkdir("{$rtRoot}/nested-ok/leaf", 0700, true);
            mkdir("{$rtRoot}/nested-foreign/leaf", 0700, true);
            file_put_contents("{$rtRoot}/file-leaf", 'x');
            file_put_contents("{$rtRoot}/file-owned", 'x');
            mkdir($rtOutside, 0700, true);
            symlink($rtOutside, "{$rtRoot}/sym-leaf");
            symlink($rtOutside, "{$rtRoot}/sym-owned");
            symlink($rtOutside, "{$rtRoot}/sym-root");
            mkdir($pinRoot, 0755, true);
            mkdir($otherOwnerRoot, 0755, true);
            chmod($rtParent, 0755);
            chmod($pinParent, 0755);
            chmod($otherOwnerParent, 0755);

            $localOwnerCode = <<<PHP
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            \$runtimeInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            \$runtimeUser = is_array(\$runtimeInfo) ? (string) \$runtimeInfo['name'] : 'daemon';
            \$runtimeUID = is_array(\$runtimeInfo) ? (int) \$runtimeInfo['uid'] : 2;
            \$runtimeGID = is_array(\$runtimeInfo) ? (int) \$runtimeInfo['gid'] : 2;
            \$otherUID = \$runtimeUID === 1 ? 2 : 1;

            \$restore = static function (string \$path) use (&\$restore): void {
               if (is_link(\$path)) {
                  @lchown(\$path, 0);
                  @lchgrp(\$path, 0);
                  return;
               }
               if (is_dir(\$path)) {
                  @lchown(\$path, 0);
                  @lchgrp(\$path, 0);
                  @chmod(\$path, 0755);
                  foreach (array_diff((array) @scandir(\$path), ['.', '..']) as \$entry) {
                     \$restore("{\$path}/{\$entry}");
                  }
                  return;
               }
               if (file_exists(\$path)) {
                  @lchown(\$path, 0);
                  @lchgrp(\$path, 0);
               }
            };

            \$prevCwd = getcwd();
            try {
               \$NonRootServer = new HTTP_Server_CLI(Modes::Test);
               \$NonRootServer->configure(new Configs(host: '127.0.0.1', port: 65111, workers: 1, user: \$runtimeUser));
               \$nonRootProvision = (fn (array \$dirs, bool \$strict = true): null|string => \$this->provision(\$dirs, \$strict))
                  ->bindTo(\$NonRootServer, TCP_Server_CLI::class);
               \$decide = (fn (string \$name, int \$mode, int \$uid, int \$gid, null|array \$pinned = null): null|string => \$this->decide(\$name, \$mode, \$uid, \$gid, \$pinned))
                  ->bindTo(\$NonRootServer, TCP_Server_CLI::class);
               \$reach = (fn (array \$parents, string \$leaf, int \$uid, int \$gid, null|array \$pinned = null): true|null|string => \$this->reach(\$parents, \$leaf, \$uid, \$gid, \$pinned))
                  ->bindTo(\$NonRootServer, TCP_Server_CLI::class);
               \$confirm = (fn (string \$base, int \$uid): array => \$this->confirm(\$base, \$uid))
                  ->bindTo(\$NonRootServer, TCP_Server_CLI::class);

               // Existing symlink local storage/ pointing to a real dir refused without creating subdirs or chowning target
               Context::bind('SymLiveLocal', '{$symLiveStorage}/');
               \$symLiveRefusal = \$nonRootProvision(['sessions' => 0o700], true);
               clearstatcache(true);
               \$symLiveTargetStat = @lstat('{$symLiveTarget}');
               \$symLiveEntries = @scandir('{$symLiveTarget}');

               // Existing 0775 local storage/ refused without creating subdirs or chowning target
               Context::bind('OpenLocal', '{$openLocalStorage}/');
               \$openLocalRefusal = \$nonRootProvision(['sessions' => 0o700], true);
               clearstatcache(true);
               \$openLocalStat = @lstat('{$openLocalStorage}');
               \$openLocalEntries = @scandir('{$openLocalStorage}');

               // Runtime-owned local storage root in decide() and reach()
               chown('{$rtRoot}', \$runtimeUID);
               chgrp('{$rtRoot}', \$runtimeGID);
               chmod('{$rtRoot}', 0755);
               chown('{$rtRoot}/sessions', \$runtimeUID);
               chgrp('{$rtRoot}/sessions', \$runtimeGID);
               chown('{$rtRoot}/nested-ok', \$runtimeUID);
               chgrp('{$rtRoot}/nested-ok', \$runtimeGID);
               chown('{$rtRoot}/nested-ok/leaf', \$runtimeUID);
               chgrp('{$rtRoot}/nested-ok/leaf', \$runtimeGID);
               lchown('{$rtRoot}/sym-owned', \$runtimeUID);
               lchgrp('{$rtRoot}/sym-owned', \$runtimeGID);
               chown('{$rtRoot}/file-owned', \$runtimeUID);
               chgrp('{$rtRoot}/file-owned', \$runtimeGID);

               clearstatcache(true);
               \$rtStat = @lstat('{$rtRoot}');
               \$rtPinned = is_array(\$rtStat)
                  ? ['dev' => (int) \$rtStat['dev'], 'ino' => (int) \$rtStat['ino'], 'uid' => (int) \$rtStat['uid']]
                  : null;
               Context::bind('RtLocal', '{$rtRoot}/');
               \$rtSessions = \$decide('sessions', 0o700, \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$rtMissing = \$decide('missing-leaf', 0o700, \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$rtMissingUnpinned = \$decide('missing-leaf', 0o700, \$runtimeUID, \$runtimeGID);
               clearstatcache(true, '{$rtRoot}/missing-leaf');
               \$rtMissingUnpinnedExists = @lstat('{$rtRoot}/missing-leaf') !== false;
               \$rtNestedMissUnpinned = \$decide('nested-miss/leaf', 0o700, \$runtimeUID, \$runtimeGID);
               clearstatcache(true, '{$rtRoot}/nested-miss');
               \$rtNestedMissUnpinnedExists = @lstat('{$rtRoot}/nested-miss') !== false;
               \$rtSymlink = \$decide('sym-leaf', 0o700, \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$rtOutsideEntries = array_values(array_diff((array) @scandir('{$rtOutside}'), ['.', '..']));
               \$rtFile = \$decide('file-leaf', 0o700, \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$rtForeign = \$decide('foreign-leaf', 0o700, \$runtimeUID, \$runtimeGID, \$rtPinned);
               clearstatcache(true, '{$rtRoot}/foreign-leaf');
               \$rtForeignStat = @lstat('{$rtRoot}/foreign-leaf');
               \$rtNestedOk = \$reach(['nested-ok'], 'leaf', \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$rtNestedMiss = \$reach(['nested-miss'], 'leaf', \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$rtNestedForeign = \$reach(['nested-foreign'], 'leaf', \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$rtReachSymOwned = \$reach(['sym-owned'], 'leaf', \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$rtReachFileOwned = \$reach(['file-owned'], 'leaf', \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$rtReachSymRoot = \$reach(['sym-root'], 'leaf', \$runtimeUID, \$runtimeGID, \$rtPinned);
               \$provMissingLeaf = \$nonRootProvision(['missing-leaf' => 0o700], true);
               \$provMissingLeafExists = @lstat('{$rtRoot}/missing-leaf') !== false;
               \$provNestedMiss = \$nonRootProvision(['nested-miss/leaf' => 0o700], true);
               \$provNestedMissExists = @lstat('{$rtRoot}/nested-miss') !== false;

               // Direct decide() with unpinned root against symlinked Context::\$root refuses without touching target
               Context::bind('SymLiveLocal', '{$symLiveStorage}/');
               \$symLiveDecideUnpinned = \$decide('missing-leaf', 0o700, \$runtimeUID, \$runtimeGID);
               clearstatcache(true);
               \$symLiveDecideTargetStat = @lstat('{$symLiveTarget}');
               \$symLiveDecideEntries = @scandir('{$symLiveTarget}');
               \$symLiveDecideNestedUnpinned = \$decide('nested-miss/leaf', 0o700, \$runtimeUID, \$runtimeGID);
               clearstatcache(true);
               \$symLiveDecideNestedTargetStat = @lstat('{$symLiveTarget}');
               \$symLiveDecideNestedEntries = @scandir('{$symLiveTarget}');

               // Pinned owner and mode (0022) drift detection in decide() and reach()
               clearstatcache(true);
               \$pinStat = @lstat('{$pinRoot}');
               \$pinValid = is_array(\$pinStat)
                  ? ['dev' => (int) \$pinStat['dev'], 'ino' => (int) \$pinStat['ino'], 'uid' => (int) \$pinStat['uid']]
                  : null;
               \$pinWrongUID = \$pinValid !== null
                  ? ['dev' => \$pinValid['dev'], 'ino' => \$pinValid['ino'], 'uid' => \$pinValid['uid'] + 1]
                  : null;
               Context::bind('PinLocal', '{$pinRoot}/');
               \$pinDecideUID = \$decide('sessions', 0o700, \$runtimeUID, \$runtimeGID, \$pinWrongUID);
               \$pinReachUID = \$reach(['nested'], 'leaf', \$runtimeUID, \$runtimeGID, \$pinWrongUID);
               chmod('{$pinRoot}', 0775);
               \$pinDecideMode = \$decide('sessions', 0o700, \$runtimeUID, \$runtimeGID, \$pinValid);
               \$pinReachMode = \$reach(['nested'], 'leaf', \$runtimeUID, \$runtimeGID, \$pinValid);
               chmod('{$pinRoot}', 0755);

               // Non-root foreign owner refusal in confirm()
               \$otherChowned = @chown('{$otherOwnerRoot}', \$otherUID);
               [\$otherOwnerRefusal] = \$confirm('{$otherOwnerRoot}/', \$runtimeUID);

               echo json_encode([
                  'runtimeUID' => \$runtimeUID,
                  'runtimeUser' => \$runtimeUser,
                  'otherUID' => \$otherUID,
                  'otherChowned' => \$otherChowned,
                  'symLiveRefusal' => \$symLiveRefusal,
                  'symLiveEntries' => is_array(\$symLiveEntries) ? array_values(array_diff(\$symLiveEntries, ['.', '..'])) : null,
                  'symLiveTargetMode' => is_array(\$symLiveTargetStat) ? ((int) \$symLiveTargetStat['mode'] & 0o7777) : -1,
                  'symLiveTargetUID' => is_array(\$symLiveTargetStat) ? (int) \$symLiveTargetStat['uid'] : -1,
                  'openLocalRefusal' => \$openLocalRefusal,
                  'openLocalEntries' => is_array(\$openLocalEntries) ? array_values(array_diff(\$openLocalEntries, ['.', '..'])) : null,
                  'openLocalMode' => is_array(\$openLocalStat) ? ((int) \$openLocalStat['mode'] & 0o7777) : -1,
                  'openLocalUID' => is_array(\$openLocalStat) ? (int) \$openLocalStat['uid'] : -1,
                  'rtSessions' => \$rtSessions,
                  'rtMissing' => \$rtMissing,
                  'rtMissingUnpinned' => \$rtMissingUnpinned,
                  'rtMissingUnpinnedExists' => \$rtMissingUnpinnedExists,
                  'rtNestedMissUnpinned' => \$rtNestedMissUnpinned,
                  'rtNestedMissUnpinnedExists' => \$rtNestedMissUnpinnedExists,
                  'symLiveDecideUnpinned' => \$symLiveDecideUnpinned,
                  'symLiveDecideEntries' => is_array(\$symLiveDecideEntries) ? array_values(array_diff(\$symLiveDecideEntries, ['.', '..'])) : null,
                  'symLiveDecideTargetMode' => is_array(\$symLiveDecideTargetStat) ? ((int) \$symLiveDecideTargetStat['mode'] & 0o7777) : -1,
                  'symLiveDecideTargetUID' => is_array(\$symLiveDecideTargetStat) ? (int) \$symLiveDecideTargetStat['uid'] : -1,
                  'symLiveDecideNestedUnpinned' => \$symLiveDecideNestedUnpinned,
                  'symLiveDecideNestedEntries' => is_array(\$symLiveDecideNestedEntries) ? array_values(array_diff(\$symLiveDecideNestedEntries, ['.', '..'])) : null,
                  'symLiveDecideNestedTargetMode' => is_array(\$symLiveDecideNestedTargetStat) ? ((int) \$symLiveDecideNestedTargetStat['mode'] & 0o7777) : -1,
                  'symLiveDecideNestedTargetUID' => is_array(\$symLiveDecideNestedTargetStat) ? (int) \$symLiveDecideNestedTargetStat['uid'] : -1,
                  'rtSymlink' => \$rtSymlink,
                  'rtOutsideEntries' => \$rtOutsideEntries,
                  'rtFile' => \$rtFile,
                  'rtForeign' => \$rtForeign,
                  'rtForeignUID' => is_array(\$rtForeignStat) ? (int) \$rtForeignStat['uid'] : -1,
                  'rtNestedOk' => \$rtNestedOk,
                  'rtNestedMiss' => \$rtNestedMiss,
                  'rtNestedForeign' => \$rtNestedForeign,
                  'rtReachSymOwned' => \$rtReachSymOwned,
                  'rtReachFileOwned' => \$rtReachFileOwned,
                  'rtReachSymRoot' => \$rtReachSymRoot,
                  'provMissingLeaf' => \$provMissingLeaf,
                  'provMissingLeafExists' => \$provMissingLeafExists,
                  'provNestedMiss' => \$provNestedMiss,
                  'provNestedMissExists' => \$provNestedMissExists,
                  'pinDecideUID' => \$pinDecideUID,
                  'pinReachUID' => \$pinReachUID,
                  'pinDecideMode' => \$pinDecideMode,
                  'pinReachMode' => \$pinReachMode,
                  'otherOwnerRefusal' => \$otherOwnerRefusal,
               ]);
            }
            finally {
               if (is_string(\$prevCwd)) {
                  @chdir(\$prevCwd);
               }
               \$restore('{$rtParent}');
               \$restore('{$pinParent}');
               \$restore('{$otherOwnerParent}');
            }
            PHP;
            [$localOwnerData, $localOwnerRaw] = $spawn(
               "{$base}/unused-kit-storage",
               $localOwnerCode,
               asRoot: $localOwnAsRoot,
               unshareFlags: $ownRootFlags
            );
            $rtUser = is_array($localOwnerData) ? (string) ($localOwnerData['runtimeUser'] ?? 'daemon') : 'daemon';
            $otherUID = is_array($localOwnerData) ? (int) ($localOwnerData['otherUID'] ?? -1) : -1;

            yield assert(
               assertion: is_array($localOwnerData)
                  && ($localOwnerData['runtimeUID'] ?? 0) > 0
                  && is_string($localOwnerData['symLiveRefusal'] ?? null)
                  && str_contains($localOwnerData['symLiveRefusal'], 'symbolic link')
                  && ($localOwnerData['symLiveEntries'] ?? null) === []
                  && ($localOwnerData['symLiveTargetMode'] ?? -1) === 0o755
                  && ($localOwnerData['symLiveTargetUID'] ?? -1) === 0
                  && ($localOwnerData['symLiveTargetUID'] ?? -1) !== ($localOwnerData['runtimeUID'] ?? 0)
                  && is_string($localOwnerData['openLocalRefusal'] ?? null)
                  && str_contains($localOwnerData['openLocalRefusal'], 'group-writable')
                  && str_contains($localOwnerData['openLocalRefusal'], '0775')
                  && str_contains($localOwnerData['openLocalRefusal'], "`chmod g-w {$openLocalStorage}`")
                  && str_contains($localOwnerData['openLocalRefusal'], "`chmod g-w {$openLocalProj}`")
                  && ($localOwnerData['openLocalEntries'] ?? null) === []
                  && ($localOwnerData['openLocalMode'] ?? -1) === 0o775
                  && ($localOwnerData['openLocalUID'] ?? -1) === 0
                  && ($localOwnerData['openLocalUID'] ?? -1) !== ($localOwnerData['runtimeUID'] ?? 0)
                  && array_key_exists('rtSessions', $localOwnerData) && $localOwnerData['rtSessions'] === null
                  && str_contains((string) ($localOwnerData['rtMissing'] ?? ''), 'could not be created safely')
                  && str_contains((string) ($localOwnerData['rtMissingUnpinned'] ?? ''), 'could not be created safely')
                  && ($localOwnerData['rtMissingUnpinnedExists'] ?? true) === false
                  && str_contains((string) ($localOwnerData['rtNestedMissUnpinned'] ?? ''), 'could not be created safely')
                  && ($localOwnerData['rtNestedMissUnpinnedExists'] ?? true) === false
                  && str_contains((string) ($localOwnerData['symLiveDecideUnpinned'] ?? ''), 'could not be created safely')
                  && str_contains((string) ($localOwnerData['symLiveDecideUnpinned'] ?? ''), 'symbolic link')
                  && ($localOwnerData['symLiveDecideEntries'] ?? null) === []
                  && ($localOwnerData['symLiveDecideTargetMode'] ?? -1) === 0o755
                  && ($localOwnerData['symLiveDecideTargetUID'] ?? -1) === 0
                  && ($localOwnerData['symLiveDecideTargetUID'] ?? -1) !== ($localOwnerData['runtimeUID'] ?? 0)
                  && str_contains((string) ($localOwnerData['symLiveDecideNestedUnpinned'] ?? ''), 'could not be created safely')
                  && str_contains((string) ($localOwnerData['symLiveDecideNestedUnpinned'] ?? ''), 'symbolic link')
                  && ($localOwnerData['symLiveDecideNestedEntries'] ?? null) === []
                  && ($localOwnerData['symLiveDecideNestedTargetMode'] ?? -1) === 0o755
                  && ($localOwnerData['symLiveDecideNestedTargetUID'] ?? -1) === 0
                  && ($localOwnerData['symLiveDecideNestedTargetUID'] ?? -1) !== ($localOwnerData['runtimeUID'] ?? 0)
                  && str_contains((string) ($localOwnerData['rtSymlink'] ?? ''), "is a link and was left as found: its target must be writable by {$rtUser}.")
                  && ($localOwnerData['rtOutsideEntries'] ?? null) === []
                  && str_contains((string) ($localOwnerData['rtFile'] ?? ''), "was not handed to {$rtUser}: not a plain directory.")
                  && str_contains((string) ($localOwnerData['rtForeign'] ?? ''), "is not {$rtUser}'s and was left as found: make it {$rtUser}'s yourself.")
                  && ($localOwnerData['rtForeignUID'] ?? -1) === 0
                  && array_key_exists('rtNestedOk', $localOwnerData) && $localOwnerData['rtNestedOk'] === null
                  && str_contains((string) ($localOwnerData['rtNestedMiss'] ?? ''), 'could not be created safely')
                  && str_contains((string) ($localOwnerData['rtNestedForeign'] ?? ''), "is not {$rtUser}'s and was left as found: make it {$rtUser}'s yourself.")
                  && str_contains((string) ($localOwnerData['rtReachSymOwned'] ?? ''), "is a link and was left as found: its target must be writable by {$rtUser}.")
                  && str_contains((string) ($localOwnerData['rtReachFileOwned'] ?? ''), "was not handed to {$rtUser}: not a plain directory.")
                  && str_contains((string) ($localOwnerData['rtReachSymRoot'] ?? ''), "is a link and was left as found: its target must be writable by {$rtUser}.")
                  && str_contains((string) ($localOwnerData['rtReachSymRoot'] ?? ''), "is not {$rtUser}'s") === false
                  && str_contains((string) ($localOwnerData['provMissingLeaf'] ?? ''), 'could not be created safely')
                  && ($localOwnerData['provMissingLeafExists'] ?? true) === false
                  && str_contains((string) ($localOwnerData['provNestedMiss'] ?? ''), 'could not be created safely')
                  && ($localOwnerData['provNestedMissExists'] ?? true) === false
                  && str_contains((string) ($localOwnerData['pinDecideUID'] ?? ''), 'changed during provisioning.')
                  && str_contains((string) ($localOwnerData['pinReachUID'] ?? ''), 'changed during provisioning.')
                  && str_contains((string) ($localOwnerData['pinDecideMode'] ?? ''), 'changed during provisioning.')
                  && str_contains((string) ($localOwnerData['pinReachMode'] ?? ''), 'changed during provisioning.')
                  && ($localOwnerData['otherChowned'] ?? false) === true
                  && str_contains((string) ($localOwnerData['otherOwnerRefusal'] ?? ''), "is owned by uid {$otherUID}"),
               description: "Demotable::provision()/confirm()/decide()/reach() reject symlinked/open/foreign-owned Context::\$root, refuse missing/symlink/non-dir/foreign leaves directly under runtime-owned roots, and catch pinned owner/mode drift ({$localOwnerRaw})"
            );

            // Demotable::store() on (a) fresh absent mounted Context::$root and (b) symlinked Context::$root
            $storeFreshProj = "{$base}/store-fresh-proj";
            $storeFreshStorage = "{$storeFreshProj}/storage";
            $storeSymProj = "{$base}/store-sym-proj";
            $storeSymOutside = "{$base}/store-sym-outside";
            $storeSymStorage = "{$storeSymProj}/storage";
            mkdir($storeFreshProj, 0755, true);
            mkdir($storeSymProj, 0755, true);
            mkdir($storeSymOutside, 0755, true);
            chmod($storeFreshProj, 0755);
            chmod($storeSymProj, 0755);
            chmod($storeSymOutside, 0755);
            symlink($storeSymOutside, $storeSymStorage);

            $storeFreshCode = <<<PHP
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            \$runtimeInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            \$runtimeUser = is_array(\$runtimeInfo) ? (string) \$runtimeInfo['name'] : 'daemon';
            \$runtimeUID = is_array(\$runtimeInfo) ? (int) \$runtimeInfo['uid'] : 2;
            \$runtimeGID = is_array(\$runtimeInfo) ? (int) \$runtimeInfo['gid'] : 2;
            Context::bind('StoreFresh', '{$storeFreshStorage}/');
            \$Server = new HTTP_Server_CLI(Modes::Daemon);
            \$Server->configure(new Configs(host: '127.0.0.1', port: 65112, workers: 1, user: \$runtimeUser));
            \$issue = (function (): null|string {
               \$this->store();

               return \$this->issue;
            })->bindTo(\$Server, TCP_Server_CLI::class)();
            clearstatcache(true);
            \$rootStat = @lstat('{$storeFreshStorage}');
            \$logsStat = @lstat('{$storeFreshStorage}/logs');
            echo json_encode([
               'issue' => \$issue,
               'runtimeUID' => \$runtimeUID,
               'runtimeGID' => \$runtimeGID,
               'rootUID' => is_array(\$rootStat) ? (int) \$rootStat['uid'] : -1,
               'rootMode' => is_array(\$rootStat) ? ((int) \$rootStat['mode'] & 0o7777) : -1,
               'logsUID' => is_array(\$logsStat) ? (int) \$logsStat['uid'] : -1,
               'logsGID' => is_array(\$logsStat) ? (int) \$logsStat['gid'] : -1,
               'logsIsDir' => is_array(\$logsStat) && ((int) \$logsStat['mode'] & 0170000) === 0040000,
            ]);
            PHP;
            [$storeFreshData, $storeFreshRaw] = $spawn(
               "{$base}/unused-kit-storage",
               $storeFreshCode,
               asRoot: $localOwnAsRoot,
               unshareFlags: $ownRootFlags
            );

            $storeSymCode = <<<PHP
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            \$runtimeInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            \$runtimeUser = is_array(\$runtimeInfo) ? (string) \$runtimeInfo['name'] : 'daemon';
            Context::bind('StoreSym', '{$storeSymStorage}/');
            \$Server = new HTTP_Server_CLI(Modes::Daemon);
            \$Server->configure(new Configs(host: '127.0.0.1', port: 65113, workers: 1, user: \$runtimeUser));
            [\$issue, \$notice] = (function (): array {
               \$this->store();

               return [\$this->issue, \$this->notice];
            })->bindTo(\$Server, TCP_Server_CLI::class)();
            clearstatcache(true);
            \$outsideStat = @lstat('{$storeSymOutside}');
            \$outsideLogsExists = @lstat('{$storeSymOutside}/logs') !== false;
            echo json_encode([
               'issue' => \$issue,
               'notice' => \$notice,
               'outsideUID' => is_array(\$outsideStat) ? (int) \$outsideStat['uid'] : -1,
               'outsideLogsExists' => \$outsideLogsExists,
            ]);
            PHP;
            [$storeSymData, $storeSymRaw] = $spawn(
               "{$base}/unused-kit-storage",
               $storeSymCode,
               asRoot: $localOwnAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($storeFreshData)
                  && array_key_exists('issue', $storeFreshData) && $storeFreshData['issue'] === null
                  && ($storeFreshData['rootUID'] ?? -1) === 0
                  && ($storeFreshData['rootMode'] ?? -1) === 0o755
                  && ($storeFreshData['logsIsDir'] ?? false) === true
                  && ($storeFreshData['logsUID'] ?? -1) === ($storeFreshData['runtimeUID'] ?? -2)
                  && ($storeFreshData['logsGID'] ?? -1) === ($storeFreshData['runtimeGID'] ?? -2)
                  && is_array($storeSymData)
                  && str_contains((string) ($storeSymData['issue'] ?? ''), 'could not be created safely')
                  && str_contains((string) ($storeSymData['issue'] ?? ''), 'symbolic link')
                  && ($storeSymData['notice'] ?? '') === $storeSymData['issue']
                  && ($storeSymData['outsideUID'] ?? -1) === 0
                  && ($storeSymData['outsideLogsExists'] ?? true) === false,
               description: "Demotable::store() creates and hands over logs/ on a fresh mounted Context::\$root and refuses a symlinked Context::\$root without touching the target ({$storeFreshRaw}; sym={$storeSymRaw})"
            );

            // Demotable::confirm()/trust() refuses mapped UID 65534 ancestor under --map-auto
            // for both $sawRuntimeOwner === false (via Context::prepare) and === true (via trust())
            $canMapAutoTrust = trim((string) shell_exec('unshare --user --map-root-user --map-auto true >/dev/null 2>&1 && echo yes')) === 'yes';
            if ($canMapAutoTrust === true) {
               $usedMapAuto = true;
               $nobodyParent = "{$base}/nobody-trust-parent";
               $nobodyStorage = "{$nobodyParent}/storage";
               mkdir($nobodyStorage, 0755, true);
               chmod($nobodyParent, 0755);
               chmod($nobodyStorage, 0755);
               $trustCode = <<<PHP
               use Bootgly\ABI\Context;
               use Bootgly\ACI\Logs\Data\Display;
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Interfaces\TCP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

               Display::show(Display::NONE);
               \$runtimeInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
               \$runtimeUser = is_array(\$runtimeInfo) ? (string) \$runtimeInfo['name'] : 'daemon';
               \$runtimeUID = is_array(\$runtimeInfo) ? (int) \$runtimeInfo['uid'] : 2;
               \$runtimeGID = is_array(\$runtimeInfo) ? (int) \$runtimeInfo['gid'] : 2;
               \$Server = new HTTP_Server_CLI(Modes::Test);
               \$Server->configure(new Configs(host: '127.0.0.1', port: 65114, workers: 1, user: \$runtimeUser));
               \$confirm = (fn (string \$base, int \$uid): array => \$this->confirm(\$base, \$uid))
                  ->bindTo(\$Server, TCP_Server_CLI::class);
               \$rootState = @lstat('/');
               \$rootUID = is_array(\$rootState) ? (int) \$rootState['uid'] : 0;
               try {
                  \$chownedParent = @chown('{$nobodyParent}', 65534);
                  Context::bind('NobodyTrust', '{$nobodyStorage}/');
                  [\$falseCause, \$falsePinned] = \$confirm('{$nobodyStorage}/', \$runtimeUID);

                  \$chownedStorage = @chown('{$nobodyStorage}', \$runtimeUID) && @chgrp('{$nobodyStorage}', \$runtimeGID);
                  [\$trueCause, \$truePinned] = \$confirm('{$nobodyStorage}/', \$runtimeUID);

                  echo json_encode([
                     'rootUID' => \$rootUID,
                     'runtimeUser' => \$runtimeUser,
                     'chownedParent' => \$chownedParent,
                     'falseCause' => \$falseCause,
                     'falsePinned' => \$falsePinned,
                     'chownedStorage' => \$chownedStorage,
                     'trueCause' => \$trueCause,
                     'truePinned' => \$truePinned,
                  ]);
               }
               finally {
                  @chown('{$nobodyStorage}', 0);
                  @chgrp('{$nobodyStorage}', 0);
                  @chown('{$nobodyParent}', 0);
               }
               PHP;
               [$trustData, $trustRaw] = $spawn(
                  "{$base}/unused-kit-storage",
                  $trustCode,
                  asRoot: true,
                  unshareFlags: '--user --map-root-user --map-auto'
               );
               $trustUser = is_array($trustData) ? (string) ($trustData['runtimeUser'] ?? 'daemon') : 'daemon';
               yield assert(
                  assertion: is_array($trustData)
                     && ($trustData['rootUID'] ?? 0) === 65534
                     && ($trustData['chownedParent'] ?? false) === true
                     && str_contains((string) ($trustData['falseCause'] ?? ''), "ancestor {$nobodyParent} is owned by uid 65534")
                     && array_key_exists('falsePinned', $trustData) && $trustData['falsePinned'] === null
                     && ($trustData['chownedStorage'] ?? false) === true
                     && str_contains((string) ($trustData['trueCause'] ?? ''), "ancestor {$nobodyParent} is owned by uid 65534 (expected root or {$trustUser})")
                     && array_key_exists('truePinned', $trustData) && $trustData['truePinned'] === null,
                  description: "Demotable::confirm()/trust() rejects a mapped 0755 UID 65534 ancestor under --map-auto when \$sawRuntimeOwner is false and true ({$trustRaw})"
               );
            }
            else {
               yield (new Assertion(
                  description: 'Demotable::trust() mapped UID 65534 leg: unshare --user --map-root-user --map-auto unavailable'
               ))->skip();
            }
         }
         else {
            yield (new Assertion(
               description: 'Demotable Context::$root non-root ownership, runtime-owned root, and pinned drift legs: root chown capability unavailable'
            ))->skip();
         }

         // census() under Context::$root (healthy creation + symlink refusal with Context::$reason and local prefix)
         $localCensusCode = <<<PHP
         use Bootgly\ABI\Context;
         use Bootgly\ACI\Logs\Data\Display;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

         Display::show(Display::NONE);
         Context::bind('LocalCensus', '{$localStorage}/');
         \$Server = new HTTP_Server_CLI(Modes::Test);
         \$Server->configure(new Configs(host: '127.0.0.1', port: 65115, workers: 1));
         HTTP_Server_CLI::\$metrics = '/metrics';
         \$censusMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'census');
         \$censusMethod->invoke(\$Server);
         \$obsDir = '{$localStorage}/observability/' . basename(\$Server->Process->State->pidFile, '.json');
         \$obsStat = @lstat(\$obsDir);
         echo json_encode([
            'obsDir' => \$obsDir,
            'obsMode' => is_array(\$obsStat) ? ((int) \$obsStat['mode'] & 0o777) : -1,
         ]);
         PHP;
         [$localCensusData, $localCensusRaw, $localCensusExit] = $spawn("{$base}/unused-kit-storage", $localCensusCode);

         $symLocalParent = "{$base}/sym-local-parent";
         $symLocalOutside = "{$base}/sym-local-outside";
         $symLocalStorage = "{$symLocalParent}/storage";
         mkdir($symLocalParent, 0755, true);
         mkdir($symLocalOutside, 0700, true);
         symlink($symLocalOutside, $symLocalStorage);
         $symLocalCensusCode = <<<PHP
         use Bootgly\ABI\Context;
         use Bootgly\ACI\Logs\Data\Display;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

         Display::show(Display::NONE);
         Context::bind('LocalSymCensus', '{$symLocalStorage}/');
         \$Server = new HTTP_Server_CLI(Modes::Test);
         \$Server->configure(new Configs(host: '127.0.0.1', port: 65116, workers: 1));
         HTTP_Server_CLI::\$metrics = '/metrics';
         \$censusMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'census');
         \$censusMethod->invoke(\$Server);
         PHP;
         [, $symLocalCensusRaw, $symLocalCensusExit] = $spawn("{$base}/unused-kit-storage", $symLocalCensusCode);
         $symLocalOutsideEntries = array_values(array_diff((array) @scandir($symLocalOutside), ['.', '..']));

         yield assert(
            assertion: $localCensusExit === 0
               && is_array($localCensusData)
               && ($localCensusData['obsMode'] ?? -1) === 0o700
               && $symLocalCensusExit === 1
               && str_contains($symLocalCensusRaw, 'Server not started:')
               && str_contains($symLocalCensusRaw, "{$symLocalStorage}/observability")
               && str_contains($symLocalCensusRaw, 'could not be prepared safely')
               && str_contains($symLocalCensusRaw, 'symbolic link')
               && $symLocalOutsideEntries === [],
            description: "census() under Context::\$root creates local observability/<instance> (0700) and refuses symlinked local storage with Context::\$reason and local prefix ({$localCensusRaw}; sym={$symLocalCensusRaw})"
         );

         // own() under Context::$root (refuses $localRoot, ancestors, and 01775 $localRoot; allows safe targets inside)
         if ($ownRootFlags !== null) {
            $ownLocalParent = "{$base}/own-local-proj";
            $ownLocalStorage = "{$ownLocalParent}/storage";
            $ownLocalTarget = "{$ownLocalStorage}/security/tls";
            mkdir($ownLocalTarget, 0700, true);
            $ownLocalStickyParent = "{$base}/own-local-sticky";
            $ownLocalStickyStorage = "{$ownLocalStickyParent}/storage";
            $ownLocalStickyTarget = "{$ownLocalStickyStorage}/security/tls";
            mkdir($ownLocalStickyTarget, 0700, true);

            $ownLocalCode = <<<PHP
            use Bootgly\ABI\Context;
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;

            Display::show(Display::NONE);
            \$userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
            \$runtimeUser = is_array(\$userInfo) ? (string) \$userInfo['name'] : 'daemon';
            \$runtimeUID = is_array(\$userInfo) ? (int) \$userInfo['uid'] : 2;
            \$uidOf = static function (string \$path): int {
               clearstatcache(true, \$path);
               \$stat = @lstat(\$path);

               return is_array(\$stat) ? (int) \$stat['uid'] : -1;
            };
            \$restore = static function (string \$path) use (&\$restore): void {
               if (is_link(\$path)) {
                  @lchown(\$path, 0);
                  @lchgrp(\$path, 0);
                  return;
               }
               if (is_dir(\$path)) {
                  @lchown(\$path, 0);
                  @lchgrp(\$path, 0);
                  @chmod(\$path, 0755);
                  foreach (array_diff((array) @scandir(\$path), ['.', '..']) as \$entry) {
                     \$restore("{\$path}/{\$entry}");
                  }
                  return;
               }
               if (file_exists(\$path)) {
                  @lchown(\$path, 0);
                  @lchgrp(\$path, 0);
               }
            };

            try {
               chmod('{$ownLocalParent}', 0755);
               chmod('{$ownLocalStorage}', 0755);
               chmod('{$ownLocalStorage}/security', 0755);
               chmod('{$ownLocalTarget}', 0700);
               chmod('{$ownLocalStickyParent}', 0755);
               chmod('{$ownLocalStickyStorage}', 01775);
               chmod('{$ownLocalStickyStorage}/security', 0755);
               chmod('{$ownLocalStickyTarget}', 0700);

               Context::bind('OwnLocal', '{$ownLocalStorage}/');
               \$Server = new HTTP_Server_CLI(Modes::Test);
               \$Server->configure(new Configs(host: '127.0.0.1', port: 65117, workers: 1, user: \$runtimeUser));
               \$own = new ReflectionMethod(HTTP_Server_CLI::class, 'own');

               \$refusedRoot = \$own->invoke(\$Server, '{$ownLocalStorage}') === false;
               \$refusedParent = \$own->invoke(\$Server, '{$ownLocalParent}') === false;
               \$refusedBase = \$own->invoke(\$Server, '{$base}') === false;
               \$handedTarget = \$own->invoke(\$Server, '{$ownLocalTarget}') === true;
               \$parentUID = \$uidOf('{$ownLocalParent}');
               \$storageUID = \$uidOf('{$ownLocalStorage}');
               \$securityUID = \$uidOf('{$ownLocalStorage}/security');
               \$targetUID = \$uidOf('{$ownLocalTarget}');

               Context::bind('OwnLocalSticky', '{$ownLocalStickyStorage}/');
               \$refusedStickyRoot = \$own->invoke(\$Server, '{$ownLocalStickyTarget}') === false;

               echo json_encode([
                  'runtimeUID' => \$runtimeUID,
                  'refusedRoot' => \$refusedRoot,
                  'refusedParent' => \$refusedParent,
                  'refusedBase' => \$refusedBase,
                  'handedTarget' => \$handedTarget,
                  'parentUID' => \$parentUID,
                  'storageUID' => \$storageUID,
                  'securityUID' => \$securityUID,
                  'targetUID' => \$targetUID,
                  'refusedStickyRoot' => \$refusedStickyRoot,
               ]);
            }
            finally {
               \$restore('{$ownLocalParent}');
               \$restore('{$ownLocalStickyParent}');
            }
            PHP;
            [$ownLocalData, $ownLocalRaw] = $spawn(
               "{$base}/unused-kit-storage",
               $ownLocalCode,
               asRoot: $ownAsRoot,
               unshareFlags: $ownRootFlags
            );

            yield assert(
               assertion: is_array($ownLocalData)
                  && ($ownLocalData['refusedRoot'] ?? false) === true
                  && ($ownLocalData['refusedParent'] ?? false) === true
                  && ($ownLocalData['refusedBase'] ?? false) === true
                  && ($ownLocalData['handedTarget'] ?? false) === true
                  && ($ownLocalData['parentUID'] ?? -1) === 0
                  && ($ownLocalData['storageUID'] ?? -1) === 0
                  && ($ownLocalData['securityUID'] ?? -1) === ($ownLocalData['runtimeUID'] ?? -2)
                  && ($ownLocalData['targetUID'] ?? -1) === ($ownLocalData['runtimeUID'] ?? -2)
                  && ($ownLocalData['refusedStickyRoot'] ?? false) === true,
               description: "HTTP_Server_CLI::own() under Context::\$root refuses localRoot, ancestors, and 01775 localRoot while handing safe targets inside ({$ownLocalRaw})"
            );
         }
         else {
            yield (new Assertion(
               description: 'HTTP_Server_CLI::own() Context::$root leg: root chown capability unavailable'
            ))->skip();
         }

         // Real setfacl -d check for Downloads::open() (with canary proving FS honors default ACL)
         $aclDownloadsDir = "{$base}/acl-downloads";
         mkdir($aclDownloadsDir, 0700, true);
         $aclReady = false;
         if (trim((string) shell_exec('command -v setfacl 2>/dev/null')) !== '') {
            $aclOut = [];
            $aclRc = 1;
            @exec('setfacl -d -m u::rwX,g::rwX,o::rX ' . escapeshellarg($aclDownloadsDir) . ' 2>/dev/null', $aclOut, $aclRc);
            if ($aclRc === 0) {
               $canaryFile = "{$aclDownloadsDir}/.acl-canary";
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
               $aclReady = ($canaryMode & 0077) !== 0;
            }
         }
         if ($aclReady === true) {
            $aclCounterCode = <<<PHP
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;

            \$counter = '{$aclDownloadsDir}/srv.lock.downloads';
            \$ok = Downloads::init(path: \$counter);
            clearstatcache(true, \$counter);
            \$stat = @lstat(\$counter);
            \$mode = is_array(\$stat) ? ((int) \$stat['mode'] & 0777) : -1;
            Downloads::destroy();
            echo json_encode(['ok' => \$ok, 'mode' => \$mode]);
            PHP;
            [$aclCounterData, $aclCounterRaw] = $spawn("{$base}/unused-kit-storage", $aclCounterCode);
            yield assert(
               assertion: is_array($aclCounterData)
                  && ($aclCounterData['ok'] ?? false) === true
                  && ($aclCounterData['mode'] ?? -1) === 0600,
               description: "Downloads::open() clamps exclusive counter inode to 0600 under real setfacl -d default ACL ({$aclCounterRaw})"
            );
         }
         else {
            yield (new Assertion(
               description: 'Downloads::open() default ACL leg: setfacl unavailable or filesystem refused/ignored default ACLs'
            ))->skip();
         }
      }
      finally {
         Logger::$Sinks = $savedSinks;
         Context::reset();
         $purge("{$storage}/projects/{$slugA}");
         if ($usedMapAuto && is_dir($base)) {
            $restoreCmd = escapeshellarg('chown -hR 0:0 "$0" 2>/dev/null || chown -R 0 "$0" 2>/dev/null || true');
            $escapedBase = escapeshellarg($base);
            @exec("unshare --user --map-root-user --map-auto sh -c {$restoreCmd} {$escapedBase} >/dev/null 2>&1");
         }
         $purge($base);
      }
   }
);
