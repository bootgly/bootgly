<?php
/*
 * A miniature kit for the cases about running a failed suite or case again.
 *
 * One project with six suites (`One` .. `Five`, and `Isolated`, a `JIT: false`
 * one), a project `Odd` with suites built in uncommon ways, a project `Site`
 * with one live HTTP server suite, and a one-suite registry per platform scope. Each suite has three cases; the second does what
 * `PLAN` says for that suite and attempt: `{"Two": ["fail", "pass"]}` fails
 * once and passes when it runs again, and the last action of a list repeats. A
 * suite the plan does not name passes. `Two/3` plans its third case. `RETRY`
 * has what such a case declares: `{"Two": 1, "Two/3": 2}`. With `RETEST` set
 * the second case also has a `retest`, which passes.
 *
 *    fail | throw | exit | crash (SIGKILL) | fatal (out of memory)
 *    skip      the case skips its assertion
 *    slow      passes after 700 ms
 *    wait      signals that it started, then never ends
 *    orphan    leaves a process that listens on a port, then fails
 *    crash-orphan, crash-parent
 *              the same, then a SIGKILL ends the suite's process, or its parent
 *    leak      listens on a port itself, in a socket it never closes, then fails
 *    bind      passes when that port is free
 *    pollute   changes the environment and the working directory, then fails
 *    clean     passes when both are the ones the run began with
 *    destruct, destruct-one
 *              passes, and leaves an object in a cycle whose destructor ends
 *              the process with code 7, or 1
 *    late, late-kill, late-signal
 *              passes, and leaves an object that does it when the process ends,
 *              or that ends it with a SIGKILL, or with the signal that also
 *              interrupts the run
 *    linger    leaves in its process group a process that is reaped 400 ms
 *              after it was killed (`gone` in the events), then fails
 *    misname   writes to the pool a number no PID can be, then a SIGKILL
 *    untrace   removes what its process traced, then a SIGKILL
 *    tidy      passes when no file of an earlier suite is left for the pool
 *    nest      runs another suite in its own process, by a runner of its own, then passes
 *    mute      passes, and leaves its worker no place to write what the suite did
 *    verbose   fails with a message of 5,000 characters
 *    cleanup   throws after its last assertion, which passed
 *
 * The suites of `Odd`, in this order. Their second case is planned too:
 *    Apart     `JIT: false`
 *    Constant  its first case is always skipped, and so is an assertion of its third
 *    Dynamic   it no longer lists its second case once that ran
 *    Partial   its `autoBoot` stops before its second case once that ran
 *    Silent    `JIT: false`, and its `autoBoot` records the cases that fail, never the
 *              ones that pass, and never says which one it is at. With `COUNT` set
 *              it only counts the ones that fail
 *    Teardown  its `autoBoot` throws after its cases when `Teardown/end` has `throw`
 *
 * `SIGNAL` names a signal the runner sends itself, and `LOSE` one a worker does,
 * when it first needs a coverage snapshot: to merge them, and to write its own.
 *
 * Returns a closure: `(string $directory) => array{...}` with the paths,
 * `reserve`, which finds a free port no process gets by chance, and `run`, which runs `bootgly test` there with a clean environment and answers
 * the exit code, the results document, both outputs and, in order, the events
 * (`begin` and `end` of every suite, `boot` of every server) and the acts: each
 * time a planned case ran, with its attempt, its process and how many suites
 * had ended by then.
 */

use Bootgly\API\Environment\Agent;


return static function (string $directory): array {
   $app = "{$directory}/projects/App";
   $state = "{$directory}/state";
   mkdir("{$app}/Source", 0o700, true);
   mkdir($state, 0o700);

   // # The kit
   $root = var_export(BOOTGLY_ROOT_DIR, true);
   file_put_contents(
      "{$directory}/bootgly",
      "<?php\n"
      . "define('BOOTGLY_WORKING_BASE', __DIR__);\n"
      . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
      . "(include {$root} . 'autoboot.php') || exit(1);\n"
   );
   // ! The class of the snapshots loads when the runner starts to merge them
   file_put_contents(
      "{$directory}/hook.php",
      <<<'HOOK'
      <?php
      // ! Read now: a worker drops the variable that tells it is one
      $signal = getenv(getenv('BOOTGLY_TEST_WORKER_MODE') === false ? 'SIGNAL' : 'LOSE');
      $isolated = (string) getenv('BOOTGLY_TEST_ISOLATE_DIR');
      spl_autoload_register(static function (string $class) use ($signal): void {
         if ($signal !== false && $class === 'Bootgly\ACI\Tests\Coverage\Snapshot') {
            posix_kill(getmypid(), (int) $signal);
         }
      }, prepend: true);
      HOOK
   );
   file_put_contents("{$directory}/projects/Bootgly.projects.php", "<?php\nreturn ['App' => ['interfaces' => ['CLI']], 'Odd' => ['interfaces' => ['CLI']], 'Site' => ['interfaces' => ['WPI']]];\n");
   // ! Loaded by the autoloader: the one route the native coverage driver measures
   file_put_contents("{$app}/Source/Hits.php", <<<'SOURCE'
   <?php
   namespace App\Source;
   class Hits {
      public static function always (): int {
         return 1;
      }
      public static function failing (): int {
         return 2;
      }
      public static function passing (): int {
         return 3;
      }
   }
   SOURCE);

   // # What the second case of every suite does
   file_put_contents("{$directory}/act.php", <<<'ACT'
   <?php
   use Bootgly\ACI\Tests\Assertion;
   use Bootgly\ACI\Tests\Coverage\Drivers\Native;

   // ! This kit lives in the temporary directory, which the native driver leaves out
   if (class_exists(Native::class, false)) {
      Native::$excludes = array_diff(Native::$excludes, ['/tmp/']);
   }

   // ! `$log` returns how many times that happened before
   $log = static function (string $event, string $suite, string $file = 'events'): int {
      $path = getenv('STATE') . "/{$file}";
      $attempt = substr_count((string) @file_get_contents($path), "{$event} {$suite} ");
      $ended = substr_count((string) @file_get_contents(getenv('STATE') . '/events'), 'end ');
      file_put_contents($path, "{$event} {$suite} {$attempt} " . getmypid() . " {$ended}\n", FILE_APPEND | LOCK_EX);

      return $attempt;
   };
   $declare = static fn (string $suite): null|int => json_decode((string) getenv('RETRY'), true)[$suite] ?? null;
   $retest = getenv('RETEST') === false ? null : static function (): Generator {
      yield assert(assertion: true, description: 'retest');
   };

   // ! An object whose destructor ends the process: with a code, by the signal of a negative one, or,
   //   with 0, by the one that also interrupts the run
   $leave = static fn (int $code): object => new class ($code) {
      public null|object $Self = null;
      private int $code;
      private int $owner;
      public function __construct (int $code) {
         $this->code = $code;
         $this->owner = getmypid();
      }
      public function __destruct () {
         if (getmypid() !== $this->owner) {
            return;
         }
         if ($this->code <= 0) {
            // ! Its output closed, the pool is already waiting for it to end
            fclose(STDOUT);
            fclose(STDERR);
            usleep(200_000);
            if ($this->code === 0) {
               posix_kill(posix_getppid(), SIGTERM);
               usleep(50_000);
            }
            posix_kill(getmypid(), $this->code === 0 ? SIGTERM : -$this->code);
         }
         exit($this->code);
      }
   };

   $act = static function (string $suite) use ($log, $leave): Generator {
      $state = getenv('STATE');
      $actions = json_decode((string) getenv('PLAN'), true)[$suite] ?? ['pass'];
      $attempt = $log('act', $suite, 'acts');
      $action = $actions[min($attempt, count($actions) - 1)];

      if (in_array($action, ['pass', 'bind', 'slow', 'clean', 'tidy'], true)) {
         \App\Source\Hits::passing();
      }
      else {
         \App\Source\Hits::failing();
      }

      switch ($action) {
         case 'throw':
            throw new RuntimeException("attempt {$attempt} of {$suite} threw");
         case 'exit':
            exit(0);
         case 'crash':
            posix_kill(getmypid(), SIGKILL);
            break;
         case 'fatal':
            ini_set('memory_limit', '64M');
            str_repeat('x', 128 << 20);
            break;
         case 'skip':
            yield (new Assertion(description: 'cannot run here'))->skip();

            return;
         case 'slow':
            usleep(700_000);
            break;
         case 'wait':
            touch("{$state}/waiting");
            while (true) {
               usleep(20_000);
            }
         case 'destruct':
         case 'destruct-one':
            $Left = $leave($action === 'destruct' ? 7 : 1);
            $Left->Self = $Left;
            break;
         case 'late':
         case 'late-kill':
         case 'late-signal':
            $GLOBALS['Late'] = $leave(['late' => 7, 'late-kill' => -SIGKILL, 'late-signal' => 0][$action]);
            break;
         case 'nest':
            new Bootgly\commands\TestCommand()->test('projects/App/Nested/tests', null);
            break;
         case 'mute':
            chmod(dirname(BOOTGLY_STORAGE_DIR), 0o500);
            break;
         case 'verbose':
            yield assert(assertion: false, description: str_repeat('x', 5_000));

            return;
         case 'cleanup':
            yield assert(assertion: true, description: 'before the cleanup');

            throw new RuntimeException("attempt {$attempt} of {$suite} did not clean up");
         case 'misname':
            file_put_contents(dirname(BOOTGLY_STORAGE_DIR) . '/isolated.pid', '99999999999');
            posix_kill(getmypid(), SIGKILL);
            break;
         case 'untrace':
            // ! An isolated process leaves its own where only its environment said
            foreach ([dirname(BOOTGLY_STORAGE_DIR), $GLOBALS['isolated'] ?? ''] as $traces) {
               foreach ($traces !== '' ? (glob("{$traces}/*.trace") ?: []) : [] as $file) {
                  unlink($file);
               }
            }
            posix_kill(getmypid(), SIGKILL);
            break;
         case 'tidy':
            $slot = dirname(BOOTGLY_STORAGE_DIR);
            yield assert(
               assertion: is_file("{$slot}/isolated.pid") === false && count(glob(dirname($slot) . '/slot-*/storage') ?: []) === 1,
               description: "attempt {$attempt} found what an earlier one left"
            );

            return;
         case 'linger':
            $null = ['file', '/dev/null', 'r+'];
            $GLOBALS['Orphan'] = proc_open(
               [PHP_BINARY, __DIR__ . '/linger.php', (string) posix_getpgid(0), $suite, $state], [$null, $null, $null], $pipes
            );
            while (is_file("{$state}/lingering") === false) {
               usleep(2_000);
               clearstatcache();
            }
            yield assert(assertion: false, description: 'left a process nobody reaped');

            return;
         case 'orphan':
         case 'crash-orphan':
         case 'crash-parent':
            // ! The retry asks for the same port
            $code = '$S = stream_socket_server("tcp://127.0.0.1:{$argv[2]}"); file_put_contents("{$argv[1]}.new", ":{$argv[2]}");'
               . ' rename("{$argv[1]}.new", $argv[1]); while (true) sleep(1);';
            $null = ['file', '/dev/null', 'r+'];
            $GLOBALS['Orphan'] = proc_open([PHP_BINARY, '-r', $code, '--', "{$state}/port", (string) getenv('PORT')], [$null, $null, $null], $pipes);
            file_put_contents("{$state}/orphan", (string) proc_get_status($GLOBALS['Orphan'])['pid']);
            while (is_file("{$state}/port") === false) {
               usleep(2_000);
               clearstatcache();
            }
            if ($action !== 'orphan') {
               posix_kill($action === 'crash-orphan' ? getmypid() : posix_getppid(), SIGKILL);
            }
            yield assert(assertion: false, description: 'left a process that holds the port');

            return;
         case 'leak':
            $GLOBALS['Leak'] = stream_socket_server('tcp://127.0.0.1:' . getenv('PORT'));
            file_put_contents("{$state}/port", ':' . getenv('PORT'));
            yield assert(assertion: false, description: 'left a socket open on the port');

            return;
         case 'pollute':
            putenv('POLLUTED=1');
            chdir('/');
            yield assert(assertion: false, description: 'changed the environment');

            return;
         case 'clean':
            yield assert(
               assertion: getenv('POLLUTED') === false && basename((string) getcwd()) === 'App',
               description: 'the environment of the run: ' . getcwd()
            );

            return;
         case 'bind':
            $Socket = @stream_socket_server('tcp://127.0.0.1' . file_get_contents("{$state}/port"), $errno, $message);
            yield assert(assertion: $Socket !== false, description: "the port of the first attempt: {$message}");

            return;
      }

      yield assert(assertion: $action !== 'fail', description: "attempt {$attempt} of {$suite} failed");
   };
   ACT);

   // ! It leaves the group of the suite, forks a process back into it, and reaps
   //   that one 400 ms after it was killed: until then the group is not empty
   file_put_contents("{$directory}/linger.php", <<<'LINGER'
   <?php
   [, $group, $suite, $state] = $argv;
   posix_setpgid(0, 0);
   $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
   $PID = pcntl_fork();
   if ($PID === 0) {
      fclose($pair[0]);
      posix_setpgid(0, (int) $group);
      fwrite($pair[1], 'x');
      while (true) {
         sleep(1);
      }
   }
   fclose($pair[1]);
   fread($pair[0], 1);
   touch("{$state}/lingering");
   // ? It ends when the other is killed
   fread($pair[0], 1);
   usleep(400_000);
   file_put_contents("{$state}/events", "gone {$suite} 0 {$PID} 0\n", FILE_APPEND | LOCK_EX);
   pcntl_waitpid($PID, $status);
   LINGER);

   // # Suites
   $plant = static function (string $path, string $suite, string $JIT = 'true') use ($directory): void {
      mkdir($path, 0o700, true);
      $act = var_export("{$directory}/act.php", true);
      file_put_contents(
         "{$path}/autoboot.php",
         "<?php\nreturn new Bootgly\\ACI\\Tests\\Suite(\n"
         . "   autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, JIT: {$JIT},\n"
         . "   suiteName: '{$suite}', tests: ['1.1-before', '1.2-act', '1.3-after']\n);\n"
      );
      foreach ([
         '1.1-before' => ["\$log('begin', '{$suite}'); yield assert(assertion: true, description: 'before');", ''],
         '1.2-act' => ["yield from \$act('{$suite}');", "retry: \$declare('{$suite}'), retest: \$retest, "],
         // ? It has a plan of its own only when the run names it
         '1.3-after' => [
            "\$log('end', '{$suite}'); yield assert(assertion: true, description: 'after');\n"
            . "   if (isset(json_decode((string) getenv('PLAN'), true)['{$suite}/3'])) { yield from \$act('{$suite}/3'); }",
            "retry: \$declare('{$suite}/3'), ",
         ],
      ] as $case => [$body, $retry]) {
         file_put_contents(
            "{$path}/{$case}.Test.php",
            "<?php\nrequire {$act};\n"
            . "return new Bootgly\\ACI\\Tests\\Suite\\Test({$retry}description: '{$case}', test: function () use (\$log, \$act) {\n"
            . "   App\\Source\\Hits::always();\n   {$body}\n});\n"
         );
      }
   };
   $suites = ['One', 'Two', 'Three', 'Four', 'Five', 'Isolated'];
   $registry = '';
   foreach ($suites as $suite) {
      $plant("{$app}/tests/{$suite}", $suite, $suite === 'Isolated' ? 'false' : 'true');
      $registry .= "'tests/{$suite}/', ";
   }
   file_put_contents("{$app}/tests/autoboot.php", "<?php\nreturn new Bootgly\\ACI\\Tests\\Suites(directories: [{$registry}]);\n");

   // # The suite a case runs by itself (`nest`)
   mkdir("{$app}/Nested/tests", 0o700, true);
   file_put_contents(
      "{$app}/Nested/tests/autoboot.php",
      "<?php\nreturn new Bootgly\\ACI\\Tests\\Suite(tests: [], autoBoot: __DIR__, autoInstance: true, autoReport: true);\n"
   );

   // # Suites built in uncommon ways
   $odd = "{$directory}/projects/Odd";
   $registry = '';
   foreach (['Apart', 'Constant', 'Dynamic', 'Partial', 'Silent', 'Teardown'] as $suite) {
      $plant("{$odd}/tests/{$suite}", $suite, $suite === 'Apart' ? 'false' : 'true');
      $registry .= "'tests/{$suite}/', ";
   }
   file_put_contents("{$odd}/tests/autoboot.php", "<?php\nreturn new Bootgly\\ACI\\Tests\\Suites(directories: [{$registry}]);\n");
   $test = '<?php return new Bootgly\\ACI\\Tests\\Suite\\Test(description: ';
   file_put_contents("{$odd}/tests/Constant/1.1-before.Test.php", "{$test}'before', skip: true, test: static fn (): bool => true);\n");
   file_put_contents(
      "{$odd}/tests/Constant/1.3-after.Test.php",
      "{$test}'after', test: function () { yield assert(assertion: true, description: 'after');"
      . " yield (new Bootgly\\ACI\\Tests\\Assertion(description: 'never here'))->skip(); });\n"
   );
   $act = var_export("{$directory}/act.php", true);
   $suite = "<?php\nrequire {$act};\n\$ran = str_contains((string) @file_get_contents(getenv('STATE') . '/acts'), 'act %s ');\n"
      . "return new Bootgly\\ACI\\Tests\\Suite(suiteName: '%s', %s);\n";
   $tests = "tests: ['1.1-before', '1.2-act', '1.3-after']";
   file_put_contents("{$odd}/tests/Dynamic/autoboot.php", sprintf(
      $suite, 'Dynamic', 'Dynamic',
      "autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, tests: \$ran ? ['1.1-before', '1.3-after'] : ['1.1-before', '1.2-act', '1.3-after']"
   ));
   file_put_contents("{$odd}/tests/Partial/autoboot.php", sprintf($suite, 'Partial', 'Partial', <<<SUITE
   autoReport: true, {$tests}, autoBoot: static function (Bootgly\ACI\Tests\Suite \$Suite) use (\$ran): void {
         \$Suite->autoboot(__DIR__);
         foreach (\$Suite->Tests as \$Test) {
            if (\$ran && \$Test->case === 2) {
               return;
            }
            \$Suite->case = \$Test->case;
            \$Suite->test(\$Test)->test();
         }
      }
   SUITE));
   file_put_contents("{$odd}/tests/Silent/autoboot.php", sprintf($suite, 'Silent', 'Silent', <<<SUITE
   {$tests}, JIT: false, autoBoot: static function (Bootgly\ACI\Tests\Suite \$Suite): void {
         \$Suite->autoboot(__DIR__);
         foreach (\$Suite->Tests as \$Test) {
            \$Tester = \$Suite->test(\$Test);
            \$Tester->test();
            if (\$Tester->passed === false) {
               getenv('COUNT') === false ? \$Tester->fail() : \$Suite->failed++;
            }
         }
      }
   SUITE));
   file_put_contents("{$odd}/tests/Teardown/autoboot.php", sprintf($suite, 'Teardown', 'Teardown', <<<SUITE
   autoReport: true, {$tests}, autoBoot: static function (Bootgly\ACI\Tests\Suite \$Suite) use (\$act): void {
         \$Suite->autoboot(__DIR__);
         \$Suite->autoinstance(true);
         \$Suite->summarize();
         foreach (\$act('Teardown/end') as \$assertion);
      }
   SUITE));

   foreach (['Bootgly', 'Console', 'Web'] as $platform) {
      $plant("{$directory}/{$platform}/Demo/tests", $platform);
      mkdir("{$directory}/{$platform}/tests", 0o700, true);
      file_put_contents("{$directory}/{$platform}/tests/autoboot.php", "<?php\nreturn new Bootgly\\ACI\\Tests\\Suites(directories: ['Demo/']);\n");
   }

   // # A live HTTP server suite: its second case declares and fails by the plan
   $site = "{$directory}/projects/Site";
   mkdir("{$site}/tests/Server", 0o700, true);
   file_put_contents("{$site}/tests/autoboot.php", "<?php\nreturn new Bootgly\\ACI\\Tests\\Suites(directories: ['tests/Server/']);\n");
   $act = var_export("{$directory}/act.php", true);
   file_put_contents("{$site}/tests/Server/autoboot.php", <<<AUTOBOOT
   <?php
   use Bootgly\ACI\Logs\Data\Display;
   use Bootgly\ACI\Tests\Suite;
   use Bootgly\API\Endpoints\Server\Modes;
   use Bootgly\WPI\Nodes\HTTP_Server_CLI;

   require {$act};

   return new Suite(
      autoBoot: function (Suite|null \$Suite = null) use (\$log): true {
         Display::show(Display::NONE);
         if (defined('BOOTGLY_PROJECT') === false) {
            define('BOOTGLY_PROJECT', require BOOTGLY_ROOT_DIR . 'projects/Demo/HTTP_Server_CLI/HTTP_Server_CLI.Project.php');
         }
         HTTP_Server_CLI::pretest(\$Suite, specs: __DIR__);

         \$Server = new HTTP_Server_CLI(Mode: Modes::Test);
         \$Server->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: (int) getenv('PORT'), workers: 1));
         \$Server->start();
         \$log('boot', 'Server');
         \$Server->Commands->command('test');

         \$Server->Process->stopping = true;
         \$Server->Process->Children->terminate();
         \$Server->Process->State->clean();

         return true;
      },
      suiteName: 'Server',
      tests: ['1.1-before', '1.2-act', '1.3-after']
   );
   AUTOBOOT);
   foreach (['1.1-before' => '', '1.2-act' => 'Server', '1.3-after' => ''] as $case => $planned) {
      $retry = $planned !== '' ? "retry: \$declare('{$planned}')," : '';
      $body = $planned !== ''
         ? "\$attempt = \$log('act', '{$planned}', 'acts');\n"
            . "      return str_ends_with(\$response, 'pong') && (json_decode((string) getenv('PLAN'), true)['{$planned}'][\$attempt] ?? 'fail') === 'pass'\n"
            . "         ?: \"attempt {\$attempt} of {$planned} failed\";"
         : "return str_ends_with(\$response, 'pong') ?: 'no answer';";
      file_put_contents("{$site}/tests/Server/{$case}.Test.php", <<<TEST
      <?php
      use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
      use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
      use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;

      require {$act};

      return new Test(
         {$retry}
         request: static fn (): string => "GET / HTTP/1.1\r\nHost: localhost\r\n\r\n",
         response: static fn (Request \$Request, Response \$Response): Response => \$Response(body: 'pong'),
         test: static function (string \$response) use (\$log) {
            {$body}
         }
      );
      TEST);
   }

   // ! What the runner itself reads from the environment stays out of the
   //   children — and a CI's own job summary out of their reach
   $clean = getenv();
   foreach ([
      ...array_merge(...array_values(Agent::MARKERS)),
      'AI_AGENT',
      'BOOTGLY_AGENT_STDOUT_REDIRECTED',
      'BOOTGLY_STORAGE_DIR',
      'BOOTGLY_TEST_DEPTH',
      'BOOTGLY_TEST_ISOLATE_DIR',
      'BOOTGLY_TEST_ISOLATE_TOKEN',
      'BOOTGLY_TEST_TRACE',
      'BOOTGLY_TEST_WORKER',
      'BOOTGLY_TEST_WORKER_COVERAGE',
      'BOOTGLY_TEST_WORKER_MODE',
      'BOOTGLY_TEST_WORKER_SOCKET',
      'BOOTGLY_TTY',
      'GITHUB_ACTIONS',
      'GITHUB_STEP_SUMMARY',
   ] as $variable) {
      unset($clean[$variable]);
   }
   $clean['STATE'] = $state;

   // ! Below the ephemeral range: no socket bound to port 0, and no connection,
   //   takes it between this check and the bind of who asked for it
   $reserve = static function (): int {
      do {
         $port = random_int(20_000, 32_000);
         $Socket = @stream_socket_server("tcp://127.0.0.1:{$port}");
      } while ($Socket === false);
      fclose($Socket);

      return $port;
   };

   $run = static function (
      array $arguments,
      array $plan = [],
      bool $agent = true,
      array $environment = [],
      array $settings = [],
      null|Closure $While = null,
      string $project = 'App',
      bool $relative = false
   ) use ($directory, $state, $clean, $reserve): array {
      foreach (glob("{$state}/*") ?: [] as $file) {
         unlink($file);
      }
      $options = [];
      if (isset($environment['SIGNAL']) || isset($environment['LOSE']) || str_contains((string) json_encode($plan), 'untrace')) {
         $settings['auto_prepend_file'] = "{$directory}/hook.php";
      }
      // ! What PHP displays never goes before the document
      $settings += ['zend.assertions' => '1', 'bootgly.assertions' => '1', 'opcache.jit' => '0', 'display_errors' => 'stderr'];
      foreach ($settings as $setting => $value) {
         $options[] = '-d';
         $options[] = "{$setting}={$value}";
      }

      $outputs = ["{$state}/stdout", "{$state}/stderr"];
      $Process = proc_open(
         [PHP_BINARY, ...$options, $relative ? '../../bootgly' : "{$directory}/bootgly", 'test', ...$arguments],
         // ! Files, not pipes: a process an attempt left behind would keep a pipe open
         [['file', '/dev/null', 'r'], ['file', $outputs[0], 'w'], ['file', $outputs[1], 'w']],
         $pipes,
         "{$directory}/projects/{$project}",
         $environment + ($agent ? ['AI_AGENT' => '1'] : [])
            + ['PLAN' => (string) json_encode($plan), 'PORT' => (string) $reserve()] + $clean
      );
      if (is_resource($Process) === false) {
         throw new RuntimeException('Could not run the retry kit.');
      }
      if ($While !== null) {
         $While($Process, $state);
      }
      $code = proc_close($Process);

      [$stdout, $stderr] = array_map(static fn (string $file): string => (string) file_get_contents($file), $outputs);
      // ! Where a coverage extension keeps the JIT off, every PHP process says so as it starts
      $stderr = (string) preg_replace('/^\n?(?:PHP )?Warning: +JIT is incompatible with third party extensions .*\n/m', '', $stderr);
      $document = json_decode($stdout, true);
      $events = ['events' => [], 'acts' => []];
      foreach (array_keys($events) as $file) {
         foreach (is_file("{$state}/{$file}") ? (array) file("{$state}/{$file}", FILE_IGNORE_NEW_LINES) : [] as $line) {
            [$event, $suite, $attempt, $PID, $ended] = explode(' ', (string) $line);
            $events[$file][] = [
               'event' => $event, 'suite' => $suite, 'attempt' => (int) $attempt, 'PID' => (int) $PID, 'ended' => (int) $ended,
            ];
         }
      }

      return [
         'exit' => $code,
         'document' => is_array($document) ? $document : null,
         'stdout' => $stdout,
         'stderr' => $stderr,
         ...$events,
      ];
   };

   return ['app' => $app, 'state' => $state, 'reserve' => $reserve, 'run' => $run];
};
