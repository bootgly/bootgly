<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Endpoints\Servers\Ownership;


use WeakMap;

use Bootgly\WPI\Endpoints\Servers\Disconnecting;


/**
 * Per-scope teardown state stored in `Ownership::$Scopes`.
 *
 * Replaces the nested array + `SplObjectStorage` entry so `attach()` and
 * `detach()` mutate in place without WeakMap write-backs or object-storage
 * hashing, while keeping `Connection` and `Stream` free of public properties.
 *
 * @internal
 */
final class Scope
{
   // * Data
   public bool $closed = false;
   /** @var array<int,Disconnecting> */
   public array $Owners = [];
   /** @var null|WeakMap<Disconnecting,true> */
   public null|WeakMap $Notified = null;
}
