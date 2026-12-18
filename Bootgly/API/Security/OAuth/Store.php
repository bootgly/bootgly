<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth;


use SensitiveParameter;


/**
 * Application-owned OAuth 2.1 token store contract.
 *
 * The OAuth client never persists tokens itself: grants leave through `save()`,
 * are loaded per canonical RFC 8707 protected resource through `load()`, and
 * are evicted on `invalid_grant` through `forget()`. Applications scope their
 * implementation to their own tenant/organization/user encryption boundary.
 */
interface Store
{
   /**
    * Load the stored grant bound to one canonical RFC 8707 resource identifier,
    * or `null` when none is stored.
    */
   public function load (#[SensitiveParameter] string $resource): null|Grant;

   /**
    * Persist a grant keyed by its canonical `$Grant->resource`.
    */
   public function save (Grant $Grant): void;

   /**
    * Evict any stored grant bound to one canonical RFC 8707 resource identifier.
    */
   public function forget (#[SensitiveParameter] string $resource): void;
}
