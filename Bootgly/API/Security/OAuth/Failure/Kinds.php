<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth\Failure;


/**
 * What went wrong in an OAuth 2.1 client operation, in the terms callers branch on.
 *
 * Each case is backed by its lowercase name (`Kinds::Discovery->value` is
 * `'discovery'`), so a kind stored or logged reads back with `Kinds::from()`.
 */
enum Kinds: string
{
   /**
    * Transport, DNS, TLS, redirect, SSRF destination-policy or response-size
    * failure while fetching a remote endpoint.
    */
   case Network = 'network';
   /**
    * RFC 9728 protected-resource metadata or RFC 8414 authorization-server
    * metadata discovery failed — missing document, invalid JSON, `resource` or
    * `issuer` mismatch, missing PKCE `S256` support, or invalid endpoint URIs.
    */
   case Discovery = 'discovery';
   /**
    * RFC 7591 dynamic client registration was unavailable, refused by the
    * authorization server, or returned invalid client credentials.
    */
   case Registration = 'registration';
   /**
    * Authorization request or callback validation failed — CSRF `state`
    * mismatch, RFC 9207 `iss` mismatch or omission, duplicate callback
    * parameters, missing `code`, or an authorization `error` from the server.
    */
   case Authorization = 'authorization';
   /**
    * Token exchange or refresh failed — server error (`invalid_grant`,
    * `invalid_client`, ...), non-`Bearer` `token_type`, missing/invalid token,
    * or missing refresh token.
    */
   case Token = 'token';
   /**
    * RFC 8707 resource-binding mismatch — a grant bound to one resource was
    * requested for another resource.
    */
   case Resource = 'resource';
   /**
    * Step-up authorization on `403 insufficient_scope` failed or could not be
    * constructed from the server's challenge.
    */
   case Scope = 'scope';
   /**
    * Token store contract was absent or failed to load, save or forget a grant.
    */
   case Storage = 'storage';
}
