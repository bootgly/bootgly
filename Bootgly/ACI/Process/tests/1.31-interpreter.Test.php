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
   skip: function_exists('proc_open') === false || is_file('/proc/self/cmdline') === false,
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
      //   of reach when a worker of `--parallel` runs this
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

      yield new Assertion(description: 'inspect(): no options, and no error, where open_basedir hides the command line')
         ->expect($output, Op::Identical, '[]')
         ->assert();
   })
);
