<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;


/**
 * Failure causes surfaced by a streamed request body reader (`Failure`).
 */
enum Causes: string
{
   case Budget = 'budget';
   case Closed = 'closed';
   case Disconnected = 'disconnected';
   case IdleTimeout = 'idle_timeout';
   case LengthMismatch = 'length_mismatch';
   case Reset = 'reset';
   case TooLarge = 'too_large';
   case WallTimeout = 'wall_timeout';
}
