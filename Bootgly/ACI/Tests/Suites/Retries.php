<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests\Suites;


use const PHP_EOL;
use function array_filter;
use function array_key_exists;
use function array_search;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function max;
use function mb_scrub;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function substr;
use function trim;
use function uasort;
use InvalidArgumentException;

use Bootgly\ABI\Code\__String\Controls;
use Bootgly\ACI\Tests\Suite;


/**
 * What failed in one run, and what running it again proved.
 *
 * It holds two things: a suite that failed, when the run was asked to repeat
 * those (`--retry=N`), and a case that failed and declares its own number
 * (`Test->retry`), when such cases are all that failed in their suite. The
 * pool runs each one again, alone and in a fresh process, and hands every new
 * attempt over to be judged.
 *
 * A retry never erases a failure: what then passes is flaky, reported apart
 * with its first failure, and what keeps failing stays failed. It passes only
 * when it proves that everything that failed in the attempts before it ran
 * again and passed (`compare()`), so an attempt reports what a proof needs:
 * its `records`, the cases it `reached`, how many failures are `unrecorded` and,
 * when its process died, its `death` — the `file` of the case that was under way,
 * empty when nobody knows which, `null` when it died outside every case — and
 * the `message` of it.
 *
 * A run with more than `CEILING` failed suites is broken, not unlucky, so none
 * of them is retried; a suite whose failures are all in cases that declare a
 * retry is not one of them.
 *
 * @phpstan-type Failure array{case: int, file: string, message: string}
 * @phpstan-type Item array{
 *    index: int,
 *    directory: string,
 *    case: int,
 *    declared: bool,
 *    limit: int,
 *    attempts: non-empty-list<array<string, mixed>>,
 *    recovered: bool
 * }
 */
final class Retries
{
   /**
    * How many failed suites a run may have and still be retried.
    */
   public const int CEILING = 3;
   /**
    * How much of a failure message one line of text shows.
    */
   private const int EXCERPT = 300;

   // * Config
   /**
    * How many times a failed suite runs again (`>= 1`), `null` for never: only
    * the cases that declare a retry do.
    */
   public private(set) null|int $limit;

   // * Data
   /**
    * The run's own report of each suite that waits for its retries, by suite
    * index.
    *
    * @var array<int, array<string, mixed>>
    */
   public private(set) array $held = [];
   /**
    * What runs again — a suite (`case` is the one a targeted run asked for, or
    * `0`), or a case that declares it — with the run's own attempt first, then
    * one per retry.
    *
    * @var array<string, Item>
    */
   private array $items = [];

   // * Metadata
   /**
    * What to run again, in suite order: `case` is the only one to run, or `0`,
    * and `limit` how many times. No suite when the run has more than `CEILING`
    * failed ones.
    *
    * @var list<array{index: int, directory: string, weight: float, case: int, limit: int}>
    */
   public array $pending {
      get {
         $refused = $this->refusal !== null;
         $pending = [];
         foreach ($this->items as $item) {
            if ($refused && $item['declared'] === false) {
               continue;
            }

            $pending[] = [
               'index' => $item['index'],
               'directory' => $item['directory'],
               'weight' => 1.0,
               'case' => $item['case'],
               'limit' => $item['limit'],
            ];
         }

         return $pending;
      }
   }
   /**
    * Why the failed suites of this run are not retried, `null` when they are.
    */
   public null|string $refusal {
      get {
         $failed = 0;
         foreach ($this->items as $item) {
            if ($item['declared'] === false) {
               $failed++;
            }
         }
         if ($failed <= self::CEILING) {
            return null;
         }

         return "{$failed} suites failed, more than the " . self::CEILING . ' a run may retry: none of them was run again.';
      }
   }
   /**
    * The one report that counts for each suite held here: the retry that
    * passed, or the run's own when none did. A suite whose failed cases ran
    * again without it keeps its own, with the cases that passed in place of the
    * ones that failed.
    *
    * @var list<array<string, mixed>>
    */
   public array $reports {
      get {
         $reports = $this->held;
         foreach ($reports as $index => $report) {
            $reports[$index]['flaky'] = true;
         }
         foreach ($this->items as $item) {
            $index = $item['index'];
            if ($item['recovered'] === false) {
               $reports[$index]['flaky'] = false;
               continue;
            }

            $retry = $item['attempts'][count($item['attempts']) - 1];
            if ($item['declared']) {
               $reports[$index]['cases'] = self::replace($reports[$index], $retry, $item['case']);
            }
            else {
               $reports[$index] = ['flaky' => true] + $retry;
            }
         }
         foreach ($reports as $index => $report) {
            $reports[$index]['failed'] = $report['flaky'] === false;
         }

         return array_values($reports);
      }
   }
   /**
    * How many suites are flaky: they failed, and all that had failed passed.
    */
   public int $recovered {
      get => count(array_filter($this->reports, static fn (array $report): bool => $report['flaky'] === true));
   }
   /**
    * What failed and then passed, each with its first failure and the number of
    * the retry that passed; `declared` tells a case that ran again without its
    * suite from a suite.
    *
    * @var list<array{index: int, directory: string, declared: bool, retry: int, limit: int, case: int, file: string, message: string}>
    */
   public array $flaky {
      get {
         $flaky = [];
         foreach ($this->items as $item) {
            if ($item['recovered'] === false) {
               continue;
            }

            $flaky[] = [
               'index' => $item['index'],
               'directory' => $item['directory'],
               'declared' => $item['declared'],
               'retry' => count($item['attempts']) - 1,
               'limit' => $item['limit'],
               ...self::blame($item['attempts'][0]),
            ];
         }

         return $flaky;
      }
   }
   /**
    * What ran again and never passed, each with the failure of every attempt:
    * the run's own first, then one per retry.
    *
    * @var list<array{index: int, directory: string, declared: bool, limit: int, failures: non-empty-list<Failure>}>
    */
   public array $failed {
      get {
         $failed = [];
         foreach ($this->items as $item) {
            // ? Recovered, or never run again
            if ($item['recovered'] || count($item['attempts']) === 1) {
               continue;
            }

            $failures = [];
            foreach ($item['attempts'] as $report) {
               $failures[] = self::blame($report);
            }
            $failed[] = [
               'index' => $item['index'],
               'directory' => $item['directory'],
               'declared' => $item['declared'],
               'limit' => $item['limit'],
               'failures' => $failures,
            ];
         }

         return $failed;
      }
   }


   /**
    * Hold what failed in one run.
    *
    * @param null|int $limit How many times each failed suite runs again (`>= 1`), `null` for never.
    */
   public function __construct (null|int $limit = null)
   {
      if ($limit !== null && $limit < 1) {
         throw new InvalidArgumentException("Retry limit must be >= 1, got {$limit}.");
      }

      // * Config
      $this->limit = $limit;
   }

   /**
    * Parse and validate a `--retry=N` value (`N >= 1`).
    */
   public static function parse (string $specification): int
   {
      $value = trim($specification);
      if (preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
         throw new InvalidArgumentException(
            "Invalid --retry value '{$specification}': use a positive integer (e.g. --retry=1)."
         );
      }
      // ? The cast stops at the largest integer, without a word
      $limit = (int) $value;
      if ((string) $limit !== $value) {
         throw new InvalidArgumentException("Invalid --retry value '{$specification}': it does not fit an integer.");
      }

      return $limit;
   }

   /**
    * Hold the report of a suite's own attempt when something of it runs again:
    * the cases its `retries` name, or the whole suite. A process that died
    * (`death`) is a failure no case declared, so its suite runs again whole or
    * not at all.
    *
    * @param array<string, mixed> $report
    * @param int $case The one case a targeted run asked for, `0` for the suite.
    *
    * @return bool Whether it waits for a retry — a failure that does not is final.
    */
   public function hold (array $report, int $case = 0): bool
   {
      if (($report['failed'] ?? true) === false) {
         return false;
      }

      // ! The output was printed: a run must not hold it until its end
      unset($report['stdout'], $report['stderr']);

      $index = self::index($report);
      $items = [];
      $retries = isset($report['death']) ? null : ($report['retries'] ?? null);
      foreach (is_array($retries) ? $retries : [] as $declared => $limit) {
         $items[] = [(int) $declared, true, is_int($limit) ? $limit : 1, self::narrow($report, (int) $declared)];
      }
      if ($items === [] && $this->limit !== null) {
         $items[] = [$case, false, $this->limit, $report];
      }
      if ($items === []) {
         return false;
      }

      $this->held[$index] = $report;
      foreach ($items as [$case, $declared, $limit, $attempt]) {
         $this->items["{$index}/{$case}"] = [
            'index' => $index,
            'directory' => is_string($report['directory'] ?? null) ? $report['directory'] : '',
            'case' => $case,
            'declared' => $declared,
            'limit' => $limit,
            'attempts' => [$attempt],
            'recovered' => false,
         ];
      }
      // ! A pool reports its suites as they end
      uasort($this->items, static fn (array $A, array $B): int => [$A['index'], $A['case']] <=> [$B['index'], $B['case']]);

      return true;
   }

   /**
    * Judge the report of one retry of what is held here.
    *
    * It passes only when it did not fail and proved what had failed in every
    * attempt before it: a retry that skipped it, or never reached it, says
    * nothing about the failure, so it counts as failed.
    *
    * @param array<string, mixed> $report
    * @param int $case The one case that ran, `0` for the suite.
    *
    * @return bool Whether it passed.
    */
   public function judge (array $report, int $case = 0): bool
   {
      $index = self::index($report);
      $key = "{$index}/{$case}";
      if (isset($this->items[$key]) === false) {
         throw new InvalidArgumentException("Suite {$index} is not held to run again" . ($case > 0 ? " at case {$case}." : '.'));
      }

      unset($report['stdout'], $report['stderr']);

      $passed = ($report['failed'] ?? true) === false;
      if ($passed) {
         // @@
         foreach ($this->items[$key]['attempts'] as $attempt) {
            $unproven = self::compare($attempt, $report);
            if ($unproven === null) {
               continue;
            }

            $passed = false;
            $report['records'] = [[
               ...$unproven,
               'status' => 'failed',
               'results' => [],
               'description' => null,
               'message' => 'The retry skipped what had failed, or never reached it, so it proves nothing.',
            ]];
            $report['cases'] = [];
            break;
         }
      }

      $this->items[$key]['attempts'][] = $report;
      $this->items[$key]['recovered'] = $passed;

      return $passed;
   }

   /**
    * Format what the retries found as a human-readable block, empty when
    * nothing ran again.
    */
   public function format (): string
   {
      $lines = [];

      $flaky = $this->flaky;
      if ($flaky !== []) {
         $count = count($flaky);
         $lines[] = "Flaky — failed, then passed when run again alone ({$count}):";
         foreach ($flaky as $item) {
            $name = self::name($item, $item['case']);
            $lines[] = "   ({$item['index']}) {$name} — passed on retry {$item['retry']} of {$item['limit']}";
            $lines[] = '      first failure: ' . self::describe($item);
         }
      }

      $failed = $this->failed;
      if ($failed !== []) {
         $count = count($failed);
         $lines[] = "Failed in every attempt ({$count}):";
         foreach ($failed as $item) {
            $name = self::name($item, $item['failures'][0]['case']);
            $lines[] = "   ({$item['index']}) {$name}";
            foreach ($item['failures'] as $attempt => $failure) {
               $label = $attempt === 0 ? 'first attempt' : "retry {$attempt} of {$item['limit']}";
               $lines[] = "      {$label}: " . self::describe($failure);
            }
         }
      }

      $refusal = $this->refusal;
      if ($refusal !== null) {
         $lines[] = "[test] --retry: {$refusal}";
      }

      $text = '';
      foreach ($lines as $line) {
         $text .= $line . PHP_EOL;
      }

      return $text;
   }

   /**
    * Compose one GitHub Actions `::warning::` command per flaky suite or case.
    *
    * @return list<string>
    */
   public function annotate (): array
   {
      $commands = [];
      foreach ($this->flaky as $item) {
         $kind = $item['declared'] ? 'case' : 'suite';
         $name = self::name($item, $item['case']);
         $failure = self::describe($item);
         // ! `%` introduces an escape in a workflow command; the text has no line break left
         $message = str_replace(
            '%',
            '%25',
            "{$name} failed, then passed on retry {$item['retry']} of {$item['limit']}: {$failure}"
         );
         $commands[] = "::warning title=Flaky test {$kind}::{$message}";
      }

      return $commands;
   }

   /**
    * Compose one Markdown list item per flaky suite or case, for a CI job
    * summary.
    *
    * @return list<string>
    */
   public function digest (): array
   {
      $items = [];
      foreach ($this->flaky as $item) {
         $kind = $item['declared'] ? 'case' : 'suite';
         // ! Both go in a code span, where only a backtick is markup
         $name = str_replace('`', "'", self::name($item, $item['case']));
         $failure = str_replace('`', "'", self::describe($item));
         $items[] = "- **Flaky test {$kind}** `{$name}`: passed on retry {$item['retry']} of {$item['limit']}; first failure: `{$failure}`";
      }

      return $items;
   }

   /**
    * Narrow the report of a suite to one of its failed cases.
    *
    * @param array<string, mixed> $report
    *
    * @return array<string, mixed>
    */
   private static function narrow (array $report, int $case): array
   {
      foreach (['cases', 'records'] as $list) {
         $kept = [];
         foreach (is_array($report[$list] ?? null) ? $report[$list] : [] as $entry) {
            if (is_array($entry) && ($entry['case'] ?? null) === $case) {
               $kept[] = $entry;
            }
         }
         $report[$list] = $kept;
      }

      return $report;
   }

   /**
    * Replace a failed case in the results of its suite by the one of the retry
    * that passed.
    *
    * @param array<string, mixed> $report
    * @param array<string, mixed> $retry
    *
    * @return list<mixed>
    */
   private static function replace (array $report, array $retry, int $case): array
   {
      $again = self::narrow($retry, $case)['cases'];
      $cases = [];
      foreach (is_array($report['cases'] ?? null) ? $report['cases'] : [] as $entry) {
         if (is_array($entry) === false || ($entry['case'] ?? null) !== $case) {
            $cases[] = $entry;
            continue;
         }

         foreach (is_array($again) ? $again : [] as $passed) {
            $cases[] = $passed;
         }
         $again = [];
      }

      return $cases;
   }

   /**
    * Compare a retry that did not fail with an attempt before it and return the
    * first failure of that attempt it did not prove.
    *
    * A failed case is proven where it failed: the assertion that was false has
    * to be in the retry, and not skipped. A case that threw is proven there too,
    * or by a retry that ran it to its end and threw nothing. When nobody knows
    * where, the retry has to have run the case whole: a case the runner failed
    * with every assertion true, and the one that was under way when the process
    * died. When nobody knows the case either — a death, or a failure the suite
    * only counted — that holds for every case of the retry, but for what the
    * first attempt itself skipped, not for what it never reached. A failure
    * outside the cases is proven by a suite that got past it: it ran one of
    * them, and reached every one that had run before.
    *
    * @param array<string, mixed> $first
    * @param array<string, mixed> $retry
    *
    * @return null|array{case: int, file: string} `null` when it proved them all.
    */
   private static function compare (array $first, array $retry): null|array
   {
      $before = self::attest($first);
      $after = self::attest($retry);

      // ? No case ran: whatever failed did not either
      if ($before + $after !== [] && array_filter($after, is_array(...)) === []) {
         return ['case' => 0, 'file' => ''];
      }

      // ! What failed: at which result, `null` when nobody knows, and then what
      //   the case did in the first attempt, when that tells where it could fail
      /** @var list<array{int, string, null|int, null|array<int, null|bool>}> $debts */
      $debts = [];
      $cases = [];
      foreach ([...self::list($retry), ...self::list($first)] as $record) {
         $cases[$record['file']] = $record['case'];
      }
      $death = is_array($first['death'] ?? null) ? $first['death'] : null;
      $file = is_string($death['file'] ?? null) ? $death['file'] : null;
      $outside = $death !== null && $file === null;
      $skips = [];
      foreach (self::list($first) as $record) {
         // ? A case that was not reached may be the one the process died in, and
         //   so may the other one when a suite lists a file twice
         $skipped = $record['status'] === 'skipped' && $record['message'] !== Suite::UNREACHED;
         $skips[$record['file']] = $skipped && ($skips[$record['file']] ?? true);
         if ($record['status'] !== 'failed') {
            continue;
         }

         if ($record['file'] === '') {
            $outside = true;
         }
         else if ($record['thrown']) {
            // ! The last result stands for the Throwable, not for an assertion
            $asserted = array_slice($record['results'], 0, -1);
            $debts[] = [$record['case'], $record['file'], count($asserted), $asserted];
         }
         else {
            $position = array_search(false, $record['results'], true);
            $debts[] = [$record['case'], $record['file'], $position === false ? null : $position, null];
         }
      }
      if ($file !== null && $file !== '') {
         $debts[] = [is_int($death['case'] ?? null) ? $death['case'] : 0, $file, null, null];
      }
      // ? A failure nobody recorded may be of any case, wherever the process died
      if ($file === '' || ($first['unrecorded'] ?? 0) > 0) {
         foreach ($before + $after as $file => $results) {
            // ? Skipped there too: it is not what failed
            if (($skips[$file] ?? false) === false) {
               $debts[] = [$cases[$file] ?? 0, (string) $file, null, is_array($before[$file] ?? null) ? $before[$file] : null];
            }
         }
      }

      // @@
      foreach ($debts as [$case, $file, $position, $known]) {
         if (self::prove($after[$file] ?? false, $position, $known) === false) {
            return ['case' => $case, 'file' => $file];
         }
      }
      // ? What failed after a case is not proven by a suite that stopped before it
      if ($outside) {
         $arrived = is_array($retry['reached'] ?? null) ? $retry['reached'] : [];
         foreach (self::list($retry) as $record) {
            if ($record['status'] !== 'skipped' || $record['message'] !== Suite::UNREACHED) {
               $arrived[$record['file']] = true;
            }
         }
         foreach ($before as $file => $results) {
            if (is_array($results) && isset($arrived[$file]) === false) {
               return ['case' => 0, 'file' => ''];
            }
         }
      }

      return null;
   }

   /**
    * Prove one failed case by what it did in the retry.
    *
    * @param false|array<int, null|bool> $results What it did in the retry, as `attest()` tells.
    * @param null|int $position The result that was false in the first attempt, `null` when nobody knows.
    * @param null|array<int, null|bool> $known What it did in the first attempt — with a `$position`, before it threw there.
    */
   private static function prove (false|array $results, null|int $position, null|array $known): bool
   {
      // ? It did not run
      if ($results === false) {
         return false;
      }
      if ($position !== null) {
         // ?: It got to where it had failed
         if (array_key_exists($position, $results)) {
            return $results[$position] !== null;
         }
         // ? It ended before that, unless what it threw came after its last assertion
         if ($known === null || $results === [] || count($results) !== $position) {
            return false;
         }
      }
      // ? A case without an assertion proves nothing, unless it never has one
      else if ($results === [] && $known !== []) {
         return false;
      }

      // @@ It ran to its end: no assertion may be skipped now that was not then
      foreach ($results as $assertion => $result) {
         if ($result === null && ($known === null || array_key_exists($assertion, $known) === false || $known[$assertion] !== null)) {
            return false;
         }
      }

      return true;
   }

   /**
    * Attest what each case of an attempt did: the results of its assertions, or
    * `false` when it was skipped, ignored, never reached or did not end.
    *
    * @param array<string, mixed> $report
    *
    * @return array<string, false|array<int, null|bool>>
    */
   private static function attest (array $report): array
   {
      $cases = [];
      // ! A runner may record no case that passed: what it reached tells it ran
      foreach (is_array($report['reached'] ?? null) ? $report['reached'] : [] as $file => $results) {
         $cases[$file] = is_array($results) ? self::normalize($results) : false;
      }

      // ! A `retest` records its case again, with the results of both: the last
      //   record counts
      $runs = [];
      foreach (self::list($report) as $record) {
         $file = $record['file'];
         if ($file === '') {
            continue;
         }

         $results = $record['results'];
         // ? Its runner passed a case that gave up at a `yield null`: nobody
         //   knows what it did not assert
         if ($record['status'] === 'passed' && ($cases[$file] ?? null) === false) {
            $results[] = null;
         }
         $runs[$file][$record['case']] = $record['status'] === 'skipped' ? false : $results;
      }

      // @@ A suite may list one file twice, as two cases: the worst of both counts
      foreach ($runs as $file => $outcomes) {
         $worst = array_shift($outcomes);
         foreach ($outcomes as $results) {
            $worst = $worst === false || $results === false ? false : self::merge($worst, $results);
         }
         $cases[$file] = $worst;
      }

      return $cases;
   }

   /**
    * Merge the results of two cases of the same file: an assertion one of them
    * skipped, or did not have, is a skipped one.
    *
    * @param array<int, null|bool> $results
    * @param array<int, null|bool> $others
    *
    * @return list<null|bool>
    */
   private static function merge (array $results, array $others): array
   {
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
    * Blame the first failure of an attempt, and the death of its process with
    * it: that one is never the failure of a case before it.
    *
    * @param array<string, mixed> $report
    *
    * @return Failure
    */
   private static function blame (array $report): array
   {
      $failure = self::find($report);
      $death = is_array($report['death'] ?? null) ? ($report['death']['message'] ?? '') : '';
      if (is_string($death) === false || str_contains($failure['message'], $death)) {
         return $failure;
      }

      // ?: Nothing failed before it
      if ($failure['message'] === '' && $failure['case'] === 0) {
         return ['message' => $death] + $failure;
      }

      $message = $failure['message'] !== '' ? $failure['message'] : 'failed';

      return ['message' => "{$message} — then: {$death}"] + $failure;
   }

   /**
    * Find the first failure of an attempt: a case, or the suite when no case
    * failed.
    *
    * @param array<string, mixed> $report
    *
    * @return Failure
    */
   private static function find (array $report): array
   {
      $suite = null;

      // ? A case of the results document, as `failures` lists it
      foreach (is_array($report['cases'] ?? null) ? $report['cases'] : [] as $case) {
         if (is_array($case) === false || ($case['status'] ?? null) !== 'failed') {
            continue;
         }

         $failure = [
            'case' => is_int($case['case'] ?? null) ? $case['case'] : 0,
            'file' => is_string($case['file'] ?? null) ? $case['file'] : '',
            'message' => is_string($case['message'] ?? null) ? $case['message'] : '',
         ];
         if ($failure['case'] > 0) {
            return $failure;
         }
         $suite ??= $failure;
      }

      // ? A record of the suite, when the run collects no document
      foreach (self::list($report) as $record) {
         if ($record['status'] === 'failed' && ($suite === null || $record['case'] > 0)) {
            return [
               'case' => $record['case'],
               'file' => $record['file'],
               'message' => match (true) {
                  $record['description'] === '' => $record['message'],
                  $record['message'] === '' => $record['description'],
                  default => "{$record['description']} ({$record['message']})",
               },
            ];
         }
      }
      if ($suite !== null) {
         return $suite;
      }

      // : A process that ended with no case to blame, or a failure nobody named
      $message = is_array($report['failures'] ?? null) ? ($report['failures'][0] ?? '') : '';
      $message = is_string($message) ? $message : '';
      if (str_starts_with($message, '(suite): ')) {
         $message = substr($message, 9);
      }
      if ($message === '' && ($report['unrecorded'] ?? 0) > 0) {
         $message = 'The suite counted a failure and recorded no case for it.';
      }

      return ['case' => 0, 'file' => '', 'message' => $message];
   }

   /**
    * List the case records of a report.
    *
    * @param array<string, mixed> $report
    *
    * @return list<array{case: int, file: string, status: string, results: list<null|bool>, description: string, message: string, thrown: bool}>
    */
   private static function list (array $report): array
   {
      $records = [];
      foreach (is_array($report['records'] ?? null) ? $report['records'] : [] as $record) {
         if (is_array($record) === false) {
            continue;
         }

         $records[] = [
            'case' => is_int($record['case'] ?? null) ? $record['case'] : 0,
            'file' => is_string($record['file'] ?? null) ? $record['file'] : '',
            'status' => is_string($record['status'] ?? null) ? $record['status'] : '',
            'results' => self::normalize(is_array($record['results'] ?? null) ? $record['results'] : []),
            'description' => is_string($record['description'] ?? null) ? $record['description'] : '',
            'message' => is_string($record['message'] ?? null) ? $record['message'] : '',
            'thrown' => ($record['thrown'] ?? false) === true,
         ];
      }

      return $records;
   }

   /**
    * Normalize the results of a case: `true`, `false`, or `null` for a skipped
    * assertion.
    *
    * @param array<mixed> $results
    *
    * @return list<null|bool>
    */
   private static function normalize (array $results): array
   {
      $normalized = [];
      foreach ($results as $result) {
         $normalized[] = $result === null ? null : $result === true;
      }

      return $normalized;
   }

   /**
    * Describe a failure in one plain line: `file: message`.
    *
    * @param array{case: int, file: string, message: string, ...} $failure
    */
   private static function describe (array $failure): string
   {
      $file = $failure['file'] !== '' ? self::flatten($failure['file']) : '(suite)';
      $message = self::flatten($failure['message']);
      if ($message === '') {
         return "{$file}: failed";
      }
      if (mb_strlen($message) > self::EXCERPT) {
         $message = mb_substr($message, 0, self::EXCERPT) . '…';
      }

      return "{$file}: {$message}";
   }

   /**
    * Flatten text that is not this program's into one plain line: no color
    * code, no line break, controls shown, no character that reorders it.
    */
   private static function flatten (string $text): string
   {
      $text = mb_scrub($text, 'UTF-8');
      $text = preg_replace(['/\e\[[\d;]*m/', '/\s+/'], ['', ' '], $text) ?? '';
      $text = preg_replace('/[\x{061C}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FEFF}]/u', '', $text) ?? '';

      return Controls::escape(trim($text));
   }

   /**
    * Read the 1-based suite index of a report.
    *
    * @param array<string, mixed> $report
    */
   private static function index (array $report): int
   {
      return is_int($report['index'] ?? null) ? $report['index'] : 0;
   }

   /**
    * Name what ran again in one plain line: the suite directory, and the case
    * when it ran without its suite.
    *
    * @param array{directory: string, declared: bool, ...} $item
    */
   private static function name (array $item, int $case): string
   {
      $directory = self::flatten($item['directory']);

      return $item['declared'] ? "{$directory} case {$case}" : $directory;
   }
}
