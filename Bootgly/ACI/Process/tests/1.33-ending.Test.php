<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Process\Ending;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * Each leg is a process that leaves an object alive, observes its own end in a
 * shutdown function and says what it was told. The object is destroyed after the
 * shutdown functions, and here after the first sentinel of `Ending` too: it has a
 * freed place before it in the order in which PHP destroys them.
 */
return new Test(
   description: 'Ending: a process is told, once nothing is left to run, whether a destructor or a shutdown function ended it',
   skip: function_exists('proc_open') === false || function_exists('posix_kill') === false,
   test: new Assertions(Case: function (): Generator {
      $script = Temporaries::reserve('ending') . '/probe.php';
      file_put_contents($script, <<<'PHP'
         <?php
         require $argv[1];
         // ! It ends the process at once: no other shutdown function runs, and no destructor
         $Break = static fn () => eval('interface Once {} class Twice implements Once, Once {}');
         class Late {
            public static null|Late $Held = null;
            public static null|Late $Second = null;
            private bool $second;
            public function __construct (bool $second = false) {
               $this->second = $second;
            }
            public function __destruct () {
               if ($this->second) {
                  throw new Exception('later');
               }
               match ($GLOBALS['argv'][2]) {
                  'object' => self::$Second = new Late(second: true),
                  'object, clean' => self::$Second = new class extends Late {
                     public function __destruct () {
                        fwrite(STDERR, 'destroyed ');
                     }
                  },
                  'fork' => pcntl_fork() === 0 ? exit(0) : pcntl_wait($status),
                  'closed' => (static function (): void {
                     while (ob_get_level() > 0) {
                        @ob_end_clean();
                     }
                  })(),
                  // ! What `set_time_limit()` answers is not looked at: with Xdebug it is always `false`
                  'time' => (static function (): never {
                     set_time_limit(1);
                     while (true);
                  })(),
                  'throw' => throw new Exception('late'),
                  'exit' => exit(3),
                  'exit 0' => exit(0),
                  'kill' => posix_kill(getmypid(), SIGKILL),
                  default => fwrite(STDERR, 'destroyed '),
               };
            }
         }
         $Free = [];
         for ($i = 0; $i < 10; $i++) {
            $Free[] = new stdClass;
         }
         Late::$Held = new Late;
         $Free = null;
         // ! As deep as `Ending` tells apart, less one
         $Nest = static function (int $levels) use (&$Nest): void {
            register_shutdown_function(static fn () => $levels === 0 ? exit(6) : $Nest($levels - 1));
         };
         register_shutdown_function(static function () use ($argv, $Break, $Nest): void {
            Bootgly\ACI\Process\Ending::observe(static function (bool $clean) use ($argv): void {
               fwrite(STDERR, $clean ? 'clean' : 'ended');
               if ($argv[2] === 'status') {
                  exit(9);
               }
            });
            // ? Registered after it, and still before the end
            register_shutdown_function(static function () use ($argv, $Break, $Nest): void {
               fwrite(STDERR, 'shutdown ');
               match ($argv[2]) {
                  'shutdown' => exit(7),
                  'nested' => $Nest(6),
                  'forked' => pcntl_fork() === 0 ? exit(0) : pcntl_wait($status),
                  'printed' => print('last'),
                  'cleaned' => (static function (): void {
                     while (ob_get_level() > 0) {
                        ob_end_clean();
                     }
                  })(),
                  'fatal' => $Break(),
                  // ! Only the end of the buffer ends the process
                  'buffer' => ob_start(static fn (string $output, int $phase): string => ($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0 ? exit(0) : $output),
                  'buffer, clean' => ob_start() && print('held'),
                  default => null
               };
            });
         });
         if ($argv[2] === 'twice') {
            register_shutdown_function(static function (): void {
               try {
                  Bootgly\ACI\Process\Ending::observe(static fn () => fwrite(STDERR, 'twice'));
               }
               catch (LogicException $Exception) {
                  fwrite(STDERR, "{$Exception->getMessage()} ");
               }
            });
         }
         if ($argv[2] === 'early') {
            register_shutdown_function(static fn () => exit(5));
         }
         if ($argv[2] === 'early, fatal') {
            register_shutdown_function($Break);
         }
         echo 'output ';
         PHP);

      // ? The output, what was told and the status
      $ends = [
         'none' => ['output ', 'shutdown destroyed clean', 0],
         'throw' => ['output ', 'shutdown ended', 255],
         'exit' => ['output ', 'shutdown ended', 3],
         'exit 0' => ['output ', 'shutdown ended', 0],
         'kill' => ['output ', 'shutdown ', -9],
         'shutdown' => ['output ', 'shutdown destroyed ended', 7],
         'early' => ['output ', 'destroyed ended', 5],
         'status' => ['output ', 'shutdown destroyed clean', 9],
         // # What one that ran late started: another function, another object
         'nested' => ['output ', 'shutdown destroyed ended', 6],
         'object' => ['output ', 'shutdown ended', 255],
         'object, clean' => ['output ', 'shutdown destroyed clean', 0],
         // # A fork made at the end has the same buffers and objects, and ends first
         ...(function_exists('pcntl_fork') ? [
            'fork' => ['output ', 'shutdown clean', 0],
            'forked' => ['output ', 'shutdown destroyed destroyed clean', 0],
         ] : []),
         // # A program that closes every buffer, and one that prints
         'closed' => ['output ', 'shutdown clean', 0],
         'cleaned' => ['output ', 'shutdown destroyed clean', 0],
         'printed' => ['output last', 'shutdown destroyed clean', 0],
         // # A buffer that it left open, whose handler ends the process, and one that only holds
         'buffer' => ['output ', 'shutdown destroyed ended', 0],
         'buffer, clean' => ['output held', 'shutdown destroyed clean', 0],
         // # A fatal error skips the functions after it and every destructor
         'fatal' => ['output ', 'shutdown ended', 255],
         'early, fatal' => ['output ', 'ended', 255],
         'time' => ['output ', 'shutdown ended', 255],
         'twice' => ['output ', 'The end of this process is observed already. shutdown destroyed clean', 0],
      ];
      $told = [];
      foreach (array_keys($ends) as $end) {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', $script, (string) new ReflectionClass(Ending::class)->getFileName(), $end],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
         );
         $output = stream_get_contents($pipes[1]);
         $errors = stream_get_contents($pipes[2]);
         $state = proc_get_status($Process);
         while ($state['running']) {
            usleep(1_000);
            $state = proc_get_status($Process);
         }
         proc_close($Process);
         $told[$end] = [$output, $errors, $state['signaled'] ? -$state['termsig'] : $state['exitcode']];
      }
      unlink($script);
      rmdir(dirname($script));

      yield new Assertion(description: 'observe(): what the process was told, after everything else, and its status')
         ->expect($told, Op::Identical, $ends)
         ->assert();
   })
);
