<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Debugging\Data\Vars;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Events\Capacity;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Io\Poll\Context;


/**
 * `TCP_Server_CLI` automatically selects `Poll` when `Io\Poll` is available
 * (PHP 8.6+) and `Select` elsewhere. Both implement `Capacity`: `Select`
 * keeps `Select::CAPACITY`, and `Poll` exposes the process open-file budget.
 */
return new Test(
   description: 'Poll: TCP_Server_CLI automatically wires Poll on PHP 8.6+ and Select on older runtimes, reporting Capacity',
   test: function () {
      // ! Every static this case writes
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $segments = Display::$segments;
      $debug = Vars::$debug;
      $print = Vars::$print;
      $exit = Vars::$exit;
      Display::show(Display::NONE);

      try {
         $hasPoll = class_exists(Context::class);
         if ($hasPoll === false) {
            yield assert(
               assertion: getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
               description: 'Io\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it'
            );
         }

         new TCP_Server_CLI(Modes::Test);
         $Wired = TCP_Server_CLI::$Event;
         $type = get_debug_type($Wired);

         if ($hasPoll) {
            yield assert(
               assertion: $Wired instanceof Poll,
               description: "The server automatically builds Poll when Io\\Poll is available — observed: {$type}"
            );

            $limits = @posix_getrlimit();
            $soft = is_array($limits) ? ($limits['soft openfiles'] ?? null) : null;
            $capacity = $Wired instanceof Capacity ? $Wired->capacity : null;
            $observed = json_encode([$capacity, $soft]);

            yield assert(
               assertion: is_int($capacity)
                  && $capacity >= 2
                  && (is_int($soft) ? $capacity <= $soft : $capacity === PHP_INT_MAX),
               description: "Wired Poll reports Capacity within contract — observed: {$observed}"
            );
         }
         else {
            $capacity = $Wired instanceof Capacity ? $Wired->capacity : null;

            yield assert(
               assertion: $Wired instanceof Select && $capacity === Select::CAPACITY,
               description: "The server falls back to Select on PHP < 8.6 and reports Select::CAPACITY — observed {$type}, capacity " . var_export($capacity, true)
            );
         }
      }
      finally {
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         Vars::$debug = $debug;
         Vars::$print = $print;
         Vars::$exit = $exit;
         Display::show($segments);
      }
   }
);
