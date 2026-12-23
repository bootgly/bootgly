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


use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_EOL;
use function json_encode;
use function round;


class Results
{
   // * Config
   public static bool $enabled = false;

   // * Data
   public static null|string $agent = null;
   /**
    * Collected test case results.
    *
    * @var array<int,array{suite:string,case:int,file:string,status:string,message:?string,elapsed_ms:float,skips:array<int,string>}>
    */
   public static array $cases = [];
   /**
    * Coverage outcome of the run, `null` when no gate ran and the coverage
    * measurement did not fail: `gate` is `passed`, `failed` (a rule failed,
    * or the measurement itself failed) or `skipped` (a diff range changed
    * nothing in the measured scope); `failures` holds the reasons. A failed
    * outcome fails the document's `result`.
    *
    * @var null|array{gate:string,failures:array<int,string>}
    */
   public static null|array $coverage = null;
   /**
    * What ran again, `null` when nothing asked for it: `limit` is how many times
    * `--retry` runs a failed suite again, `null` without the option; `refusal`
    * says why none did, or is `null`; `recovered` counts the suites that are
    * flaky; `flaky` lists what failed and then passed, each with its first
    * failure, and `failed` what never passed, each with the failure of every
    * attempt — a suite, or a case that declares its own retry (`declared`).
    *
    * @var null|array{
    *    limit: null|int,
    *    refusal: null|string,
    *    recovered: int,
    *    flaky: list<array{index: int, directory: string, declared: bool, retry: int, limit: int, case: int, file: string, message: string}>,
    *    failed: list<array{index: int, directory: string, declared: bool, limit: int, failures: list<array{case: int, file: string, message: string}>}>
    * }
    */
   public static null|array $retry = null;

   // * Metadata
   // # Suites
   public static int $suitesTotal = 0;
   public static int $suitesFailed = 0;
   public static int $suitesSkipped = 0;
   public static int $suitesPassed = 0;
   // # Assertions
   public static int $assertions = 0;
   // # Time
   public static float $durationMs = 0;


   /**
    * Record a test case result.
    *
    * @param string $suite
    * @param int $case
    * @param string $file
    * @param string $status 'passed'|'failed'|'skipped'
    * @param null|string $message
    * @param float $elapsedMs
    * @param array<int,string> $skips The descriptions of the assertions the
    *        case skipped (`Assertion->skip()`), one plain line each.
    *
    * @return void
    */
   public static function record (
      string $suite,
      int $case,
      string $file,
      string $status,
      null|string $message = null,
      float $elapsedMs = 0,
      array $skips = []
   ): void
   {
      if (self::$enabled === false) {
         return;
      }

      self::$cases[] = [
         'suite'      => $suite,
         'case'       => $case,
         'file'       => $file,
         'status'     => $status,
         'message'    => $message,
         'elapsed_ms' => round($elapsedMs, 2),
         'skips'      => $skips,
      ];
   }

   /**
    * Compile the collected records into the structured result array:
    * `failures` lists the failed cases and `skips` the cases that skipped
    * assertions, each key present only when it has an entry. A run with
    * `--retry`, or with a failed case that declares its own, also counts
    * `suites.flaky`, lists what was flaky in `flaky` and has a `retry` key.
    *
    * @return array<string,mixed>
    */
   public static function compile (): array
   {
      // @ Count cases
      $casesFailed = 0;
      $casesSkipped = 0;
      $casesPassed = 0;
      $failures = [];
      $skips = [];

      foreach (self::$cases as $entry) {
         match ($entry['status']) {
            'failed' => $casesFailed++,
            'skipped' => $casesSkipped++,
            'passed' => $casesPassed++,
            default => null,
         };

         if ($entry['status'] === 'failed') {
            $failures[] = [
               'suite'      => $entry['suite'],
               'case'       => $entry['case'],
               'file'       => $entry['file'],
               'message'    => $entry['message'],
               'elapsed_ms' => $entry['elapsed_ms'],
            ];
         }

         // ! A case that skipped some of its assertions still counts as ran:
         //   the skipped legs are listed so the report never reads as full
         if ($entry['skips'] !== []) {
            $skips[] = [
               'suite'      => $entry['suite'],
               'case'       => $entry['case'],
               'file'       => $entry['file'],
               'assertions' => $entry['skips'],
            ];
         }
      }

      // ! A suite may fail without any failed CASE recorded (an Error thrown
      //   inside a test body aborts the suite before its cases register) —
      //   the aggregate must not report "passed" over a failed suite
      // ! Every registered suite is accounted for. A fail-fast run ends
      //   inside the failing suite, so the ones after it never report an
      //   outcome — they are SKIPPED, and reporting only what ran made a
      //   partial run look like a complete one (`skipped: 0` over a total
      //   that had silently shrunk to the suites the run got to).
      // ! A flaky suite is in no other counter
      $suitesFlaky = self::$retry['recovered'] ?? 0;
      $suitesSkipped = self::$suitesTotal - self::$suitesFailed - self::$suitesPassed - $suitesFlaky;
      if ($suitesSkipped < 0) {
         $suitesSkipped = self::$suitesSkipped;
      }

      $result = [
         'result'     => ($casesFailed > 0 || self::$suitesFailed > 0 || (self::$coverage['gate'] ?? null) === 'failed')
         ? 'failed'
         : 'passed',
         'agent'      => self::$agent,
         'suites'     => [
            'total'   => self::$suitesTotal,
            'failed'  => self::$suitesFailed,
            'skipped' => $suitesSkipped,
            'passed'  => self::$suitesPassed,
         ],
         'cases'      => [
            'total'   => $casesFailed + $casesSkipped + $casesPassed,
            'failed'  => $casesFailed,
            'skipped' => $casesSkipped,
            'passed'  => $casesPassed,
         ],
         'assertions' => self::$assertions,
         'duration_ms' => round(self::$durationMs, 2),
      ];

      if ($failures !== []) {
         $result['failures'] = $failures;
      }

      if ($skips !== []) {
         $result['skips'] = $skips;
      }

      if (self::$coverage !== null) {
         $result['coverage'] = self::$coverage;
      }

      // ! The cases of a flaky suite are the ones of the attempt that passed:
      //   its first failure is only listed here
      if (self::$retry !== null) {
         $result['suites']['flaky'] = $suitesFlaky;
         if (self::$retry['flaky'] !== []) {
            $result['flaky'] = self::$retry['flaky'];
         }
         $result['retry'] = [
            'limit'   => self::$retry['limit'],
            'refusal' => self::$retry['refusal'],
            'failed'  => self::$retry['failed'],
         ];
      }

      return $result;
   }

   /**
    * Encode the compiled results as a single-line JSON document. A byte that
    * is not UTF-8 (in a failure message or a skipped assertion's description)
    * becomes U+FFFD instead of failing the whole document.
    *
    * @return string
    */
   public static function encode (): string
   {
      return json_encode(
         self::compile(),
         JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
      ) . PHP_EOL;
   }
}
