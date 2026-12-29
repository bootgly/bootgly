<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cache(Shared): one process at a time holds the lock, across forks, kills and destroy()',
   skip: extension_loaded('shmop') === false
      || extension_loaded('sysvsem') === false
      || function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false,
   test: function () {
      $config = [
         'driver' => 'shared',
         'prefix' => 'l:',
         'segment' => random_int(0x20000000, 0x6fffffff),
         'size' => 65_536,
      ];
      $PIDs = [];
      // ! A process of its own that talks over a socket. It ends after 10 s at
      //   most: a lock never released fails the case instead of stopping the run
      $start = static function (Closure $Work) use (&$PIDs): mixed {
         [$Ours, $Theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
         $PID = pcntl_fork();
         if ($PID === -1) {
            throw new RuntimeException('Failed to fork.');
         }
         if ($PID === 0) {
            fclose($Ours);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm(10);
            try {
               $Work($Theirs);
            }
            catch (Throwable $Throwable) {
               fwrite($Theirs, "{$Throwable->getMessage()}\n");
            }
            finally {
               // ! Never back into the test runner
               posix_kill(posix_getpid(), SIGKILL);
            }
         }
         fclose($Theirs);
         $PIDs[] = $PID;

         return $Ours;
      };
      $lock = static fn (Cache $Cache): mixed => (fn () => $this->lock())->call($Cache->Driver);
      $unlock = static fn (Cache $Cache): mixed => (fn () => sem_release($this->Semaphore))->call($Cache->Driver);
      // : Whether another handle of this process gets the lock right now
      $enter = static function () use ($config): bool {
         $Semaphore = sem_get($config['segment'], 1, 0600, false);
         $entered = sem_acquire($Semaphore, true);
         $entered && sem_release($Semaphore);

         return $entered;
      };
      $Cache = new Cache($config);

      try {
         // # Attached before the fork, as a daemon does: the launcher attaches,
         //   forks the worker and ends
         $Socket = $start(static function (mixed $Socket) use ($config, $lock, $unlock): void {
            $Inherited = new Cache($config);
            $Inherited->store('launcher', 1);
            $launcher = posix_getpid();
            if (pcntl_fork() !== 0) {
               return;
            }

            pcntl_alarm(10);
            while (posix_getppid() === $launcher) {
               usleep(1_000);
            }
            $lock($Inherited);
            fwrite($Socket, "held\n");
            fgets($Socket);
            $unlock($Inherited);
            // ! What the end of a process does with the handle
            unset($Inherited);
            fwrite($Socket, "ended\n");
         });
         $held = fgets($Socket);
         $entered = [$enter(), $enter()];
         fwrite($Socket, "go\n");
         $ended = fgets($Socket);
         yield assert(
            assertion: $held === "held\n" && $entered === [false, false] && $ended === "ended\n"
               && $Cache->fetch('launcher') === 1 && $enter(),
            description: 'A worker whose launcher ended still excludes a newcomer, and ends: '
               . json_encode([$held, $entered, $ended])
         );

         // # One handle in each process, however many caches it makes: PHP never
         //   lowers the count of them, and past 32,767 the next one waits for ever
         $handle = static fn (Cache $Cache): object => (fn (): object => $this->Semaphore)->call($Cache->Driver);
         $Cache->check('any');
         $handles = [];
         for ($index = 0; $index < 100; $index++) {
            $Another = new Cache($config);
            $Another->check('any');
            $handles[spl_object_id($handle($Another))] = true;
         }
         $Socket = $start(static function (mixed $Socket) use ($config, $handle, $Cache): void {
            $Inherited = $handle($Cache);
            $Cache->check('any');
            $Own = new Cache($config);
            $Own->check('any');
            fwrite($Socket, json_encode([
               $handle($Cache) !== $Inherited, $handle($Own) === $handle($Cache)
            ]) . "\n");
         });
         $forked = fgets($Socket);
         yield assert(
            assertion: array_keys($handles) === [spl_object_id($handle($Cache))] && $forked === "[true,true]\n",
            description: "The caches of a process share its semaphore, and a fork takes its own: {$forked}"
         );
         // ! A refused one is not taken again at each attempt
         $Strange = new Cache(['permissions' => 0660] + $config);
         $refused = [];
         for ($index = 0; $index < 3; $index++) {
            try {
               $Strange->check('any');
            }
            catch (RuntimeException $Exception) {
               $refused[] = str_contains($Exception->getMessage(), 'unexpected owner or permissions');
            }
         }
         $kept = (new ReflectionProperty(Shared::class, 'Semaphores'))->getValue();
         yield assert(
            assertion: is_readable('/proc/sysvipc/sem') === false
               || $refused === [true, true, true] && ($kept[$config['segment']] ?? null) === $handle($Cache),
            description: 'A cache of other permissions is refused each time, with the handle there is'
         );
         // ! And a pair that is gone is let go, by whoever finds out
         $Gone = $handle($Cache);
         $Late = new Cache($config);
         $Late->check('any');
         $Another->Driver->destroy();
         $Cache->store('launcher', 1);
         // ! It finds out after the next one was taken
         $Late->check('any');
         $Fresh = new Cache($config);
         yield assert(
            assertion: $handle($Cache) !== $Gone && $Fresh->fetch('launcher') === 1
               && $handle($Fresh) === $handle($Cache) && $handle($Late) === $handle($Cache),
            description: 'After destroy() the process takes the next semaphore, once'
         );

         // ! One that another process removed before anybody here used it again
         $elsewhere = ['segment' => $config['segment'] + 1] + $config;
         $Removed = sem_get($elsewhere['segment'], 1, 0600, false);
         sem_remove($Removed);
         $Handles = new ReflectionProperty(Shared::class, 'Semaphores');
         $Handles->setValue(null, $Handles->getValue() + [$elsewhere['segment'] => $Removed]);
         $Next = new Cache($elsewhere);
         try {
            $counted = $Next->increment('n');
         }
         catch (RuntimeException $Exception) {
            $counted = $Exception->getMessage();
         }
         finally {
            if ($Next->Driver instanceof Shared) {
               $Next->Driver->destroy();
            }
         }
         yield assert(
            assertion: $counted === 1,
            description: 'A semaphore that is not there any more is taken again: ' . json_encode($counted)
         );

         // # Killed with the lock held
         $Socket = $start(static function (mixed $Socket) use ($config, $lock): void {
            $lock(new Cache($config));
            fwrite($Socket, "held\n");
         });
         $held = fgets($Socket);
         stream_get_contents($Socket);
         yield assert(
            assertion: $held === "held\n" && $Cache->increment('after kill') === 1,
            description: 'The kernel gives back the lock of a killed process'
         );

         // # destroy() waits for who is inside
         $Holder = $start(static function (mixed $Socket) use ($config, $lock, $unlock): void {
            $Inside = new Cache($config);
            $lock($Inside);
            fwrite($Socket, "held\n");
            fgets($Socket);
            $unlock($Inside);
            fwrite($Socket, (string) $Inside->increment('next') . "\n");
         });
         $held = fgets($Holder);
         $Destroyer = $start(static function (mixed $Socket) use ($config): void {
            $Removing = new Cache($config);
            // ! destroy() removes an attached segment only
            fwrite($Socket, "ready\n");
            fgets($Socket);
            $Removing->check('any');
            $Removing->Driver->destroy();
            fwrite($Socket, "destroyed\n");
         });
         fgets($Destroyer);
         fwrite($Destroyer, "go\n");
         $Read = [$Destroyer];
         $Write = $Except = null;
         $early = stream_select($Read, $Write, $Except, 0, 200_000);
         fwrite($Holder, "go\n");
         $answers = [fgets($Destroyer), fgets($Holder)];
         yield assert(
            assertion: $held === "held\n" && $early === 0 && $answers === ["destroyed\n", "1\n"],
            description: 'destroy() does not remove a segment somebody is inside of: ' . json_encode([$early, $answers])
         );

         // # destroy() cut between its two removals
         $Other = new Cache($config);
         $Cache->store('k', 'before');
         $Other->fetch('k');
         (fn () => $this->Segment->destroy())->call($Cache->Driver);
         $Fresh = new Cache($config);
         $Fresh->store('k', 'after');
         yield assert(
            assertion: $Other->fetch('k') === 'after' && $Cache->fetch('k') === 'after',
            description: 'The workers attached to the removed segment move to the one that follows'
         );

         // # Workers counting while others destroy
         $Workers = [];
         for ($index = 0; $index < 3; $index++) {
            $Workers[] = $start(static function (mixed $Socket) use ($config): void {
               $Worker = new Cache($config);
               $errors = [];
               for ($count = 0; $count < 3_000; $count++) {
                  try {
                     $Worker->increment('n');
                  }
                  catch (Throwable $Throwable) {
                     $errors[] = $Throwable->getMessage();
                  }
               }
               fwrite($Socket, json_encode($errors) . "\n");
            });
         }
         for ($index = 0; $index < 60; $index++) {
            $Cache->store('z', 1);
            $Cache->Driver->destroy();
            usleep(500);
         }
         $errors = [];
         foreach ($Workers as $Worker) {
            $errors[] = fgets($Worker);
         }
         yield assert(
            assertion: $errors === ["[]\n", "[]\n", "[]\n"],
            description: 'A worker never sees an error of a segment destroyed under it: ' . json_encode($errors)
         );
      }
      finally {
         foreach ($PIDs as $PID) {
            pcntl_waitpid($PID, $status);
         }
         $Cache->check('any');
         if ($Cache->Driver instanceof Shared) {
            $Cache->Driver->destroy();
         }
      }
   }
);
