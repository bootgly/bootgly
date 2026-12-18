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


use Bootgly\API\Security\OAuth\Metadata\Resource;
use Bootgly\API\Security\OAuth\Metadata\Server;


/**
 * Paired OAuth 2.1 discovery result: the RFC 9728 Protected Resource Metadata
 * (`$Resource`) and the selected RFC 8414 Authorization Server Metadata
 * (`$Server`).
 */
final class Metadata
{
   // * Config
   /**
    * Verified RFC 9728 Protected Resource Metadata.
    */
   public private(set) Resource $Resource;
   /**
    * Verified RFC 8414 Authorization Server Metadata (with mandatory PKCE `S256`).
    */
   public private(set) Server $Server;


   /**
    * Pair a verified protected resource metadata document with its verified
    * authorization server metadata document.
    */
   public function __construct (Resource $Resource, Server $Server)
   {
      // * Config
      $this->Resource = $Resource;
      $this->Server = $Server;
   }
}
