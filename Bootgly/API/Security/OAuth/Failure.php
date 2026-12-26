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


use function strlen;
use function substr;
use RuntimeException;
use Throwable;

use Bootgly\ABI\Code\__String\Controls;
use Bootgly\ABI\Data\URI;
use Bootgly\API\Security\OAuth\Failure\Kinds;


/**
 * Typed failure of an OAuth 2.1 client operation. Branch on `$kind`.
 *
 * Every message, OAuth `error` code and `error_description` is sanitized with
 * `URI::redact()` and `Controls::escape()` and bounded in length so untrusted
 * server payloads never leak credentials or inject terminal control sequences.
 */
final class Failure extends RuntimeException
{
   /** Maximum byte length preserved for untrusted `error` / `error_description` fields. */
   private const int LIMIT = 512;

   // * Config
   /**
    * Category of OAuth failure (`Network`, `Discovery`, `Registration`,
    * `Authorization`, `Token`, `Resource`, `Scope`, `Storage`).
    */
   public private(set) Kinds $kind;
   /**
    * HTTP status code of the failing response, or `0` when none arrived.
    */
   public private(set) int $status;
   /**
    * OAuth `error` code returned by the server (e.g. `invalid_grant`), or `null`.
    */
   public private(set) null|string $error;
   /**
    * OAuth `error_description` returned by the server (sanitized), or `null`.
    */
   public private(set) null|string $description;
   /**
    * Whether this failure represents a security or policy refusal (e.g. SSRF,
    * disallowed destination or port) that must abort discovery immediately
    * without falling through to remaining candidates.
    */
   public private(set) bool $refusal;


   /**
    * Create a typed OAuth failure.
    *
    * @param Kinds $kind Failure category.
    * @param string $message Diagnostic summary (redacted and control-escaped).
    * @param int $status HTTP status code (`0` when none).
    * @param null|string $error OAuth error code, if reported by the server.
    * @param null|string $description OAuth error description, if reported by the server.
    * @param null|Throwable $Previous Underlying cause, if any.
    * @param bool $refusal Whether this failure is a policy refusal that aborts discovery immediately.
    */
   public function __construct (
      Kinds $kind,
      string $message,
      int $status = 0,
      null|string $error = null,
      null|string $description = null,
      null|Throwable $Previous = null,
      bool $refusal = false
   )
   {
      $safeMessage = self::sanitize($message, 1024);
      $safeError = $error === null ? null : self::sanitize($error, self::LIMIT);
      $safeDescription = $description === null ? null : self::sanitize($description, self::LIMIT);

      parent::__construct($safeMessage, 0, $Previous);

      // * Config
      $this->kind = $kind;
      $this->status = $status;
      $this->error = $safeError;
      $this->description = $safeDescription;
      $this->refusal = $refusal;
   }

   /**
    * Redact URL userinfo, escape control sequences and bound untrusted text.
    */
   private static function sanitize (string $text, int $limit): string
   {
      // @
      $sanitized = Controls::escape(URI::redact($text));
      if (strlen($sanitized) > $limit) {
         $sanitized = substr($sanitized, 0, $limit);
      }

      // :
      return $sanitized;
   }
}
