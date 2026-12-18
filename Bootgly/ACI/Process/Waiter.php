<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Process;


use const FILTER_FLAG_IPV4;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;
use const SIGINT;
use const SIGQUIT;
use const SIGTERM;
use const STREAM_CLIENT_CONNECT;
use function count;
use function fclose;
use function filter_var;
use function function_exists;
use function hrtime;
use function implode;
use function is_finite;
use function is_resource;
use function is_string;
use function max;
use function min;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_signal_get_handler;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strcspn;
use function stream_socket_client;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function strtolower;
use function substr;
use function trim;
use function usleep;
use Closure;
use InvalidArgumentException;
use Throwable;

use Bootgly\ABI\Code\__String\Controls;
use Bootgly\ABI\Data\URI;


/**
 * Dependency readiness waiter for TCP endpoints, Unix domain sockets and
 * custom boolean probes.
 *
 * Probes pending targets with exponential backoff and a bounded per-probe
 * connect timeout until every target succeeds, the deadline expires, or a
 * termination signal (`SIGTERM`, `SIGINT`, `SIGQUIT`) cancels the wait.
 */
class Waiter
{
   // * Data
   /**
    * Registered readiness targets.
    *
    * @var list<array{label:string,kind:string,address:string,Probe:null|Closure}>
    */
   private array $targets = [];

   // * Metadata
   /**
    * Last redacted failure message per pending target.
    *
    * @var array<string,string>
    */
   public private(set) array $failures = [];
   /**
    * Whether the last wait was cancelled by a termination signal.
    */
   public private(set) bool $cancelled = false;
   /**
    * Last redacted diagnostic summary when `wait()` returned `false`.
    */
   public private(set) string $reason = '';


   /**
    * @param list<string|Closure> $targets Optional initial TCP (`host:port` / `[ipv6]:port`), Unix socket (`unix:///path`), or `Closure(): bool` targets.
    *
    * @throws InvalidArgumentException When any string target is malformed.
    */
   public function __construct (array $targets = [])
   {
      foreach ($targets as $target) {
         $this->add($target);
      }
   }

   /**
    * Register a TCP target (`host:port`, `[ipv6]:port`), Unix socket
    * (`unix:///path`), or `Closure(): bool` readiness probe.
    *
    * @throws InvalidArgumentException When a string target is malformed or uses an unsupported scheme.
    */
   public function add (string|Closure $target, string $label = ''): static
   {
      // ?: Closure probe
      if ($target instanceof Closure) {
         $name = $label !== ''
            ? $this->sanitize($label)
            : 'probe #' . (count($this->targets) + 1);

         $this->targets[] = [
            'label' => $name,
            'kind' => 'closure',
            'address' => '',
            'Probe' => $target,
         ];

         return $this;
      }

      // @ Parse and validate string target strictly (fail closed)
      $parsed = $this->parse($target);
      $address = $parsed['address'];
      $name = $label !== '' ? $this->sanitize($label) : $parsed['label'];

      // ? Deduplicate identical socket targets
      foreach ($this->targets as $existing) {
         if ($existing['kind'] === $parsed['kind'] && $existing['address'] === $address) {
            return $this;
         }
      }

      $this->targets[] = [
         'label' => $name,
         'kind' => $parsed['kind'],
         'address' => $address,
         'Probe' => null,
      ];

      // :
      return $this;
   }

   /**
    * Wait until every registered target becomes ready, the timeout expires,
    * or a termination signal interrupts waiting.
    *
    * Note: hostname resolution uses synchronous libc `getaddrinfo()` inside
    * `stream_socket_client()`, which cannot be interrupted by `$timeout` or
    * termination signals until the resolver returns.
    *
    * @throws InvalidArgumentException When `$timeout`, `$interval`, or `$cap` is invalid.
    */
   public function wait (float $timeout = 60.0, float $interval = 0.25, float $cap = 5.0): bool
   {
      // ? Validate wait parameters
      if (is_finite($timeout) === false || $timeout < 0.0) {
         throw new InvalidArgumentException('Wait timeout must be zero or a positive finite number of seconds.');
      }
      if (is_finite($interval) === false || $interval <= 0.0) {
         throw new InvalidArgumentException('Wait interval must be a positive finite number of seconds.');
      }
      if (is_finite($cap) === false || $cap <= 0.0) {
         throw new InvalidArgumentException('Wait backoff cap must be a positive finite number of seconds.');
      }
      if ($cap < $interval) {
         $cap = $interval;
      }

      // ! Reset state from any previous wait
      $this->failures = [];
      $this->cancelled = false;
      $this->reason = '';

      // ?: Nothing to wait for
      if ($this->targets === []) {
         return true;
      }

      $pending = $this->targets;
      $cancelled = false;
      $signals = [SIGTERM, SIGINT, SIGQUIT];
      $previous = [];
      $canSignal = function_exists('pcntl_signal') && function_exists('pcntl_signal_get_handler');
      $canDispatch = function_exists('pcntl_signal_dispatch');
      $handler = static function () use (&$cancelled): void {
         $cancelled = true;
      };

      // ! Trap termination signals and restore previous dispositions cleanly on exit
      if ($canSignal === true) {
         foreach ($signals as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            @pcntl_signal($signal, $handler, false);
         }
      }

      $deadline = (hrtime(true) / 1_000_000_000) + $timeout;
      $delay = $interval;
      $probed = false;

      try {
         // @@ Probe pending targets until ready, cancelled, or timed out
         while (true) {
            if ($canDispatch === true) {
               pcntl_signal_dispatch();
            }
            if ($cancelled === true) {
               return $this->cancel();
            }

            foreach ($pending as $index => $entry) {
               $remaining = $deadline - (hrtime(true) / 1_000_000_000);
               if ($remaining <= 0.0 && $probed === true && $timeout > 0.0) {
                  foreach ($pending as $pendingEntry) {
                     $this->failures[$pendingEntry['label']] ??= 'Deadline expired before probe.';
                  }
                  break;
               }
               $probed = true;
               $probeTimeout = min(1.0, max(0.05, $remaining));
               $label = $entry['label'];

               if ($entry['kind'] === 'closure') {
                  try {
                     /** @var Closure $Probe */
                     $Probe = $entry['Probe'];
                     if ((bool) $Probe() === true) {
                        unset($pending[$index], $this->failures[$label]);
                     }
                     else {
                        $this->failures[$label] = 'Probe returned false.';
                     }
                  }
                  catch (Throwable $Throwable) {
                     $this->failures[$label] = $this->sanitize($Throwable->getMessage());
                  }
               }
               else {
                  $errno = 0;
                  $errstr = '';
                  $Socket = @stream_socket_client(
                     $entry['address'],
                     $errno,
                     $errstr,
                     $probeTimeout,
                     STREAM_CLIENT_CONNECT
                  );
                  if (is_resource($Socket)) {
                     @fclose($Socket);
                     unset($pending[$index], $this->failures[$label]);
                  }
                  else {
                     $this->failures[$label] = is_string($errstr) && $errstr !== ''
                        ? $this->sanitize($errstr)
                        : "Connection failed (error {$errno}).";
                  }
               }

               if ($canDispatch === true) {
                  pcntl_signal_dispatch();
               }
               if ($cancelled === true) { // @phpstan-ignore identical.alwaysFalse (signal handler mutates $cancelled by reference)
                  return $this->cancel();
               }
            }

            if ($canDispatch === true) {
               pcntl_signal_dispatch();
            }
            if ($cancelled === true) { // @phpstan-ignore identical.alwaysFalse (signal handler mutates $cancelled by reference)
               return $this->cancel();
            }
            if ($pending === []) {
               // : All targets ready
               return true;
            }

            $remaining = $deadline - (hrtime(true) / 1_000_000_000);
            if ($remaining <= 0.0) {
               $summary = [];
               foreach ($this->failures as $label => $message) {
                  $summary[] = "{$label} ({$message})";
               }
               $this->reason = "Timed out after {$timeout}s waiting for: " . implode(', ', $summary);

               // : Deadline expired
               return false;
            }

            // @ Backoff sleep in <= 100 ms chunks so signals abort promptly
            $sleep = min($delay, $cap, $remaining);
            while ($sleep > 0.0) {
               $chunk = min(0.1, $sleep);
               usleep((int) max(1, $chunk * 1_000_000));
               $sleep -= $chunk;

               if ($canDispatch === true) {
                  pcntl_signal_dispatch();
               }
               if ($cancelled === true) { // @phpstan-ignore identical.alwaysFalse (signal handler mutates $cancelled by reference)
                  return $this->cancel();
               }
            }

            $delay = min($delay * 2.0, $cap);
         }
      }
      finally {
         if ($canSignal === true) {
            foreach ($previous as $signal => $disposition) {
               if (pcntl_signal_get_handler($signal) === $handler) {
                  @pcntl_signal($signal, $disposition, false);
               }
            }
         }
      }
   }

   // ---

   /**
    * Record signal cancellation state and diagnostic reason.
    */
   private function cancel (): bool
   {
      $this->cancelled = true;
      $this->reason = 'Wait cancelled by termination signal.';

      // :
      return false;
   }

   /**
    * Parse and strictly validate one string target into a stream address.
    *
    * @return array{kind:string,address:string,label:string}
    *
    * @throws InvalidArgumentException When the target is malformed or unsafe.
    */
   private function parse (string $target): array
   {
      $trimmed = trim($target);

      // ? Reject empty strings, control bytes, whitespace, or userinfo credentials
      if (
         $trimmed === ''
         || preg_match('/[\x00-\x20\x7F\\\\]/', $trimmed) === 1
         || str_contains($trimmed, '@')
      ) {
         throw new InvalidArgumentException("Invalid wait target: {$this->redact($trimmed)}.");
      }

      // # Unix domain socket (`unix:///path/to/socket`)
      if (str_starts_with($trimmed, 'unix://')) {
         $path = substr($trimmed, 7);
         if ($path === '' || str_starts_with($path, '/') === false || str_contains($path, '?') || str_contains($path, '#')) {
            throw new InvalidArgumentException("Invalid Unix socket wait target: {$this->redact($trimmed)}.");
         }

         // :
         return [
            'kind' => 'unix',
            'address' => "unix://{$path}",
            'label' => "unix://{$path}",
         ];
      }

      // ? Any other URI scheme is rejected (fail closed)
      if (str_contains($trimmed, '://') || str_contains($trimmed, '/') || str_contains($trimmed, '?') || str_contains($trimmed, '#')) {
         throw new InvalidArgumentException("Invalid wait target: {$this->redact($trimmed)}.");
      }

      // # IPv6 bracketed endpoint (`[ipv6]:port`)
      if (str_starts_with($trimmed, '[')) {
         if (preg_match('/^\[([^\]]+)\]:(\d{1,5})$/D', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid IPv6 wait target: {$this->redact($trimmed)}.");
         }

         $host = $matches[1];
         $port = (int) $matches[2];
         if (
            filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
            || $port < 1
            || $port > 65535
         ) {
            throw new InvalidArgumentException("Invalid IPv6 wait target: {$this->redact($trimmed)}.");
         }

         // :
         return [
            'kind' => 'tcp',
            'address' => "tcp://[{$host}]:{$port}",
            'label' => "[{$host}]:{$port}",
         ];
      }

      // # Hostname or IPv4 endpoint (`host:port`)
      $colon = strrpos($trimmed, ':');
      if ($colon === false || $colon === 0) {
         throw new InvalidArgumentException("Invalid TCP wait target: {$this->redact($trimmed)}.");
      }

      $host = substr($trimmed, 0, $colon);
      $portRaw = substr($trimmed, $colon + 1);
      if (
         preg_match('/^\d{1,5}$/D', $portRaw) !== 1
         || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/D', $host) !== 1
         || str_contains($host, '..')
      ) {
         throw new InvalidArgumentException("Invalid TCP wait target: {$this->redact($trimmed)}.");
      }
      if (
         preg_match('/^\d+(?:\.\d+)*$/D', $host) === 1
         && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
      ) {
         throw new InvalidArgumentException("Invalid TCP wait target: {$this->redact($trimmed)}.");
      }

      $port = (int) $portRaw;
      if ($port < 1 || $port > 65535) {
         throw new InvalidArgumentException("Invalid TCP wait target: {$this->redact($trimmed)}.");
      }

      // :
      return [
         'kind' => 'tcp',
         'address' => "tcp://{$host}:{$port}",
         'label' => "{$host}:{$port}",
      ];
   }

   /**
    * Redact URL userinfo, query/fragment, and scp-style credentials from an
    * invalid target string.
    */
   private function redact (string $value): string
   {
      $rest = str_starts_with($value, 'unix://') ? substr($value, 7) : $value;
      $lower = strtolower($value);

      // ? Never echo raw or encoded userinfo, queries, fragments, or non-unix schemes from rejected targets
      if (
         str_contains($value, '@')
         || str_contains($value, '?')
         || str_contains($value, '#')
         || str_contains($rest, '://')
         || str_contains($lower, '%40')
         || str_contains($lower, '%3f')
         || str_contains($lower, '%23')
      ) {
         return '[redacted target]';
      }

      // :
      return Controls::escape(URI::redact($value));
   }

   /**
    * Redact URL userinfo, scp-style credentials, and control bytes from
    * diagnostic text.
    */
   private function sanitize (string $value): string
   {
      $redacted = $value;
      if (str_contains($redacted, '@')) {
         // ! Pre-redact scheme://...@ in O(n) before URI::redact() so embedded `://` inside userinfo cannot bypass redaction or backtrack
         if (str_contains($redacted, '://')) {
            $redacted = $this->mask($redacted, true);
         }

         $redacted = URI::redact($redacted);
         if (str_contains($redacted, '@')) {
            // ! Redact scp-style and colon-less user@host:port credentials in O(n)
            $redacted = $this->mask($redacted, false);
         }
      }
      else {
         $redacted = URI::redact($redacted);
      }

      // :
      return Controls::escape($redacted);
   }

   /**
    * Redact URL-scheme (including embedded `://` inside credentials) or
    * scp-style / colon-less `token@host:port` credential tokens in O(n),
    * scanning opening-quoted spans that contain spaces.
    */
   private function mask (string $text, bool $schemes): string
   {
      $length = strlen($text);
      $offset = 0;
      $out = '';
      /** @var array<string,bool> $unclosed */
      $unclosed = [];

      while ($offset < $length) {
         $space = strspn($text, " \t\r\n\f\v", $offset);
         if ($space > 0) {
            $out .= substr($text, $offset, $space);
            $offset += $space;
            continue;
         }

         $span = strcspn($text, " \t\r\n\f\v", $offset);
         $spanEnd = $offset + $span;
         $scanPos = $offset;
         while ($scanPos < $spanEnd) {
            $remaining = $spanEnd - $scanPos;
            $quoteRel = strcspn($text, "'\"`", $scanPos, $remaining);
            if ($quoteRel >= $remaining) {
               break;
            }
            $quotePos = $scanPos + $quoteRel;
            $quote = $text[$quotePos];
            // ? Skip word-internal quotes (e.g. `user:pa'ss@host:22`) so they do not swallow later tokens
            if ($quotePos > $offset && str_contains('=([{:;,<', $text[$quotePos - 1]) === false) {
               $scanPos = $quotePos + 1;
               continue;
            }
            $afterQuote = $quotePos + 1;
            $restLen = $spanEnd - $afterQuote;
            $innerCloseRel = $restLen > 0 ? strcspn($text, $quote, $afterQuote, $restLen) : 0;
            if ($innerCloseRel < $restLen) {
               $scanPos = $afterQuote + $innerCloseRel + 1;
               continue;
            }
            if (isset($unclosed[$quote]) === true) {
               $scanPos = $afterQuote;
               continue;
            }
            if ($spanEnd < $length) {
               $closePos = strpos($text, $quote, $spanEnd);
               if ($closePos !== false) {
                  $end = $closePos + 1;
                  $spanEnd = $end + strcspn($text, " \t\r\n\f\v", $end);
                  $span = $spanEnd - $offset;
                  $scanPos = $end;
                  continue;
               }
            }
            $unclosed[$quote] = true;
            $scanPos = $afterQuote;
         }

         $first = $text[$offset];
         $token = substr($text, $offset, $span);
         $atPos = strrpos($token, '@');
         if ($atPos !== false) {
            $lead = '';
            if ($first === "'" || $first === '"' || $first === '`') {
               $closeQuote = strpos($token, $first, 1);
               if ($closeQuote === false || $closeQuote > $atPos) {
                  $lead = $first;
               }
            }

            $schemePos = strpos($token, '://');
            if ($schemes === true) {
               if ($schemePos !== false && $atPos >= $schemePos + 3) {
                  $prefix = substr($token, 0, $schemePos);
                  if (
                     str_contains($prefix, ':') === false
                     && str_contains($prefix, '@') === false
                     && preg_match('/^[\'"`(]?[A-Za-z][A-Za-z0-9+.-]*$/D', $prefix) === 1
                  ) {
                     $token = substr($token, 0, $schemePos + 3) . '[redacted]' . substr($token, $atPos);
                  }
                  else {
                     $token = $lead . '[redacted]' . substr($token, $atPos);
                  }
               }
            }
            else {
               $colonPos = strpos($token, ':');
               $hasUserPass = $colonPos !== false && $colonPos < $atPos;
               $hasHostPort = preg_match('/\A@[^\s:\'"`]+:[^\s\'"`]/', substr($token, $atPos)) === 1;
               if (
                  ($hasUserPass || $hasHostPort)
                  && ($schemePos === false || $atPos < $schemePos)
               ) {
                  $token = $lead . '[redacted]' . substr($token, $atPos);
               }
            }
         }

         $out .= $token;
         $offset += $span;
      }

      // :
      return $out;
   }
}
