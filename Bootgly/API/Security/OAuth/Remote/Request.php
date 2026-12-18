<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth\Remote;


use function in_array;
use function is_string;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function strtoupper;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Data\URI;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * Immutable HTTP request snapshot passed to an OAuth fetcher (`OAuth\Remote`).
 *
 * `$URI` has any userinfo redacted in debug dumps; `Authorization`,
 * `Proxy-Authorization` and `Cookie` headers and request `$body` (which may
 * carry `client_secret`, `code`, `code_verifier` or `refresh_token`) are
 * masked under `#[Secret]`.
 */
final class Request
{
   use Redactable;


   /** Supported HTTP methods for OAuth 2.1 client requests. */
   public const array METHODS = ['GET', 'POST'];
   /** Sensitive header names that suppress redirect following and are masked in dumps. */
   public const array SENSITIVE_HEADERS = [
      'authorization',
      'proxy-authorization',
      'cookie',
   ];
   /** RFC 9110 §5.6.2 HTTP field-name token grammar. */
   private const string HEADER_NAME = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';
   /** Prohibited control characters in HTTP header values (CR, LF, NUL, C0/DEL). */
   private const string HEADER_CONTROL = '/[\x00-\x08\x0A-\x1F\x7F]/';
   /** Strict non-IPv6 hostname / IPv4 literal grammar (no percent-encoding or sub-delims). */
   private const string HOSTNAME = '/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*\.?$/D';

   // * Config
   /**
    * HTTP method (`GET` or `POST`).
    */
   public private(set) string $method;
   /**
    * Target absolute HTTP(S) URL (without userinfo or fragment).
    */
   #[Secret(URI: true)]
   public private(set) string $URI;
   /**
    * HTTP request headers (`field-name => field-value`).
    *
    * @var array<string,string>
    */
   #[Secret(self::SENSITIVE_HEADERS)]
   public private(set) array $headers;
   /**
    * Request body for `POST` requests, or `null` for `GET`.
    */
   #[Secret]
   public private(set) null|string $body;
   /**
    * Whether the transport may follow redirects (`false` always on `POST`,
    * body-carrying requests, or whenever a sensitive credential header is present).
    */
   public private(set) bool $follow;


   /**
    * Create an OAuth HTTP request snapshot.
    *
    * @param string $method HTTP method (`GET` or `POST`).
    * @param string $URI Target absolute URL.
    * @param array<int|string,mixed> $headers Outbound HTTP headers.
    * @param null|string $body Optional request body (`POST`).
    * @param bool $follow Whether redirects may be followed (forced `false` for
    *        `POST`, requests with a body, or requests carrying `Authorization`,
    *        `Proxy-Authorization` or `Cookie`).
    *
    * @throws InvalidArgumentException When method, URI or headers are invalid.
    */
   public function __construct (
      string $method,
      #[SensitiveParameter] string $URI,
      #[SensitiveParameter] array $headers = [],
      #[SensitiveParameter] null|string $body = null,
      bool $follow = false
   )
   {
      $upper = strtoupper($method);
      if (in_array($upper, self::METHODS, true) === false) {
         throw new InvalidArgumentException("Unsupported OAuth HTTP method: {$method}.");
      }
      if ($URI === '' || str_contains($URI, '#')) {
         throw new InvalidArgumentException('OAuth HTTP request URI must be an absolute HTTP(S) URI without fragment.');
      }
      $Parsed = URI::parse($URI);
      if (
         $Parsed === null
         || ($Parsed->scheme !== 'https' && $Parsed->scheme !== 'http')
         || $Parsed->userinfo !== null
         || (str_starts_with($Parsed->host, '[') === false && preg_match(self::HOSTNAME, $Parsed->host) !== 1)
      ) {
         throw new InvalidArgumentException('OAuth HTTP request URI must be an absolute HTTP(S) URI with a valid host and no userinfo.');
      }

      $validated = [];
      $hasCredentials = false;
      foreach ($headers as $name => $value) {
         if (is_string($name) === false || preg_match(self::HEADER_NAME, $name) !== 1) {
            throw new InvalidArgumentException('OAuth HTTP request header names must be valid RFC 9110 tokens.');
         }
         if (strcasecmp($name, 'Transfer-Encoding') === 0 || strcasecmp($name, 'Content-Length') === 0) {
            throw new InvalidArgumentException("OAuth HTTP request must not specify {$name}.");
         }
         if (is_string($value) === false || preg_match(self::HEADER_CONTROL, $value) === 1) {
            throw new InvalidArgumentException('OAuth HTTP request header values must be strings without control characters.');
         }
         foreach (self::SENSITIVE_HEADERS as $sensitive) {
            if (strcasecmp($name, $sensitive) === 0) {
               $hasCredentials = true;
               break;
            }
         }

         $validated[$name] = $value;
      }

      // * Config
      $this->method = $upper;
      $this->URI = $URI;
      $this->headers = $validated;
      $this->body = $body;
      $this->follow = $follow && $upper === 'GET' && $body === null && $hasCredentials === false;
   }
}
