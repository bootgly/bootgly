<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\Preflight;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs as TCPConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs as HTTPConfigs;


return new Test(
   description: 'TCP/HTTP server v1.6.0-beta.4 Cluster B: boot-fork child exit (56), tick-based btime-immune key/preflight/vet sweep + legacy fallback (57/R1-05/R1-07), symlink TMPDIR key sweep (51), tmpfile cleanup with open sockets/pipes/data streams (59/R1-01), live AutoTLS Tier 2 helper bind-lock release (60/R1-03), unseeded AutoTLS options/path preflight + RO TLS-13 reload + vet cleanup (42/R1-05/R1-06), symlink-flip deploy + preflight/drain/hardlink flip guards (58-TCP/R1-02/R1-04), and mid-preflight file drift retry cap (48)',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $isRoot = posix_geteuid() === 0;
      $runtimeUser = null;
      $runtimeUid = posix_geteuid();
      $runtimeGid = posix_getegid();
      if ($isRoot) {
         $info = posix_getpwnam('bootgly') ?: posix_getpwnam('nobody');
         if (is_array($info)) {
            $runtimeUser = $info['name'];
            $runtimeUid = (int) $info['uid'];
            $runtimeGid = (int) $info['gid'];
         }
      }
      // ! When running as root inside a container, `Temporaries::reserve()`
      //   lives under `0700 /tmp/bootgly-tests-0`, which demoted server
      //   processes cannot traverse. Use a dedicated `0755` root directly under
      //   the temp dir and remove it unconditionally in `finally`.
      if ($isRoot) {
         $root = rtrim(sys_get_temp_dir(), '/') . '/bootgly-b4-' . getmypid() . '-' . bin2hex(random_bytes(6));
         mkdir($root, 0755, true);
         @chmod($root, 0755);
      }
      else {
         $root = Temporaries::reserve('tcp-beta4-cluster-b');
      }

      $autoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $userNamed = $isRoot && $runtimeUser !== null ? "user: '{$runtimeUser}'," : '';
      $userArray = $isRoot && $runtimeUser !== null ? "'user' => '{$runtimeUser}'," : '';

      $Own = static function (string $dir, int $mode = 0700) use ($isRoot, $runtimeUid, $runtimeGid): void {
         if (is_dir($dir) === false) {
            mkdir($dir, $mode, true);
         }
         @chmod($dir, $mode);
         if ($isRoot) {
            @chown($dir, $runtimeUid);
            @chgrp($dir, $runtimeGid);
         }
      };

      $SetWritable = static function (string $path, bool $writable) use (&$SetWritable): void {
         if (is_link($path)) {
            return;
         }
         if (is_dir($path) === false) {
            $st = @lstat($path);
            if (is_array($st)) {
               $mode = (int) $st['mode'] & 0777;
               @chmod($path, $writable ? ($mode | 0200) : ($mode & ~0222));
            }
            return;
         }
         if ($writable) {
            $st = @lstat($path);
            if (is_array($st)) {
               @chmod($path, ((int) $st['mode'] & 0777) | 0700);
            }
         }
         foreach (@scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            $SetWritable("{$path}/{$entry}", $writable);
         }
         if ($writable === false) {
            $st = @lstat($path);
            if (is_array($st)) {
               @chmod($path, ((int) $st['mode'] & 0777) & ~0222);
            }
         }
      };

      $Remove = static function (string $path) use (&$Remove): void {
         if (is_link($path) || is_dir($path) === false) {
            @chmod($path, 0600);
            @unlink($path);
            return;
         }
         @chmod($path, 0700);
         foreach (@scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            $Remove("{$path}/{$entry}");
         }
         @rmdir($path);
      };

      $Ask = static function (int $port, string $path = '/', bool $TLS = false, string $host = '127.0.0.1', float $readTimeout = 3.0): string {
         $target = $TLS ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";
         $Ctx = $TLS
            ? stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]])
            : stream_context_create();
         $S = @stream_socket_client($target, $c, $m, min(1.0, $readTimeout), STREAM_CLIENT_CONNECT, $Ctx);
         if ($S === false) {
            return '';
         }
         $sec = (int) floor($readTimeout);
         $usec = (int) (($readTimeout - $sec) * 1_000_000);
         stream_set_timeout($S, $sec, $usec);
         @fwrite($S, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
         $raw = (string) @stream_get_contents($S);
         fclose($S);
         $sep = strpos($raw, "\r\n\r\n");

         return $sep !== false ? trim(substr($raw, $sep + 4)) : '';
      };

      $Stop = static function (mixed $Proc): void {
         if (is_resource($Proc) === false) {
            return;
         }
         $status = proc_get_status($Proc);
         if ($status['running'] && $status['pid'] > 0) {
            @posix_kill($status['pid'], SIGINT);
            $dl = hrtime(true) + 4_000_000_000;
            while (proc_get_status($Proc)['running'] && hrtime(true) < $dl) {
               usleep(50_000);
            }
            if (proc_get_status($Proc)['running']) {
               proc_terminate($Proc, SIGKILL);
            }
         }
         proc_close($Proc);
      };

      $ports = [];
      for ($i = 0; $i < 19; $i++) {
         $ports[] = Ports::reserve('tcp');
      }
      [
         $p56,
         $p51, $p51Gate,
         $p59,
         $p60, $p60Live, $p60Gate,
         $p42A, $p42AGate, $p42B, $p42BGate, $p42Ro, $p42RoGate,
         $p58, $p58Flip, $p58Drain, $p58Eacces,
         $p48, $p48Cap
      ] = $ports;

      $RefTcp = new ReflectionClass(TCP_Server_CLI::class);
      $RefSweep = $RefTcp->getMethod('sweep');
      $RefPlace = $RefTcp->getMethod('place');
      $RefReceive = $RefTcp->getMethod('receive');
      $RefUnlock = $RefTcp->getMethod('unlock');

      try {
         // ================================================================
         // # 1) Item 56: Boot-time pcntl_fork() child exits normally during preflight
         // ================================================================
         mkdir("{$root}/st56", 0755, true);
         $Own("{$root}/out56", 0700);
         $srv56 = "{$root}/srv56.php";
         $log56 = "{$root}/56.log";
         $childExit56 = "{$root}/out56/56-child.txt";
         file_put_contents($srv56, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st56');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$pid = pcntl_fork();
         if (\$pid === 0) {
            exit(0);
         }
         pcntl_waitpid(\$pid, \$status);
         if (pcntl_wifexited(\$status) === false || pcntl_wexitstatus(\$status) !== 0) {
            throw new RuntimeException('boot helper child did not exit 0');
         }
         // Also prove non-zero child exit codes are preserved verbatim
         \$pid2 = pcntl_fork();
         if (\$pid2 === 0) {
            exit(7);
         }
         pcntl_waitpid(\$pid2, \$status2);
         if (pcntl_wifexited(\$status2) === false || pcntl_wexitstatus(\$status2) !== 7) {
            throw new RuntimeException('boot helper child exit 7 was lost');
         }
         file_put_contents('{$childExit56}', 'ok');
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p56}, workers: 1, {$userNamed}));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send((string) getmypid()));
         \$Server->start();
         PHP);
         @chmod($srv56, 0644);

         $Proc56 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv56],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log56, 'w'], 2 => ['file', $log56, 'a']],
            $pipes56,
            BOOTGLY_ROOT_BASE
         );
         $pid56 = is_resource($Proc56) ? (int) proc_get_status($Proc56)['pid'] : 0;
         $item56Ok = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $wBefore = '';
            while (hrtime(true) < $dl && ($wBefore = $Ask($p56)) === '') {
               usleep(50_000);
            }
            @unlink($childExit56);
            posix_kill($pid56, SIGUSR2);
            $dlR = hrtime(true) + 10_000_000_000;
            $wAfter = $wBefore;
            while (hrtime(true) < $dlR) {
               $cur = $Ask($p56);
               if ($cur !== '' && $cur !== $wBefore) {
                  $wAfter = $cur;
                  break;
               }
               usleep(50_000);
            }
            $log56Text = (string) @file_get_contents($log56);
            $item56Ok = $wBefore !== ''
               && $wAfter !== ''
               && $wAfter !== $wBefore
               && is_file($childExit56)
               && str_contains($log56Text, 'Reload aborted') === false;
         }
         finally {
            $Stop($Proc56);
         }

         yield assert(
            assertion: $item56Ok,
            description: 'Item 56: boot-time pcntl_fork() child exits with its true status code during preflight so SIGUSR2 reloads cleanly'
         );

         // ================================================================
         // # 2) Item 57 + R1-05 + R1-07: Monotonic tick-based TLS/preflight/vet naming, sweep & receive
         // ================================================================
         $selfPid = posix_getpid();
         $selfTick = Preflight::tick($selfPid);
         $tickValid = is_int($selfTick) && $selfTick >= 0
            && Preflight::tick(0) === null
            && Preflight::tick(-1) === null
            && Preflight::tick(99999999) === null;

         // place() embeds {$pid}-{$tick}-{$hex32}
         $K57 = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
         $CSR57 = openssl_csr_new(['commonName' => 'localhost'], $K57, ['digest_alg' => 'sha256']);
         $X57 = openssl_csr_sign($CSR57, null, $K57, 1, ['digest_alg' => 'sha256']);
         $cert57 = '';
         $key57 = '';
         openssl_x509_export($X57, $cert57);
         openssl_pkey_export($K57, $key57);

         $shelf57 = "{$root}/shelf57";
         mkdir($shelf57, 0700, true);
         $SweepHost57 = new class($shelf57) extends TCP_Server_CLI {
            // * Data
            public static string $forcedShelf = '';

            public function __construct (string $shelf)
            {
               self::$forcedShelf = $shelf;
            }
            protected static function shelve (): array
            {
               return [self::$forcedShelf];
            }
         };

         /** @var null|array{directory:string,files:array<int,string>,handles:array<int,resource>,owner:int} $placed57 */
         $placed57 = $RefPlace->invoke($SweepHost57, $cert57, $key57);
         $placedPatternOk = is_array($placed57)
            && preg_match('/^bootgly-tls-' . $selfPid . '-' . $selfTick . '-[a-f0-9]{32}$/D', basename($placed57['directory'])) === 1;
         if (is_array($placed57)) {
            $RefTcp->getMethod('release')->invoke($SweepHost57, $placed57);
         }

         // Sweep preserves tick-matched dir even with ancient mtime (immune to btime/clock jump),
         // deletes wrong-tick dir even with fresh mtime (PID reuse), and preserves live legacy beta.3 dir
         $liveTickDir = "{$shelf57}/bootgly-tls-{$selfPid}-{$selfTick}-" . bin2hex(random_bytes(16));
         $staleTickDir = "{$shelf57}/bootgly-tls-{$selfPid}-" . (($selfTick ?? 0) + 99999) . '-' . bin2hex(random_bytes(16));
         $legacyLiveDir = "{$shelf57}/bootgly-tls-{$selfPid}-" . bin2hex(random_bytes(16));
         foreach ([$liveTickDir, $staleTickDir, $legacyLiveDir] as $d) {
            mkdir($d, 0700);
            file_put_contents("{$d}/certificate.pem", 'pem');
            chmod($d, 0500);
         }
         $ancient = time() - 3600;
         @touch($liveTickDir, $ancient, $ancient);

         // R1-05 + R1-07: Preflight::sweep() covers BOTH bootgly-preflight-* and bootgly-vet-*
         $preLiveTick = "{$shelf57}/bootgly-preflight-{$selfPid}-{$selfTick}-" . bin2hex(random_bytes(8));
         $preWrongTick = "{$shelf57}/bootgly-preflight-{$selfPid}-" . (($selfTick ?? 0) + 88888) . '-' . bin2hex(random_bytes(8));
         $preLegacyLive = "{$shelf57}/bootgly-preflight-{$selfPid}-" . bin2hex(random_bytes(8));
         $preLegacyDead = "{$shelf57}/bootgly-preflight-99999998-" . bin2hex(random_bytes(8));
         foreach ([$preLiveTick, $preWrongTick, $preLegacyLive, $preLegacyDead] as $d) {
            mkdir($d, 0700);
            file_put_contents("{$d}/prepend.php", "<?php\n");
         }
         @touch($preLiveTick, $ancient, $ancient);

         $vetLiveTick = "{$shelf57}/bootgly-vet-{$selfPid}-{$selfTick}-" . bin2hex(random_bytes(8));
         $vetWrongTick = "{$shelf57}/bootgly-vet-{$selfPid}-" . (($selfTick ?? 0) + 77777) . '-' . bin2hex(random_bytes(8));
         $vetLegacyLive = "{$shelf57}/bootgly-vet-{$selfPid}-" . bin2hex(random_bytes(8));
         $vetLegacyDead = "{$shelf57}/bootgly-vet-99999997-" . bin2hex(random_bytes(8));
         foreach ([$vetLiveTick, $vetWrongTick, $vetLegacyLive, $vetLegacyDead] as $d) {
            mkdir($d, 0700);
            file_put_contents("{$d}/openssl.cnf", "[req]\n");
            file_put_contents("{$d}/probe.pem", "pem\n");
         }
         @touch($vetLiveTick, $ancient, $ancient);

         $RefSweep->invoke($SweepHost57);
         $sweep57Ok = is_dir($liveTickDir)
            && is_dir($staleTickDir) === false
            && is_dir($legacyLiveDir);
         $sweepPreVetOk = is_dir($preLiveTick)
            && is_dir($preWrongTick) === false
            && is_dir($preLegacyLive)
            && is_dir($preLegacyDead) === false
            && is_dir($vetLiveTick)
            && is_dir($vetWrongTick) === false
            && is_dir($vetLegacyLive)
            && is_dir($vetLegacyDead) === false;
         foreach ([
            $liveTickDir, $staleTickDir, $legacyLiveDir,
            $preLiveTick, $preWrongTick, $preLegacyLive, $preLegacyDead,
            $vetLiveTick, $vetWrongTick, $vetLegacyLive, $vetLegacyDead
         ] as $d) {
            $Remove($d);
         }

         // R1-07: Pin that Preflight::prove() creates tick-stamped bootgly-preflight-{pid}-{tick}-{hex16}
         $probe57App = "{$root}/probe57-pre.php";
         $probe57Out = "{$root}/probe57-pre.txt";
         file_put_contents($probe57App, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         require '{$autoboot}';
         \$found = '';
         foreach (get_included_files() as \$f) {
            if (basename(\$f) === 'prepend.php') {
               \$found = basename(dirname(\$f));
               break;
            }
         }
         file_put_contents('{$probe57Out}', \$found);
         Bootgly\WPI\Interfaces\Preflight::endorse(static fn (): null => null);
         PHP);
         $probe57Res = Preflight::prove(
            binary: PHP_BINARY,
            options: ['-d', 'opcache.jit=0'],
            argv: [$probe57App],
            directory: $root,
            timeout: 5,
            timeoutProperty: 'TCP_Server_CLI::$preflightTimeout',
            shelves: [$shelf57],
            stripEnv: [],
            Cleanup: static function (): void {},
            Stopping: static fn (): bool => false,
            Pulse: null,
            Log: static function (string $_): void {}
         );
         $preDirName = is_file($probe57Out) ? trim((string) file_get_contents($probe57Out)) : '';
         $proveTickNamedOk = is_array($probe57Res)
            && preg_match('/^bootgly-preflight-' . $selfPid . '-' . $selfTick . '-[a-f0-9]{16}$/D', $preDirName) === 1;

         // receive() accepts matching-tick & legacy beta.3 artifact dirs, rejects wrong-tick dirs
         $recvShelf = "{$root}/recv57";
         mkdir($recvShelf, 0700, true);
         $recvGoodTick = "{$recvShelf}/bootgly-tls-{$selfPid}-{$selfTick}-" . str_repeat('a', 32);
         $recvLegacy = "{$recvShelf}/bootgly-tls-{$selfPid}-" . str_repeat('b', 32);
         $recvWrongTick = "{$recvShelf}/bootgly-tls-{$selfPid}-" . (($selfTick ?? 0) + 77777) . '-' . str_repeat('c', 32);
         foreach ([$recvGoodTick, $recvLegacy, $recvWrongTick] as $d) {
            mkdir($d, 0700);
            file_put_contents("{$d}/certificate.pem", 'x');
            chmod($d, 0500);
         }
         $relaySock57 = "{$root}/r57.sock";
         $tok57 = bin2hex(random_bytes(32));
         $rPid57 = pcntl_fork();
         if ($rPid57 === 0) {
            $Srv = stream_socket_server("unix://{$relaySock57}", $ec, $em);
            $Conn = is_resource($Srv) ? @stream_socket_accept($Srv, 5.0) : false;
            if (is_resource($Conn)) {
               fgets($Conn, 128);
               $Sock = socket_import_stream($Conn);
               $Dummy = stream_socket_server('tcp://127.0.0.1:0');
               $DummySock = is_resource($Dummy) ? socket_import_stream($Dummy) : false;
               $payload = json_encode([
                  'batch' => 0,
                  'batches' => 0,
                  'resources' => ['listener.0.0'],
                  'contract' => ['listeners' => [0 => ['host' => '127.0.0.1', 'port' => 19957]]],
                  'artifacts' => [$recvGoodTick, $recvLegacy, $recvWrongTick]
               ]);
               if ($Sock !== false && $DummySock !== false && is_string($payload)) {
                  $frame = pack('N', strlen($payload)) . $payload;
                  @socket_sendmsg($Sock, [
                     'iov' => [$frame],
                     'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$DummySock]]]
                  ], 0);
               }
               usleep(150_000);
               is_resource($Dummy) && fclose($Dummy);
               fclose($Conn);
            }
            is_resource($Srv) && fclose($Srv);
            @unlink($relaySock57);
            exit(0);
         }
         $dlSock57 = hrtime(true) + 2_000_000_000;
         while (file_exists($relaySock57) === false && hrtime(true) < $dlSock57) {
            usleep(10_000);
         }
         $oldHp = getenv('BOOTGLY_RELOAD_HANDOFF_PATH');
         $oldHt = getenv('BOOTGLY_RELOAD_HANDOFF_TOKEN');
         $oldHd = getenv('BOOTGLY_RELOAD_HANDOFF_PID');
         putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$relaySock57}");
         putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$tok57}");
         putenv("BOOTGLY_RELOAD_HANDOFF_PID={$rPid57}");
         $RecvTcp57 = new TCP_Server_CLI(Mode: Modes::Test);
         $RecvTcp57->configure(new TCPConfigs(host: '127.0.0.1', port: 19957, workers: 1));
         $RefReceive->invoke($RecvTcp57);
         pcntl_waitpid($rPid57, $stR57);
         $oldHp === false ? putenv('BOOTGLY_RELOAD_HANDOFF_PATH') : putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$oldHp}");
         $oldHt === false ? putenv('BOOTGLY_RELOAD_HANDOFF_TOKEN') : putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$oldHt}");
         $oldHd === false ? putenv('BOOTGLY_RELOAD_HANDOFF_PID') : putenv("BOOTGLY_RELOAD_HANDOFF_PID={$oldHd}");
         $recv57Ok = is_dir($recvGoodTick) === false
            && is_dir($recvLegacy) === false
            && is_dir($recvWrongTick);
         $Remove($recvWrongTick);

         yield assert(
            assertion: $tickValid && $placedPatternOk && $sweep57Ok && $sweepPreVetOk && $proveTickNamedOk && $recv57Ok,
            description: 'Item 57 + R1-05/R1-07: Preflight::tick() + tick-stamped TLS/preflight/vet dirs resist btime jumps, sweep PID-reused wrong-tick dirs, and stay compatible with legacy beta.3 dirs'
         );

         // ================================================================
         // # 3) Item 51: Symlink TMPDIR cleans sealed TLS key copies on reload & stop
         // ================================================================
         mkdir("{$root}/st51", 0755, true);
         $Own("{$root}/tmp51-real", 0700);
         symlink("{$root}/tmp51-real", "{$root}/tmp51-link");
         $srv51 = "{$root}/srv51.php";
         $log51 = "{$root}/51.log";
         file_put_contents($srv51, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st51');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$p51},
            workers: 2,
            {$userNamed}
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$root}/st51/tls/',
               port: {$p51Gate},
               verify: false,
               allowPrivate: true
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('ok'));
         \$Server->start();
         PHP);
         @chmod($srv51, 0644);
         $env51 = ['TMPDIR' => "{$root}/tmp51-link"] + (array) getenv();
         $Proc51 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv51],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log51, 'w'], 2 => ['file', $log51, 'a']],
            $pipes51,
            BOOTGLY_ROOT_BASE,
            $env51
         );
         $pid51 = is_resource($Proc51) ? (int) proc_get_status($Proc51)['pid'] : 0;
         $item51Ok = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl && $Ask($p51, '/', true) !== 'ok') {
               usleep(100_000);
            }
            $countStart = count(glob("{$root}/tmp51-real/bootgly-tls-*") ?: []);
            $countsMatch = $countStart === 3;
            for ($r = 0; $r < 2; $r++) {
               $mark51 = strlen((string) @file_get_contents($log51));
               posix_kill($pid51, SIGUSR2);
               $dlR = hrtime(true) + 12_000_000_000;
               while (hrtime(true) < $dlR && str_contains(substr((string) @file_get_contents($log51), $mark51), 'Forking 2 workers') === false) {
                  usleep(100_000);
               }
               $dlReady = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < $dlReady && $Ask($p51, '/', true) !== 'ok') {
                  usleep(100_000);
               }
               usleep(300_000);
               $cNow = count(glob("{$root}/tmp51-real/bootgly-tls-*") ?: []);
               if ($cNow !== 3) {
                  $countsMatch = false;
               }
            }
            $Stop($Proc51);
            $Proc51 = null;
            $countEnd = count(glob("{$root}/tmp51-real/bootgly-tls-*") ?: []);
            $item51Ok = $countsMatch && $countEnd === 0;
         }
         finally {
            $Stop($Proc51);
         }

         yield assert(
            assertion: $item51Ok,
            description: 'Item 51: AutoTLS with symlink TMPDIR keeps key copy count constant across reloads and leaves 0 on stop'
         );

         // ================================================================
         // # 4) Item 59 + R1-01: tmpfile() unlinked cleanly even with open sockets, pipes & data: streams at boot
         // ================================================================
         mkdir("{$root}/st59", 0755, true);
         $Own("{$root}/tmp59", 0700);
         $mode59 = "{$root}/mode59.php";
         $srv59 = "{$root}/srv59.php";
         $log59 = "{$root}/59.log";
         file_put_contents($mode59, '<?php return "ok";');
         @chmod($mode59, 0644);
         file_put_contents($srv59, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st59');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         // R1-01: keep wrapper-less streams (TCP socket, UNIX pair, data: stream) open alongside tmpfile()
         \$BootSock = stream_socket_server('tcp://127.0.0.1:0');
         \$BootPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         \$BootData = fopen('data://text/plain,boot59', 'r');
         \$Report = tmpfile();
         \$m = require '{$mode59}';
         if (\$m === 'throw') {
            throw new RuntimeException('boom-59');
         }
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         if (\$m === 'bad-tls') {
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p59}, workers: 1, {$userNamed} secure: ['local_cert' => '/nonexistent/59.pem']));
         }
         else {
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p59}, workers: 1, {$userNamed}));
         }
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send((string) getmypid()));
         \$Server->start();
         PHP);
         @chmod($srv59, 0644);
         $env59 = ['TMPDIR' => "{$root}/tmp59"] + (array) getenv();
         $Proc59 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv59],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log59, 'w'], 2 => ['file', $log59, 'a']],
            $pipes59,
            BOOTGLY_ROOT_BASE,
            $env59
         );
         $pid59 = is_resource($Proc59) ? (int) proc_get_status($Proc59)['pid'] : 0;
         $item59Ok = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $w59 = '';
            while (hrtime(true) < $dl && ($w59 = $Ask($p59)) === '') {
               usleep(50_000);
            }
            $cStart59 = count(glob("{$root}/tmp59/php*") ?: []);

            // Accepted reload #1 (endorse pass path with live socket/pair/data streams)
            posix_kill($pid59, SIGUSR2);
            $dlR = hrtime(true) + 10_000_000_000;
            $w59After = $w59;
            while (hrtime(true) < $dlR) {
               $cur = $Ask($p59);
               if ($cur !== '' && $cur !== $w59) {
                  $w59After = $cur;
                  break;
               }
               usleep(50_000);
            }
            $reloaded59 = $w59 !== '' && $w59After !== '' && $w59After !== $w59;
            $cPass59 = count(glob("{$root}/tmp59/php*") ?: []);

            // Accepted reload #2 (proves count stays pinned at 1 across reloads even after root demotion)
            posix_kill($pid59, SIGUSR2);
            $dlR2 = hrtime(true) + 10_000_000_000;
            $w59After2 = $w59After;
            while (hrtime(true) < $dlR2) {
               $cur = $Ask($p59);
               if ($cur !== '' && $cur !== $w59After) {
                  $w59After2 = $cur;
                  break;
               }
               usleep(50_000);
            }
            $reloaded59b = $w59After !== '' && $w59After2 !== '' && $w59After2 !== $w59After;
            $cPass59b = count(glob("{$root}/tmp59/php*") ?: []);

            // Validation-refused reload (endorse error path)
            $m59 = strlen((string) @file_get_contents($log59));
            file_put_contents($mode59, '<?php return "bad-tls";');
            posix_kill($pid59, SIGUSR2);
            $dlE1 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlE1 && str_contains(substr((string) @file_get_contents($log59), $m59), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $cVetErr59 = count(glob("{$root}/tmp59/php*") ?: []);

            // Exception-refused reload ($prependBase shutdown path with live socket/pair/data streams)
            $m59b = strlen((string) @file_get_contents($log59));
            file_put_contents($mode59, '<?php return "throw";');
            posix_kill($pid59, SIGUSR2);
            $dlE2 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlE2 && str_contains(substr((string) @file_get_contents($log59), $m59b), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $throwSlice59 = substr((string) @file_get_contents($log59), $m59b);
            $cThrow59 = count(glob("{$root}/tmp59/php*") ?: []);

            $Stop($Proc59);
            $Proc59 = null;
            $cEnd59 = count(glob("{$root}/tmp59/php*") ?: []);
            $fullLog59 = (string) @file_get_contents($log59);
            // ! On a root launch, booting() forks the demoted upload-sweep child
            //   (reclaim()), whose normal exit unlinks the initial inherited tmpfile;
            //   after reload (demoted), count is 1 across all pass/error reloads and 0 on stop.
            $item59Ok = $reloaded59
               && $reloaded59b
               && str_contains($fullLog59, 'wrapper_type') === false
               && str_contains($throwSlice59, 'boom-59')
               && ($isRoot ? $cStart59 <= 1 : $cStart59 === 1)
               && $cPass59 === 1
               && $cPass59b === 1
               && $cVetErr59 === 1
               && $cThrow59 === 1
               && $cEnd59 === 0;
         }
         finally {
            $Stop($Proc59);
         }

         yield assert(
            assertion: $item59Ok,
            description: 'Item 59 + R1-01: tmpfile() files unlink cleanly before SIGKILL across pass, vet-error, and throw-error preflights even with open boot-time sockets, pipes, and data: streams'
         );

         // ================================================================
         // # 5) Item 60 + R1-03: unlock() is protected and real AutoTLS attend() releases Tier 2 abstract bind locks
         // ================================================================
         $unlockIsProtected = $RefUnlock->isProtected();
         $tier2ReleasedOk = false;
         $LockTcp60 = $RefTcp->newInstanceWithoutConstructor();
         $LockSock60 = @socket_create(AF_UNIX, SOCK_STREAM, 0);
         if ($LockSock60 instanceof Socket) {
            $euid60 = posix_geteuid();
            $abstractName60 = "\0bootgly-tcp-bind-{$euid60}-{$p60}";
            if (@socket_bind($LockSock60, $abstractName60)) {
               $RefPortLocks = $RefTcp->getProperty('portLocks');
               $RefPortLocks->setValue($LockTcp60, [$p60 => $LockSock60]);
               $Pair60 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $c60 = pcntl_fork();
               if ($c60 === 0) {
                  is_array($Pair60) && fclose($Pair60[0]);
                  $RefUnlock->invoke($LockTcp60, false);
                  is_array($Pair60) && fwrite($Pair60[1], '1');
                  is_array($Pair60) && fclose($Pair60[1]);
                  sleep(5);
                  exit(0);
               }
               if ($c60 > 0) {
                  try {
                     is_array($Pair60) && fclose($Pair60[1]);
                     if (is_array($Pair60)) {
                        stream_set_timeout($Pair60[0], 3);
                        fread($Pair60[0], 1);
                        fclose($Pair60[0]);
                     }
                     $RefUnlock->invoke($LockTcp60, true);
                     $Probe60 = @socket_create(AF_UNIX, SOCK_STREAM, 0);
                     $tier2ReleasedOk = $Probe60 instanceof Socket
                        && @socket_bind($Probe60, $abstractName60)
                        && posix_kill($c60, 0);
                     if ($Probe60 instanceof Socket) {
                        socket_close($Probe60);
                     }
                  }
                  finally {
                     @posix_kill($c60, SIGKILL);
                     pcntl_waitpid($c60, $st60);
                  }
               }
            }
            else {
               socket_close($LockSock60);
            }
         }

         // R1-03: End-to-end AutoTLS server running under Tier 2 abstract bind lock
         // (kills mutant 60-attend: removing $this->unlock(release: false) from HTTP_Server_CLI::attend())
         $liveAttendReleasedOk = false;
         $Own("{$root}/st60", 0700);
         $srv60 = "{$root}/srv60.php";
         $log60 = "{$root}/60.log";
         // When running as root, drop the subprocess directly to $runtimeUid BEFORE
         // start() so guard() uses non-root Tier 2 (since /run/user/$runtimeUid is
         // absent in containers or when using `nobody`), never /run/bootgly.
         $drop60 = '';
         $targetUid60 = posix_geteuid();
         if ($isRoot) {
            $nobodyInfo = posix_getpwnam('nobody');
            $dropUid60 = is_array($nobodyInfo) ? (int) $nobodyInfo['uid'] : $runtimeUid;
            $dropGid60 = is_array($nobodyInfo) ? (int) $nobodyInfo['gid'] : $runtimeGid;
            @chown("{$root}/st60", $dropUid60);
            @chgrp("{$root}/st60", $dropGid60);
            $targetUid60 = $dropUid60;
            $drop60 = "posix_setgid({$dropGid60}); posix_setuid({$dropUid60});";
         }
         file_put_contents($srv60, <<<PHP
         <?php
         {$drop60}
         putenv('XDG_RUNTIME_DIR');
         unset(\$_SERVER['XDG_RUNTIME_DIR']);
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st60');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$p60Live},
            workers: 1,
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$root}/st60/tls/',
               port: {$p60Gate},
               verify: false,
               allowPrivate: true
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('ok60'));
         \$Server->start();
         PHP);
         @chmod($srv60, 0644);

         $env60 = (array) getenv();
         unset($env60['XDG_RUNTIME_DIR']);
         // If /run/user/$targetUid60 does not exist, guard() naturally selects Tier 2 abstract sockets.
         // If it exists on a desktop host, also verify via direct HTTP_Server_CLI::guard() -> attend() below.
         $Proc60 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv60],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log60, 'w'], 2 => ['file', $log60, 'a']],
            $pipes60,
            BOOTGLY_ROOT_BASE,
            $env60
         );
         try {
            $dl60 = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl60 && $Ask($p60Live, '/', true) !== 'ok60') {
               usleep(100_000);
            }
            $served60 = $Ask($p60Live, '/', true) === 'ok60';
            $unixTable = (string) @file_get_contents('/proc/net/unix');
            $needle60 = "@bootgly-tcp-bind-{$targetUid60}-{$p60Live}";
            $noStuckUnix = str_contains($unixTable, $needle60) === false;
            $ProbeLive60 = @socket_create(AF_UNIX, SOCK_STREAM, 0);
            $canBindNow = $ProbeLive60 instanceof Socket
               && @socket_bind($ProbeLive60, "\0bootgly-tcp-bind-{$targetUid60}-{$p60Live}");
            if ($ProbeLive60 instanceof Socket) {
               socket_close($ProbeLive60);
            }
            $liveAttendReleasedOk = $served60 && $noStuckUnix && $canBindNow;
         }
         finally {
            $Stop($Proc60);
         }

         // Desktop fallback pin when /run/user/$targetUid60 exists: directly invoke
         // HTTP_Server_CLI::guard() -> attend() while holding a Tier 2 abstract lock
         $directAttendReleasedOk = true;
         if (is_dir("/run/user/{$targetUid60}")) {
            $directAttendReleasedOk = false;
            $p60Direct = Ports::reserve('tcp');
            $p60DirectGate = Ports::reserve('tcp');
            $Own("{$root}/st60d", 0700);
            $DirectHttp = new HTTP_Server_CLI(Mode: Modes::Test);
            $DirectHttp->configure(new HTTPConfigs(
               host: '127.0.0.1',
               port: $p60Direct,
               workers: 1,
               user: $isRoot ? $runtimeUser : null,
               AutoTLS: new AutoTLS(
                  domains: ['localhost'],
                  email: 'a@b.test',
                  directory: 'https://127.0.0.1:1/directory',
                  path: "{$root}/st60d/tls/",
                  port: $p60DirectGate,
                  verify: false,
                  allowPrivate: true
               )
            ));
            $DirectSock = @socket_create(AF_UNIX, SOCK_STREAM, 0);
            $DirectGate = @stream_socket_server("tcp://127.0.0.1:{$p60DirectGate}");
            if ($DirectSock instanceof Socket && is_resource($DirectGate)) {
               $directName = "\0bootgly-tcp-bind-" . posix_geteuid() . "-{$p60Direct}";
               if (@socket_bind($DirectSock, $directName)) {
                  $RefHttp = new ReflectionClass(HTTP_Server_CLI::class);
                  $RefTcp->getProperty('portLocks')->setValue($DirectHttp, [$p60Direct => $DirectSock]);
                  $RefHttp->getProperty('Gate')->setValue($DirectHttp, $DirectGate);
                  try {
                     $RefHttp->getMethod('guard')->invoke($DirectHttp);
                     $RefUnlock->invoke($DirectHttp, true);
                     $helperPid60 = (int) $RefHttp->getProperty('helper')->getValue($DirectHttp);
                     $Check60 = @socket_create(AF_UNIX, SOCK_STREAM, 0);
                     $directAttendReleasedOk = $helperPid60 > 1
                        && posix_kill($helperPid60, 0)
                        && $Check60 instanceof Socket
                        && @socket_bind($Check60, $directName);
                     if ($Check60 instanceof Socket) {
                        socket_close($Check60);
                     }
                  }
                  finally {
                     $RefHttp->getMethod('halt')->invoke($DirectHttp);
                  }
               }
               else {
                  socket_close($DirectSock);
                  fclose($DirectGate);
               }
            }
         }

         yield assert(
            assertion: $unlockIsProtected && $tier2ReleasedOk && $liveAttendReleasedOk && $directAttendReleasedOk,
            description: 'Item 60 + R1-03: TCP_Server_CLI::unlock() is protected and live AutoTLS HTTP-01 helper attend() releases Tier 2 abstract bind-lock sockets'
         );

         // ================================================================
         // # 6) Item 42 + R1-05 + R1-06: Unseeded AutoTLS options/path preflight, vet cleanup & RO TLS-13 reload
         // ================================================================
         mkdir("{$root}/st42a", 0755, true);
         $Own("{$root}/w42a", 0700);
         $Own("{$root}/tmp42", 0700);
         $opts42A = "{$root}/opts42a.php";
         $srv42A = "{$root}/srv42a.php";
         $log42A = "{$root}/42a.log";
         $tlsPath42A = "{$root}/w42a/unseeded-tls/";
         $roParent42 = "{$root}/ro-parent-42";
         mkdir($roParent42, 0500, true);
         $unwritablePath42 = $isRoot ? '/nao/pode/' : "{$roParent42}/tls/";
         file_put_contents($opts42A, '<?php return [];');
         @chmod($opts42A, 0644);
         file_put_contents($srv42A, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st42a');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$extra = require '{$opts42A}';
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(...['host' => '127.0.0.1', 'port' => {$p42A}, 'workers' => 1, {$userArray} ...\$extra]));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('ok'));
         \$Server->start();
         PHP);
         @chmod($srv42A, 0644);
         $env42A = ['TMPDIR' => "{$root}/tmp42"] + (array) getenv();
         $Proc42A = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv42A],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log42A, 'w'], 2 => ['file', $log42A, 'a']],
            $pipes42A,
            BOOTGLY_ROOT_BASE,
            $env42A
         );
         $pid42A = is_resource($Proc42A) ? (int) proc_get_status($Proc42A)['pid'] : 0;
         $item42UnseededCiphers = false;
         $item42UnwritablePath = false;
         $item42VetClean = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p42A) !== 'ok') {
               usleep(50_000);
            }
            // Case 1: Enable AutoTLS for the first time with invalid ciphers
            $m1 = strlen((string) @file_get_contents($log42A));
            file_put_contents($opts42A, "<?php return ['AutoTLS' => new Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\AutoTLS(domains: ['localhost'], email: 'a@b.test', directory: 'https://127.0.0.1:1/directory', path: '{$tlsPath42A}', port: {$p42AGate}, verify: false, allowPrivate: true, options: ['ciphers' => 'NADA'])];");
            posix_kill($pid42A, SIGUSR2);
            $dl1 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dl1 && str_contains(substr((string) @file_get_contents($log42A), $m1), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $s1 = substr((string) @file_get_contents($log42A), $m1);
            $item42UnseededCiphers = str_contains($s1, 'Reload aborted:')
               && str_contains($s1, 'OpenSSL handshake probe')
               && $Ask($p42A) === 'ok'
               && is_dir($tlsPath42A) === false;
            // R1-05: Assert zero bootgly-vet-* throwaway dirs leaked after preflight (kills 42-vet-leaks-dir)
            $item42VetClean = (glob("{$root}/tmp42/bootgly-vet-*") ?: []) === [];

            // Case 2: Enable AutoTLS with unwritable path (no directory created)
            $m2 = strlen((string) @file_get_contents($log42A));
            file_put_contents($opts42A, "<?php return ['AutoTLS' => new Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\AutoTLS(domains: ['localhost'], email: 'a@b.test', directory: 'https://127.0.0.1:1/directory', path: '{$unwritablePath42}', port: {$p42AGate}, verify: false, allowPrivate: true)];");
            posix_kill($pid42A, SIGUSR2);
            $dl2 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dl2 && str_contains(substr((string) @file_get_contents($log42A), $m2), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $s2 = substr((string) @file_get_contents($log42A), $m2);
            $item42UnwritablePath = str_contains($s2, 'Reload aborted:')
               && str_contains($s2, 'cannot be prepared')
               && $Ask($p42A) === 'ok'
               && is_dir($unwritablePath42) === false;
         }
         finally {
            $Stop($Proc42A);
            @chmod($roParent42, 0700);
         }

         // Case 3: Existing AutoTLS adding a new domain + invalid ciphers
         mkdir("{$root}/st42b", 0755, true);
         $opts42B = "{$root}/opts42b.php";
         $srv42B = "{$root}/srv42b.php";
         $log42B = "{$root}/42b.log";
         $tlsPath42B = "{$root}/st42b/tls/";
         file_put_contents($opts42B, "<?php return ['domains' => ['localhost'], 'options' => []];");
         @chmod($opts42B, 0644);
         file_put_contents($srv42B, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st42b');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$o = require '{$opts42B}';
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(...[
            'host' => '127.0.0.1',
            'port' => {$p42B},
            'workers' => 1,
            {$userArray}
            'AutoTLS' => new AutoTLS(
               domains: \$o['domains'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$tlsPath42B}',
               port: {$p42BGate},
               verify: false,
               allowPrivate: true,
               options: \$o['options']
            )
         ]));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('ok'));
         \$Server->start();
         PHP);
         @chmod($srv42B, 0644);
         $Proc42B = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv42B],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log42B, 'w'], 2 => ['file', $log42B, 'a']],
            $pipes42B,
            BOOTGLY_ROOT_BASE
         );
         $pid42B = is_resource($Proc42B) ? (int) proc_get_status($Proc42B)['pid'] : 0;
         $item42NewDomainCiphers = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl && $Ask($p42B, '/', true) !== 'ok') {
               usleep(100_000);
            }
            $certsBefore = glob("{$tlsPath42B}certificates/*", GLOB_ONLYDIR) ?: [];
            $mB = strlen((string) @file_get_contents($log42B));
            file_put_contents($opts42B, "<?php return ['domains' => ['localhost', 'b.example.com'], 'options' => ['ciphers' => 'NADA']];");
            posix_kill($pid42B, SIGUSR2);
            $dlB = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlB && str_contains(substr((string) @file_get_contents($log42B), $mB), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $sB = substr((string) @file_get_contents($log42B), $mB);
            $certsAfter = glob("{$tlsPath42B}certificates/*", GLOB_ONLYDIR) ?: [];
            $item42NewDomainCiphers = str_contains($sB, 'Reload aborted:')
               && str_contains($sB, 'OpenSSL handshake probe')
               && $Ask($p42B, '/', true) === 'ok'
               && $certsAfter === $certsBefore;
         }
         finally {
            $Stop($Proc42B);
         }

         // Case 4 (R1-06 / TLS-13): Reload of a read-only AutoTLS store that holds a valid
         // unexpired certificate still succeeds (kills mutant 42-inspect-always)
         mkdir("{$root}/st42ro", 0755, true);
         $tlsPath42Ro = "{$root}/st42ro/tls/";
         $srv42Ro = "{$root}/srv42ro.php";
         $log42Ro = "{$root}/42ro.log";
         file_put_contents($srv42Ro, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st42ro');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$p42Ro},
            workers: 1,
            {$userNamed}
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$tlsPath42Ro}',
               port: {$p42RoGate},
               verify: false,
               allowPrivate: true
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send((string) getmypid()));
         \$Server->start();
         PHP);
         @chmod($srv42Ro, 0644);
         $Proc42Ro = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv42Ro],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log42Ro, 'w'], 2 => ['file', $log42Ro, 'a']],
            $pipes42Ro,
            BOOTGLY_ROOT_BASE
         );
         $pid42Ro = is_resource($Proc42Ro) ? (int) proc_get_status($Proc42Ro)['pid'] : 0;
         $item42ReadOnlyReload = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            $wRoBefore = '';
            while (hrtime(true) < $dl && ($wRoBefore = $Ask($p42Ro, '/', true)) === '') {
               usleep(100_000);
            }
            $SetWritable(rtrim($tlsPath42Ro, '/'), false);
            posix_kill($pid42Ro, SIGUSR2);
            $dlRo = hrtime(true) + 12_000_000_000;
            $wRoAfter = $wRoBefore;
            while (hrtime(true) < $dlRo) {
               $cur = $Ask($p42Ro, '/', true);
               if ($cur !== '' && $cur !== $wRoBefore) {
                  $wRoAfter = $cur;
                  break;
               }
               usleep(100_000);
            }
            $logRoText = (string) @file_get_contents($log42Ro);
            $item42ReadOnlyReload = $wRoBefore !== ''
               && $wRoAfter !== ''
               && $wRoAfter !== $wRoBefore
               && str_contains($logRoText, 'Reload aborted:') === false;
         }
         finally {
            $Stop($Proc42Ro);
            $SetWritable(rtrim($tlsPath42Ro, '/'), true);
         }

         // Direct preflight check: non-directory ancestor, symlink ancestor & root+user demoted path
         $fileBlock42 = "{$root}/not-a-dir-42";
         file_put_contents($fileBlock42, 'x');
         @chmod($fileBlock42, 0644);
         $symParent42 = "{$root}/sym-parent-42";
         mkdir("{$root}/real-parent-42", 0755);
         symlink("{$root}/real-parent-42", $symParent42);
         $prevPre42 = getenv(Preflight::TOKEN);
         putenv(Preflight::TOKEN . '=' . str_repeat('a', 64));
         $nonDirRefused = false;
         $symRefused = false;
         $rootUnwritableRefused = $isRoot === false;
         try {
            try {
               $H = new HTTP_Server_CLI(Mode: Modes::Test);
               $H->configure(new HTTPConfigs(
                  host: '127.0.0.1',
                  port: $p42A,
                  workers: 1,
                  user: $isRoot ? $runtimeUser : null,
                  AutoTLS: new AutoTLS(
                     domains: ['localhost'],
                     email: 'a@b.test',
                     directory: 'https://127.0.0.1:1/directory',
                     path: "{$fileBlock42}/tls/",
                     port: $p42AGate,
                     verify: false,
                     allowPrivate: true
                  )
               ));
            }
            catch (RuntimeException $E) {
               $nonDirRefused = str_contains($E->getMessage(), 'not a directory');
            }
            try {
               $H2 = new HTTP_Server_CLI(Mode: Modes::Test);
               $H2->configure(new HTTPConfigs(
                  host: '127.0.0.1',
                  port: $p42A,
                  workers: 1,
                  user: $isRoot ? $runtimeUser : null,
                  AutoTLS: new AutoTLS(
                     domains: ['localhost'],
                     email: 'a@b.test',
                     directory: 'https://127.0.0.1:1/directory',
                     path: "{$symParent42}/tls/",
                     port: $p42AGate,
                     verify: false,
                     allowPrivate: true
                  )
               ));
            }
            catch (RuntimeException $E) {
               $symRefused = str_contains($E->getMessage(), 'symlink');
            }
            if ($isRoot && $runtimeUser !== null) {
               try {
                  $H3 = new HTTP_Server_CLI(Mode: Modes::Test);
                  $H3->configure(new HTTPConfigs(
                     host: '127.0.0.1',
                     port: $p42A,
                     workers: 1,
                     user: $runtimeUser,
                     AutoTLS: new AutoTLS(
                        domains: ['localhost'],
                        email: 'a@b.test',
                        directory: 'https://127.0.0.1:1/directory',
                        path: '/nao/pode/',
                        port: $p42AGate,
                        verify: false,
                        allowPrivate: true
                     )
                  ));
               }
               catch (RuntimeException $E) {
                  $rootUnwritableRefused = str_contains($E->getMessage(), 'not writable')
                     && str_contains($E->getMessage(), $runtimeUser);
               }
            }
         }
         finally {
            $prevPre42 === false ? putenv(Preflight::TOKEN) : putenv(Preflight::TOKEN . '=' . $prevPre42);
         }

         yield assert(
            assertion: $item42UnseededCiphers && $item42VetClean && $item42UnwritablePath && $item42NewDomainCiphers && $item42ReadOnlyReload && $nonDirRefused && $symRefused && $rootUnwritableRefused,
            description: 'Item 42 + R1-05/R1-06: unseeded AutoTLS options/path preflight, zero leaked bootgly-vet-* dirs, RO TLS-13 store reload, and non-dir/symlink/root+user ancestor checks'
         );

         // ================================================================
         // # 7) Item 58-TCP + R1-02: Symlink-flip deploy + preflight/drain/hardlink flip guards
         // ================================================================
         mkdir("{$root}/st58", 0755, true);
         $deploy58 = "{$root}/deploy58";
         mkdir($deploy58, 0755, true);
         @chmod($deploy58, 0755);
         mkdir("{$deploy58}/versoes", 0755, true);
         @chmod("{$deploy58}/versoes", 0755);
         foreach ([1, 2, 3] as $rel) {
            mkdir("{$deploy58}/versoes/{$rel}", 0755, true);
            @chmod("{$deploy58}/versoes/{$rel}", 0755);
            file_put_contents("{$deploy58}/versoes/{$rel}/servidor.php", <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            define('BOOTGLY_STORAGE_BASE', '{$root}/st58');
            require '{$autoboot}';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
            \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p58}, workers: 1, {$userNamed}));
            \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('rel-' . basename(__DIR__)));
            \$Server->start();
            PHP);
            @chmod("{$deploy58}/versoes/{$rel}/servidor.php", 0644);
         }
         symlink('versoes/1', "{$deploy58}/atual");
         $log58 = "{$root}/58.log";
         $Proc58 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', 'atual/servidor.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log58, 'w'], 2 => ['file', $log58, 'a']],
            $pipes58,
            $deploy58
         );
         $pid58 = is_resource($Proc58) ? (int) proc_get_status($Proc58)['pid'] : 0;
         $item58SeqOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p58) !== 'rel-1') {
               usleep(50_000);
            }
            $v1Ok = $Ask($p58) === 'rel-1';

            // R2-01: Transient dangling symlink (ENOENT) must abort cleanly WITHOUT
            // overwriting self::$argv[0] with versoes/1/servidor.php, so fixing the
            // symlink to versoes/2 deploys rel-2 on the next SIGUSR2.
            @unlink("{$deploy58}/atual");
            symlink('versoes/missing', "{$deploy58}/atual");
            posix_kill($pid58, SIGUSR2);
            $dlMiss = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlMiss && str_contains((string) @file_get_contents($log58), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $log58Miss = (string) @file_get_contents($log58);
            $danglingRefusedOk = str_contains($log58Miss, 'Reload aborted:')
               && str_contains($log58Miss, 'not found')
               && str_contains($log58Miss, 'not accessible after demotion') === false
               && $Ask($p58) === 'rel-1'
               && proc_get_status($Proc58)['running'] === true;

            // Flip atual -> versoes/2 and reload (proves $argv[0] remained atual/servidor.php)
            @unlink("{$deploy58}/atual");
            symlink('versoes/2', "{$deploy58}/atual");
            posix_kill($pid58, SIGUSR2);
            $dl2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl2 && $Ask($p58) !== 'rel-2') {
               usleep(50_000);
            }
            $v2Ok = $Ask($p58) === 'rel-2';

            // Check old versoes/1/servidor.php FD was closed across exec
            $oldFdLeaked = false;
            foreach (@scandir("/proc/{$pid58}/fd") ?: [] as $fd) {
               if (ctype_digit($fd)) {
                  $target = @readlink("/proc/{$pid58}/fd/{$fd}");
                  if (is_string($target) && str_contains($target, 'versoes/1/servidor.php')) {
                     $oldFdLeaked = true;
                  }
               }
            }

            // Flip atual -> versoes/3 and reload a second time
            @unlink("{$deploy58}/atual");
            symlink('versoes/3', "{$deploy58}/atual");
            posix_kill($pid58, SIGUSR2);
            $dl3 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl3 && $Ask($p58) !== 'rel-3') {
               usleep(50_000);
            }
            $v3Ok = $Ask($p58) === 'rel-3';
            $log58Text = (string) @file_get_contents($log58);
            $item58SeqOk = $v1Ok && $danglingRefusedOk && $v2Ok && $v3Ok && $oldFdLeaked === false
               && substr_count($log58Text, 'Reload aborted:') === 1
               && str_contains($log58Text, 'not accessible after demotion') === false;
         }
         finally {
            $Stop($Proc58);
         }

         // R1-02 Leg A: Symlink flipped DURING preflight window to a broken v3 -> aborted, v1 stays serving
         mkdir("{$root}/st58pre", 0755, true);
         $d58Pre = "{$root}/d58pre";
         mkdir("{$d58Pre}/versoes/1", 0755, true);
         mkdir("{$d58Pre}/versoes/2", 0755, true);
         mkdir("{$d58Pre}/versoes/3", 0755, true);
         @chmod($d58Pre, 0755);
         @chmod("{$d58Pre}/versoes", 0755);
         foreach ([1, 2, 3] as $r) {
            @chmod("{$d58Pre}/versoes/{$r}", 0755);
         }
         file_put_contents("{$d58Pre}/versoes/1/servidor.php", <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st58pre');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p58Flip}, workers: 1, {$userNamed}));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('v1-pre'));
         \$Server->start();
         PHP);
         file_put_contents("{$d58Pre}/versoes/2/servidor.php", <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st58pre');
         require '{$autoboot}';
         if (getenv('BOOTGLY_RELOAD_PREFLIGHT') !== false) {
            sleep(2);
         }
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p58Flip}, workers: 1, {$userNamed}));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('v2-pre'));
         \$Server->start();
         PHP);
         file_put_contents("{$d58Pre}/versoes/3/servidor.php", "<?php broken syntax ((\n");
         foreach ([1, 2, 3] as $r) {
            @chmod("{$d58Pre}/versoes/{$r}/servidor.php", 0644);
         }
         symlink('versoes/1', "{$d58Pre}/atual");
         $log58Pre = "{$root}/58pre.log";
         $Proc58Pre = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', 'atual/servidor.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log58Pre, 'w'], 2 => ['file', $log58Pre, 'a']],
            $pipes58Pre,
            $d58Pre
         );
         $pid58Pre = is_resource($Proc58Pre) ? (int) proc_get_status($Proc58Pre)['pid'] : 0;
         $item58FlipPreOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p58Flip) !== 'v1-pre') {
               usleep(50_000);
            }
            @unlink("{$d58Pre}/atual");
            symlink('versoes/2', "{$d58Pre}/atual");
            posix_kill($pid58Pre, SIGUSR2);
            // Flip atual -> broken v3 while v2 is sleeping inside preflight
            usleep(700_000);
            @unlink("{$d58Pre}/atual");
            symlink('versoes/3', "{$d58Pre}/atual");
            $dlAb = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlAb && str_contains((string) @file_get_contents($log58Pre), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $logPreText = (string) @file_get_contents($log58Pre);
            $item58FlipPreOk = str_contains($logPreText, 'Reload aborted:')
               && (str_contains($logPreText, 'ParseError') || str_contains($logPreText, 'syntax error'))
               && $Ask($p58Flip) === 'v1-pre'
               && proc_get_status($Proc58Pre)['running'] === true;
         }
         finally {
            $Stop($Proc58Pre);
         }

         // R1-02 Leg B: Symlink flipped DURING worker drain to a HARDLINKED entry script (cp -al)
         // whose sibling rotas.php in v3 has a syntax error -> post-drain re-prove aborts & revives v1
         mkdir("{$root}/st58dr", 0755, true);
         $d58Dr = "{$root}/d58dr";
         mkdir("{$d58Dr}/versoes/1", 0755, true);
         mkdir("{$d58Dr}/versoes/2", 0755, true);
         mkdir("{$d58Dr}/versoes/3", 0755, true);
         @chmod($d58Dr, 0755);
         @chmod("{$d58Dr}/versoes", 0755);
         foreach ([1, 2, 3] as $r) {
            @chmod("{$d58Dr}/versoes/{$r}", 0755);
         }
         $drScript = <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st58dr');
         require '{$autoboot}';
         \$ver = require __DIR__ . '/rotas.php';
         use Bootgly\ACI\Events\Delay;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p58Drain}, workers: 1, {$userNamed}));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$R->URI === '/slow'
            ? \$S->defer(static function (\$S): void { Fiber::suspend(new Delay(2.5)); \$S(body: 'slow-dr'); })
            : \$S->send(\$ver));
         \$Server->start();
         PHP;
         file_put_contents("{$d58Dr}/versoes/1/servidor.php", $drScript);
         file_put_contents("{$d58Dr}/versoes/1/rotas.php", "<?php return 'v1-dr';");
         file_put_contents("{$d58Dr}/versoes/2/servidor.php", $drScript);
         file_put_contents("{$d58Dr}/versoes/2/rotas.php", "<?php return 'v2-dr';");
         // Hardlink v3/servidor.php to v2/servidor.php (identical dev+ino, simulating `cp -al` / `rsync --link-dest`)
         link("{$d58Dr}/versoes/2/servidor.php", "{$d58Dr}/versoes/3/servidor.php");
         file_put_contents("{$d58Dr}/versoes/3/rotas.php", "<?php broken hardlink syntax ((\n");
         foreach ([1, 2, 3] as $r) {
            @chmod("{$d58Dr}/versoes/{$r}/servidor.php", 0644);
            @chmod("{$d58Dr}/versoes/{$r}/rotas.php", 0644);
         }
         symlink('versoes/1', "{$d58Dr}/atual");
         $log58Dr = "{$root}/58dr.log";
         $Proc58Dr = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', 'atual/servidor.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log58Dr, 'w'], 2 => ['file', $log58Dr, 'a']],
            $pipes58Dr,
            $d58Dr
         );
         $pid58Dr = is_resource($Proc58Dr) ? (int) proc_get_status($Proc58Dr)['pid'] : 0;
         $item58FlipDrainOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p58Drain) !== 'v1-dr') {
               usleep(50_000);
            }
            @unlink("{$d58Dr}/atual");
            symlink('versoes/2', "{$d58Dr}/atual");
            $Slow58 = @stream_socket_client("tcp://127.0.0.1:{$p58Drain}", $sc, $sm, 1.0);
            if ($Slow58 !== false) {
               stream_set_blocking($Slow58, false);
               fwrite($Slow58, "GET /slow HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            }
            usleep(200_000);
            posix_kill($pid58Dr, SIGUSR2);
            // Wait past v2 preflight into the 2.5s worker drain, then flip atual -> hardlinked broken v3
            usleep(1_000_000);
            @unlink("{$d58Dr}/atual");
            symlink('versoes/3', "{$d58Dr}/atual");
            $slowBody58 = '';
            if ($Slow58 !== false) {
               stream_set_blocking($Slow58, true);
               stream_set_timeout($Slow58, 6);
               $slowBody58 = (string) stream_get_contents($Slow58);
               fclose($Slow58);
            }
            $dlAb = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlAb && str_contains((string) @file_get_contents($log58Dr), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $dlSrv = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlSrv && $Ask($p58Drain) !== 'v1-dr') {
               usleep(50_000);
            }
            $logDrText = (string) @file_get_contents($log58Dr);
            $item58FlipDrainOk = str_contains($slowBody58, 'slow-dr')
               && str_contains($logDrText, 'Reload aborted:')
               && (str_contains($logDrText, 'ParseError') || str_contains($logDrText, 'syntax error'))
               && $Ask($p58Drain) === 'v1-dr'
               && proc_get_status($Proc58Dr)['running'] === true;
         }
         finally {
            $Stop($Proc58Dr);
         }

         // R1-04 + R2-01 (root-only): Launch via symlink inside a 0700 root-only parent
         // with user: demotion -> after demotion symlink triggers EACCES (13), so reload
         // falls back with warning to resolved launch path instead of aborting.
         $item58EaccesOk = true;
         if ($isRoot && $runtimeUser !== null) {
            mkdir("{$root}/st58eacces", 0755, true);
            $priv58 = "{$root}/priv58";
            $pub58 = "{$root}/pub58/v1";
            mkdir($priv58, 0700, true);
            @chmod($priv58, 0700);
            mkdir($pub58, 0755, true);
            @chmod("{$root}/pub58", 0755);
            @chmod($pub58, 0755);
            file_put_contents("{$pub58}/servidor.php", <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            define('BOOTGLY_STORAGE_BASE', '{$root}/st58eacces');
            require '{$autoboot}';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
            \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p58Eacces}, workers: 1, {$userNamed}));
            \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send((string) getmypid()));
            \$Server->start();
            PHP);
            @chmod("{$pub58}/servidor.php", 0644);
            symlink($pub58, "{$priv58}/atual");
            $log58Ea = "{$root}/58ea.log";
            $Proc58Ea = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', "{$priv58}/atual/servidor.php"],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log58Ea, 'w'], 2 => ['file', $log58Ea, 'a']],
               $pipes58Ea
            );
            $pid58Ea = is_resource($Proc58Ea) ? (int) proc_get_status($Proc58Ea)['pid'] : 0;
            $item58EaccesOk = false;
            try {
               $dl = hrtime(true) + 10_000_000_000;
               $wA = '';
               while (hrtime(true) < $dl && ($wA = $Ask($p58Eacces)) === '') {
                  usleep(50_000);
               }
               posix_kill($pid58Ea, SIGUSR2);
               $dl2 = hrtime(true) + 10_000_000_000;
               $wB = '';
               while (hrtime(true) < $dl2 && (($wB = $Ask($p58Eacces)) === '' || $wB === $wA)) {
                  usleep(50_000);
               }
               $logEaText = (string) @file_get_contents($log58Ea);
               $item58EaccesOk = $wA !== '' && $wB !== '' && $wA !== $wB
                  && str_contains($logEaText, 'not accessible after demotion')
                  && str_contains($logEaText, 'falling back to resolved launch path')
                  && str_contains($logEaText, 'Reload aborted:') === false;
            }
            finally {
               $Stop($Proc58Ea);
            }
         }

         yield assert(
            assertion: $item58SeqOk && $item58FlipPreOk && $item58FlipDrainOk && $item58EaccesOk,
            description: 'Item 58-TCP + R1-02 + R1-04 + R2-01: symlink-flip deploy refuses dangling ENOENT without mutating $argv[0], falls back on demoted EACCES, loads consecutive releases, closes old script FD, and aborts on preflight-window or drain-window (including hardlinked) broken flips'
         );

         // ================================================================
         // # 8) Item 48: File changed mid-preflight triggers 1 auto-reprove (and caps at 1)
         // ================================================================
         mkdir("{$root}/st48", 0755, true);
         $Own("{$root}/w48", 0700);
         $routes48 = "{$root}/w48/routes48.php";
         $flag48 = "{$root}/w48/flag48";
         $srv48 = "{$root}/srv48.php";
         $log48 = "{$root}/48.log";
         file_put_contents($routes48, '<?php $ver = "ok";');
         @chmod($routes48, 0644);
         file_put_contents($srv48, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st48');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$ver = 'none';
         require '{$routes48}';
         if (is_file('{$flag48}')) {
            sleep(2);
         }
         else {
            touch('{$flag48}');
         }
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p48}, workers: 1, {$userNamed}));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send(\$ver));
         \$Server->start();
         PHP);
         @chmod($srv48, 0644);
         $Proc48 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv48],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log48, 'w'], 2 => ['file', $log48, 'a']],
            $pipes48,
            BOOTGLY_ROOT_BASE
         );
         $pid48 = is_resource($Proc48) ? (int) proc_get_status($Proc48)['pid'] : 0;
         $item48MidCaught = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p48) !== 'ok') {
               usleep(50_000);
            }
            sleep(1);
            posix_kill($pid48, SIGUSR2);
            usleep(800_000);
            file_put_contents($routes48, '<?php syntax error here');
            $dlAb = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlAb && str_contains((string) @file_get_contents($log48), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $log48Text = (string) @file_get_contents($log48);
            $item48MidCaught = str_contains($log48Text, 'Reload aborted:')
               && (str_contains($log48Text, 'ParseError') || str_contains($log48Text, 'syntax error'))
               && $Ask($p48) === 'ok'
               && proc_get_status($Proc48)['running'] === true;
         }
         finally {
            $Stop($Proc48);
         }

         // Cap check: app that rewrites an included cache PHP file on EVERY boot
         // triggers at most ONE automatic re-prove and still reloads cleanly (never loops)
         mkdir("{$root}/st48cap", 0755, true);
         $Own("{$root}/w48cap", 0700);
         $cache48 = "{$root}/w48cap/cache48.php";
         $counter48 = "{$root}/w48cap/counter48.txt";
         $srv48Cap = "{$root}/srv48cap.php";
         $log48Cap = "{$root}/48cap.log";
         file_put_contents($srv48Cap, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st48cap');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         @unlink('{$cache48}');
         file_put_contents('{$cache48}', '<?php return ' . time() . ';');
         require '{$cache48}';
         if (getenv('BOOTGLY_RELOAD_PREFLIGHT') !== false) {
            file_put_contents('{$counter48}', "1\\n", FILE_APPEND);
         }
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p48Cap}, workers: 1, {$userNamed}));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send((string) getmypid()));
         \$Server->start();
         PHP);
         @chmod($srv48Cap, 0644);
         $Proc48Cap = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv48Cap],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log48Cap, 'w'], 2 => ['file', $log48Cap, 'a']],
            $pipes48Cap,
            BOOTGLY_ROOT_BASE
         );
         $pid48Cap = is_resource($Proc48Cap) ? (int) proc_get_status($Proc48Cap)['pid'] : 0;
         $item48CapOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $wBefore = '';
            while (hrtime(true) < $dl && ($wBefore = $Ask($p48Cap)) === '') {
               usleep(50_000);
            }
            @unlink($counter48);
            posix_kill($pid48Cap, SIGUSR2);
            $dlR = hrtime(true) + 10_000_000_000;
            $wAfter = $wBefore;
            while (hrtime(true) < $dlR) {
               $cur = $Ask($p48Cap);
               if ($cur !== '' && $cur !== $wBefore) {
                  $wAfter = $cur;
                  break;
               }
               usleep(50_000);
            }
            $preflightRuns = is_file($counter48)
               ? count(array_filter(explode("\n", trim((string) file_get_contents($counter48))), static fn (string $l): bool => $l !== ''))
               : 0;
            // Exactly 2 runs: initial attempt (0) + at most ONE automatic retry (1)
            $item48CapOk = $wBefore !== '' && $wAfter !== '' && $wAfter !== $wBefore && $preflightRuns === 2;
         }
         finally {
            $Stop($Proc48Cap);
         }

         yield assert(
            assertion: $item48MidCaught && $item48CapOk,
            description: 'Item 48: file corrupted mid-preflight triggers automatic re-prove and aborts reload while retry cap prevents loops for cache-writing apps'
         );
      }
      finally {
         $Remove($root);
      }
   })
);
