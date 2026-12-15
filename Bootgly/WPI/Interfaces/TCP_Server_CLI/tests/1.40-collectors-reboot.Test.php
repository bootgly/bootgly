<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Metrics\Counter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;


/**
 * Two servers booted in sequence in one process, with one registry: the
 * second boot replaces the probes of the first — the loop-lag timer arms on
 * the second (live) loop, the registry keeps one transport and one lag
 * instrument set, its identity and the application's own metrics. A boot on
 * the same loop again keeps a single lag timer there.
 */
return new Test(
   description: 'TCP collectors: a second boot in one process re-arms the probes on its own loop',
   test: function () {
      $OldInstance = Observability::$Instance;
      $collectors = TCP_Server_CLI::$collectors;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      // ! A typed static never set cannot return to unset: it is left off
      $stats = new ReflectionProperty(Connections::class, 'stats')->isInitialized() ? Connections::$stats : false;

      try {
         $Registry = new Observability(collectors: false);
         $App = new Counter(name: 'app_jobs_total');
         $Registry->Metrics->push($App);
         Observability::$Instance = $Registry;
         TCP_Server_CLI::$collectors = true;

         $Observe = new ReflectionMethod(TCP_Server_CLI::class, 'observe');
         // ! A loop's recurring timers live in the timer engine it composes
         $Timers = new ReflectionProperty(Select::class, 'Timers');
         $Repeaters = new ReflectionProperty(Timers::class, 'Repeaters');
         $Make = static fn (string $class): object => new ReflectionClass($class)->newInstanceWithoutConstructor();
         $Count = static function (Observability $Registry, string $name): int {
            $count = 0;
            foreach ($Registry->Metrics->Metrics as $Metric) {
               $count += $Metric->name === $name ? 1 : 0;
            }
            return $count;
         };

         // @ First server, first loop
         $Collection = $Make(Connections::class);
         $First = new Select($Collection);
         TCP_Server_CLI::$Event = $First;
         $Observe->invoke($Make(TCP_Server_CLI::class));
         $armed = count($Repeaters->getValue($Timers->getValue($First)));

         // @ Second server, second loop, same registry
         $Collection = $Make(Connections::class);
         $Second = new Select($Collection);
         TCP_Server_CLI::$Event = $Second;
         $Observe->invoke($Make(TCP_Server_CLI::class));

         yield assert(
            assertion: $armed === 1 && count($Repeaters->getValue($Timers->getValue($Second))) === 1,
            description: 'each boot arms one lag timer on its own loop — the second loop has its timer'
         );
         yield assert(
            assertion: Observability::$Instance === $Registry
               && in_array($App, $Registry->Metrics->Metrics, true),
            description: 'the registry is the same object and keeps the application metric'
         );
         yield assert(
            assertion: $Count($Registry, 'event_loop_lag_seconds') === 1
               && $Count($Registry, 'server_connections_accepted_total') === 1,
            description: 'one lag histogram and one transport set — the first boot\'s probes left the registry'
         );
         $metrics = $Registry->Metrics->read();
         yield assert(
            assertion: ($metrics['server_connections_accepted_total']['series'][0]['labels'] ?? null) === ['transport' => 'tcp'],
            description: 'the transport series is labelled tcp'
         );

         // @ A boot on the second loop again: still one timer there
         $Observe->invoke($Make(TCP_Server_CLI::class));
         yield assert(
            assertion: count($Repeaters->getValue($Timers->getValue($Second))) === 1
               && $Count($Registry, 'event_loop_lag_seconds') === 1,
            description: 'a re-boot on the same loop replaces its lag timer, never adds one'
         );
      }
      finally {
         Observability::$Instance = $OldInstance;
         TCP_Server_CLI::$collectors = $collectors;
         Connections::$stats = $stats;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
      }
   }
);
