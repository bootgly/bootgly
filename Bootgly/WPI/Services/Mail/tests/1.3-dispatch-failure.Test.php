<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Services\Mail\Tests;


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
   description: 'WPI\\Services\\Mail and Messenger: dispatch() throws RuntimeException on enqueue failure while Queues::push() returns false',
   skip: (function_exists('posix_geteuid') === true && posix_geteuid() === 0) || function_exists('shell_exec') === false,
   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('wpi-mail-dispatch-failure');
      $mailReady = "{$directory}/mail/ready";
      $newslettersReady = "{$directory}/newsletters/ready";

      mkdir($mailReady, 0700, true);
      mkdir($newslettersReady, 0700, true);
      chmod($mailReady, 0500);
      chmod($newslettersReady, 0500);

      try {
         // ! Run in an isolated child process so typed non-nullable Queues::$Messenger,
         //   Mail::$Messenger and Courier::$Mail (which PHP cannot unset) never leak.
         $script = <<<'PHP'
$root = rtrim($argv[1], '/');
$directory = $argv[2];
require "{$root}/autoboot.php";

use Bootgly\ACI\Mail\Message;
use Bootgly\ACI\Queues\Job;
use Bootgly\WPI\Queues;
use Bootgly\WPI\Services\Mail;
use Bootgly\WPI\Services\Mail\Courier;

Queues::boot(['driver' => 'file', 'path' => $directory]);
$Messenger = Mail::boot(['host' => 'smtp.example.com', 'secure' => 'none']);

$Message = new Message();
$Message->from = 'no-reply@bootgly.com';
$Message->to = 'user@example.net';
$Message->subject = 'Queued';
$Message->text = 'Deliver me later.';

// @ 1. Mail::dispatch() throws RuntimeException on read-only mail/ready/
$facadeMessage = '';
try {
   Mail::dispatch($Message);
}
catch (RuntimeException $Exception) {
   $facadeMessage = $Exception->getMessage();
}

// @ 2. Messenger::dispatch() throws RuntimeException on custom read-only queue ready/
$messengerMessage = '';
try {
   $Messenger->dispatch($Message, 'newsletters');
}
catch (RuntimeException $Exception) {
   $messengerMessage = $Exception->getMessage();
}

// @ 3. Underlying Queues::push() still returns false without throwing
$pushed = Queues::push(new Job(Courier::class, $Message->export()), 'mail');

echo json_encode([
   'facadeMessage' => $facadeMessage,
   'messengerMessage' => $messengerMessage,
   'pushed' => $pushed,
]);
PHP;

         $raw = trim((string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
            . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
            . ' ' . escapeshellarg($directory)
            . ' 2>&1'
         ));
         $result = json_decode($raw, true);

         yield new Assertion(
            description: 'Mail::dispatch() and Messenger::dispatch() throw RuntimeException while Queues::push() returns false on read-only ready/',
            fallback: "Child output: {$raw}"
         )
            ->expect([
               'decoded' => is_array($result),
               'facadeMatched' => is_array($result) && preg_match("/^Failed to enqueue mail job .+ onto queue 'mail'\\.$/", (string) ($result['facadeMessage'] ?? '')) === 1,
               'messengerMatched' => is_array($result) && preg_match("/^Failed to enqueue mail job .+ onto queue 'newsletters'\\.$/", (string) ($result['messengerMessage'] ?? '')) === 1,
               'pushed' => is_array($result) ? ($result['pushed'] ?? null) : null,
               'mailEntries' => scandir($mailReady),
               'newsletterEntries' => scandir($newslettersReady),
            ], Op::Identical, [
               'decoded' => true,
               'facadeMatched' => true,
               'messengerMatched' => true,
               'pushed' => false,
               'mailEntries' => ['.', '..'],
               'newsletterEntries' => ['.', '..'],
            ])
            ->assert();
      }
      finally {
         chmod($mailReady, 0700);
         chmod($newslettersReady, 0700);
         remove_recursively($directory);
      }
   }),
);
