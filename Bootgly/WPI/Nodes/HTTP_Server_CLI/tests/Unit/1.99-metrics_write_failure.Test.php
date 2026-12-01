<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Handlers\Memory;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Data\Snapshot;
use Bootgly\ACI\Observability\Exporters\JSON;
use Bootgly\ACI\Observability\Exporters\OTLP;
use Bootgly\ACI\Observability\Metrics\Counter;
use Bootgly\ACI\Observability\Metrics\Gauge;
use Bootgly\ACI\Observability\Metrics\Histogram;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Access;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Census;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Exposition;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * A worker whose metrics snapshot cannot be written is not silent: the first
 * failure of a streak logs one warning naming the instance directory and the
 * cause (PHP's, never a path, nor the byte count of a refused write) — and one
 * more whenever the cause changes, never for a cause that stays however many
 * bytes each write held —, `failure` says why, and a scrape whose own write
 * failed is answered `503` with an empty body and `Cache-Control: no-store`
 * instead of a frozen `200`.
 * The next write that lands, or that is refused for its size, ends the streak
 * (`failure` back to `null`; a later failure logs again). A snapshot larger
 * than `BYTES` is no failure: nothing is logged and the scrape still exposes
 * the last written snapshot.
 *
 * Nor is a non-finite sample (`NAN`, `INF`, `-INF`) a failure: the worker file
 * holds the token the text exposition prints (`Census::encode()`) in a
 * document marked `"finite": false`, and every reader — another worker's
 * scrape, the master's fold, the ship script's OTLP export — reads the number
 * back. The scrape answers `200`: `NaN`, `+Inf`, `-Inf` in the text, the token
 * in the JSON exposition — also for a histogram whose sum one `INF`
 * observation poisoned for good.
 */
return new Test(
   description: 'Metrics census: a failed write logs once per streak and cause and answers 503; a non-finite sample is no failure',
   test: new Assertions(Case: function (): Generator {
      // ! The statics this case swaps, restored at its end
      $Tap = Logger::$Tap;
      $segments = Display::$segments;
      $Access = Server::$Access;
      $Previous = Server::$Census;
      $Instance = Observability::$Instance;

      $root = Temporaries::reserve('census-write-failure');
      $directory = "{$root}/instance";
      $away = "{$root}/away";
      mkdir($directory, 0700);
      $PID = getmypid();
      $requests = 3;
      $Observability = new Observability(collectors: false);
      $Observability->Metrics->push(new Counter(name: 'requests_total', observe: static function () use (&$requests): int {
         return $requests;
      }));
      $Census = new Census($directory);
      // ! One scrape through the real responder — with that `Accept`, if any
      $Respond = static function (string $accept = ''): Response {
         $Request = new Request;
         $Request->method = 'GET';
         $Request->token = '';
         if ($accept !== '') {
            $Request->Header->adopt(['accept' => $accept]);
         }
         new ReflectionProperty(Request::class, 'peer')->setValue($Request, '127.0.0.1');

         return Exposition::respond($Request, new Response);
      };
      // ! One scrape: [status, Cache-Control, the value of `requests_total`,
      //   or the body when there is none]
      $Scrape = static function () use ($Respond): array {
         $Response = $Respond();
         $body = (string) $Response->Body->raw;

         return [
            $Response->code,
            $Response->Header->get('Cache-Control'),
            preg_match('/^requests_total (\S+)$/m', $body, $Match) === 1 ? (float) $Match[1] : $body,
         ];
      };
      // ! The value a text exposition shows for one series, or null
      $Sample = static function (string $body, string $series): null|string {
         $quoted = preg_quote($series, '/');

         return preg_match("/^{$quoted} (\S+)$/m", $body, $Match) === 1 ? $Match[1] : null;
      };
      // ! This worker's file, as the last write left it
      $Disk = static fn (): string => (string) @file_get_contents("{$directory}/worker-{$PID}.json");
      // ! The census warnings logged since the last look
      $Warnings = static function (): array {
         $warnings = [];
         $Memory = Logger::$Tap;
         foreach ($Memory instanceof Memory ? $Memory->Records : [] as $Record) {
            if ($Record->channel === Census::class) {
               $warnings[] = "{$Record->Level->name}: {$Record->message}";
            }
         }
         Logger::$Tap = new Memory;

         return $warnings;
      };
      // ! What $Probe returns, run in a child process — a per-process limit
      //   it sets (a file-size cap) never reaches this one; the child ends
      //   without running anything of this process
      $Spawn = static function (Closure $Probe): string {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            return 'no socket pair';
         }
         $child = pcntl_fork();
         if ($child === 0) {
            fclose($Pair[0]);
            try {
               fwrite($Pair[1], (string) $Probe());
            }
            catch (Throwable $Throwable) {
               fwrite($Pair[1], "probe failed: {$Throwable->getMessage()}");
            }
            finally {
               // ! Hard exit — no shutdown handler, no inherited output flush
               posix_kill(posix_getpid(), SIGKILL);
            }
         }
         fclose($Pair[1]);
         if ($child < 0) {
            fclose($Pair[0]);

            return 'no child process';
         }
         // ! A child that stalls never holds the run
         stream_set_timeout($Pair[0], 15);
         $output = (string) stream_get_contents($Pair[0]);
         fclose($Pair[0]);
         if (pcntl_waitpid($child, $status, WNOHANG) === 0) {
            posix_kill($child, SIGKILL);
            pcntl_waitpid($child, $status);
         }

         return $output;
      };

      try {
         Display::show(Display::NONE);
         Logger::$Tap = new Memory;
         Server::$Access = new Access;
         Server::$Census = $Census;
         Observability::$Instance = $Observability;

         // @ Written: the live snapshot, nothing logged
         $Landed = $Scrape();
         yield assert(
            assertion: $Landed === [200, 'no-store', 3.0] && $Warnings() === [],
            description: 'a scrape whose write lands answers 200 with the live snapshot and logs nothing — got ' . json_encode($Landed)
         );

         // @ The directory wiped: the scrape's own write fails
         rename($directory, $away);
         $requests = 1000;
         $Failed = $Scrape();
         $Logged = $Warnings();
         yield assert(
            assertion: $Failed === [503, 'no-store', ''],
            description: 'a scrape whose own write fails answers 503, an empty body and Cache-Control: no-store — got ' . json_encode($Failed)
         );
         yield assert(
            assertion: count($Logged) === 1
               && str_starts_with($Logged[0], 'Warning: ')
               && str_contains($Logged[0], "in {$directory}: no such directory.")
               && $Census->failure === 'no such directory',
            description: 'the first failure of a streak logs one warning naming the directory and the reason — got ' . json_encode($Logged)
         );

         // @ The same streak: the timer's write and another scrape
         $requests = 5000;
         $timer = $Census->write($Observability->gather());
         $Again = $Scrape();
         yield assert(
            assertion: $timer === false && $Again === [503, 'no-store', ''] && $Warnings() === []
               && (float) ($Census->Published?->metrics['requests_total']['series'][0]['value'] ?? -1) === 3.0,
            description: 'a streak logs once: the timer write and the next scrape fail without a new warning; Published keeps the last written snapshot'
         );

         // @ The directory back: the next write that lands ends the streak
         rename($away, $directory);
         $requests = 6000;
         $Back = $Scrape();
         yield assert(
            assertion: $Back === [200, 'no-store', 6000.0] && $Census->failure === null && $Warnings() === [],
            description: 'the next write that lands ends the streak: 200 with the live snapshot, failure back to null — got ' . json_encode($Back)
         );

         // @ A failure after a landed write starts a new streak
         rename($directory, $away);
         $renewed = $Census->write($Observability->gather());
         $Renewed = $Warnings();
         rename($away, $directory);
         yield assert(
            assertion: $renewed === false && count($Renewed) === 1 && str_contains($Renewed[0], $directory),
            description: 'a failure after a landed write starts a new streak: one more warning — got ' . json_encode($Renewed)
         );

         // @ PHP's reason — a read-only directory (not for root, who writes anyway)
         if (posix_geteuid() !== 0) {
            $requests = 6500;
            $Census->write($Observability->gather());
            $Warnings();
            chmod($directory, 0500);
            $Denied = $Scrape();
            chmod($directory, 0700);
            $Reasons = $Warnings();
            yield assert(
               assertion: $Denied === [503, 'no-store', ''] && $Census->failure === 'Permission denied'
                  && count($Reasons) === 1 && str_contains($Reasons[0], "in {$directory}: Permission denied."),
               description: "a read-only directory: 503, and PHP's reason without the paths it quotes — got " . json_encode([$Census->failure, $Reasons])
            );
         }

         // @ Larger than BYTES: no failure — the last written snapshot stays exposed
         $requests = 7000;
         $Landed = $Scrape();
         $Warnings();
         $Large = new Counter(name: 'large_total', labels: ['blob' => str_repeat('a', Census::BYTES)]);
         $Observability->Metrics->push($Large);
         $requests = 8000;
         $Capped = $Scrape();
         $Observability->Metrics->remove($Large);
         yield assert(
            assertion: $Landed === [200, 'no-store', 7000.0] && $Capped === [200, 'no-store', 7000.0]
               && $Census->failure === null && $Warnings() === [],
            description: 'a snapshot larger than BYTES is no failure: no warning, and the scrape exposes the last written snapshot (200) — got ' . json_encode($Capped)
         );

         // @ A non-finite sample is no failure: a NAN gauge is written as the
         //   token the text exposition prints, in a document that says so
         $Ratio = new Gauge(name: 'ratio');
         $Ratio->set(NAN);
         $Observability->Metrics->push($Ratio);
         $requests = 9000;
         $Scraped = $Respond();
         $text = (string) $Scraped->Body->raw;
         $written = $Disk();
         yield assert(
            assertion: $Scraped->code === 200 && $Sample($text, 'ratio') === 'NaN'
               && (float) $Sample($text, 'requests_total') === 9000.0
               && $Census->failure === null && $Warnings() === []
               && str_contains($written, '"value":"NaN"') && str_contains($written, '"finite":false'),
            description: 'a NAN gauge is no failure: 200 with NaN in the text, its token in the worker file — got ' . json_encode([$Scraped->code, $Census->failure, $written])
         );
         $Typed = $Respond('application/json');
         $document = json_decode((string) $Typed->Body->raw, true);
         yield assert(
            assertion: $Typed->code === 200 && $Typed->Header->type === 'application/json'
               && is_array($document) && ($document['finite'] ?? null) === false
               && ($document['metrics']['ratio']['series'][0]['value'] ?? null) === 'NaN'
               && ($document['metrics']['requests_total']['series'][0]['value'] ?? null) === 9000.0,
            description: 'the JSON exposition of a NAN gauge is valid JSON: its token, in a document marked finite: false — got ' . json_encode([$Typed->code, (string) $Typed->Body->raw])
         );

         // @ INF and -INF alike; a finite snapshot again is written unmarked
         $Ratio->set(INF);
         $high = $Sample((string) $Respond()->Body->raw, 'ratio');
         $Ratio->set(-INF);
         $low = $Sample((string) $Respond()->Body->raw, 'ratio');
         $Ratio->set(0.5);
         $finite = $Sample((string) $Respond()->Body->raw, 'ratio');
         $unmarked = str_contains($Disk(), '"finite"') === false;
         yield assert(
            assertion: $high === '+Inf' && $low === '-Inf' && $finite === '0.5' && $unmarked
               && $Census->failure === null && $Warnings() === [],
            description: 'INF and -INF gauges are no failure either (+Inf, -Inf); a finite snapshot is written unmarked — got ' . json_encode([$high, $low, $finite, $unmarked])
         );

         // @ One INF observation poisons a histogram's sum for good: every
         //   later scrape still answers 200, with the live counts
         $Histogram = new Histogram(name: 'job_seconds', buckets: [0.1, 1.0]);
         $Observability->Metrics->push($Histogram);
         $Histogram->observe(0.5);
         $Histogram->observe(INF);
         $requests = 10000;
         $poisoned = (string) $Respond()->Body->raw;
         for ($observation = 0; $observation < 100; $observation++) {
            $Histogram->observe(0.2);
         }
         $requests = 11000;
         $Last = $Respond();
         $body = (string) $Last->Body->raw;
         $got = [
            $Sample($poisoned, 'job_seconds_sum'),
            $Sample($poisoned, 'job_seconds_count'),
            $Last->code,
            $Sample($body, 'job_seconds_sum'),
            $Sample($body, 'job_seconds_count'),
            $Sample($body, 'job_seconds_bucket{le="+Inf"}'),
            $Sample($body, 'requests_total'),
         ];
         yield assert(
            assertion: $got === ['+Inf', '2', 200, '+Inf', '102', '102', '11000']
               && $Census->failure === null && $Warnings() === [],
            description: 'a histogram one INF observation poisoned is no failure: every later scrape answers 200, the sum +Inf, the counts live — got ' . json_encode($got)
         );

         // @ Another worker's file holding a token is read back as the number;
         //   a token in a document not marked so is no number. Another worker:
         //   any PID but this process's own — never its parent, which a
         //   container's entrypoint (PID 1) does not have; the file is fresh,
         //   and merge() asks whether its worker runs only once it is older
         //   than AGE
         $peer = $PID === 1 ? 2 : 1;
         $Peer = new Snapshot(['peer_ratio' => ['type' => 'gauge', 'help' => '', 'series' => [['labels' => [], 'value' => -INF]]]]);
         file_put_contents("{$directory}/worker-{$peer}.json", Census::encode($Peer));
         $read = $Sample((string) $Respond()->Body->raw, 'peer_ratio');
         file_put_contents(
            "{$directory}/worker-{$peer}.json",
            '{"timestamp":1.0,"metrics":{"peer_ratio":{"type":"gauge","help":"","series":[{"labels":[],"value":"-Inf"}]}}}'
         );
         $plain = $Sample((string) $Respond()->Body->raw, 'peer_ratio');
         unlink("{$directory}/worker-{$peer}.json");
         yield assert(
            assertion: $read === '-Inf' && $plain === '0',
            description: "another worker's file written by encode() is read back as the number (-Inf); a token in an unmarked document is none (0) — got " . json_encode([$read, $plain])
         );

         // @ The master's fold keeps a gone worker's non-finite counter:
         //   retired.json holds its token, a scrape the number
         $dead = 4_194_000;
         while ($dead > 1000 && @posix_kill($dead, 0)) {
            $dead--;
         }
         file_put_contents(
            "{$directory}/worker-{$dead}.json",
            '{"timestamp":1.0,"metrics":{"gone_total":{"type":"counter","help":"","series":[{"labels":[],"value":"+Inf"}]}},"finite":false}'
         );
         $folded = $Census->fold([$PID]);
         $retired = (string) @file_get_contents("{$directory}/" . Census::RETIRED);
         $gone = $Sample((string) $Respond()->Body->raw, 'gone_total');
         yield assert(
            assertion: $folded === 1 && is_file("{$directory}/worker-{$dead}.json") === false
               && str_contains($retired, '"value":"+Inf"') && str_contains($retired, '"finite":false')
               && $gone === '+Inf',
            description: "fold() keeps a gone worker's non-finite counter: retired.json holds its token, the scrape +Inf — got " . json_encode([$folded, $retired, $gone])
         );

         // @ The ship script's flow — the census merged outside a worker, as
         //   OTLP: valid JSON, each non-finite double as its proto3 JSON string
         $Peer = new Snapshot([
            'peer_ratio' => ['type' => 'gauge', 'help' => '', 'series' => [['labels' => [], 'value' => NAN]]],
            'peer_floor' => ['type' => 'gauge', 'help' => '', 'series' => [['labels' => [], 'value' => -INF]]],
         ]);
         file_put_contents("{$directory}/worker-{$peer}.json", Census::encode($Peer));
         $shipped = json_decode(new OTLP(service: 'spec')->export($Census->merge(new Snapshot)), true);
         unlink("{$directory}/worker-{$peer}.json");
         $doubles = [];
         foreach ($shipped['resourceMetrics'][0]['scopeMetrics'][0]['metrics'] ?? [] as $metric) {
            $doubles[$metric['name']] = $metric['sum']['dataPoints'][0]['asDouble']
               ?? $metric['gauge']['dataPoints'][0]['asDouble']
               ?? null;
         }
         ksort($doubles);
         yield assert(
            assertion: $doubles === ['gone_total' => 'Infinity', 'peer_floor' => '-Infinity', 'peer_ratio' => 'NaN'],
            description: 'the merged census exported as OTLP is valid JSON: NaN, Infinity, -Infinity as strings — got ' . json_encode($doubles)
         );

         // @ encode(): a finite snapshot is the JSON exporter's document; one
         //   JSON cannot hold even with tokens (invalid UTF-8) is ''
         $Finite = new Snapshot(['requests_total' => ['type' => 'counter', 'help' => '', 'series' => [['labels' => [], 'value' => 3.0]]]]);
         $Garbled = new Snapshot(['garbled_ratio' => ['type' => 'gauge', 'help' => "\xff", 'series' => [['labels' => [], 'value' => NAN]]]]);
         yield assert(
            assertion: Census::encode($Finite) === new JSON()->export($Finite) && Census::encode($Garbled) === '',
            description: "encode(): a finite snapshot is the JSON exporter's document; invalid UTF-8 is '', with tokens or not"
         );

         // @ A failure, a write refused for its size, a failure again: the
         //   size refusal ended the streak — the failure after it logs again
         $requests = 12000;
         $Before = $Scrape();
         $Warnings();
         rename($directory, $away);
         $Opened = $Scrape();
         $opening = count($Warnings());
         $Observability->Metrics->push($Large);
         $Refused = $Scrape();
         $refusing = [$Census->failure, $Warnings()];
         $Observability->Metrics->remove($Large);
         $Reopened = $Scrape();
         $Reopening = $Warnings();
         rename($away, $directory);
         $After = $Scrape();
         $Warnings();
         yield assert(
            assertion: $Before === [200, 'no-store', 12000.0]
               && $Opened === [503, 'no-store', ''] && $opening === 1
               && $Refused === [200, 'no-store', 12000.0] && $refusing === [null, []]
               && $Reopened === [503, 'no-store', ''] && count($Reopening) === 1
               && str_contains($Reopening[0], "in {$directory}: no such directory.")
               && $After === [200, 'no-store', 12000.0],
            description: 'a write refused for its size ends a failure streak: the failure after it logs again — got ' . json_encode([$Opened, $opening, $Refused, $refusing, $Reopened, $Reopening])
         );

         // @ A failure whose reason changes logs again: the directory gone,
         //   then a snapshot JSON cannot hold (invalid UTF-8), then the
         //   directory gone again — one warning each, each scrape a 503
         rename($directory, $away);
         $Invalid = new Counter(name: 'invalid_total', help: "\xff");
         $steps = [];
         $steps[] = [$Scrape(), $Census->failure, count($Warnings())];
         $Observability->Metrics->push($Invalid);
         $steps[] = [$Scrape(), $Census->failure, count($Warnings())];
         $Observability->Metrics->remove($Invalid);
         $steps[] = [$Scrape(), $Census->failure, count($Warnings())];
         rename($away, $directory);
         $Recovered = $Scrape();
         $Warnings();
         $unencodable = 'the snapshot cannot be encoded as JSON (invalid UTF-8, or a value JSON cannot hold)';
         yield assert(
            assertion: $steps === [
               [[503, 'no-store', ''], 'no such directory', 1],
               [[503, 'no-store', ''], $unencodable, 1],
               [[503, 'no-store', ''], 'no such directory', 1],
            ] && $Recovered === [200, 'no-store', 12000.0],
            description: 'a failure whose reason changes logs again — the directory gone, invalid UTF-8, the directory gone: one warning each, 503 each — got ' . json_encode($steps)
         );

         // @ A cause that stays is one streak, however many bytes each write
         //   held: past a file-size cap (SIGXFSZ ignored) the system refuses
         //   each write as a full disk does, and PHP's reason counts the
         //   bytes of a snapshot a little longer each time — one warning,
         //   naming the cause alone. A cause that changes (invalid UTF-8)
         //   logs again, and so does the cap after it. In a child: the cap is
         //   per process
         $cause = posix_strerror(27); // EFBIG — 27 on Linux, macOS and the BSDs
         $Spill = static fn (string $help): Snapshot => new Snapshot([
            'spill_total' => ['type' => 'counter', 'help' => $help, 'series' => [['labels' => [], 'value' => 1]]],
         ]);
         $probe = $Spawn(static function () use ($Census, $Spill, $Warnings): string {
            Logger::$Sinks = null;
            $Warnings();
            pcntl_signal(SIGXFSZ, SIG_IGN);
            $limited = posix_setrlimit(POSIX_RLIMIT_FSIZE, 4096, 4096);
            $writes = [];
            foreach ([5000, 5100, 5200, 0, 5300] as $bytes) {
               $written = $Census->write($Spill($bytes > 0 ? str_repeat('h', $bytes) : "\xff"));
               $writes[] = [$written, $Census->failure, $Warnings()];
            }

            return (string) json_encode([$limited, $writes]);
         });
         $capped = json_decode($probe, true);
         [$limited, $writes] = is_array($capped) ? $capped + [false, []] : [false, []];
         $named = "in {$directory}: {$cause}. Until one is written";
         yield assert(
            assertion: $limited === true && count($writes) === 5
               && array_column($writes, 0) === [false, false, false, false, false]
               && array_column($writes, 1) === [$cause, $cause, $cause, $unencodable, $cause]
               && array_map('count', array_column($writes, 2)) === [1, 0, 0, 1, 1]
               && str_contains($writes[0][2][0], $named) && str_contains($writes[4][2][0], $named),
            description: "a failure whose cause stays logs once, however many bytes each refused write held ({$cause}); a cause that changes logs again — got {$probe}"
         );
      }
      finally {
         Logger::$Tap = $Tap;
         Display::$segments = $segments;
         Server::$Access = $Access;
         Server::$Census = $Previous;
         Observability::$Instance = $Instance;
         if (is_dir($away) && is_dir($directory) === false) {
            rename($away, $directory);
         }
         foreach ((array) glob("{$directory}/{,.}*", GLOB_BRACE) as $file) {
            if (is_file((string) $file)) {
               @unlink((string) $file);
            }
         }
         @chmod($directory, 0700);
         @rmdir($directory);
         @rmdir($root);
      }
   })
);
