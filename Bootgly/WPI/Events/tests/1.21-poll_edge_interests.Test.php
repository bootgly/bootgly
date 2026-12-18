<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Poll\Kernel;
use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\Watcher;
use Time\Duration;


/**
 * Edge-triggered Kernel Interests, forced-rearm contract, static token pins
 * and Watcher::getWatchedEvents() source-of-truth audit (OL-POLL-1 Phase 1/5):
 *
 * (a) Token pin on `Kernel.php`: every `->add(` and `->modifyEvents(` passes
 *     `$this->Interests[...]` and never a literal `Event::` list;
 * (b) Token pin across `Bootgly/` (non-test): `new Context` (`Io\Poll\Context`)
 *     appears ONLY in `Bootgly/WPI/Events/Poll/Kernel.php` and
 *     `Bootgly/ABI/Events/Selector.php`;
 * (c) Forced id with unchanged mask receives exactly one `modifyEvents()`
 *     rearm on `flush()`, re-reporting unread kernel data, staying quiet on a
 *     drained socket, and re-reporting EOF;
 * (d) `confirm()` with a matching mask clears `$dirty` while preserving
 *     `$forced` so `flush()` still re-arms the watcher;
 * (e) `drop()`, `renew()` and `abandon()` clear affected `$forced` entries;
 * (f) `Watcher::getWatchedEvents()` audit on live mask 1/2/3 watchers confirms
 *     no Epoll `Event::Read` exists without `Event::EdgeTriggered` +
 *     `Event::ReadHangUp` (`$scanning === false`, master-probe shape too), and
 *     injecting `[Event::Read]` into `Interests[1]` trips `AssertionError`
 *     under `zend.assertions=1`;
 * (g) Fork with pending `$forced` ids: child `renew()` clears `$forced` and
 *     re-ADDs cleanly without touching parent watchers; parent's forced id
 *     still delivers on the parent loop.
 *
 * The token pins (a) and (b) need no `Io\Poll` and run on every PHP version
 * (so the CI lanes without PHP 8.6 still guard `Kernel.php`); (c)-(g) run
 * only where `Io\Poll` exists, and fail when `BOOTGLY_REQUIRE_IO_POLL=1`
 * asks for it on a PHP without it.
 */
return new Test(
   description: 'Poll Kernel: ET interests token pins, forced rearm, confirm/drop/renew/fork hygiene, and Watcher audit',
   test: function () {
      // # (a) Token pin on Kernel.php: every ->add( / ->modifyEvents( passes $this->Interests[
      $kernelPath = BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Events/Poll/Kernel.php';
      $source = file_get_contents($kernelPath);
      if ($source === false) {
         throw new RuntimeException("Could not read {$kernelPath}.");
      }

      $rawTokens = token_get_all($source);
      $tokens = [];
      foreach ($rawTokens as $token) {
         if (is_array($token) && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
            continue;
         }
         $tokens[] = $token;
      }

      $addCalls = 0;
      $modifyCalls = 0;
      $badCalls = [];
      $literalEventInCall = [];
      $count = count($tokens);

      for ($i = 0; $i < $count - 2; $i++) {
         $cur = $tokens[$i];
         $next = $tokens[$i + 1];
         $open = $tokens[$i + 2];
         if (
            is_array($cur) === false || $cur[0] !== T_OBJECT_OPERATOR
            || is_array($next) === false || $next[0] !== T_STRING
            || ($next[1] !== 'add' && $next[1] !== 'modifyEvents')
            || $open !== '('
         ) {
            continue;
         }

         $method = $next[1];
         if ($method === 'add') {
            $addCalls++;
         }
         else {
            $modifyCalls++;
         }

         // @ Extract top-level arguments inside (...)
         $args = [[]];
         $argIndex = 0;
         $depth = 0;
         for ($j = $i + 3; $j < $count; $j++) {
            $tok = $tokens[$j];
            if ($tok === '(' || $tok === '[' || $tok === '{') {
               $depth++;
               $args[$argIndex][] = $tok;
               continue;
            }
            if ($tok === ')' || $tok === ']' || $tok === '}') {
               if ($depth === 0 && $tok === ')') {
                  break;
               }
               $depth--;
               $args[$argIndex][] = $tok;
               continue;
            }
            if ($depth === 0 && $tok === ',') {
               $argIndex++;
               $args[$argIndex] = [];
               continue;
            }
            $args[$argIndex][] = $tok;
         }

         $eventsArg = $method === 'add' ? ($args[1] ?? []) : ($args[0] ?? []);
         $usesInterests = count($eventsArg) >= 4
            && is_array($eventsArg[0]) && $eventsArg[0][0] === T_VARIABLE && $eventsArg[0][1] === '$this'
            && is_array($eventsArg[1]) && $eventsArg[1][0] === T_OBJECT_OPERATOR
            && is_array($eventsArg[2]) && $eventsArg[2][0] === T_STRING && $eventsArg[2][1] === 'Interests'
            && $eventsArg[3] === '[';

         if ($usesInterests === false) {
            $badCalls[] = "{$method}@line:" . $next[2];
         }

         foreach ($args as $arg) {
            $argLen = count($arg);
            for ($k = 0; $k < $argLen - 1; $k++) {
               if (
                  is_array($arg[$k]) && $arg[$k][0] === T_STRING && $arg[$k][1] === 'Event'
                  && is_array($arg[$k + 1]) && $arg[$k + 1][0] === T_DOUBLE_COLON
               ) {
                  $literalEventInCall[] = "{$method}@line:" . $next[2];
               }
            }
         }
      }

      yield assert(
         assertion: $addCalls === 3 && $modifyCalls === 2 && $badCalls === [] && $literalEventInCall === [],
         description: '(a) Kernel.php token pin: all 3 ->add() and 2 ->modifyEvents() calls pass $this->Interests[...] with no literal Event:: list — observed: '
            . json_encode([$addCalls, $modifyCalls, $badCalls, $literalEventInCall])
      );

      // # (b) Token pin across Bootgly/ (excluding tests/ and examples/): new Io\Poll\Context allowlist
      $contextFiles = [];
      $Iterator = new RecursiveIteratorIterator(
         new RecursiveDirectoryIterator(BOOTGLY_ROOT_DIR . 'Bootgly', FilesystemIterator::SKIP_DOTS)
      );
      foreach ($Iterator as $File) {
         if ($File->isFile() === false || $File->getExtension() !== 'php') {
            continue;
         }
         $full = $File->getPathname();
         $rel = substr($full, strlen(BOOTGLY_ROOT_DIR));
         if (
            str_contains($rel, '/tests/')
            || str_contains($rel, '/examples/')
            || str_contains($rel, '/vendor/')
         ) {
            continue;
         }

         $code = file_get_contents($full);
         if ($code === false || (str_contains($code, 'Context') === false && str_contains($code, 'Io\\Poll') === false)) {
            continue;
         }

         $raw = token_get_all($code);
         $toks = [];
         foreach ($raw as $t) {
            if (is_array($t) && ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) {
               continue;
            }
            $toks[] = $t;
         }

         // ! Collect local aliases imported from Io\Poll\Context (or Io\Poll)
         $aliases = [];
         $pollNamespaceAlias = [];
         $len = count($toks);
         for ($i = 0; $i < $len; $i++) {
            if (is_array($toks[$i]) === false || $toks[$i][0] !== T_USE) {
               continue;
            }
            // ? Skip closure `use (...)` and `use const`/`use function`
            $j = $i + 1;
            if ($j >= $len || $toks[$j] === '(') {
               continue;
            }
            if (is_array($toks[$j]) && ($toks[$j][0] === T_CONST || $toks[$j][0] === T_FUNCTION)) {
               continue;
            }
            $name = '';
            while ($j < $len && $toks[$j] !== ';' && $toks[$j] !== ',' && (is_array($toks[$j]) === false || $toks[$j][0] !== T_AS)) {
               if (is_array($toks[$j]) && ($toks[$j][0] === T_STRING || $toks[$j][0] === T_NAME_QUALIFIED || $toks[$j][0] === T_NAME_FULLY_QUALIFIED || $toks[$j][0] === T_NS_SEPARATOR)) {
                  $name .= $toks[$j][1];
               }
               $j++;
            }
            $alias = null;
            if ($j < $len && is_array($toks[$j]) && $toks[$j][0] === T_AS && isset($toks[$j + 1]) && is_array($toks[$j + 1])) {
               $alias = $toks[$j + 1][1];
            }
            $trimmed = ltrim($name, '\\');
            if ($trimmed === 'Io\\Poll\\Context') {
               $aliases[$alias ?? 'Context'] = true;
            }
            else if ($trimmed === 'Io\\Poll') {
               $pollNamespaceAlias[$alias ?? 'Poll'] = true;
            }
         }

         for ($i = 0; $i < $len - 1; $i++) {
            if (is_array($toks[$i]) === false || $toks[$i][0] !== T_NEW) {
               continue;
            }
            $target = $toks[$i + 1];
            if (is_array($target) === false) {
               continue;
            }
            $text = $target[1];
            $trimmed = ltrim($text, '\\');
            $matched = $trimmed === 'Io\\Poll\\Context'
               || ($target[0] === T_STRING && isSet($aliases[$text]))
               || (str_ends_with($trimmed, '\\Context') && isSet($pollNamespaceAlias[substr($trimmed, 0, -8)]));
            if ($matched) {
               $contextFiles[$rel] = true;
               break;
            }
         }
      }
      $foundFiles = array_keys($contextFiles);
      sort($foundFiles);

      yield assert(
         assertion: $foundFiles === [
            'Bootgly/ABI/Events/Selector.php',
            'Bootgly/WPI/Events/Poll/Kernel.php',
         ],
         description: '(b) Token pin: new Io\\Poll\\Context appears only in Kernel.php and Selector.php — observed: '
            . json_encode($foundFiles)
      );

      // ? The runtime legs need PHP 8.6's Io\Poll; the token pins above run everywhere
      if (class_exists(Context::class) === false) {
         yield assert(
            assertion: getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
            description: 'Io\\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it'
         );

         return;
      }

      // ! Helpers for runtime Kernel assertions
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Reader = new class {
         public function reading (mixed $Socket): void {}
      };
      $Pairs = [];
      $pair = static function () use (&$Pairs): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not create socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Pairs[] = $Pair;

         return $Pair;
      };
      $getKernel = static fn (Poll $Loop): Kernel => (fn (): Kernel => $this->Kernel)->call($Loop);
      $getWatchers = static fn (Kernel $Kernel): array => (fn (): array => $this->Watchers)->call($Kernel);
      $flushLoop = static function (Poll $Loop, Kernel $Kernel): void {
         $reads = (fn (): array => $this->reads)->call($Loop);
         $writes = (fn (): array => $this->writes)->call($Loop);
         $Kernel->flush($reads, $writes, true);
      };
      $Zero = Duration::fromNanoseconds(0);

      try {
         // # (c) Forced id with unchanged mask gets exact MOD rearm
         $Loop = new Poll($Connections);
         $Kernel = $getKernel($Loop);
         [$a, $b] = $pair();
         $idA = (int) $a;
         $Loop->add($a, Poll::EVENT_READ, $Reader);
         $isEpoll = $Loop->Backend === Backend::Epoll;

         fwrite($b, 'hello');
         $First = $Kernel->poll($Zero);
         $firstIds = is_array($First)
            ? array_map(static fn (Watcher $Watcher): int => (int) $Watcher->getData(), $First)
            : [];

         // ! Negative control on Epoll: without force(), unread data is not re-reported
         $withoutForce = $Kernel->poll($Zero);

         $rearmsBefore = $Kernel->rearms;
         $Kernel->force([$idA => true]);
         $forcedBeforeFlush = $Kernel->forced;
         $flushLoop($Loop, $Kernel);
         $AfterForce = $Kernel->poll($Zero);
         $afterForceIds = is_array($AfterForce)
            ? array_map(static fn (Watcher $Watcher): int => (int) $Watcher->getData(), $AfterForce)
            : [];

         // ! Drain socket, then force + flush -> no spurious event
         $body = (string) fread($a, 64);
         $Kernel->force([$idA => true]);
         $flushLoop($Loop, $Kernel);
         $afterDrain = $Kernel->poll($Zero);

         // ! Close peer (EOF), harvest once, then force + flush -> EOF re-reported
         fclose($b);
         $eof1 = $Kernel->poll($Zero);
         $Kernel->force([$idA => true]);
         $flushLoop($Loop, $Kernel);
         $EOF2 = $Kernel->poll($Zero);
         $eof2Ids = is_array($EOF2)
            ? array_map(static fn (Watcher $Watcher): int => (int) $Watcher->getData(), $EOF2)
            : [];

         yield assert(
            assertion: $firstIds === [$idA]
               && ($isEpoll === false || $withoutForce === [])
               && $forcedBeforeFlush === [$idA => true]
               && $Kernel->forced === []
               && $Kernel->rearms === $rearmsBefore + 3
               && $afterForceIds === [$idA]
               && $body === 'hello'
               && $afterDrain === []
               && is_array($eof1) && count($eof1) === 1
               && $eof2Ids === [$idA],
            description: '(c) Forced id gets exact MOD rearm: re-reports unread data, quiet on drained, re-reports EOF — observed: '
               . json_encode([
                  'epoll' => $isEpoll,
                  'first' => $firstIds,
                  'withoutForce' => is_array($withoutForce) ? count($withoutForce) : $withoutForce,
                  'afterForce' => $afterForceIds,
                  'rearmsDelta' => $Kernel->rearms - $rearmsBefore,
                  'afterDrain' => is_array($afterDrain) ? count($afterDrain) : $afterDrain,
                  'eof1' => is_array($eof1) ? count($eof1) : $eof1,
                  'eof2' => $eof2Ids,
               ])
         );
         $Loop->destroy();

         // # (d) confirm() with matching mask clears $dirty while keeping $forced intact
         $Loop = new Poll($Connections);
         $Kernel = $getKernel($Loop);
         [$c, $d] = $pair();
         $idC = (int) $c;
         $Loop->add($c, Poll::EVENT_READ, $Reader);
         fwrite($d, 'x');
         $Kernel->poll($Zero); // harvest

         $Kernel->force([$idC => true]);
         $Kernel->mark($idC);
         $Kernel->confirm($idC, Poll::EVENT_READ);
         $dirtyAfterConfirm = isSet($Kernel->dirty[$idC]);
         $forcedAfterConfirm = isSet($Kernel->forced[$idC]);
         $rearmsBefore = $Kernel->rearms;
         $flushLoop($Loop, $Kernel);
         $Rearmed = $Kernel->poll($Zero);
         $rearmedIds = is_array($Rearmed)
            ? array_map(static fn (Watcher $Watcher): int => (int) $Watcher->getData(), $Rearmed)
            : [];

         yield assert(
            assertion: $dirtyAfterConfirm === false
               && $forcedAfterConfirm === true
               && $Kernel->rearms === $rearmsBefore + 1
               && $rearmedIds === [$idC],
            description: '(d) confirm() clears $dirty on matching mask while preserving $forced so flush() rearms — observed: '
               . json_encode([$dirtyAfterConfirm, $forcedAfterConfirm, $Kernel->rearms - $rearmsBefore, $rearmedIds])
         );
         $Loop->destroy();

         // # (e) drop(), renew(), abandon() clear $forced
         $Loop = new Poll($Connections);
         $Kernel = $getKernel($Loop);
         [$e1, $e2] = $pair();
         [$f1, $f2] = $pair();
         $idE = (int) $e1;
         $idF = (int) $f1;
         $Loop->add($e1, Poll::EVENT_READ, $Reader);
         $Loop->add($f1, Poll::EVENT_READ, $Reader);

         $Kernel->force([$idE => true, $idF => true]);
         $Kernel->drop($idE, [], []);
         $afterDrop = $Kernel->forced;

         $Kernel->renew([$idF => $f1], []);
         $afterRenew = $Kernel->forced;

         $Kernel->force([$idF => true]);
         $Kernel->abandon();
         $afterAbandon = $Kernel->forced;

         yield assert(
            assertion: $afterDrop === [$idF => true]
               && $afterRenew === []
               && $afterAbandon === [],
            description: '(e) drop(), renew() and abandon() clear affected $forced entries — observed: '
               . json_encode([$afterDrop, $afterRenew, $afterAbandon])
         );
         $Loop->destroy();

         // # (f) Watcher::getWatchedEvents() audit + master-probe shape + negative AssertionError control
         $Loop = new Poll($Connections);
         $Kernel = $getKernel($Loop);
         [$r1, $r2] = $pair();
         [$w1, $w2] = $pair();
         [$rw1, $rw2] = $pair();
         [$probe1, $probe2] = $pair();

         $Loop->add($r1, Poll::EVENT_READ, $Reader);
         $Loop->add($w1, Poll::EVENT_WRITE, $Reader);
         $Loop->add($rw1, Poll::EVENT_READ, $Reader);
         $Loop->add($rw1, Poll::EVENT_WRITE, $Reader);
         // ! Master-probe shape: admit and delete immediately
         $Loop->add($probe1, Poll::EVENT_READ, $Reader);
         $Loop->del($probe1, Poll::EVENT_READ);
         $flushLoop($Loop, $Kernel);

         $Watchers = $getWatchers($Kernel);
         $auditErrors = [];
         foreach ($Watchers as $id => $Watcher) {
            $events = $Watcher->getWatchedEvents();
            $hasRead = in_array(Event::Read, $events, true);
            $hasWrite = in_array(Event::Write, $events, true);
            $hasEdge = in_array(Event::EdgeTriggered, $events, true);
            $hasRdhup = in_array(Event::ReadHangUp, $events, true);

            if ($Kernel->edge) {
               if ($hasRead && ($hasEdge === false || $hasRdhup === false)) {
                  $auditErrors[] = "id={$id}:Read-without-ET-or-ReadHangUp";
               }
               if ($hasRead === false && $hasWrite && ($hasEdge || $hasRdhup)) {
                  $auditErrors[] = "id={$id}:Write-only-carried-ET";
               }
            }
         }
         // ? Only an edge-triggered (Epoll) Context must stay scan-free; kqueue keeps level lists
         $scanningClean = $Kernel->edge === false || $Kernel->scanning === false;
         $Loop->destroy();

         // ! Negative control: injecting level [Event::Read] into Interests[1] on Epoll trips AssertionError
         $assertTripped = false;
         if ($isEpoll && (int) ini_get('zend.assertions') === 1) {
            $Loop2 = new Poll($Connections);
            $Kernel2 = $getKernel($Loop2);
            [$n1, $n2] = $pair();
            [$n3, $n4] = $pair();
            $Loop2->add($n1, Poll::EVENT_READ, $Reader);
            (function (): void {
               $this->Interests[1] = [Event::Read];
            })->call($Kernel2);
            try {
               $Loop2->add($n3, Poll::EVENT_READ, $Reader);
            }
            catch (AssertionError) {
               $assertTripped = true;
            }
            $Loop2->destroy();
         }
         else {
            $assertTripped = true;
         }

         yield assert(
            assertion: count($Watchers) === 3
               && $auditErrors === []
               && $scanningClean === true
               && $assertTripped === true,
            description: '(f) Watcher::getWatchedEvents() audit passes for masks 1/2/3 + master probe, $scanning === false, and level-Read injection trips AssertionError — observed: '
               . json_encode([count($Watchers), $auditErrors, $scanningClean, $assertTripped])
         );

         // # (g) Fork with $forced ids pending (Critique §9 item 11)
         if (function_exists('pcntl_fork')) {
            $Channel = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Channel === false) {
               throw new RuntimeException('Could not open fork report channel.');
            }
            $Loop = new Poll($Connections);
            $Kernel = $getKernel($Loop);
            [$p0, $p1] = $pair();
            $idP = (int) $p0;
            $Loop->add($p0, Poll::EVENT_READ, $Reader);
            fwrite($p1, 'parent-edge');
            $Kernel->poll($Zero); // harvest
            $Kernel->force([$idP => true]);

            $pid = pcntl_fork();
            if ($pid === -1) {
               throw new RuntimeException('Could not fork.');
            }
            if ($pid === 0) {
               fclose($Channel[0]);
               $childPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $childOk = false;
               $childForcedAfterRenew = null;
               $childScanning = null;
               if ($childPair !== false) {
                  stream_set_blocking($childPair[0], false);
                  stream_set_blocking($childPair[1], false);
                  $ChildReader = new class {
                     public string $got = '';
                     public function reading (mixed $Socket): void { $this->got .= (string) @fread($Socket, 64); }
                  };
                  // ! Admitting in child triggers renew() (clearing inherited $forced)
                  $Loop->add($childPair[0], Poll::EVENT_READ, $ChildReader);
                  $Loop->del($p0, Poll::EVENT_READ);
                  $childForcedAfterRenew = $Kernel->forced;
                  $childScanning = $Kernel->edge && $Kernel->scanning;
                  fwrite($childPair[1], 'kid-edge');
                  $Loop->repeat(0.002, static function () use ($ChildReader, $Loop): void {
                     if ($ChildReader->got === 'kid-edge') {
                        $Loop->destroy();
                     }
                  });
                  $Loop->defer(microtime(true) + 1.0, static fn () => $Loop->destroy());
                  $Loop->loop();
                  $childOk = $ChildReader->got === 'kid-edge';
                  fclose($childPair[0]);
                  fclose($childPair[1]);
               }
               fwrite($Channel[1], (string) json_encode([
                  'ok' => $childOk,
                  'forced' => $childForcedAfterRenew,
                  'scanning' => $childScanning,
               ]));
               fclose($Channel[1]);
               posix_kill(posix_getpid(), SIGKILL);
               exit(0);
            }

            fclose($Channel[1]);
            $deadline = microtime(true) + 5.0;
            $status = 0;
            $waited = 0;
            while ($waited === 0 && microtime(true) < $deadline) {
               $waited = pcntl_waitpid($pid, $status, WNOHANG);
               if ($waited === 0) {
                  usleep(5_000);
               }
            }
            if ($waited === 0) {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $status);
            }
            $childReport = json_decode((string) stream_get_contents($Channel[0]), true);
            fclose($Channel[0]);

            // @ Parent still holds its forced id and delivers the unread edge
            $parentForcedStill = isSet($Kernel->forced[$idP]);
            $flushLoop($Loop, $Kernel);
            $ParentReady = $Kernel->poll($Zero);
            $parentIds = is_array($ParentReady)
               ? array_map(static fn (Watcher $Watcher): int => (int) $Watcher->getData(), $ParentReady)
               : [];
            $parentBytes = (string) @fread($p0, 64);
            $Loop->destroy();

            yield assert(
               assertion: is_array($childReport)
                  && ($childReport['ok'] ?? false) === true
                  && ($childReport['forced'] ?? null) === []
                  && ($childReport['scanning'] ?? true) === false
                  && $parentForcedStill === true
                  && $parentIds === [$idP]
                  && $parentBytes === 'parent-edge',
               description: '(g) Fork with pending $forced: child renews cleanly (empty $forced, $scanning=false) and parent still delivers forced edge — observed: '
                  . json_encode([$childReport, $parentForcedStill, $parentIds, $parentBytes])
            );
         }
      }
      finally {
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $Stream) {
               if (is_resource($Stream)) {
                  @fclose($Stream);
               }
            }
         }
      }
   }
);
