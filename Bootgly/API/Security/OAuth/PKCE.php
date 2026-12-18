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


use function base64_encode;
use function hash;
use function hash_equals;
use function preg_match;
use function random_bytes;
use function rtrim;
use function strtr;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * RFC 7636 Proof Key for Code Exchange (PKCE), `S256` ONLY.
 *
 * OAuth 2.1 prohibits the `plain` challenge method: every verifier generated
 * or validated here obeys RFC 7636 §4.1 (43–128 unreserved ASCII characters)
 * and produces an `S256` challenge (`BASE64URL-ENCODE(SHA256(ASCII(verifier)))`).
 * `$verifier` is marked `#[Secret]` and never reaches dumps or traces.
 */
final class PKCE
{
   use Redactable;


   /** The sole PKCE method permitted by OAuth 2.1. */
   public const string METHOD = 'S256';
   /** RFC 7636 §4.1 `code_verifier` grammar: 43–128 unreserved characters. */
   private const string VERIFIER = '/^[A-Za-z0-9\-._~]{43,128}$/D';

   // * Config
   /**
    * CSPRNG `code_verifier` (43–128 unreserved ASCII characters).
    */
   #[Secret]
   public private(set) string $verifier;

   // * Metadata
   /**
    * Derived `S256` `code_challenge` (43 base64url characters).
    */
   public private(set) string $challenge;
   /**
    * Challenge method — always `S256`.
    */
   public private(set) string $method = self::METHOD;


   /**
    * Construct a PKCE `S256` pair from an explicit verifier.
    *
    * @param string $verifier 43–128 unreserved ASCII characters (RFC 7636 §4.1).
    *
    * @throws InvalidArgumentException When `$verifier` violates RFC 7636 §4.1.
    */
   public function __construct (#[SensitiveParameter] string $verifier)
   {
      $challenge = self::derive($verifier);

      // * Config
      $this->verifier = $verifier;

      // * Metadata
      $this->challenge = $challenge;
   }

   /**
    * Generate a fresh CSPRNG PKCE `S256` pair.
    *
    * @param int $bytes Random byte count (32–96 bytes → 43–128 base64url characters).
    *
    * @throws InvalidArgumentException When `$bytes` falls outside 32..96.
    */
   public static function generate (int $bytes = 32): self
   {
      // ? 32 bytes → 43 chars (256 bits entropy); 96 bytes → 128 chars (RFC 7636 §4.1 bounds)
      if ($bytes < 32 || $bytes > 96) {
         throw new InvalidArgumentException('PKCE verifier entropy must be between 32 and 96 random bytes.');
      }

      $verifier = rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');

      // :
      return new self($verifier);
   }

   /**
    * Derive the `S256` `code_challenge` from a valid RFC 7636 `code_verifier`.
    *
    * @throws InvalidArgumentException When `$verifier` violates RFC 7636 §4.1.
    */
   public static function derive (#[SensitiveParameter] string $verifier): string
   {
      // ? RFC 7636 §4.1 length and unreserved charset
      if (preg_match(self::VERIFIER, $verifier) !== 1) {
         throw new InvalidArgumentException('PKCE code_verifier must be 43 to 128 unreserved ASCII characters.');
      }

      // : BASE64URL-ENCODE(SHA256(ASCII(code_verifier)))
      return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
   }

   /**
    * Verify a `code_verifier` against an `S256` `code_challenge` in constant time.
    */
   public static function verify (#[SensitiveParameter] string $verifier, string $challenge): bool
   {
      // ?
      if ($challenge === '') {
         return false;
      }

      try {
         $derived = self::derive($verifier);
      }
      catch (InvalidArgumentException) {
         return false;
      }

      // :
      return hash_equals($derived, $challenge);
   }
}
