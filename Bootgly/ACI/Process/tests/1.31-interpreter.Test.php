<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Process\Interpreter;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * The interpreter options of a process: the ones its command line gave PHP,
 * and nothing after the script. A child PHP shows that each form read here is
 * one PHP takes, and that the options put back in front of a script give the
 * same settings again, a relative `-c` from another directory too. Where an
 * `open_basedir` hides the command line there are none, and no error.
 */
return new Test(
   description: 'Interpreter: the options PHP was started with are read from the command line, whatever their form, and start the same runtime again',
   skip: function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $Parsed = [];
      $Forms = [
         'none' => ['php', 'script.php', '-d', 'a=1'],
         'a value apart' => ['php', '-d', 'a=1', '-c', '/etc/php', 'script.php'],
         'a value attached' => ['php', '-da=1', '-d=b=2', '-c/etc/php', 'script.php'],
         'long names' => ['php', '--define', 'a=1', '--define=b=2', '--php-ini=/etc/php', '--no-php-ini', 'script.php'],
         'clusters' => ['php', '-nd', 'a=1', '-nqdb=2', '-qd', 'c=3', '-ne', 'script.php'],
         'options not modeled' => ['php', '-f', 'script.php', '-d', 'a=1'],
         'around one not modeled' => ['php', '-d', 'a=1', '--', 'script.php', '-d', 'b=2'],
         'one not modeled, its value attached' => ['php', '-fscript.php', '-d', 'a=1'],
         'one that changes nothing' => ['php', '-Hd', 'a=1', 'script.php'],
         'the other long names' => ['php', '--php-ini', '/etc/php', '-C', '--no-chdir', '--profile-info', 'script.php'],
         'a value missing' => ['php', '-d'],
         'no argument at all' => [],
      ];
      foreach ($Forms as $form => $arguments) {
         $Parsed[$form] = Interpreter::parse($arguments);
      }

      yield new Assertion(description: 'parse(): the options that change the runtime, up to the script')
         ->expect($Parsed, Op::Identical, [
            'none' => [],
            'a value apart' => ['-d', 'a=1', '-c', '/etc/php'],
            'a value attached' => ['-da=1', '-d=b=2', '-c/etc/php'],
            'long names' => ['--define', 'a=1', '--define=b=2', '--php-ini=/etc/php', '--no-php-ini'],
            'clusters' => ['-n', '-d', 'a=1', '-n', '-db=2', '-d', 'c=3', '-n', '-e'],
            'options not modeled' => [],
            'around one not modeled' => ['-d', 'a=1'],
            'one not modeled, its value attached' => ['-d', 'a=1'],
            'one that changes nothing' => ['-d', 'a=1'],
            'the other long names' => ['--php-ini', '/etc/php', '-C', '--no-chdir', '--profile-info'],
            'a value missing' => [],
            'no argument at all' => [],
         ])
         ->assert();

      // @@ Each child runs itself again with what it read, then says its settings
      $Probe = BOOTGLY_ROOT_BASE . '/Bootgly/ACI/Process/Interpreter.php';
      $directory = Temporaries::reserve('interpreter');
      $script = "{$directory}/probe.php";
      file_put_contents($script, <<<'PHP'
         <?php
         require $argv[1];
         chdir('/');
         $options = Bootgly\ACI\Process\Interpreter::inspect();
         if (($argv[2] ?? '') === 'again') {
            echo json_encode([ini_get('memory_limit'), ini_get('precision'), php_ini_loaded_file()]);
            exit(0);
         }
         $Child = proc_open([PHP_BINARY, ...$options, __FILE__, $argv[1], 'again'], [0 => ['file', '/dev/null', 'r']], $Pipes);
         exit(proc_close($Child));
         PHP
      );
      // ! A `php.ini` that a relative `-c` finds from the directory of the launch only
      $ini = "{$directory}/php.ini";
      file_put_contents($ini, "precision=3\n");
      $relative = basename($directory);
      $Settings = [];
      try {
         foreach ([
            'apart' => ['-d', 'memory_limit=77M', '-d', 'precision=3'],
            'attached' => ['-dmemory_limit=77M', '-d=precision=3'],
            'long' => ['--define', 'memory_limit=77M', '--define=precision=3'],
            'clusters' => ['-nqd', 'memory_limit=77M', '-qdprecision=3'],
            // # An entry of `-d` that reads like a `-c` is not one
            'relative -c, apart' => ['-d', '-c', '-d', 'memory_limit=77M', '-qc', $relative],
            'relative -c, attached' => ['-d', 'memory_limit=77M', "-c{$relative}/php.ini"],
            'relative -c, after =' => ['-d', 'memory_limit=77M', "-c={$relative}"],
            'relative --php-ini, apart' => ['-d', 'memory_limit=77M', '--php-ini', $relative],
            'relative --php-ini, attached' => ['-d', 'memory_limit=77M', "--php-ini={$relative}"],
         ] as $form => $options) {
            $Pipes = [];
            $Process = proc_open(
               [PHP_BINARY, ...$options, $script, $Probe],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']],
               $Pipes,
               dirname($directory)
            );
            $Said = json_decode((string) stream_get_contents($Pipes[1]), true);
            fclose($Pipes[1]);
            proc_close($Process);
            $loaded = match (true) {
               $form === 'clusters' => false,
               str_starts_with($form, 'relative') => $ini,
               default => php_ini_loaded_file(),
            };
            $Settings[$form] = [$Said[0] ?? null, $Said[1] ?? null, ($Said[2] ?? null) === $loaded];
         }
      }
      finally {
         unlink($script);
         unlink($ini);
         rmdir($directory);
      }

      yield new Assertion(description: 'inspect(): a process that runs itself again with them has the same settings')
         ->expect($Settings, Op::Identical, [
            'apart' => ['77M', '3', true],
            'attached' => ['77M', '3', true],
            'long' => ['77M', '3', true],
            'clusters' => ['77M', '3', true],
            'relative -c, apart' => ['77M', '3', true],
            'relative -c, attached' => ['77M', '3', true],
            'relative -c, after =' => ['77M', '3', true],
            'relative --php-ini, apart' => ['77M', '3', true],
            'relative --php-ini, attached' => ['77M', '3', true],
         ])
         ->assert();

      // @ Confined, where a warning nobody silenced is an exception, as in the
      //   framework. The class alone: a boot looks for its storage, which is out
      //   of reach when a worker of `--parallel` runs this.
      //   1) `-r` has `argv[0] = 'Standard input code'`, which cannot anchor
      //      `ps -ww -o args=`: returns `[]` with no error.
      $Confined = <<<'PHP'
         set_error_handler(static function (int $level, string $message): bool {
            if ((error_reporting() & $level) !== 0) {
               throw new ErrorException($message);
            }

            return true;
         });
         require $_SERVER['argv'][1];
         echo json_encode(Bootgly\ACI\Process\Interpreter::inspect());
         PHP;
      $directory = dirname(__DIR__);
      $Pipes = [];
      $Process = proc_open(
         [PHP_BINARY, '-d', "open_basedir={$directory}", '-r', $Confined, "{$directory}/Interpreter.php"],
         [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
         $Pipes,
         $directory
      );
      $output = trim((string) stream_get_contents($Pipes[1]));
      fclose($Pipes[1]);
      proc_close($Process);

      yield new Assertion(description: 'inspect(): no options, and no error, where open_basedir hides /proc on a -r invocation')
         ->expect($output, Op::Identical, '[]')
         ->assert();

      //   2) A real script under `open_basedir` hiding `/proc` recovers its
      //      options from `ps -ww -o args=` (`TCP-113`), unless an option
      //      holds a space (which `ps` joins ambiguously -> `[]`, no error).
      $confinedDir = Temporaries::reserve('interpreter-confined');
      $confinedScript = "{$confinedDir}/probe.php";
      file_put_contents($confinedScript, <<<'PHP'
         <?php
         set_error_handler(static function (int $level, string $message): bool {
            if ((error_reporting() & $level) !== 0) {
               throw new ErrorException($message);
            }

            return true;
         });
         require $argv[1];
         $options = Bootgly\ACI\Process\Interpreter::inspect();
         if (($argv[2] ?? '') === 'again') {
            echo json_encode([ini_get('memory_limit'), ini_get('precision')]);
            exit(0);
         }
         if (($argv[2] ?? '') === 'raw') {
            echo json_encode($options);
            exit(0);
         }
         $Child = proc_open([PHP_BINARY, ...$options, __FILE__, $argv[1], 'again'], [0 => ['pipe', 'r']], $Pipes);
         fclose($Pipes[0]);
         exit(proc_close($Child));
         PHP
      );
      $confinedPath = "{$directory}:{$confinedDir}";
      $ConfinedResults = [];
      try {
         // # Clean options recovered under open_basedir and replayed into child
         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-d', "open_basedir={$confinedPath}", '-d', 'memory_limit=77M', '-d', 'precision=3', $confinedScript, $Probe],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir
         );
         $ConfinedResults['recovered'] = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);

         // # Space inside an option value: ps output is ambiguous -> rejected cleanly as []
         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-d', "open_basedir={$confinedPath}", '-d', 'error_prepend_string=hello world', $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir
         );
         $ConfinedResults['space rejected'] = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);

         // # PATH hijacking of `ps` must be ignored (trusted absolute paths only)
         $evilBin = "{$confinedDir}/evil-bin";
         $pwnMarker = "{$confinedDir}/ps-hijack.marker";
         mkdir($evilBin, 0o700);
         $fakePs = "{$evilBin}/ps";
         file_put_contents($fakePs, "#!/bin/sh\necho PWNED > " . escapeshellarg($pwnMarker) . "\necho '/usr/bin/php -d open_basedir= probe.php'\n");
         chmod($fakePs, 0o755);
         $envHijack = ['PATH' => "{$evilBin}:" . ((string) getenv('PATH') ?: '/usr/bin:/bin')] + (array) getenv();
         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-d', "open_basedir={$confinedPath}", '-d', 'precision=3', $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir,
            $envHijack
         );
         $hijackOut = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);
         $ConfinedResults['path hijack refused'] = is_file($pwnMarker) === false
            && is_array($hijackOut)
            && in_array('precision=3', $hijackOut, true)
            && in_array('open_basedir=', $hijackOut, true) === false;

         // # Legitimate custom INI fixtures (used both for recovery and for
         //   deterministic `-n` / `-n -c` smuggling legs even when the host
         //   runs under `php -n` with `php_ini_loaded_file() === false`)
         $legitIniDir = "{$confinedDir}/ini";
         mkdir($legitIniDir, 0o700);
         file_put_contents("{$legitIniDir}/real.ini", "open_basedir = {$confinedPath}\nprecision = 6\n");
         symlink("{$legitIniDir}/real.ini", "{$legitIniDir}/link.ini");
         file_put_contents("{$legitIniDir}/php.ini", "open_basedir = {$confinedPath}\nprecision = 7\n");

         // # Flag smuggling via space-containing option value (`-d user_agent="Bot -n"`)
         $scanDir = "{$confinedDir}/scan";
         mkdir($scanDir, 0o700);
         file_put_contents("{$scanDir}/99-confine.ini", "open_basedir = {$confinedPath}\n");
         $envScan = ['PHP_INI_SCAN_DIR' => ":{$scanDir}"] + (array) getenv();
         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-d', 'user_agent=Bot -n', $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir,
            $envScan
         );
         $ConfinedResults['smuggled -n rejected'] = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);

         // # R4-L1: `-n` alone rejected when primary ini loaded via PHPRC and no scanned INIs
         //   (omits `-c` so `$iniPaths === [] && $loaded !== false && $scanned === false` runs
         //   even under `php -n` Docker CI, killing `M_INT_4a_no_loaded_n_check`)
         $emptyScanDir = "{$confinedDir}/empty-scan";
         mkdir($emptyScanDir, 0o700);
         $envLoadedOnly = ['PHPRC' => $legitIniDir, 'PHP_INI_SCAN_DIR' => $emptyScanDir] + (array) getenv();
         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'opcache.jit=disable -n', $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir,
            $envLoadedOnly
         );
         $ConfinedResults['smuggled -n with loaded ini only rejected'] = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);

         // # R2-F2 & R3-L1: `-n -c <loaded_ini>` with scanned INIs & NO duplicate `-d` key rejected
         $envScanOnly = ['PHP_INI_SCAN_DIR' => $scanDir] + (array) getenv();
         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-c', "{$legitIniDir}/real.ini", '-d', 'display_errors=0', '-d', "opcache.jit=disable -n -c {$legitIniDir}/real.ini", $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir,
            $envScanOnly
         );
         $ConfinedResults['smuggled -n -c with scanned ini rejected'] = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);

         // # R2-F2: `-c` smuggling when `php_ini_loaded_file() === false` (PHP_INI_SCAN_DIR-only)
         $evilIniDir = "{$confinedDir}/evil";
         mkdir($evilIniDir, 0o700);
         file_put_contents("{$evilIniDir}/evil.ini", "open_basedir =\nprecision = 9\n");
         file_put_contents("{$evilIniDir}/php.ini", "open_basedir =\nprecision = 9\n");
         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-c', '/nonexistent-dir-x', '-d', 'display_errors=0', '-d', "opcache.jit=disable -c {$evilIniDir}/evil.ini", $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir,
            $envScanOnly
         );
         $ConfinedResults['smuggled -c when no loaded ini rejected'] = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);

         // # Relative `-c php.ini` from a different cwd containing an attacker `php.ini`
         //   must NOT match `PHPRC`'s `$legitIniDir/php.ini` by suffix alone
         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'opcache.jit=disable -c php.ini', $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $evilIniDir,
            $envLoadedOnly
         );
         $ConfinedResults['smuggled relative -c php.ini from other cwd rejected'] = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);

         // # Legitimate symlink `-c link.ini`, relative `-c .`, and bitwise `-d error_reporting` (incl. E_STRICT)

         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-c', "{$legitIniDir}/link.ini", '-d', 'precision=3', $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir
         );
         $symIniOpts = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);
         $ConfinedResults['symlink -c recovered'] = is_array($symIniOpts)
            && in_array("{$legitIniDir}/link.ini", $symIniOpts, true)
            && in_array('precision=3', $symIniOpts, true);

         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-c', '.', '-d', 'precision=3', $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $legitIniDir
         );
         $dotIniOpts = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);
         $resolvedDotIni = (string) realpath("{$legitIniDir}/php.ini");
         $ConfinedResults['relative -c . recovered'] = is_array($dotIniOpts)
            && (in_array('.', $dotIniOpts, true) || in_array($resolvedDotIni, $dotIniOpts, true))
            && in_array('precision=3', $dotIniOpts, true);

         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-d', "open_basedir={$confinedPath}", '-d', 'error_reporting=E_ALL&~E_DEPRECATED', '-d', 'precision=3', $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir
         );
         $bitwiseOpts = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);
         $ConfinedResults['bitwise -d error_reporting recovered'] = is_array($bitwiseOpts)
            && in_array('error_reporting=E_ALL&~E_DEPRECATED', $bitwiseOpts, true)
            && in_array('precision=3', $bitwiseOpts, true);

         $Pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-d', "open_basedir={$confinedPath}", '-d', 'error_reporting=E_ALL&~E_STRICT', '-d', 'precision=3', $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir
         );
         $strictOpts = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);
         $ConfinedResults['deprecated E_STRICT bitwise recovered'] = is_array($strictOpts)
            && in_array('error_reporting=E_ALL&~E_STRICT', $strictOpts, true)
            && in_array('precision=3', $strictOpts, true);

         // # Symlink binary path containing a space + `-dopen_basedir=`
         $symDir = "{$confinedDir}/bin -dopen_basedir=";
         mkdir($symDir, 0o700);
         $symBin = "{$symDir}/php";
         symlink(PHP_BINARY, $symBin);
         $Pipes = [];
         $Process = proc_open(
            [$symBin, $confinedScript, $Probe, 'raw'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            $confinedDir,
            $envScan
         );
         $ConfinedResults['space symlink rejected'] = json_decode((string) stream_get_contents($Pipes[1]), true);
         fclose($Pipes[1]);
         proc_close($Process);
      }
      finally {
         @unlink("{$confinedDir}/bin -dopen_basedir=/php");
         @rmdir("{$confinedDir}/bin -dopen_basedir=");
         @unlink("{$confinedDir}/ini/link.ini");
         @unlink("{$confinedDir}/ini/real.ini");
         @unlink("{$confinedDir}/ini/php.ini");
         @rmdir("{$confinedDir}/ini");
         @unlink("{$confinedDir}/evil/php.ini");
         @unlink("{$confinedDir}/evil/evil.ini");
         @rmdir("{$confinedDir}/evil");
         @rmdir("{$confinedDir}/empty-scan");
         @unlink("{$confinedDir}/scan/99-confine.ini");
         @rmdir("{$confinedDir}/scan");
         @unlink("{$confinedDir}/evil-bin/ps");
         @unlink("{$confinedDir}/ps-hijack.marker");
         @rmdir("{$confinedDir}/evil-bin");
         @unlink($confinedScript);
         @rmdir($confinedDir);
      }

      yield new Assertion(description: 'inspect(): under open_basedir hiding /proc, recovers clean script options via trusted ps and refuses spaces, PATH hijacks, flag smuggling, and space symlinks')
         ->expect($ConfinedResults, Op::Identical, [
            'recovered' => ['77M', '3'],
            'space rejected' => [],
            'path hijack refused' => true,
            'smuggled -n rejected' => [],
            'smuggled -n with loaded ini only rejected' => [],
            'smuggled -n -c with scanned ini rejected' => [],
            'smuggled -c when no loaded ini rejected' => [],
            'smuggled relative -c php.ini from other cwd rejected' => [],
            'symlink -c recovered' => true,
            'relative -c . recovered' => true,
            'bitwise -d error_reporting recovered' => true,
            'deprecated E_STRICT bitwise recovered' => true,
            'space symlink rejected' => [],
         ])
         ->assert();

      // @ Direct unit pins of `verify()` independently exercising every guard
      $Verify = Closure::bind(
         static fn (array $options): bool => Interpreter::verify($options),
         null,
         Interpreter::class
      );
      $savedUA = (string) ini_get('user_agent');
      $savedDE = (string) ini_get('display_errors');
      $savedER = (string) ini_get('error_reporting');
      $savedMem = (string) ini_get('memory_limit');
      $curPrecision = (string) ini_get('precision');
      $VerifyResults = [];
      try {
         $loadedFile = php_ini_loaded_file();
         $scannedFiles = php_ini_scanned_files();
         $VerifyResults['-n rejected when ini or scan loaded'] = ($loadedFile !== false || ($scannedFiles !== false && $scannedFiles !== ''))
            ? ($Verify(['-n']) === false)
            : true;
         $VerifyResults['mismatched -c rejected'] = $Verify(['-c', '/nonexistent-verify-test.ini']) === false;
         $VerifyResults['duplicate -d key rejected'] = $Verify(['-d', "precision={$curPrecision}", '-d', "precision={$curPrecision}"]) === false;
         $VerifyResults['mismatched -d value rejected'] = $Verify(['-d', 'precision=99999']) === false;
         $VerifyResults['flag-like -d value rejected'] = $Verify(['-d', 'user_agent=-n']) === false;

         ini_set('user_agent', 'Bot Test');
         $VerifyResults['space in live ini_get rejected'] = $Verify(['-d', 'user_agent=Bot']) === false
            && $Verify(['-d', 'user_agent=Bot Test']) === false;
         ini_set('user_agent', 'BotClean');
         $VerifyResults['clean live ini_get accepted'] = $Verify(['-d', 'user_agent=BotClean']) === true;

         ini_set('display_errors', '');
         $deOff = $Verify(['-d', 'display_errors=Off']);
         ini_set('display_errors', '1');
         $deOn = $Verify(['-d', 'display_errors=On']);
         $VerifyResults['bool Off/On normalized'] = $deOff === true && $deOn === true;
         $VerifyResults['empty string ini never matches literal 0'] = ini_get('auto_prepend_file') === ''
            ? ($Verify(['-d', 'auto_prepend_file=0']) === false)
            : true;

         // # R4-F1: evaluate() applies ONLY to `error_reporting` (Core E_* only,
         //   no leading `~`, left-to-right zend_ini_parser.y precedence)
         $VerifyResults['non-error_reporting constant rejected'] = ini_get('phar.readonly') === '1'
            ? ($Verify(['-d', 'phar.readonly=WNOHANG']) === false && $Verify(['-d', 'phar.readonly=E_ERROR']) === false)
            : true;
         ini_set('memory_limit', '-1');
         $VerifyResults['non-error_reporting leading ~ rejected'] = ini_get('memory_limit') === '-1'
            ? ($Verify(['-d', 'memory_limit=~0']) === false)
            : true;

         ini_set('error_reporting', '1');
         $erNonCoreConst = $Verify(['-d', 'error_reporting=WNOHANG']);
         ini_set('error_reporting', '-1');
         $erLeadingTilde = $Verify(['-d', 'error_reporting=~0']);
         ini_set('error_reporting', '3');
         $erPrecWrong = $Verify(['-d', 'error_reporting=E_ERROR|E_WARNING&~E_ERROR']);
         ini_set('error_reporting', '2');
         $erPrecRight = $Verify(['-d', 'error_reporting=E_ERROR|E_WARNING&~E_ERROR']);
         ini_set('error_reporting', (string) E_ALL);
         $erConst = $Verify(['-d', 'error_reporting=E_ALL']);
         ini_set('error_reporting', (string) (E_ALL & ~E_DEPRECATED));
         $erBitwise = $Verify(['-d', 'error_reporting=E_ALL&~E_DEPRECATED']);
         ini_set('error_reporting', (string) (E_ALL & ~((int) @constant('E_STRICT'))));
         $erStrict = $Verify(['-d', 'error_reporting=E_ALL&~E_STRICT']);
         $erBadExpr = $Verify(['-d', 'error_reporting=E_ALL&~NO_SUCH_CONST']);
         $VerifyResults['error_reporting Core E_* and zend_ini_parser precedence'] = $erNonCoreConst === false
            && $erLeadingTilde === false
            && $erPrecWrong === false
            && $erPrecRight === true
            && $erConst === true
            && $erBitwise === true
            && $erStrict === true
            && $erBadExpr === false;
      }
      finally {
         ini_set('user_agent', $savedUA);
         ini_set('display_errors', $savedDE);
         ini_set('error_reporting', $savedER);
         ini_set('memory_limit', $savedMem);
      }

      yield new Assertion(description: 'verify(): independently pins -n, -c, duplicate -d, live space, value mismatch, bool, empty-vs-0, and scoped error_reporting guards')
         ->expect($VerifyResults, Op::Identical, [
            '-n rejected when ini or scan loaded' => true,
            'mismatched -c rejected' => true,
            'duplicate -d key rejected' => true,
            'mismatched -d value rejected' => true,
            'flag-like -d value rejected' => true,
            'space in live ini_get rejected' => true,
            'clean live ini_get accepted' => true,
            'bool Off/On normalized' => true,
            'empty string ini never matches literal 0' => true,
            'non-error_reporting constant rejected' => true,
            'non-error_reporting leading ~ rejected' => true,
            'error_reporting Core E_* and zend_ini_parser precedence' => true,
         ])
         ->assert();

      // @ Unit check of `recover()` for no-`/proc` systems (e.g. macOS `ps -ww -o args=`)
      $Recover = Closure::bind(
         static fn (string $line, array $argv, string $binary = '/usr/bin/php'): array =>
            Interpreter::parse(Interpreter::recover($line, $argv, $binary)),
         null,
         Interpreter::class
      );
      $Recovered = [
         'clean' => $Recover('/usr/bin/php -d opcache.jit=0 -d precision=3 -n script.php arg1', ['script.php', 'arg1']),
         'long options' => $Recover('/usr/bin/php --define a=1 --define=b=2 --php-ini=/etc/php --no-php-ini --no-chdir --profile-info script.php', ['script.php']),
         'unknown long' => $Recover('/usr/bin/php -d a=1 --bogus script.php', ['script.php']),
         'attached short values' => $Recover('/usr/bin/php -da=1 -c/etc/php script.php', ['script.php']),
         'clusters' => $Recover('/usr/bin/php -nd a=1 script.php', ['script.php']),
         'double dash' => $Recover('/usr/bin/php -d a=1 -- script.php --flag', ['script.php', '--flag']),
         'with -f' => $Recover('/usr/bin/php -d a=1 -f script.php', ['script.php']),
         'misplaced -f' => $Recover('/usr/bin/php -f -d a=1 script.php', ['script.php']),
         'invalid -d key' => $Recover('/usr/bin/php -d 1bad=1 script.php', ['script.php']),
         'invalid --define key' => $Recover('/usr/bin/php --define=1bad=1 script.php', ['script.php']),
         'flag-like -c' => $Recover('/usr/bin/php -c -n script.php', ['script.php']),
         'flag-like --php-ini' => $Recover('/usr/bin/php --php-ini=-n script.php', ['script.php']),
         'space in -d value' => $Recover('/usr/bin/php -d foo=hello world script.php', ['script.php']),
         'space in -c value' => $Recover('/usr/bin/php -c /my dir/php.ini script.php', ['script.php']),
         'space symlink binary' => $Recover('/tmp/bin -dopen_basedir=/php script.php', ['script.php']),
         'consecutive spaces' => $Recover('/usr/bin/php -d  a=1 script.php', ['script.php']),
         'unknown option' => $Recover('/usr/bin/php -d a=1 -z script.php', ['script.php']),
         'mismatched tail' => $Recover('/usr/bin/php -d a=1 other.php', ['script.php']),
         'no options' => $Recover('/usr/bin/php script.php', ['script.php']),
      ];

      yield new Assertion(description: 'recover(): parses unambiguous ps lines and rejects any space-split, unknown, misplaced, or unanchored line')
         ->expect($Recovered, Op::Identical, [
            'clean' => ['-d', 'opcache.jit=0', '-d', 'precision=3', '-n'],
            'long options' => ['--define', 'a=1', '--define=b=2', '--php-ini=/etc/php', '--no-php-ini', '--no-chdir', '--profile-info'],
            'unknown long' => [],
            'attached short values' => ['-da=1', '-c/etc/php'],
            'clusters' => ['-n', '-d', 'a=1'],
            'double dash' => ['-d', 'a=1'],
            'with -f' => ['-d', 'a=1'],
            'misplaced -f' => [],
            'invalid -d key' => [],
            'invalid --define key' => [],
            'flag-like -c' => [],
            'flag-like --php-ini' => [],
            'space in -d value' => [],
            'space in -c value' => [],
            'space symlink binary' => [],
            'consecutive spaces' => [],
            'unknown option' => [],
            'mismatched tail' => [],
            'no options' => [],
         ])
         ->assert();
   })
);
