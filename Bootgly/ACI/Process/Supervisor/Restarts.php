<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Process\Supervisor;


/**
 * Restart policy for supervised worker slots.
 */
enum Restarts
{
   /**
    * Always refork an exited worker while supervision is active (applies
    * crash-loop backoff if a worker exits cleanly faster than `$stability`).
    */
   case Always;
   /**
    * Refork workers that crash (non-zero exit or signal) or recycle cleanly
    * (`Supervisor::RECYCLE`); treat exit code `0` as completed and stop reforking
    * that slot.
    */
   case Failure;
   /**
    * Never refork exited workers; exit supervision once every slot finishes.
    */
   case Never;
}
