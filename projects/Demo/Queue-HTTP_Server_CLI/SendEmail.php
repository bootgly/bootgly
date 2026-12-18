<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Demo\Queue_HTTP_Server_CLI;


use const FILE_APPEND;
use function date;
use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use RuntimeException;

use Bootgly\ABI\Context;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;


/**
 * Demo job handler — runs in the `bootgly queue run` worker, not in the HTTP request.
 *
 * A real application does not need this stub: the framework ships
 * `Bootgly\WPI\Services\Mail\Courier`, the handler behind
 * `WPI\Services\Mail::dispatch($Message)`
 * that delivers a queued `Mail\Message` over SMTP. To keep the demo
 * self-contained (no SMTP server required) this handler just appends a line to
 * `projects/Demo/Queue-HTTP_Server_CLI/storage/queue-demo.log` so you can watch
 * jobs being processed.
 */
final class SendEmail implements Handler
{
   /**
    * Process one queued email job.
    *
    * @param Job $Job The job to handle.
    */
   public function handle (Job $Job): void
   {
      $to = $Job->payload['to'] ?? '(unknown)';
      $subject = $Job->payload['subject'] ?? 'Hello from Bootgly';

      $line = date('Y-m-d H:i:s') . "  sent '{$subject}' to {$to}  [job {$Job->id}]" . "\n";

      // ! Resolve the active project's isolated storage path
      $log = Context::locate('queue-demo.log');
      if ($log === '' || Context::prepare($log) === false) {
         throw new RuntimeException('Queue demo log storage path could not be prepared.');
      }
      $directory = dirname($log);
      if (is_dir($directory) === false) {
         mkdir($directory, 0755, true);
      }

      // @
      file_put_contents($log, $line, FILE_APPEND);
   }
}
