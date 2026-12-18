<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Process;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Process::demote() is idempotent for the current identity and fails closed on unknown or unauthorized targets',
   skip: function_exists('posix_getuid') === false,
   test: new Assertions(Case: function (): Generator {
      $Process = new Process('DemoteTest', (string) getmypid());

      $currentUser = $Process->User->current;
      $currentGroup = $Process->Group->current;

      // # Idempotent no-op for current identity
      $idempotent = true;
      try {
         $Process->demote($currentUser, $currentGroup);
      }
      catch (Throwable) {
         $idempotent = false;
      }

      // # Unknown user fails closed
      $unknownUser = false;
      try {
         $Process->demote('bootgly_nonexistent_user_9f8e7d6c');
      }
      catch (RuntimeException $Exception) {
         $unknownUser = str_contains($Exception->getMessage(), 'not found');
      }

      // # Unknown group fails closed
      $unknownGroup = false;
      try {
         $Process->demote($currentUser, 'bootgly_nonexistent_group_9f8e7d6c');
      }
      catch (RuntimeException $Exception) {
         $unknownGroup = str_contains($Exception->getMessage(), 'not found');
      }

      // # Non-root switching to a different account fails closed (never silently succeeds)
      $unauthorized = true;
      if (posix_geteuid() !== 0 && posix_getuid() !== 0) {
         $unauthorized = false;
         try {
            $Process->demote('root');
         }
         catch (RuntimeException $Exception) {
            $unauthorized = str_contains($Exception->getMessage(), 'not privileged');
         }
      }

      yield new Assertion(description: 'Process::demote() succeeds idempotently for self and throws RuntimeException on invalid or unauthorized drops')
         ->expect([
            'idempotent' => $idempotent,
            'unknownUser' => $unknownUser,
            'unknownGroup' => $unknownGroup,
            'unauthorized' => $unauthorized,
         ], Op::Identical, [
            'idempotent' => true,
            'unknownUser' => true,
            'unknownGroup' => true,
            'unauthorized' => true,
         ])
         ->assert();
   }),
);
