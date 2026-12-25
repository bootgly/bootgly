<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Events;
use Bootgly\ADI\Databases\SQL\Operation;
use Bootgly\ADI\Databases\SQL\Transaction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Backend;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * A client leaves during a statement of `transact()`, whose work asks for more
 * in a `finally` and retries what fails.
 *
 * - `loop`: through the transaction it was handed. The loop ends once the
 *   statement in flight does, the worker answers again, and what the work wrote
 *   is rolled back, although its last turn went well.
 * - `around`: a loop around `transact()`, on a pool whose only connection still
 *   ends the first one. Each turn is refused, and leaves nothing behind.
 *
 * Both loops are bounded here: without end is what this is about.
 */
$Probe = new class {
   /** @var array<string,array<string,mixed>> */
   public array $states = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),
   skip: function_exists('pcntl_fork') === false,

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $Backend = null;

      try {
         $Backend = new Backend('pgsql', 0.0);
         $Monitor = Client::open($hostPort);
         // ! The worker may be held when it is asked: what the loop waits for
         //   is answered meanwhile
         $until = static function (string $mark, bool $release) use ($Monitor, $testIndex, $Backend): array {
            $deadline = hrtime(true) + 20_000_000_000;

            do {
               usleep(5_000);
               fwrite($Monitor, Client::request('/abandoned/state', $testIndex));

               do {
                  $release && $Backend->release();
                  $read = [$Monitor];
                  $write = $except = null;
                  $ready = stream_select($read, $write, $except, 0, 20_000);
               }
               while ($ready === 0 && hrtime(true) < $deadline);

               $state = (array) json_decode(Client::send($Monitor, '', 6.0)['body'], true);
            }
            while (($state[$mark] ?? false) !== true && hrtime(true) < $deadline);

            // :
            return $state;
         };

         foreach (['loop', 'around'] as $case) {
            $Socket = Client::open($hostPort);
            fwrite($Socket, Client::request("/abandoned/{$case}/{$Backend->port}", $testIndex));
            $until('ready', release: false);

            // @ Leave
            Client::close($Socket);
            $Probe->states[$case] = $until('over', release: true);
         }

         Client::send($Monitor, Client::request('/abandoned/end', $testIndex), 6.0);
         Client::close($Monitor);
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ': ' . $Throwable->getMessage();
      }
      finally {
         $Backend?->stop();
      }

      return "GET /deferred/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      /** @var stdClass $Log */
      $Log = $GLOBALS['BOOTGLY_E2E_ABANDONED'] ??= new stdClass;
      $forget = static function () use ($Log): void {
         isset($Log->Listener) && Emitter::$Instance->forget(Events::Executed, $Log->Listener);
         unset($Log->Listener);
      };

      yield $Router->route('/abandoned/state', static function (Request $Request, Response $Response) use ($Log) {
         $Pool = $Log->Database->Pool;
         $idle = count($Pool->idle) === 1 && $Pool->busy === [] && $Pool->pending === [];

         return $Response(body: (string) json_encode([
            'ready' => $Log->ready,
            'over' => $Log->left && $idle,
            'ended' => $Log->ended,
            'statements' => $Log->statements,
            'errors' => $Log->errors,
            'grown' => $Log->grown,
         ]));
      }, GET);
      yield $Router->route('/abandoned/end', static function (Request $Request, Response $Response) use ($forget) {
         $forget();

         return $Response(body: 'ended');
      }, GET);
      yield $Router->route('/abandoned/:case/:port', function (Request $Request, Response $Response) use ($Log, $forget) {
         $case = $this->Params->case;
         $forget();
         $Log->ready = $Log->left = $Log->ended = false;
         $Log->statements = $Log->errors = [];
         $Log->grown = 0;
         $Log->Database = new SQL([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => (int) $this->Params->port,
            'timeout' => $case === 'loop' ? 20.0 : 2.0,
            'secure' => ['mode' => 'disable'],
            'pool' => ['min' => 0, 'max' => 1],
         ]);
         $Log->Listener = static function (Emission $Emission) use ($Log): void {
            preg_match('/^(BEGIN|COMMIT|ROLLBACK|INSERT)/', $Emission->payload[0]->SQL, $matches) === 1
               && $Log->statements[] = $matches[1];
         };
         Emitter::$Instance->listen(Events::Executed, $Log->Listener);

         return $Response->defer(static function (Response $Response) use ($Log, $case): void {
            $Database = $Response->mount(new Database($Log->Database), 'Database');
            $limit = hrtime(true) + 6_000_000_000;
            // @@ Until the work passes: what it answers, or that it never did
            $retry = static function (Closure $Work, int $turns) use ($Log, $limit): bool {
               for ($turn = 0; $turn < $turns && hrtime(true) < $limit; $turn++) {
                  try {
                     $Work();

                     return true;
                  }
                  catch (RuntimeException $Exception) {
                     $Log->errors[$Exception->getMessage()] = true;
                  }
               }

               return false;
            };

            try {
               if ($case === 'loop') {
                  $Database->transact(static function (Transaction $Transaction, Database $Database) use ($Log, $retry): void {
                     $ask = static function (string $SQL) use ($Transaction, $Database): Operation {
                        $Operation = $Database->await($Transaction->query($SQL));

                        return $Operation->error === null ? $Operation : throw new RuntimeException($Operation->error);
                     };
                     $ask('INSERT 1');
                     $Log->ended = $retry(static function () use ($Log, $ask): void {
                        try {
                           $Log->ready = true;
                           $ask('SELECT 0 HOLD');
                        }
                        finally {
                           // ! Not the first time: whatever the unwinding of the
                           //   request turned into, the loop is what is asked about
                           if ($Log->left === false) {
                              $Log->left = true;

                              throw new RuntimeException('The cleanup failed.');
                           }

                           $ask('SELECT 1');
                        }
                     }, PHP_INT_MAX);
                  });

                  return;
               }

               $used = 0;
               $retry(static function () use ($Database, $Log, &$used): void {
                  $Database->transact(static function (Transaction $Transaction, Database $Database) use ($Log, &$used): void {
                     try {
                        $Log->ready = true;
                        $Database->fetch('SELECT 0 HOLD');
                     }
                     finally {
                        $Log->left = true;
                        $used = memory_get_usage();

                        throw new RuntimeException('The cleanup failed.');
                     }
                  });
               }, 300);
               $Log->grown = memory_get_usage() - $used;
            }
            catch (Throwable $Throwable) {
               $Log->errors[$Throwable->getMessage()] = true;
            }
         });
      }, GET);
      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode([$Probe->error, $Probe->states]);
      $loop = $Probe->states['loop'] ?? [];
      $around = $Probe->states['around'] ?? [];

      yield new Assertion(
         description: 'A loop inside transact() ends once the statement its client left behind does',
         fallback: "The loop held the worker: {$evidence}"
      )
         ->expect([$Probe->error, $loop['over'] ?? null, $loop['ended'] ?? null])
         ->to->be(['', true, true])
         ->assert();

      yield new Assertion(
         description: 'What it wrote is rolled back, never committed',
         fallback: "Half-done work was committed, or never ended: {$evidence}"
      )
         ->expect([
            $loop['statements'] ?? null,
            isset($loop['errors']['SQL transaction was abandoned: it can only be rolled back.'])
         ])
         ->to->be([['BEGIN', 'INSERT', 'ROLLBACK'], true])
         ->assert();

      yield new Assertion(
         description: 'A loop around transact() leaves nothing behind for each turn refused',
         fallback: "Every turn kept something: {$evidence}"
      )
         ->expect([$around['over'] ?? null, ($around['grown'] ?? PHP_INT_MAX) < 1_000_000])
         ->to->be([true, true])
         ->assert();
   })
);
