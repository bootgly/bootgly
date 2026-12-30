<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;


use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Reasons;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Raw\Header;


class Response
{
   use Redactable;


   // * Config
   // ...

   // * Data
   public protected(set) Header $Header;
   public protected(set) Body $Body;

   // | HTTP Response
   public string $protocol;
   public int $code;
   public string $status;
   /**
    * Deterministic policy refusal reason (`code = 0`, never retried).
    * Always `null` on normal responses and transient DNS/TCP/TLS network errors.
    */
   public null|Reasons $refusal = null;
   /**
    * Connected remote peer IP address (canonicalized without port or brackets),
    * populated once a transport connection is established to carry the request
    * (including if the peer closes without sending a response), or `''` when
    * never connected or refused pre-connect.
    */
   public string $address = '';
   /**
    * @var array<string,string|array<int,string>>
    */
   public array $headers {
      get => $this->Header->fields;
   }
   public string $body {
      get => $this->Body->raw;
   }

   // * Metadata
   public bool $closeConnection;
   /**
    * Response trailer fields (HTTP/1.1 chunked trailer section and HTTP/2 trailing HEADERS),
    * lowercased keys, matching `$headers` shape (`string` or `array<int,string>`).
    * Never merged into `$Header` / `$headers`.
    *
    * @var array<string,string|array<int,string>>
    */
   #[Secret(HTTP::SECRET_HEADERS, suffixes: ['-bin'])]
   public private(set) array $trailers;


   public function __construct ()
   {
      $this->Header = new Header;
      $this->Body = new Body;

      // * Config
      // ...

      // * Data
      $this->protocol = 'HTTP/1.1';
      $this->code = 0;
      $this->status = '';
      $this->refusal = null;
      $this->address = '';

      // * Metadata
      $this->closeConnection = false;
      $this->trailers = [];
   }

   /**
    * Attach validated response trailer fields without merging them into `$Header`.
    *
    * @param array<string,string|array<int,string>> $trailers
    *
    * @return void
    */
   public function attach (#[SensitiveParameter] array $trailers): void
   {
      $this->trailers = $trailers;
   }

   /**
    * Reset response state for reuse.
    *
    * @return void
    */
   public function reset (): void
   {
      $this->Header->reset();
      $this->Body->reset();

      $this->protocol = 'HTTP/1.1';
      $this->code = 0;
      $this->status = '';
      $this->refusal = null;
      $this->address = '';
      $this->closeConnection = false;
      $this->trailers = [];
   }

   /**
    * Clone support.
    */
   public function __clone ()
   {
      $this->Header = clone $this->Header;
      $this->Body = clone $this->Body;
   }
}
