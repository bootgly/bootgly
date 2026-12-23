<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


// ! A child PHP with OPcache's tracing JIT on (this suite runs with it off)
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
 * The File driver under OPcache's tracing JIT: one process enqueues 500 jobs
 * and lives.
 *
 * `enqueue()` stamps a job with the driver's clock, a property hook. Passed
 * straight to `Job->postpone()`, its read killed the process on PHP 8.5 after
 * about a hundred jobs (php/php-src#26048), so the driver reads it into a
 * local first.
 *
 * The child reports its JIT, so the case cannot pass without one; it is
 * skipped where OPcache cannot turn it on.
 */
return new Test(
   description: 'Queues(File): one process enqueues 500 jobs under the tracing JIT without a crash',
   skip: $jit['output'] !== 'true',
   test: new Assertions(Case: function () use ($Run): Generator {
      $storage = Temporaries::reserve('queue-file-enqueue-jit');

      try {
         $Observed = $Run(
            <<<'PHP'
            define('BOOTGLY_STORAGE_BASE', $argv[2]);
            define('BOOTGLY_STORAGE_DIR', "{$argv[2]}/");
            require "{$argv[1]}/autoboot.php";
            $Queue = (new Bootgly\ACI\Queues(['driver' => 'file', 'path' => "{$argv[2]}/queues"]))->fetch('default');
            $enqueued = 0;
            for ($job = 0; $job < 500; $job++) {
               $enqueued += (int) $Queue->enqueue(new Bootgly\ACI\Queues\Job('Probe', ['job' => $job]));
            }
            echo json_encode(['jit' => opcache_get_status(false)['jit']['on'], 'enqueued' => $enqueued, 'stored' => $Queue->count()]);
            PHP,
            [BOOTGLY_ROOT_BASE, $storage]
         );
      }
      finally {
         remove_recursively($storage);
      }

      yield new Assertion(description: 'Every job is stored and the process ends by itself')
         ->expect($Observed, Op::Identical, ['exit' => 0, 'output' => '{"jit":true,"enqueued":500,"stored":500}'])
         ->assert();
   })
);
