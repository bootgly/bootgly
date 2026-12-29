<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests;


use const DIRECTORY_SEPARATOR;
use const PHP_EOL;
use const STR_PAD_BOTH;
use function count;
use function current;
use function is_array;
use function is_callable;
use function is_file;
use function key;
use function max;
use function method_exists;
use function microtime;
use function next;
use function preg_replace;
use function sprintf;
use function str_pad;
use function strlen;
use function trim;
use Closure;
use Exception;
use Throwable;

use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Results;
use Bootgly\ACI\Tests\Suite\Outputs;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Suite\Tester;
use Bootgly\ACI\Tests\Suites;
use Bootgly\API\Environment;


class Suite
{
   /**
    * The message a registered case carries when the run never reached it.
    */
   public const string UNREACHED = 'not reached';

   // * Config
   // auto
   public string|Closure $autoBoot;
   public bool|Closure $autoInstance;
   public bool $autoReport;
   public bool $autoSummarize;
   /**
    * Default Fixture propagated to Tests without their own Fixture.
    */
   public null|Fixture $Fixture;
   // engine
   /**
    * Whether this Suite's cases run under the JIT. `false` isolates the Suite
    * in a fresh child PHP process started with `-d opcache.jit=0` whenever the
    * runner's JIT is active — for a Suite an engine defect crashes under the
    * JIT, so neither its `autoBoot` closure, its cases, nor classes compiled by
    * earlier suites execute JIT code. Note that `autoboot.php` itself is still
    * included in the parent once to read `Suite::$JIT` (and again in the child),
    * so top-level `autoboot.php` should remain side-effect-free. When the JIT
    * is already off or disabled at startup, the Suite runs in-process without
    * an error.
    */
   public bool $JIT;
   // exit
   public static bool $exitOnFailure = false;
   // output
   /** Mute per-case and per-suite human output — runner views render instead. */
   public static bool $quiet = false;
   /**
    * How deep the human list output goes (`--output`) — rendering only. At
    * `Outputs::Suite` the runner prints each suite's line: a Suite prints only
    * its failed cases, framed by its header.
    */
   public static Outputs $output = Outputs::Assertion;
   /** Runner-view observer — notified with the owning Suite after each case record. */
   public static null|Closure $Observer = null;
   /** Runner trace — notified with the owning Suite each time it moves to another case, or is handed one, before that case runs. */
   public static null|Closure $Tracer = null;
   // pretesting
   /** @var array<object> */
   public array $testables;

   // * Data
   public Logger $Logger {
      get {
         if ( isSet($this->Logger) === false ) {
            $this->Logger = new Logger(channel: static::class);
         }

         return $this->Logger;
      }
   }
   public string $name;
   /** @var array<string> */
   public array $tests;
   /** @var array<int,Test> */
   public array $Tests;
   public protected(set) Tester $Tester;
   /** @var array<string> */
   public array $artfacts;

   // * Metadata
   public int $failed;
   public int $passed;
   public int $skipped;
   /**
    * Files of the cases handed to a Tester — a case that ran, even when its
    * runner does not record it (a Suite without `autoReport`) — each with the
    * results of its assertions, or `false` when it did not run to its end. A
    * file listed twice has the worst of its two cases (`merge()`).
    * @var array<string,false|array<int,bool|null>>
    */
   public array $reached = [];
   /**
    * The same, apart for each case of a file: `file => case => results`.
    * @var array<string,array<int,false|array<int,bool|null>>>
    */
   private array $outcomes = [];
   /**
    * Files of the cases handed to a Tester that declare `Test->retry`, with
    * the number each one declares.
    * @var array<string,int>
    */
   private array $declared = [];
   /**
    * How many times each failed case runs again, by case index — `[]` unless
    * those cases alone decide this Suite: every failure is in a case that
    * declares `Test->retry`, and every case of the run was reached.
    * @var array<int,int>
    */
   public array $retries {
      get {
         // ? A failure without a record
         if ($this->unrecorded !== 0) {
            return [];
         }

         $retries = [];
         $reached = $this->reached;
         // @@
         foreach ($this->records as $record) {
            if ($record['status'] === 'failed') {
               $retry = $this->declared[$record['file']] ?? null;
               // ? A failure that is not of such a case
               if ($retry === null || $record['case'] < 1) {
                  return [];
               }
               $retries[$record['case']] = $retry;
            }
            if ($record['status'] !== 'skipped' || $record['message'] !== self::UNREACHED) {
               $reached[$record['file']] = $record['results'];
            }
         }

         // ? A case that did not run proves nothing, whatever a retry finds
         foreach ($this->expect() as $file) {
            if (isSet($reached[$file]) === false) {
               return [];
            }
         }

         // :
         return $retries;
      }
   }
   /**
    * Ordered per-case records (status + per-assertion results) for runner views.
    * `thrown` tells a failure that is of no assertion: the last result, a
    * `false`, stands for the Throwable that ended the case.
    * @var array<int,array{case:int,file:string,status:string,results:array<int,bool|null>,description:null|string,message:null|string,debug:null|string,elapsed:null|string,thrown?:true}>
    */
   public array $records;
   /**
    * How many failures this Suite only counts: no record tells of them, so
    * nobody knows of which case they are.
    */
   public int $unrecorded {
      get {
         $unrecorded = $this->failed;
         foreach ($this->records as $record) {
            if ($record['status'] === 'failed') {
               $unrecorded--;
            }
         }

         return $unrecorded;
      }
   }
   /**
    * Whether this run expects cases and not one ran, nor was even handed to a
    * Tester: whatever drove the Suite never ran them. A case recorded only as
    * "not reached" (summarize() settles those) did not run either.
    */
   public bool $vacant {
      get {
         if ($this->reached !== [] || $this->expect() === []) {
            return false;
         }
         foreach ($this->records as $record) {
            if ($record['status'] !== 'skipped' || $record['message'] !== self::UNREACHED) {
               return false;
            }
         }

         return true;
      }
   }
   /**
    * One line per failed case, in run order — `file: description (message)`,
    * `file: message` when the failing assertion has no description of its own,
    * `(suite)` for a failure outside any case — what the runner prints for a
    * Suite whose `autoBoot` muted the Display (a live E2E suite), and what any
    * caller can report to name which case failed and why.
    * @var array<int,string>
    */
   public array $failures {
      get {
         $failures = [];
         // @@
         foreach ($this->records as $record) {
            // ?
            if ($record['status'] !== 'failed') {
               continue;
            }

            $file = $record['file'] !== '' ? $record['file'] : '(suite)';
            $description = $record['description'] ?? '';
            $message = $record['message'] ?? '';
            $line = match (true) {
               $description !== '' && $message !== '' => "{$file}: {$description} ({$message})",
               $description !== '' => "{$file}: {$description}",
               $message !== '' => "{$file}: {$message}",
               default => "{$file}: failed"
            };

            // ! One plain line: no color codes, no line breaks
            $failures[] = trim((string) preg_replace(['/\e\[[\d;]*m/', '/\s+/'], ['', ' '], $line));
         }

         // :
         return $failures;
      }
   }
   // # Stats
   public int $assertions;
   // public static int $cases = 0;
   public static int $suite = 0;
   // # Time
   public float $started;
   public float $finished;
   public float $elapsed;
   // # Output
   public int $case = 0 {
      set {
         $this->case = $value;
         $this->handed = null;
         $this->settled = 0;

         if (self::$Tracer !== null) {
            (self::$Tracer)($this);
         }
      }
   }
   /**
    * The last case handed to a Tester since `case` moved: a runner does not have
    * to move it.
    * @var null|array{case:int,file:string}
    */
   private null|array $handed = null;
   /**
    * How many records there were when the case under way started: one of them may
    * be its own, from before its `retest`.
    */
   private int $settled = 0;
   /**
    * The case under way: the one the run is at, when it neither ran to its end
    * nor has a record — `null` between two cases, `file` empty when this Suite
    * registers no such case.
    * @var null|array{case:int,file:string}
    */
   public null|array $running {
      get {
         $running = $this->handed;
         if ($running === null) {
            if ($this->case < 1) {
               return null;
            }
            $running = ['case' => $this->case, 'file' => $this->expect()[$this->case] ?? ''];
         }

         ['case' => $case, 'file' => $file] = $running;
         if ($file === '') {
            return $running;
         }
         if (($this->outcomes[$file][$case] ?? false) !== false) {
            return null;
         }
         // ? A Suite may list one file twice: only its own record ends a case
         foreach ($this->records as $index => $record) {
            if ($index >= $this->settled && $record['file'] === $file && $record['case'] === $case) {
               return null;
            }
         }

         return $running;
      }
   }
   public int $target;
   public static int $width = 0;
   /** Whether this Suite's header banner already printed to an unmuted Display */
   private bool $headed = false;


   /**
    * Construct Test Suite.
    * 
    * @param null|string|Closure $autoBoot
    * @param null|bool $autoInstance
    * @param null|bool $autoReport
    * @param null|bool $autoSummarize
    * @param null|bool $exitOnFailure
    * @param null|array<object> $testables
    * @param null|string $suiteName
   * @param null|Fixture $Fixture
    * @param null|bool $JIT `false` runs this Suite's cases with the JIT off (see `$JIT`).
    * @param array<int|string,string|array<string>> $tests
    */
   public function __construct (
      // * Data (required)
      array $tests,
      // * Config (optional)
      null|string|Closure $autoBoot = null,
      null|bool $autoInstance = null,
      null|bool $autoReport = null,
      null|bool $autoSummarize = null,
      null|bool $exitOnFailure = null,
      null|array $testables = null,
      null|string $suiteName = null,
      null|Fixture $Fixture = null,
      null|bool $JIT = null,
   )
   {
      // !
      // * Config
      // auto
      $this->autoBoot = $autoBoot ?? '';
      $this->autoInstance = $autoInstance ?? false;
      $this->autoReport = $autoReport ?? false;
      $this->autoSummarize = $autoSummarize ?? false;
      $this->Fixture = $Fixture;
      // engine
      $this->JIT = $JIT ?? true;
      // exit
      self::$exitOnFailure = $exitOnFailure ?? self::$exitOnFailure;
      // pretesting
      $this->testables = $testables ?? [];

      // * Data
      $this->name = $suiteName ?? '';
      $this->tests = self::list($tests);
      $this->Tests = [];

      // * Metadata
      // # Status
      $this->failed = 0;
      $this->passed = 0;
      $this->skipped = 0;
      $this->records = [];
      // # Stats
      $this->assertions = count($this->tests);
      Assertions::$count += $this->assertions;
      // # Time
      $this->started = microtime(true);
      // # Output
      // width
      $width = 0;
      foreach ($this->tests as $file) {
         $length = strlen($file);
         if ($length > $width) {
            $width = $length;
         }
      }
      self::$width = $width + 1;


      // @
      // # Pretest
      $testables = $this->testables;
      foreach ($testables as $testable) {
         method_exists($testable, 'pretest')
            ? $testable::pretest()
            : false;
      }
   }

   // # Test Suite
   /**
    * Autoboot Test Suite.
    * 
    * @param string $pathbase
    */
   public function autoboot (string $pathbase): void
   {
      $this->separate(header: $this->name); // Test Suite Specs

      // @@
      // !
      $case_target = $this->target ?? 0;
      $dir = $pathbase . DIRECTORY_SEPARATOR;
      foreach ($this->tests as $index => $test) {
         // !
         $case_index = $index + 1;
         // ?
         if ($case_target > 0 && $case_index !== $case_target) {
            continue;
         }

         // ! The case being loaded — set before the include, so a spec that
         //   fails to load is blamed on itself, not on the one before it
         $this->case = $case_index;
         $file = "{$dir}{$test}.Test.php";
         // ? Absent test case
         // Resolved here, not through a silenced include: silencing the include
         // also hides every diagnostic the test case emits while loading, which
         // turns a broken case into a silent no-op.
         if ( is_file($file) === false ) {
            // ? Private test case (`_*.Test.php` is not versioned)
            if ($test[0] === '_') {
               // ! A placeholder, not a `continue`: dropping the entry made the
               //   case vanish from every counter AND handed its name to the
               //   next case that ran, which then reported a pass under a file
               //   that does not exist. It is listed, so it is skipped.
               $Placeholder = new Test(
                  test: static fn (): bool => true,
                  skip: true
               );
               $Placeholder->index(case: $case_index, file: $test);

               $this->Tests[] = $Placeholder;

               continue;
            }

            throw new Exception("Test case not found: \n {$dir}{$test}");
         }

         // @
         $Test = include $file;
         // ?
         if ($Test instanceof Test === false) {
            throw new Exception("Test case must return a Test instance: \n {$dir}{$test}");
         }

         // * Metadata (Test Case)
         $Test->index(
            case: $case_index,
            last: $this->assertions === $case_index ? true : null,
            file: $test
         );

         $this->Tests[] = $Test;
      }

      // ! Every spec is loaded — no case runs until one is started, so a
      //   crash from here on is the suite's own (Suite::abort())
      $this->case = 0;
   }
   /**
    * Autoinstance Test Suite.
    * 
    * @param bool|callable $instance
    */
   public function autoinstance (bool|callable $instance): void
   {
      if ($instance === true) {
         foreach ($this->Tests as $Test) {
            // ! The case being run — skip() stamps its records with it, the same
            //   channel the WPI runners already write before each case. Without it
            //   a skipped case inherits whatever index autoboot() left behind.
            $this->case = $Test->case ?? $this->case;
            // ! The name travels with the case. The array pointer cannot be the
            //   cursor here: autoboot() walks past every non-target case without
            //   advancing it, so a targeted run read the FIRST entry's name for
            //   whatever case it actually ran.
            $file = $Test->file ?? (current($this->tests) ?: '');
            // @ Skip test
            // ? Private files — `_*.Test.php` is not versioned, so it is absent
            //   on any checkout but its author's (skip already set by autoboot)
            if (
               $file !== ''
               && $file[0] === '_'
               && ($Test->skip === true || Environment::match(Environment::CI_CD) === true)
            ) {
               $this->skip('(@private)', $file);

               continue;
            }
            // ? Skip
            if ($Test->skip === true && $Test->ignore === false) {
               $this->skip(file: $file);

               continue;
            }

            // @
            $this->test($Test)?->test();
         }
      }

      // @ Check if is callable
      if ( is_callable($instance) ) {
         // @ Pass artfacts returned by autoboot
         $instance(...$this->artfacts);
      }
   }
   /**
    * Add a separator to the Test Suite.
    * 
    * @param string $header
    *
    * @return void
    */
   public function separate (string $header): void
   {
      if (Results::$enabled || self::$quiet) {
         return;
      }
      // ? Suite output — the header only frames failed cases (the runner
      //   prints the suite's own line at its end)
      if (self::$output === Outputs::Suite && $this->failed === 0) {
         return;
      }
      // ? Once per suite, and only when the message segment can print
      if ($this->headed || (Display::$segments & Display::MESSAGE) === 0) {
         return;
      }

      $label = match (true) {
         $header !== '' => ' @#Cyan:(' . Suites::$count . ') @;' . ' @#Blue: ' . $header . '  @;',
         self::$output === Outputs::Suite => ' @#Cyan:(' . Suites::$count . ')  @;',
         default => '',
      };
      if ($label !== '') {
         $this->headed = true;

         // @ Pad string with `=`
         $length = self::$width + 44;

         $banner = str_pad(
            string: $label,
            length: $length,
            pad_string: '=',
            pad_type: STR_PAD_BOTH
         );

         // @ Output header separator
         $this->Logger->log(debug: "@#white:{$banner} @;@\\;");
      }
   }

   // # Test Case(s)
   /**
    * List Test Cases.
    * 
    * @param array<string|array<string>> $tests
    * @param string $prefix
    * 
    * @return array<string>
    */
   public static function list (array $tests, string $prefix = ''): array
   {
      $result = [];

      foreach ($tests as $key => $value) {
         if ( is_array($value) ) {
            $newPrefix = "{$prefix}{$key}";

            $result = [
               ...$result, ...self::list($value, $newPrefix)
            ];
         }
         else {
            $result[] = "{$prefix}{$value}";
         }
      }

      return $result;
   }
   /**
    * Test the current Test Case.
    * 
    * @param null|Test $Test
    *
    * @return Tester|null
    */
   public function test (null|Test $Test): Tester|null
   {
      if ($Test === null) {
         $this->skipped++;

         next($this->tests);

         return null;
      }

      $Test->Fixture ??= $this->Fixture;

      $running = self::$Tracer !== null ? $this->running : null;

      $this->Tester = new Tester($this, $Test);
      // ! Reached — never settled as "not reached", recorded or not
      $file = $Test->file ?? (current($this->tests) ?: '');
      $this->reach($Test->case ?? 0, $file, false);
      $this->handed = ['case' => $Test->case ?? 0, 'file' => $file];
      $this->settled = 0;
      if ($Test->retry !== null) {
         $this->declared[$file] = $Test->retry;
      }
      // ? Told already by a runner that moved `case` to it
      if (self::$Tracer !== null && $this->running !== $running) {
         (self::$Tracer)($this);
      }

      if (key($this->tests) < $this->assertions) {
         next($this->tests);
      }

      return $this->Tester;
   }
   /**
    * Resume a case that already ended, for its `retest`: it is under way again,
    * and a process that dies from here on died in it, not between two cases.
    *
    * @param int $case The case index.
    * @param string $file The case file.
    */
   public function resume (int $case, string $file): void
   {
      $this->reach($case, $file, false);
      $this->handed = ['case' => $case, 'file' => $file];
      $this->settled = count($this->records);

      if (self::$Tracer !== null) {
         (self::$Tracer)($this);
      }
   }
   /**
    * Tell how far a case handed to a Tester got.
    *
    * @param int $case The case index.
    * @param string $file The case file.
    * @param false|array<int,bool|null> $results The results of its assertions once
    *        it ran to its end, `false` until then.
    */
   public function reach (int $case, string $file, false|array $results): void
   {
      $this->outcomes[$file][$case] = $results;

      foreach ($this->outcomes[$file] as $other => $outcome) {
         if ($other !== $case) {
            $results = self::merge($results, $outcome);
         }
      }
      $this->reached[$file] = $results;
   }
   /**
    * Merge what two cases of one file did into the worst of both: `false` when one
    * of them did not run to its end, and an assertion that one of them skipped, or
    * did not have, is a skipped one.
    *
    * @param false|array<int,bool|null> $results
    * @param false|array<int,bool|null> $others
    *
    * @return false|list<bool|null>
    */
   public static function merge (false|array $results, false|array $others): false|array
   {
      if ($results === false || $others === false) {
         return false;
      }

      $merged = [];
      $count = max(count($results), count($others));
      for ($assertion = 0; $assertion < $count; $assertion++) {
         $result = $results[$assertion] ?? null;
         $other = $others[$assertion] ?? null;
         $merged[] = $result === null || $other === null ? null : $result && $other;
      }

      return $merged;
   }
   /**
    * Skip a Test Case.
    * 
    * @param null|string $info
    * @param null|string $file The case's file name. Falls back to the internal
    *        array pointer for runners that walk the list themselves (the WPI
    *        SAPI runner, the Mail E2E autoboot), which keep it in sync.
    * @return void
    */
   public function skip (null|string $info = null, null|string $file = null): void
   {
      $file ??= current($this->tests);

      $this->skipped++;

      next($this->tests);

      $case_index = sprintf('%03d', $this->case);

      // @ Record the case for runner views
      $this->records[] = [
         'case' => $this->case,
         'file' => $file ?: '',
         'status' => 'skipped',
         'results' => [],
         'description' => null,
         'message' => $info,
         'debug' => null,
         'elapsed' => null,
      ];
      if (self::$Observer !== null) {
         (self::$Observer)($this);
      }

      if (Results::$enabled === false && self::$quiet === false && self::$output !== Outputs::Suite) {
         // @ Set additional info
         if ($info) {
            $info = "\033[1;35m $info \033[0m";
         }

         $this->Logger->log(debug: 
            "\e[30m\e[47m $case_index \e[0m\e[0;30;43m SKIP  @; \e[90m$file\e[0m$info" . PHP_EOL
         );
      }

      // @ Record result for AI agent output
      Results::record(
         suite: $this->name,
         case: $this->case,
         file: $file ?: '',
         status: 'skipped'
      );
   }

   /**
    * Abort the Test Suite on a Throwable that escaped its cases.
    *
    * The crash becomes a failed case — the case that was running when it has
    * no record yet, the next case without one otherwise, or the suite itself
    * (case 0) when no case had started — and the Suite is summarized, so every
    * registered case is still accounted for.
    *
    * @param Throwable $Throwable
    *
    * @return void
    */
   public function abort (Throwable $Throwable): void
   {
      // !
      $origin = $Throwable::class;
      $message = "{$origin}: {$Throwable->getMessage()} in {$Throwable->getFile()}:{$Throwable->getLine()}";
      $recorded = [];
      foreach ($this->records as $record) {
         $recorded[$record['file']] = true;
      }

      // @ Blame the running case, or the next one without a record
      $case = 0;
      $file = '';
      if ($this->case > 0) {
         foreach ($this->expect() as $index => $name) {
            if ($index >= $this->case && isSet($recorded[$name]) === false) {
               $case = $index;
               $file = $name;
               break;
            }
         }
      }

      $this->failed++;

      // @ Record the case for runner views
      $this->records[] = [
         'case' => $case,
         'file' => $file,
         'status' => 'failed',
         'results' => [],
         'description' => null,
         'message' => $message,
         'debug' => null,
         'elapsed' => null,
      ];
      if (self::$Observer !== null) {
         (self::$Observer)($this);
      }

      if (Results::$enabled === false && self::$quiet === false) {
         // ? Suite output — frame with the suite header once if not yet printed
         if (self::$output === Outputs::Suite) {
            $this->separate(header: $this->name);
         }

         $case_index = sprintf('%03d', $case);

         $this->Logger->log(debug:
            "\033[30m\033[47m {$case_index} \033[0m\033[0;30;41m FAIL \033[0m {$file}" . PHP_EOL
            . " ↪️\033[91m{$message}\033[0m" . PHP_EOL . PHP_EOL
         );
      }

      // @ Record result for AI agent output
      Results::record(
         suite: $this->name,
         case: $case,
         file: $file,
         status: 'failed',
         message: $message
      );

      $this->summarize();
   }
   /**
    * Expect the registered cases of this run.
    *
    * @return array<int,string> The case index => the case file.
    */
   private function expect (): array
   {
      $target = $this->target ?? 0;
      $count = count($this->tests);

      // ? Targeted run
      if ($target > 0) {
         // ? Narrowed list — the WPI runners keep only the targeted spec
         if ($count < $target) {
            return $count === 1 ? [$target => $this->tests[0]] : [];
         }

         return [$target => $this->tests[$target - 1]];
      }

      $expected = [];
      foreach ($this->tests as $index => $file) {
         $expected[$index + 1] = $file;
      }

      return $expected;
   }
   /**
    * Settle the cases this run never reached as skipped.
    *
    * A runner that stops early (fail-fast, a crash, an unreachable server)
    * would otherwise report a total that silently shrank to what ran. Matched
    * by file, so it is idempotent and never re-reports a case that has a record.
    *
    * @return int How many registered cases were not reached.
    */
   private function settle (): int
   {
      // !
      $recorded = $this->reached;
      foreach ($this->records as $record) {
         $recorded[$record['file']] = $record['results'];
      }

      // @@
      $unreached = 0;
      foreach ($this->expect() as $case => $file) {
         if (isSet($recorded[$file])) {
            continue;
         }
         $recorded[$file] = false;

         $unreached++;
         $this->skipped++;

         // @ Record the case for runner views (never printed: a fail-fast
         //   run must not name the cases it did not run)
         $this->records[] = [
            'case' => $case,
            'file' => $file,
            'status' => 'skipped',
            'results' => [],
            'description' => null,
            'message' => self::UNREACHED,
            'debug' => null,
            'elapsed' => null,
         ];
         if (self::$Observer !== null) {
            (self::$Observer)($this);
         }

         // @ Record result for AI agent output
         Results::record(
            suite: $this->name,
            case: $case,
            file: $file,
            status: 'skipped',
            message: self::UNREACHED
         );
      }

      // :
      return $unreached;
   }

   // # Summary
   /**
    * Summarize the Test Suite.
    *
    * Registered cases the run never reached are settled as skipped first, so
    * the counters always add up to the registered total.
    *
    * @return void
    */
   public function summarize (): void
   {
      // !
      $this->settle();
      // ? Counted over every record — a second summarize() (a crash after the
      //   first) must not claim that every case ran
      $unreached = 0;
      foreach ($this->records as $record) {
         if ($record['status'] === 'skipped' && $record['message'] === self::UNREACHED) {
            $unreached++;
         }
      }

      // # Time
      $started = $this->started;
      $finished = $this->finished = microtime(true);

      if (Results::$enabled) {
         // @ Feed incremental stats to Results so the JSON reflects what
         // actually ran (Suites::summarize() may never run if a case fails
         // and exitOnFailure triggers exit(1) before reaching the outer
         // iterator's summarize()). The TOTAL is not fed here: the runner
         // publishes the registered count up front, and the suites this one
         // never reached are the difference.
         if ($this->failed > 0) {
            Results::$suitesFailed++;
         } else if ($this->passed === 0 && $this->skipped > 0) {
            Results::$suitesSkipped++;
         } else {
            Results::$suitesPassed++;
         }
         Results::$assertions += $this->assertions;
         Results::$durationMs += ($finished - $started) * 1000;
         return;
      }

      // ? Quiet — runner views render their own per-suite summary; at Suite
      //   output the runner prints the suite's one line instead
      if (self::$quiet || self::$output === Outputs::Suite) {
         return;
      }

      // # Result
      $failed = "@:error:{$this->failed} failed @;";
      $skipped = "@:notice:{$this->skipped} skipped @;";
      $passed = "@:success:{$this->passed} passed @;";
      // # Stats
      $assertions = "@:info:{$this->assertions} @;";
      // # Time
      $started = $this->started;
      $finished = $this->finished = microtime(true);
      // duration
      $duration = Benchmark::format($started, $finished);
      $duration = "@#Magenta:{$duration}s @;";

      $ran = $unreached > 0
         ? "@#Black:Not reached: {$unreached} test cases. @;"
         : "@#Black:Ran all tests cases. @;";

      // TODO temp
      $this->Logger->log(debug: <<<TESTS

      @#white:------------------------------------------------------------ @;
      @#white:Test Cases: @; {$failed}, {$skipped}, {$passed}
      @#white:# of Assertions: @; {$assertions}
      @#white:Duration: @; {$duration}
      {$ran}
      @#white:------------------------------------------------------------ @;
      \n
      TESTS);
   }
}
