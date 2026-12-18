<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth\Stores;


use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\Security\OAuth\Endpoint;
use Bootgly\API\Security\OAuth\Grant;
use Bootgly\API\Security\OAuth\Store;


/**
 * Process-local in-memory reference `OAuth\Store` implementation.
 *
 * Intended for tests and ephemeral CLI commands — never writes tokens to disk.
 * Stored grants are keyed by canonical RFC 8707 resource identifier and masked
 * under `#[Secret]` in debug dumps.
 */
final class Memory implements Store
{
   use Redactable;


   // * Config
   /**
    * Allow `http://` resource identifiers when canonicalizing keys (local tests only).
    */
   public private(set) bool $insecure;

   // * Data
   /**
    * Stored grants keyed by canonical RFC 8707 resource identifier.
    *
    * @var array<string,Grant>
    */
   #[Secret]
   private array $Grants = [];


   /**
    * Create an in-memory OAuth token store.
    *
    * @param bool $insecure Allow `http://` resource identifiers (default `false`).
    */
   public function __construct (bool $insecure = false)
   {
      // * Config
      $this->insecure = $insecure;
   }

   /**
    * Load the stored grant bound to `$resource`, or `null` when absent.
    */
   public function load (#[SensitiveParameter] string $resource): null|Grant
   {
      $key = Endpoint::normalize($resource, $this->insecure);

      // :
      return $this->Grants[$key] ?? null;
   }

   /**
    * Save a grant keyed by its canonical RFC 8707 resource identifier.
    */
   public function save (Grant $Grant): void
   {
      $key = Endpoint::normalize($Grant->resource, $this->insecure);

      $this->Grants[$key] = $Grant;
   }

   /**
    * Forget any grant stored for `$resource`.
    */
   public function forget (#[SensitiveParameter] string $resource): void
   {
      $key = Endpoint::normalize($resource, $this->insecure);

      unset($this->Grants[$key]);
   }

   /**
    * Remove every stored grant from memory.
    */
   public function clear (): void
   {
      $this->Grants = [];
   }
}
