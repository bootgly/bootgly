<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs;


use function trim;
use ArgumentCountError;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Argument;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * Configuration of an additional listener on a TCP Server.
 *
 * Passed in `TCP_Server_CLI\Configs(Listeners: [new Listener(...)])` so one
 * server master and worker pool accepts connections on several ports — each
 * with its own optional `host` (inheriting the primary `Configs::$host` when
 * omitted) and optional `secure` TLS stream context.
 *
 * Named arguments only: `$Named` is a guard slot no named call ever fills.
 * The `passphrase` of the `secure` context never reaches a debug dump nor a
 * stack trace of its constructor.
 */
class Listener
{
   use Redactable;


   // * Config
   /** Domain name or IP address to bind; `null` inherits the server's primary `host`. */
   public private(set) null|string $host;
   /** Port number to bind (`0`–`65535`). */
   public private(set) int $port;
   /** @var null|array<string,mixed> Secure SSL/TLS Stream Context options. */
   #[Secret(['passphrase'])]
   public private(set) null|array $secure;


   /**
    * @param Argument $Named Guard slot — never pass it; it only rejects positional calls.
    * @param null|string $host Bind address; `null` inherits the server's primary `host`.
    * @param null|int $port Port number to bind (`0`–`65535`).
    * @param null|array<string,mixed> $secure Secure SSL/TLS Stream Context options.
    *
    * @throws ArgumentCountError When `port` is missing.
    * @throws InvalidArgumentException When `port` is outside `0`–`65535` or `host` is blank.
    */
   public function __construct (
      Argument $Named = Argument::Undefined,
      null|string $host = null,
      null|int $port = null,
      #[SensitiveParameter] null|array $secure = null
   )
   {
      // ? Required — the guard slot forces every parameter to be optional
      if ($port === null) {
         $Listener = static::class;

         throw new ArgumentCountError(
            "{$Listener} requires the named argument: port."
         );
      }
      if ($port < 0 || $port > 65_535) {
         throw new InvalidArgumentException(
            "port must be between 0 and 65535, {$port} given."
         );
      }
      if ($host !== null) {
         $host = trim($host);
         if ($host === '') {
            throw new InvalidArgumentException(
               'host must be a non-empty bind address when given.'
            );
         }
      }

      // * Config
      $this->host = $host;
      $this->port = $port;
      $this->secure = $secure;
   }
}
