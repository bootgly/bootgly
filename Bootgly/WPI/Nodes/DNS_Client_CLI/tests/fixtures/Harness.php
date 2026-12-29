<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\DNS_Client_CLI\tests\fixtures;


use function assert;
use function file_put_contents;
use function is_dir;
use function microtime;
use function rmdir;
use function scandir;
use function unlink;
use Closure;
use Fiber;
use ReflectionMethod;

use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\DNS_Client_CLI\Configs;
use Bootgly\WPI\Nodes\DNS_Client_CLI\Query;
use Bootgly\WPI\Nodes\DNS_Client_CLI\State;


/**
 * Shared setup of the resolver specs: a fake nameserver, a temporary
 * directory for the files a case writes, Configs that never read the
 * machine's files, and a worker-like event loop installed where the resolver
 * looks for it.
 */
final class Harness
{
   // * Config
   public private(set) Nameserver $Nameserver;
   public private(set) string $directory;

   // * Data
   // ...

   // * Metadata
   /** The server's reactor before the first `loop()` (null: none was installed). */
   private static null|(Events & Loops & Scheduler) $Original = null;
   private static bool $saved = false;


   private function __construct (Nameserver $Nameserver, string $directory)
   {
      // * Config
      $this->Nameserver = $Nameserver;
      $this->directory = $directory;
   }

   /**
    * Start a fake nameserver, beside a fresh temporary directory.
    */
   public static function start (string $label): self
   {
      $directory = Temporaries::reserve($label);
      $Nameserver = Nameserver::start();

      return new self($Nameserver, $directory);
   }

   /**
    * Configs pointing at the fake: no system file, no environment, a fixed host name, and a probe
    * that sees an IPv4 source only. `$values` override any named argument.
    *
    * @param array<string,mixed> $values
    */
   public function configure (array $values = []): Configs
   {
      $defaults = [
         'nameservers' => ['127.0.0.1'],
         'port' => $this->Nameserver->port,
         'search' => [],
         'timeout' => 1,
         'attempts' => 1,
         'resolv' => null,
         'hosts' => null,
         'nsswitch' => null,
         'environment' => [],
         'hostname' => 'box.example',
         'Probe' => static fn (int $family): null|string => $family === 4 ? '192.0.2.50' : null,
      ];

      return new Configs(...($values + $defaults));
   }

   /**
    * Write a file in the temporary directory; returns its path.
    */
   public function write (string $name, string $contents): string
   {
      $path = "{$this->directory}/{$name}";
      file_put_contents($path, $contents);

      return $path;
   }

   /**
    * A fresh worker-like event loop, installed as the server's reactor.
    *
    * @param class-string<Select|Poll> $Loop The loop to build: `Select` (the default) or `Poll`
    *    (PHP 8.6+, built on the test client's connections and adopted by it).
    */
   public static function loop (string $Loop = Select::class): Select|Poll
   {
      // ! Remember what the process had installed, once
      if (self::$saved === false) {
         self::$saved = true;
         self::$Original = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      }

      $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
      $Event = $Client->Event;
      // ? The client builds its own `Select`: any other loop is built on its connections and adopted
      if ($Loop !== Select::class) {
         $Connections = $Client->Connections;
         $Event = new $Loop($Connections);
         $Client->react($Event);
      }
      TCP_Server_CLI::$Event = $Event;

      return $Event;
   }

   /**
    * Run tasks as Fibers on a fresh loop until they all end or `$budget` seconds pass. A destroyed
    * loop cannot run again, so each call installs its own.
    *
    * @param list<Closure(): void> $Tasks
    * @param null|Closure(Select|Poll): void $Setup Called with the loop before the tasks start.
    * @param class-string<Select|Poll> $Loop The loop to run on: `Select` (the default) or `Poll` (PHP 8.6+).
    *
    * @return list<Fiber<mixed,mixed,mixed,mixed>> The Fibers (a still-running one was cut by the budget).
    */
   public static function run (
      array $Tasks,
      float $budget = 5.0,
      null|Closure $Setup = null,
      string $Loop = Select::class
   ): array
   {
      $Event = self::loop($Loop);
      if ($Setup !== null) {
         $Setup($Event);
      }

      $Fibers = [];
      foreach ($Tasks as $Task) {
         $Fiber = new Fiber($Task);
         $Fibers[] = $Fiber;
         $value = $Fiber->start();
         if ($Fiber->isTerminated() === false) {
            $Event->schedule($Fiber, $value);
         }
      }

      // ! Stop when every Fiber ended, or at the budget (a lost wake never hangs the suite)
      $deadline = microtime(true) + $budget;
      $Event->repeat(0.005, static function () use ($Event, $Fibers, $deadline): void {
         $running = 0;
         foreach ($Fibers as $Fiber) {
            if ($Fiber->isTerminated() === false) {
               $running++;
            }
         }
         if ($running === 0 || microtime(true) >= $deadline) {
            $Event->destroy();
         }
      });
      $Event->loop();

      return $Fibers;
   }

   /**
    * Put back the reactor the process had before the first `loop()`. A typed static cannot be
    * unset: when there was none, the last test loop stays installed (destroyed, never run).
    */
   public static function restore (): void
   {
      if (self::$Original !== null) {
         TCP_Server_CLI::$Event = self::$Original;
      }
   }

   /**
    * The shared state a node's configuration uses in this process (created on first use).
    */
   public static function state (DNS_Client_CLI $DNS): State
   {
      $State = new ReflectionMethod($DNS, 'load')->invoke($DNS, Query::clock());
      assert($State instanceof State);

      return $State;
   }

   /**
    * Stop the fake and remove the temporary directory.
    */
   public function stop (): void
   {
      $this->Nameserver->stop();
      self::wipe($this->directory);
      self::restore();
   }

   /**
    * Remove a tree.
    */
   private static function wipe (string $path): void
   {
      if (is_dir($path) === false) {
         @unlink($path);

         return;
      }
      foreach (scandir($path) ?: [] as $entry) {
         if ($entry !== '.' && $entry !== '..') {
            self::wipe("{$path}/{$entry}");
         }
      }
      @rmdir($path);
   }
}
