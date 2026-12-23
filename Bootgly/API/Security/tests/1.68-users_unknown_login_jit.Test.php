<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


// ! A child PHP with OPcache's tracing JIT on
$PHP = [
   PHP_BINARY,
   '-d', 'opcache.enable_cli=1',
   '-d', 'opcache.jit=tracing',
   '-d', 'opcache.jit_buffer_size=64M',
   '-d', 'opcache.file_update_protection=0',
   '-d', 'zend.assertions=-1',
   '-r',
];
/**
 * Run one script in such a child.
 *
 * @param list<string> $arguments
 *
 * @return array{exit: int, output: string}
 */
$Run = static function (string $script, array $arguments = []) use ($PHP): array {
   $Pipes = [];
   $Process = proc_open(
      [...$PHP, $script, ...$arguments],
      [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
      $Pipes
   );
   if (is_resource($Process) === false) {
      return ['exit' => -1, 'output' => ''];
   }
   $output = (string) stream_get_contents($Pipes[1]);
   fclose($Pipes[1]);

   return ['exit' => proc_close($Process), 'output' => $output];
};
$jit = $Run('echo json_encode(function_exists("opcache_get_status") && (opcache_get_status(false)["jit"]["on"] ?? false));');


/**
 * `Users` under OPcache's tracing JIT: one process refuses 500 logins of
 * e-mails that have no account, refuses 500 password checks of accounts that
 * do not exist and confirms 500 addresses, and lives. Each in a child of its
 * own: what one compiles must not hide the other.
 *
 * Such a login, and such a check, cost one verify against the decoy, a
 * property hook; a confirmation stamps the time, another one. Passed straight
 * to the call, the read killed the process on PHP 8.5 after about a hundred of
 * them (php/php-src#26048): a stranger could take a server down. The store
 * reads each into a local first.
 *
 * The policy of the child counts the verifies and does no Argon2 work. The
 * child reports its JIT, so the case cannot pass without one; it is skipped
 * where OPcache cannot turn it on.
 */
return new Test(
   description: 'Security: logins, checks and confirmations of unknown accounts, 500 each, under the tracing JIT without a crash',
   skip: $jit['output'] !== 'true' || defined('PASSWORD_ARGON2ID') === false || extension_loaded('sqlite3') === false,
   test: new Assertions(Case: function () use ($Run): Generator {
      $Observed = [];
      foreach (['verify', 'check', 'confirm'] as $method) {
         $Observed[$method] = $Run(
            <<<'PHP'
            require "{$argv[1]}/autoboot.php";
            final class Policy extends Bootgly\API\Security\Password {
               public int $verifies = 0;
               public function verify (string $password, string $hash): bool {
                  $this->verifies += (int) str_starts_with($hash, '$argon2id$');
                  return false;
               }
            }
            $Database = new Bootgly\ADI\Databases\SQL(['driver' => 'sqlite', 'database' => ':memory:']);
            $Database->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, password TEXT NOT NULL, email_verified_at INTEGER)');
            $Policy = new Policy;
            $Users = new Bootgly\API\Security\Users($Database, $Policy);
            $refused = 0;
            for ($call = 1; $call <= 500; $call++) {
               $refused += (int) match ($argv[2]) {
                  'verify' => $Users->verify("stranger-{$call}@example.test", 'guess') === null,
                  'check' => $Users->check((string) $call, 'guess') === false,
                  'confirm' => $Users->confirm((string) $call) === false,
               };
            }
            echo json_encode(['jit' => opcache_get_status(false)['jit']['on'], 'refused' => $refused, 'verifies' => $Policy->verifies]);
            PHP,
            [BOOTGLY_ROOT_BASE, $method]
         );
      }

      yield new Assertion(description: 'Every call is refused — a login and a check at the cost of one verify — and each process ends by itself')
         ->expect($Observed, Op::Identical, [
            'verify' => ['exit' => 0, 'output' => '{"jit":true,"refused":500,"verifies":500}'],
            'check' => ['exit' => 0, 'output' => '{"jit":true,"refused":500,"verifies":500}'],
            'confirm' => ['exit' => 0, 'output' => '{"jit":true,"refused":500,"verifies":0}'],
         ])
         ->assert();
   })
);
