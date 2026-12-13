<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests\Suite;


/**
 * How deep the human list output of a test run goes — rendering only: it never
 * changes what the run executes nor how a failure stops it.
 *
 * A failed case prints in full (its line, its assertions, its message and the
 * debug output it captured) at every level; a suite whose `autoBoot` mutes the
 * display (live-server E2E harnesses) surfaces one `FAIL` line and any captured
 * debug output per failed case after the suite.
 */
enum Outputs: string
{
   /** One line per suite, at its end — a failed suite also gets its header and its failed cases */
   case Suite = 'suite';
   /** The suite header, one line per case and the suite summary — no assertion of a passing case */
   case Case = 'case';
   /** Everything: the suite header, each case and each of its assertions, the suite summary */
   case Assertion = 'assertion';
}
