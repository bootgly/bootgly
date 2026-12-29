<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Schedule;


use function array_key_first;
use function count;
use function ctype_digit;
use function date;
use function explode;
use function ksort;
use function preg_split;
use function str_contains;
use function strtoupper;
use function trim;
use InvalidArgumentException;


/**
 * Native 5-field (`m h dom mon dow`) or 6-field (`s m h dom mon dow`) cron expression.
 *
 * Supports `*`, lists (`,`), ranges (`a-b`), steps (`* / n`, `a-b/n`), month
 * names (`JAN`–`DEC`) and weekday names (`SUN`–`SAT`, case-insensitive).
 * Day-of-week accepts both 0 and 7 for Sunday.
 */
final class Cron
{
   /**
    * Month name aliases (case-insensitive on parse).
    *
    * @var array<string,int>
    */
   private const array MONTHS = [
      'JAN' => 1,
      'FEB' => 2,
      'MAR' => 3,
      'APR' => 4,
      'MAY' => 5,
      'JUN' => 6,
      'JUL' => 7,
      'AUG' => 8,
      'SEP' => 9,
      'OCT' => 10,
      'NOV' => 11,
      'DEC' => 12,
   ];

   /**
    * Weekday name aliases (case-insensitive on parse).
    *
    * @var array<string,int>
    */
   private const array WEEKDAYS = [
      'SUN' => 0,
      'MON' => 1,
      'TUE' => 2,
      'WED' => 3,
      'THU' => 4,
      'FRI' => 5,
      'SAT' => 6,
   ];
   // * Config
   /**
    * The raw cron expression.
    */
   public private(set) string $expression;

   // * Metadata
   /**
    * Search horizon (years) for advance() to bound the minute scan.
    */
   private const int MAX_YEARS = 4;

   /**
    * Whether the expression carries a leading seconds field (6-field form).
    */
   public private(set) bool $subminute = false;

   /** @var array<int,true> */
   private array $seconds = [];
   /** @var array<int,true> */
   private array $minutes;
   /** @var array<int,true> */
   private array $hours;
   /** @var array<int,true> */
   private array $days;
   /** @var array<int,true> */
   private array $months;
   /** @var array<int,true> */
   private array $weekdays;
   /**
    * Whether the day-of-month field is unrestricted (`*`).
    */
   private bool $domWild;
   /**
    * Whether the day-of-week field is unrestricted (`*`).
    */
   private bool $dowWild;


   public function __construct (string $expression)
   {
      // * Config
      $this->expression = $expression;

      // @
      $this->parse();
   }

   /**
    * Whether the expression matches the given timestamp.
    *
    * Five-field expressions match at minute granularity (ignoring seconds);
    * six-field expressions also require the second field to match.
    */
   public function check (int $timestamp): bool
   {
      // ? 6-field expressions restrict the second within the minute
      if ($this->subminute === true) {
         $second = (int) date('s', $timestamp);
         if (isSet($this->seconds[$second]) === false) {
            return false;
         }
      }

      // :
      return $this->match($timestamp);
   }

   /**
    * Next matching unix timestamp strictly after $from.
    *
    * Five-field expressions advance at minute granularity; six-field
    * expressions check remaining seconds in `$from`'s minute first, then scan
    * forward at minute granularity to pick the earliest allowed second.
    * Returns the end of the search horizon when no match is found.
    */
   public function advance (int $from): int
   {
      // ! Align to the minute containing $from and the next whole minute after it
      $currentSecond = (int) date('s', $from);
      $currentMinute = $from - $currentSecond;
      $next = $currentMinute + 60;
      $limit = $next + (self::MAX_YEARS * 366 * 86400);

      // ? Short-circuit impossible expressions with any empty field map
      //   (preserving Vixie OR semantics when both dom and dow are restricted)
      $impossibleDay = ($this->domWild === false && $this->dowWild === false)
         ? ($this->days === [] && $this->weekdays === [])
         : ($this->days === [] || $this->weekdays === []);
      if (
         ($this->subminute === true && $this->seconds === [])
         || $this->minutes === []
         || $this->hours === []
         || $impossibleDay === true
         || $this->months === []
      ) {
         // : No match possible within any horizon
         return $limit + 60;
      }

      // ? 6-field expressions may still match later inside $from's own minute
      if ($this->subminute === true && $this->match($currentMinute) === true) {
         foreach ($this->seconds as $second => $_) {
            if ($second > $currentSecond) {
               // :
               return $currentMinute + $second;
            }
         }
      }

      // ! Earliest allowed second when advancing into a later minute
      $offset = $this->subminute === true
         ? (int) array_key_first($this->seconds)
         : 0;

      // @ O(minute) scan with safe hour skips across non-matching hours/days/months
      while ($next <= $limit) {
         $minute  = (int) date('i', $next);
         $hour    = (int) date('G', $next);
         $day     = (int) date('j', $next);
         $month   = (int) date('n', $next);
         $weekday = (int) date('w', $next);

         if (
            isSet($this->months[$month]) === false
            || $this->verify($day, $weekday) === false
            || isSet($this->hours[$hour]) === false
         ) {
            // ? Skip to the next hour when safely away from midnight (DST <= 2h)
            //   and the jump stays within the same hour and UTC offset
            $jump = (60 - $minute) * 60;
            $step = (
               $hour < 21
               && (int) date('G', $next + $jump - 60) === $hour
               && date('Z', $next + $jump) === date('Z', $next)
            ) ? $jump : 60;
            $next += $step;
            continue;
         }

         if (isSet($this->minutes[$minute])) {
            // :
            return $next + $offset;
         }

         $next += 60;
      }

      // : No match within the horizon
      return $next;
   }

   /**
    * Whether the minute, hour, day-of-month, month and weekday match.
    */
   private function match (int $timestamp): bool
   {
      $minute  = (int) date('i', $timestamp);
      $hour    = (int) date('G', $timestamp);
      $day     = (int) date('j', $timestamp);
      $month   = (int) date('n', $timestamp);
      $weekday = (int) date('w', $timestamp);

      // ? Minute, hour and month must always match
      if (
         isSet($this->minutes[$minute]) === false ||
         isSet($this->hours[$hour]) === false ||
         isSet($this->months[$month]) === false
      ) {
         return false;
      }

      // :
      return $this->verify($day, $weekday);
   }

   /**
    * Whether day-of-month and day-of-week satisfy Vixie cron semantics.
    */
   private function verify (int $day, int $weekday): bool
   {
      $domMatch = isSet($this->days[$day]);
      $dowMatch = isSet($this->weekdays[$weekday]);

      // ? Vixie cron: when both day-of-month and day-of-week are restricted,
      // ? the entry runs when EITHER field matches.
      if ($this->domWild === false && $this->dowWild === false) {
         // :?
         return $domMatch || $dowMatch;
      }

      // :
      return $domMatch && $dowMatch;
   }

   /**
    * Parse the expression into per-field allowed-value maps.
    */
   private function parse (): void
   {
      // ? Split on any run of whitespace
      $fields = preg_split('/\s+/', trim($this->expression));
      $count = $fields === false ? 0 : count($fields);

      if ($fields === false || ($count !== 5 && $count !== 6)) {
         throw new InvalidArgumentException("Invalid cron expression: {$this->expression}");
      }

      if ($count === 6) {
         [$second, $minute, $hour, $day, $month, $weekday] = $fields;
         $this->subminute = true;
         [$this->seconds,] = $this->expand($second, 0, 59);
         ksort($this->seconds);
      }
      else {
         [$minute, $hour, $day, $month, $weekday] = $fields;
         $this->subminute = false;
         $this->seconds = [];
      }

      // @
      [$this->minutes,]                 = $this->expand($minute, 0, 59);
      [$this->hours,]                   = $this->expand($hour, 0, 23);
      [$this->days, $this->domWild]     = $this->expand($day, 1, 31, question: true);
      [$this->months,]                  = $this->expand($month, 1, 12, self::MONTHS);
      [$this->weekdays, $this->dowWild] = $this->expand($weekday, 0, 7, self::WEEKDAYS, question: true);

      // ! Normalize Sunday (7 → 0)
      if (isSet($this->weekdays[7])) {
         $this->weekdays[0] = true;
         unset($this->weekdays[7]);
      }
   }

   /**
    * Expand a single cron field into a map of allowed integers.
    *
    * @param array<string,int> $names Optional uppercase token-name map (months or weekdays).
    * @param bool $question Whether `?` is allowed as a wildcard (day-of-month and day-of-week only).
    *
    * @return array{0: array<int,true>, 1: bool} The value map and the wildcard flag.
    */
   private function expand (string $field, int $min, int $max, array $names = [], bool $question = false): array
   {
      $wild = ($field === '*' || ($question === true && $field === '?'));
      $values = [];

      foreach (explode(',', $field) as $part) {
         if ($part === '') {
            throw new InvalidArgumentException("Invalid cron expression: {$this->expression}");
         }

         // # Step (*/n, ?/n or a-b/n — never on a single value)
         $step = 1;
         $hasStep = str_contains($part, '/');
         $stepRaw = '';
         if ($hasStep === true) {
            $pieces = explode('/', $part);
            if (count($pieces) !== 2) {
               throw new InvalidArgumentException("Invalid cron expression: {$this->expression}");
            }

            [$part, $stepRaw] = $pieces;
            if ($part === '' || ctype_digit($stepRaw) === false) {
               throw new InvalidArgumentException("Invalid cron step \"{$stepRaw}\" in expression: {$this->expression}");
            }

            $step = (int) $stepRaw;
            if ($step < 1) {
               throw new InvalidArgumentException("Invalid cron step \"{$stepRaw}\" in expression: {$this->expression}");
            }
         }

         // # Range bounds
         if ($part === '*' || ($question === true && $part === '?')) {
            $start = $min;
            $end = $max;
         }
         else if (str_contains($part, '-')) {
            $bounds = explode('-', $part);
            if (count($bounds) !== 2) {
               throw new InvalidArgumentException("Invalid cron expression: {$this->expression}");
            }

            $start = $this->resolve($bounds[0], $names);
            $end = $this->resolve($bounds[1], $names);

            if ($start < $min || $start > $max || $end < $min || $end > $max) {
               throw new InvalidArgumentException("Cron range \"{$part}\" out of bounds ({$min}-{$max}) in expression: {$this->expression}");
            }

            if ($start > $end) {
               throw new InvalidArgumentException("Invalid inverted cron range \"{$part}\" in expression: {$this->expression}");
            }
         }
         else {
            if ($hasStep === true) {
               throw new InvalidArgumentException("Invalid cron step on single value \"{$part}/{$stepRaw}\" in expression: {$this->expression}");
            }

            $start = $this->resolve($part, $names);
            if ($start < $min || $start > $max) {
               throw new InvalidArgumentException("Cron value \"{$part}\" out of bounds ({$min}-{$max}) in expression: {$this->expression}");
            }

            $end = $start;
         }

         // @ Expand the validated (stepped) range within field bounds
         for ($i = $start; $i <= $end; $i += $step) {
            $values[$i] = true;
         }
      }

      // :
      return [$values, $wild];
   }

   /**
    * Resolve a single numeric or named cron token.
    *
    * @param array<string,int> $names
    */
   private function resolve (string $token, array $names): int
   {
      if (ctype_digit($token)) {
         return (int) $token;
      }

      if ($names !== []) {
         $upper = strtoupper($token);
         if (isSet($names[$upper])) {
            return $names[$upper];
         }
      }

      throw new InvalidArgumentException("Invalid cron token \"{$token}\" in expression: {$this->expression}");
   }
}
