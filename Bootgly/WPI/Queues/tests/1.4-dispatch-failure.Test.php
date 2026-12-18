<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Queues\Tests;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use function chmod;
use function escapeshellarg;
use function function_exists;
use function is_array;
use function json_decode;
use function mkdir;
use function posix_geteuid;
use function preg_match;
use function scandir;
use function shell_exec;
use function trim;
use Generator;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'WPI\\Queues\\Messenger and facade: dispatch() throws RuntimeException on enqueue failure while push() returns false',
   skip: (function_exists('posix_geteuid') === true && posix_geteuid() === 0) || function_exists('shell_exec') === false,
   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('wpi-queue-dispatch-failure');
      $ready = "{$directory}/mail/ready";

      mkdir($ready, 0700, true);
      chmod($ready, 0500);

      try {
         // ! Run in an isolated child process so typed non-nullable Queues::$Messenger
         //   (which PHP cannot unset once initialized) never leaks into this runner process.
         $script = <<<'PHP'
$root = rtrim($argv[1], '/');
$directory = $argv[2];
require "{$root}/autoboot.php";
require_once "{$root}/Bootgly/ACI/Queues/tests/Recorder.php";

use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\tests\Recorder;
use Bootgly\WPI\Queues;

$Messenger = Queues::boot(['driver' => 'file', 'path' => $directory]);

// @ 1. Messenger::dispatch() throws RuntimeException on read-only ready/
$messengerMessage = '';
try {
   $Messenger->dispatch(Recorder::class, ['n' => 1], 'mail');
}
catch (RuntimeException $Exception) {
   $messengerMessage = $Exception->getMessage();
}

// @ 2. Queues::dispatch() throws RuntimeException on read-only ready/
$facadeMessage = '';
try {
   Queues::dispatch(Recorder::class, ['n' => 2], 'mail');
}
catch (RuntimeException $Exception) {
   $facadeMessage = $Exception->getMessage();
}

// @ 3. Messenger::push() and Queues::push() still return false without throwing
$messengerPushed = $Messenger->push(new Job(Recorder::class, ['n' => 3]), 'mail');
$facadePushed = Queues::push(new Job(Recorder::class, ['n' => 4]), 'mail');

echo json_encode([
   'messengerMessage' => $messengerMessage,
   'facadeMessage' => $facadeMessage,
   'messengerPushed' => $messengerPushed,
   'facadePushed' => $facadePushed,
]);
PHP;

         $raw = trim((string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
            . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
            . ' ' . escapeshellarg($directory)
            . ' 2>&1'
         ));
         $result = json_decode($raw, true);
         $entries = scandir($ready);

         yield new Assertion(
            description: 'dispatch() throws RuntimeException with job id and queue name while push() returns false on read-only ready/',
            fallback: "Child output: {$raw}"
         )
            ->expect([
               'decoded' => is_array($result),
               'messengerMatched' => is_array($result) && preg_match("/^Failed to enqueue job .+ onto queue 'mail'\\.$/", (string) ($result['messengerMessage'] ?? '')) === 1,
               'facadeMatched' => is_array($result) && preg_match("/^Failed to enqueue job .+ onto queue 'mail'\\.$/", (string) ($result['facadeMessage'] ?? '')) === 1,
               'messengerPushed' => is_array($result) ? ($result['messengerPushed'] ?? null) : null,
               'facadePushed' => is_array($result) ? ($result['facadePushed'] ?? null) : null,
               'readyEntries' => $entries,
            ], Op::Identical, [
               'decoded' => true,
               'messengerMatched' => true,
               'facadeMatched' => true,
               'messengerPushed' => false,
               'facadePushed' => false,
               'readyEntries' => ['.', '..'],
            ])
            ->assert();
      }
      finally {
         chmod($ready, 0700);
         remove_recursively($directory);
      }
   }),
);
