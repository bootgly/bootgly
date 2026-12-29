<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests\tests\fixtures;


/**
 * A class only the case of the Native autoload hook loads
 * (`7.2.7-Coverage-Native_autoboot`): loaded before it, that case proves nothing.
 */
final class NativeAutoboot
{
   public static int $value = 0;
}

NativeAutoboot::$value = 2;
