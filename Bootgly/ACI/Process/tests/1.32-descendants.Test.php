<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Process\Descendants;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * A process that nothing else ties to its start: it called `setsid()`, its parent
 * is gone, and for one of the two its program too, replaced by an exec.
 */
return new Test(
   description: 'Descendants: what a start left is found and ended, whatever its session, its parent and its program are',
   skip: is_dir('/proc/self/fd') === false || function_exists('posix_setsid') === false || function_exists('pcntl_exec') === false,
   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('descendants');
      $code = <<<'PHP'
         foreach (['fork', 'exec'] as $kind) {
            if (pcntl_fork() !== 0) {
               continue;
            }
            posix_setsid();
            if (pcntl_fork() !== 0) {
               posix_kill(getmypid(), SIGKILL);
            }
            file_put_contents("{$argv[1]}/{$kind}.new", (string) getmypid());
            rename("{$argv[1]}/{$kind}.new", "{$argv[1]}/{$kind}");
            if ($kind === 'exec') {
               pcntl_exec(PHP_BINARY, ['-r', 'while (true) { sleep(1); }']);
            }
            while (true) {
               sleep(1);
            }
         }
         while (is_file("{$argv[1]}/exec") === false || is_file("{$argv[1]}/fork") === false) {
            usleep(2_000);
            clearstatcache();
         }
         PHP;
      $null = ['file', '/dev/null', 'r+'];
      $left = [];

      try {
         $Descendants = new Descendants("{$directory}/mark");
         // ! Of another start: never one of them
         $Others = new Descendants("{$directory}/other");
         $Stranger = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [$null, $null, $null, 9 => $Others->descriptor], $pipes);
         $Process = proc_open([PHP_BINARY, '-r', $code, '--', $directory], [$null, $null, $null, 9 => $Descendants->descriptor], $pipes);
         proc_close($Process);
         $stranger = proc_get_status($Stranger)['pid'];
         $left = [(int) file_get_contents("{$directory}/fork"), (int) file_get_contents("{$directory}/exec")];
         $sessions = array_map(posix_getsid(...), $left);

         $found = $Descendants->find();
         sort($found);
         $expected = $left;
         sort($expected);
         yield new Assertion(description: 'find(): the one that forked and the one that ran another program, each out of the session of the start')
            ->expect([$found, in_array(posix_getsid(0), $sessions, true)], Op::Identical, [$expected, false])
            ->assert();
         yield new Assertion(description: 'find(): a process of another start is not one of them, nor is this process')
            ->expect([$Others->find(), new Descendants("{$directory}/none")->find()], Op::Identical, [[$stranger], []])
            ->assert();

         // ? Its directory may be removed first
         $Mark = fopen($Descendants->mark, 'r');
         unlink($Descendants->mark);
         yield new Assertion(description: 'kill(): all of them, with the mark removed, and never this process, which has it open too')
            ->expect([$Descendants->kill(10.0), $Descendants->find(), $Descendants->kill()], Op::Identical, [2, [], 0])
            ->assert();
         fclose($Mark);
         yield new Assertion(description: 'kill(): the process of another start is still there')
            ->expect($Others->find(), Op::Identical, [$stranger])
            ->assert();
         $left = [];

         // @ Two marks where the path of one begins with the other
         $Second = new Descendants("{$directory}/other-2");
         // ! A fork older than the one it finds: it would end the processes beside it
         $PID = pcntl_fork();
         if ($PID === 0) {
            while (is_file("{$directory}/started") === false) {
               usleep(2_000);
               clearstatcache();
            }
            file_put_contents("{$directory}/forked", json_encode([$Second->find(), $Second->end(0.05), $Second->kill()]));
            posix_kill(getmypid(), SIGKILL);
         }
         $Pair = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [$null, $null, $null, 9 => $Second->descriptor], $pipes);
         $left = [proc_get_status($Pair)['pid']];
         yield new Assertion(description: 'find(): one mark is not another whose path begins with it')
            ->expect([$Others->find(), $Second->find()], Op::Identical, [[$stranger], $left])
            ->assert();

         touch("{$directory}/started");
         pcntl_waitpid($PID, $status);
         yield new Assertion(description: 'end() and kill(): nothing in a fork of the process that made the mark, whatever it finds')
            ->expect([file_get_contents("{$directory}/forked"), $Second->find()], Op::Identical, [json_encode([$left, 0, 0]), $left])
            ->assert();
         proc_terminate($Pair, SIGKILL);
         proc_close($Pair);
         $left = [];

         // @ Asked first, and killed only when that was not enough: one that ends by itself, one that
         //   a second request would end at once, one in a group that was asked already and one that is deaf
         $code = <<<'PHP'
            [, $directory, $kind] = $argv;
            pcntl_async_signals(true);
            if ($kind === 'told') {
               posix_setpgid(0, 0);
            }
            pcntl_signal(SIGTERM, $kind === 'deaf' ? SIG_IGN : static function () use ($directory, $kind): never {
               pcntl_signal(SIGTERM, SIG_DFL);
               for ($pass = 0; $pass < 10; $pass++) {
                  usleep(10_000);
               }
               file_put_contents("{$directory}/ended", "{$kind} ", FILE_APPEND);
               exit(0);
            });
            touch("{$directory}/{$kind}.ready");
            for ($pass = 0; $pass < 300; $pass++) {
               usleep(100_000);
            }
            PHP;
         $ask = static function (Descendants $Descendants, array $kinds) use ($code, $directory, $null, &$left): array {
            $Processes = [];
            foreach ($kinds as $kind) {
               $Processes[$kind] = proc_open([PHP_BINARY, '-r', $code, '--', $directory, $kind], [$null, $null, $null, 9 => $Descendants->descriptor], $pipes);
               $left[] = proc_get_status($Processes[$kind])['pid'];
               while (is_file("{$directory}/{$kind}.ready") === false) {
                  usleep(2_000);
                  clearstatcache();
               }
               unlink("{$directory}/{$kind}.ready");
            }

            return $Processes;
         };
         $Asked = new Descendants("{$directory}/asked");
         $Processes = $ask($Asked, ['heeds']);
         $started = microtime(true);
         $told = [$Asked->end(20.0), $Asked->find(), microtime(true) - $started < 10.0, file_get_contents("{$directory}/ended")];
         yield new Assertion(description: 'end(): the one that ends by itself does, asked once, and is not waited for any longer')
            ->expect($told, Op::Identical, [1, [], true, 'heeds '])
            ->assert();

         $Processes = $ask($Asked, ['told', 'deaf']);
         $told = [$Asked->end(0.4, $left[1]), $Asked->find(), file_get_contents("{$directory}/ended")];
         yield new Assertion(description: 'end(): what ignores the request is killed when its time is over, and a group that was asked already is not asked again')
            ->expect($told, Op::Identical, [2, [], 'heeds '])
            ->assert();
         $left = [];
         $Processes = [];

         // @ The time is the one of who is asked: a search that takes longer than all of it asks too
         $Slow = new class ("{$directory}/slow") extends Descendants {
            /** Whether the next search is the slow one */
            public bool $slow = false;

            public function find (): array
            {
               if ($this->slow) {
                  $this->slow = false;
                  usleep(800_000);
               }

               return parent::find();
            }
         };
         $Processes = $ask($Slow, ['heeds']);
         $told = [$Slow->end(0.0), $Slow->kill(10.0) <= 1, $Slow->find()];
         yield new Assertion(description: 'end(): with no time at all, each one is asked and counted before it is killed')
            ->expect($told, Op::Identical, [1, true, []])
            ->assert();
         @unlink("{$directory}/ended");
         $Processes = $ask($Slow, ['heeds']);
         $Slow->slow = true;
         $told = [$Slow->end(0.7), $Slow->find(), @file_get_contents("{$directory}/ended")];
         yield new Assertion(description: 'end(): the time begins when the first ones were asked, however long the search took')
            ->expect($told, Op::Identical, [1, [], 'heeds '])
            ->assert();
         $left = [];
         $Processes = [];

         // @ A mark that this process has open: what it starts inherits it, and the lock tells when none is left
         $Shared = new Descendants("{$directory}/shared");
         $opened = [$Shared->Stream, $Shared->open(), is_resource($Shared->Stream), $Shared->open(), $Shared->find()];
         $Heir = proc_open([PHP_BINARY, '-r', 'posix_setsid(); sleep(60);'], [$null, $null, $null], $pipes);
         $left = [proc_get_status($Heir)['pid']];
         // ! A fork that ends normally closes the same open file, and the lock stays
         $PID = pcntl_fork();
         if ($PID === 0) {
            $Shared->close();
            posix_kill(getmypid(), SIGKILL);
         }
         pcntl_waitpid($PID, $status);
         $found = [$Shared->find()];
         $Shared->close();
         $Shared->close();
         $found[] = $Shared->find();
         $told = [...$opened, $Shared->Stream, ...$found, $Shared->end(10.0), $Shared->find()];
         proc_close($Heir);
         yield new Assertion(description: 'open(), close(): what this process started is found while it has the mark open and after it closed it')
            ->expect($told, Op::Identical, [null, true, true, true, [], null, $left, $left, 1, []])
            ->assert();
         $left = [];

         // ? With the mark gone, or another file in its place, only the search tells
         $told = [];
         foreach (['removed', 'replaced', 'whole'] as $kind) {
            $Shared = new Descendants("{$directory}/shared-{$kind}");
            $Shared->open();
            $Heir = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [$null, $null, $null], $pipes);
            $left = [proc_get_status($Heir)['pid']];
            $Shared->close();
            $kind === 'whole' || unlink($Shared->mark);
            // ! Made before the other one goes away, for it not to get the same inode
            $kind === 'replaced' && touch($Shared->mark);
            $told[$kind] = [$Shared->find() === $left, $Shared->kill(10.0), $Shared->find()];
            proc_close($Heir);
            $left = [];
         }
         yield new Assertion(description: 'find(): a descendant is found when its mark was removed or replaced')
            ->expect($told, Op::Identical, array_fill_keys(['removed', 'replaced', 'whole'], [true, 1, []]))
            ->assert();

         // ? It is the lock that answers when nobody shares it, with no search: one that opened the mark by itself is not seen
         $Shared = new Descendants("{$directory}/unshared");
         $Shared->open();
         $Apart = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [$null, $null, $null, 40 => $Shared->descriptor], $pipes);
         $left = [proc_get_status($Apart)['pid']];
         // ! What was open here went with it too: only the other one stays
         $Shared->close();
         $before = $Shared->find();
         proc_terminate($Apart, SIGKILL);
         proc_close($Apart);
         $Apart = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [$null, $null, $null, 40 => $Shared->descriptor], $pipes);
         $left = [...$left, proc_get_status($Apart)['pid']];
         $after = $Shared->find();
         proc_terminate($Apart, SIGKILL);
         proc_close($Apart);
         yield new Assertion(description: 'find(): the lock answers when nobody shares it, and a search is made while somebody does')
            ->expect([$before, $after], Op::Identical, [[$left[0]], []])
            ->assert();
         $left = [];

         // @ The `/proc` of another PID namespace: its numbers are of other processes here
         $code = 'require $argv[1]; $D = new Bootgly\\ACI\\Process\\Descendants($argv[2]); $M = fopen($argv[2], "r");'
            . ' echo json_encode([(int) readlink("/proc/self") !== getmypid(), $D->find(), $D->kill()]);';
         $Process = @proc_open(
            ['unshare', '-Urpf', '--kill-child', PHP_BINARY, '-r', $code, '--', (string) new ReflectionClass(Descendants::class)->getFileName(), "{$directory}/apart"],
            [$null, ['pipe', 'w'], $null],
            $pipes
         );
         $answer = is_resource($Process) ? stream_get_contents($pipes[1]) : '';
         is_resource($Process) && proc_close($Process);
         // ? No tool for it, or not allowed here
         $Apart = new Assertion(description: 'find(): nothing where `/proc` is the one of another PID namespace');
         if ($answer === '') {
            yield $Apart->skip();
         }
         else {
            yield $Apart->expect($answer, Op::Identical, '[true,[],0]')->assert();
         }

         $refused = '';
         try {
            new Descendants("{$directory}/missing/mark");
         }
         catch (RuntimeException $Exception) {
            $refused = $Exception->getMessage();
         }
         yield new Assertion(description: 'a mark that cannot be created is refused by name')
            ->expect($refused, Op::Identical, "Could not create the mark of a process start: {$directory}/missing/mark")
            ->assert();
      }
      finally {
         foreach ($left as $PID) {
            if ($PID > 1) {
               @posix_kill($PID, SIGKILL);
            }
         }
         if (isset($Stranger) && is_resource($Stranger)) {
            proc_terminate($Stranger, SIGKILL);
            proc_close($Stranger);
         }
         array_map(unlink(...), glob("{$directory}/*") ?: []);
         rmdir($directory);
      }
   })
);
