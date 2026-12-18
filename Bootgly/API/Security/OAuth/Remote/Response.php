<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth\Remote;


use function is_string;
use function preg_match;
use function strcasecmp;
use function trim;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * Immutable HTTP response snapshot returned by an OAuth fetcher (`OAuth\Remote`).
 *
 * Both `$body` and `$headers` are masked under `#[Secret]`: token and
 * registration bodies carry access tokens, refresh tokens and client secrets,
 * and response headers (whether associative or 0-indexed raw header lines) may
 * carry `Set-Cookie`, `Authorization` or redirect `Location` URLs containing
 * authorization codes and `state`.
 */
final class Response
{
   use Redactable;


   // * Config
   /**
    * HTTP status code (`100`–`599`).
    */
   public private(set) int $status;
   /**
    * Raw HTTP response body.
    */
   #[Secret]
   public private(set) string $body;
   /**
    * HTTP response headers (either `['Name' => 'value']` or raw status/header lines).
    * Masked as a whole under `#[Secret]` so raw header lines cannot leak sensitive fields.
    *
    * @var array<int|string,string>
    */
   #[Secret]
   public private(set) array $headers;


   /**
    * Create an OAuth HTTP response snapshot.
    *
    * @param int $status HTTP status code (`100`–`599`).
    * @param string $body Raw response body.
    * @param array<int|string,mixed> $headers Response headers (associative or raw lines).
    *
    * @throws InvalidArgumentException When status or header entries are invalid.
    */
   public function __construct (
      int $status,
      #[SensitiveParameter] string $body,
      #[SensitiveParameter] array $headers = []
   )
   {
      if ($status < 100 || $status > 599) {
         throw new InvalidArgumentException('OAuth response status must be an HTTP status code.');
      }

      $validated = [];
      foreach ($headers as $name => $header) {
         if (is_string($header) === false) {
            throw new InvalidArgumentException('OAuth response headers must be strings.');
         }

         $validated[$name] = $header;
      }

      // * Config
      $this->status = $status;
      $this->body = $body;
      $this->headers = $validated;
   }

   /**
    * Read the first response header matching `$name` (case-insensitively), or `null`.
    */
   public function read (string $name): null|string
   {
      // @@
      foreach ($this->headers as $key => $header) {
         if (is_string($key)) {
            if (strcasecmp(trim($key), $name) === 0) {
               return trim($header);
            }

            continue;
         }

         if (preg_match('/^([^:\s]+)\s*:\s*(.*)$/', $header, $matches) === 1 && strcasecmp($matches[1], $name) === 0) {
            return trim($matches[2]);
         }
      }

      // :
      return null;
   }
}
