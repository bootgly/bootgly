<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth\Tests;


use Bootgly\ACI\Tests\Suite;


return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      '1.1-oauth_challenge_and_endpoints',
      '1.2-oauth_pkce_and_authorization',
      '1.3-oauth_discovery',
      '1.4-oauth_registration_and_tokens',
      '1.5-oauth_resource_isolation_and_stepup',
      '1.6-oauth_redaction_and_layer_pins',
      '1.7-oauth_remote_security',
      '1.8-oauth_e2e_live',
      '1.9-oauth_fetcher_refusal',
   ]
);
