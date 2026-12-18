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


use function explode;
use function is_array;
use function is_string;
use function ord;
use function preg_match;
use function str_contains;
use function strlen;
use function strtolower;
use function substr;


/**
 * Parsed HTTP `WWW-Authenticate: Bearer ...` challenge (RFC 9110 §11.6.1,
 * RFC 6750 §3, RFC 9728 §5.1).
 *
 * Extracts `resource_metadata`, `scope`, `error`, `error_description` and
 * `realm` from single- or multi-challenge `WWW-Authenticate` header values.
 * Malformed syntax, control characters, unclosed quotes, invalid scope tokens
 * and duplicate parameters within a Bearer challenge are refused (`null`).
 */
final class Challenge
{
   /** RFC 9110 §5.6.2 HTTP token characters. */
   private const string TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';
   /** RFC 6749 §3.3 `scope-token` grammar (printable ASCII except space, `"` and `\`). */
   private const string SCOPE = '/^[\x21\x23-\x5B\x5D-\x7E]+$/D';

   // * Data
   /**
    * RFC 9728 `resource_metadata` URL from the challenge, or `null` when absent.
    */
   public private(set) null|string $metadata;
   /**
    * Required scopes parsed from the `scope` parameter, deduplicated in order.
    *
    * @var list<string>
    */
   public private(set) array $scopes;
   /**
    * OAuth Bearer `error` code (e.g. `invalid_token`, `insufficient_scope`), or `null`.
    */
   public private(set) null|string $error;
   /**
    * Human-readable `error_description`, or `null`.
    */
   public private(set) null|string $description;
   /**
    * Optional `realm` parameter, or `null`.
    */
   public private(set) null|string $realm;
   /**
    * All parsed Bearer auth-parameters keyed by lowercase parameter name.
    *
    * @var array<string,string>
    */
   public private(set) array $parameters;

   // * Metadata
   /**
    * Whether the challenge requests step-up scopes (`error="insufficient_scope"`).
    */
   public bool $insufficient {
      get => $this->error === 'insufficient_scope';
   }


   /**
    * Create a parsed Bearer challenge snapshot.
    *
    * @param array<string,string> $parameters
    * @param list<string> $scopes
    */
   private function __construct (
      null|string $metadata,
      array $scopes,
      null|string $error,
      null|string $description,
      null|string $realm,
      array $parameters
   )
   {
      // * Data
      $this->metadata = $metadata;
      $this->scopes = $scopes;
      $this->error = $error;
      $this->description = $description;
      $this->realm = $realm;
      $this->parameters = $parameters;
   }

   /**
    * Parse the `Bearer` challenge from one or more `WWW-Authenticate` header values.
    *
    * Returns `null` when no `Bearer` challenge is present or when the header
    * syntax, quoting, control characters, parameter uniqueness or scope syntax
    * is invalid.
    *
    * @param string|array<int,mixed> $header Raw `WWW-Authenticate` header value(s).
    */
   public static function parse (string|array $header): null|self
   {
      // ! Normalize to a list of header lines
      $lines = is_array($header) ? $header : [$header];
      $Bearer = null;

      // @@
      foreach ($lines as $line) {
         if (is_string($line) === false) {
            return null;
         }
         // ? Refuse C0 controls (except HTAB) and DEL anywhere in the header value
         if (self::clean($line) === false) {
            return null;
         }

         $Found = self::scan($line);
         if ($Found === false) {
            return null;
         }
         if ($Found !== null) {
            if ($Bearer !== null) {
               return null;
            }
            $Bearer = $Found;
         }
      }

      // :
      return $Bearer;
   }

   /**
    * Scan one `WWW-Authenticate` header value for a `Bearer` challenge.
    *
    * Returns `self` when a valid `Bearer` challenge was found, `null` when the
    * header is syntactically valid but contains no `Bearer` challenge, and
    * `false` when the header is malformed.
    */
   private static function scan (string $header): null|false|self
   {
      // !
      $length = strlen($header);
      $offset = 0;
      $Bearer = null;

      // @@ Walk comma-separated challenges (RFC 9110 §11.6.1)
      while (true) {
         $offset = self::skip($header, $offset, $length);
         if ($offset >= $length) {
            break;
         }
         // ? Empty list element between commas
         if ($header[$offset] === ',') {
            $offset++;

            continue;
         }

         // ! Auth scheme token
         $scheme = self::read($header, $offset, $length);
         if ($scheme === null) {
            return false;
         }
         $isBearer = strtolower($scheme) === 'bearer';
         $parameters = [];

         // ? End of header or bare scheme followed by comma (e.g. `Bearer` or `Bearer, Basic ...`)
         $after = self::skip($header, $offset, $length);
         if ($after >= $length) {
            if ($isBearer) {
               if ($Bearer !== null) {
                  return false;
               }
               $Bearer = self::build($parameters);
               if ($Bearer === null) {
                  return false;
               }
            }

            break;
         }
         if ($header[$after] === ',') {
            if ($isBearer) {
               if ($Bearer !== null) {
                  return false;
               }
               $Bearer = self::build($parameters);
               if ($Bearer === null) {
                  return false;
               }
            }
            $offset = $after + 1;

            continue;
         }

         // ? RFC 9110 §11.6.1 requires at least 1 SP after auth-scheme before params/token68
         if ($header[$offset] !== ' ') {
            return false;
         }
         $offset = self::skip($header, $offset, $length);
         if ($offset >= $length) {
            if ($isBearer) {
               if ($Bearer !== null) {
                  return false;
               }
               $Bearer = self::build($parameters);
               if ($Bearer === null) {
                  return false;
               }
            }

            break;
         }

         // @@ Parse auth-params (or token68 for non-Bearer schemes) until next challenge
         $first = true;
         while ($offset < $length) {
            $mark = $offset;
            // ? RFC 9110 §11.6.1: a non-Bearer challenge may carry a bare token68
            //   (including trailing `=` / `==` padding) instead of auth-params
            if ($isBearer === false && $first) {
               $token68End = self::consume($header, $mark, $length);
               if ($token68End !== null) {
                  $afterToken68 = self::skip($header, $token68End, $length);
                  if ($afterToken68 >= $length || $header[$afterToken68] === ',') {
                     $offset = $afterToken68;
                     if ($offset < $length) {
                        $offset++;
                     }

                     break;
                  }
               }
            }

            $key = self::read($header, $offset, $length);
            if ($key === null) {
               return false;
            }

            $afterKey = self::skip($header, $offset, $length);
            // ? Not followed by `=` — start of the next challenge (after at least one param)
            if ($afterKey >= $length || $header[$afterKey] !== '=') {
               if ($first === false) {
                  $offset = $mark;

                  break;
               }

               return false;
            }

            // @ Parse `=` BWS (token / quoted-string)
            $offset = self::skip($header, $afterKey + 1, $length);
            if ($offset >= $length) {
               return false;
            }
            if ($header[$offset] === '"') {
               $value = self::unquote($header, $offset, $length);
            }
            else {
               $value = self::read($header, $offset, $length);
            }
            if ($value === null) {
               return false;
            }

            $name = strtolower($key);
            // ? RFC 6750 §3: duplicate parameters inside a Bearer challenge are invalid
            if ($isBearer && isset($parameters[$name])) {
               return false;
            }
            $parameters[$name] = $value;
            $first = false;

            // @ Expect end-of-header or comma separator
            $offset = self::skip($header, $offset, $length);
            if ($offset >= $length) {
               break;
            }
            if ($header[$offset] !== ',') {
               return false;
            }
            $offset++;
            // ! Skip OWS and empty comma slots after `,`
            while ($offset < $length) {
               $offset = self::skip($header, $offset, $length);
               if ($offset < $length && $header[$offset] === ',') {
                  $offset++;

                  continue;
               }

               break;
            }
            if ($offset >= $length) {
               break;
            }

            // ? Peek ahead: if the next token is NOT followed by `=`, it starts a new challenge
            $peek = $offset;
            $nextToken = self::read($header, $peek, $length);
            if ($nextToken === null) {
               return false;
            }
            $afterNext = self::skip($header, $peek, $length);
            if ($afterNext >= $length || $header[$afterNext] !== '=') {
               break;
            }
         }

         if ($isBearer) {
            if ($Bearer !== null) {
               return false;
            }
            $Bearer = self::build($parameters);
            if ($Bearer === null) {
               return false;
            }
         }
      }

      // :
      return $Bearer;
   }

   /**
    * Build a validated `Challenge` from parsed Bearer auth-parameters.
    *
    * @param array<string,string> $parameters
    */
   private static function build (array $parameters): null|self
   {
      // ! Parse and validate `scope` (RFC 6749 §3.3) when present
      $scopes = [];
      if (isset($parameters['scope'])) {
         $raw = $parameters['scope'];
         if ($raw === '') {
            return null;
         }
         $seen = [];
         foreach (explode(' ', $raw) as $token) {
            if ($token === '' || preg_match(self::SCOPE, $token) !== 1) {
               return null;
            }
            if (isset($seen[$token]) === false) {
               $seen[$token] = true;
               $scopes[] = $token;
            }
         }
      }

      // ! Validate `error` token if present (RFC 6750 §3: NQSCHAR / visible ASCII)
      $error = $parameters['error'] ?? null;
      if ($error !== null && ($error === '' || preg_match(self::SCOPE, $error) !== 1)) {
         return null;
      }

      // ! Validate `resource_metadata` is non-empty if present
      $metadata = $parameters['resource_metadata'] ?? null;
      if ($metadata !== null && $metadata === '') {
         return null;
      }

      // :
      return new self(
         metadata: $metadata,
         scopes: $scopes,
         error: $error,
         description: $parameters['error_description'] ?? null,
         realm: $parameters['realm'] ?? null,
         parameters: $parameters
      );
   }

   /**
    * Read an RFC 9110 HTTP token starting at `$offset`.
    */
   private static function read (string $input, int &$offset, int $length): null|string
   {
      // !
      $start = $offset;
      while ($offset < $length) {
         $char = $input[$offset];
         if (
            ($char >= 'A' && $char <= 'Z')
            || ($char >= 'a' && $char <= 'z')
            || ($char >= '0' && $char <= '9')
            || str_contains("!#$%&'*+-.^_`|~", $char)
         ) {
            $offset++;

            continue;
         }

         break;
      }
      // ?
      if ($offset === $start) {
         return null;
      }

      $value = substr($input, $start, $offset - $start);
      // ?:
      return preg_match(self::TOKEN, $value) === 1 ? $value : null;
   }

   /**
    * Read an RFC 9110 §11.2 `token68` (for skipping non-Bearer challenges).
    */
   private static function consume (string $input, int $offset, int $length): null|int
   {
      // !
      $start = $offset;
      while ($offset < $length) {
         $char = $input[$offset];
         if (
            ($char >= 'A' && $char <= 'Z')
            || ($char >= 'a' && $char <= 'z')
            || ($char >= '0' && $char <= '9')
            || str_contains('-._~+/', $char)
         ) {
            $offset++;

            continue;
         }

         break;
      }
      // ? At least one non-`=` character required
      if ($offset === $start) {
         return null;
      }
      // @@ Optional trailing `=` padding
      while ($offset < $length && $input[$offset] === '=') {
         $offset++;
      }

      // :
      return $offset;
   }

   /**
    * Read an RFC 9110 §5.6.4 `quoted-string` starting at the opening `"`.
    */
   private static function unquote (string $input, int &$offset, int $length): null|string
   {
      // ?
      if ($offset >= $length || $input[$offset] !== '"') {
         return null;
      }
      $offset++;

      // !
      $value = '';
      // @@
      while ($offset < $length) {
         $char = $input[$offset];
         if ($char === '"') {
            $offset++;

            return $value;
         }
         if ($char === '\\') {
            $offset++;
            if ($offset >= $length) {
               return null;
            }
            $escaped = $input[$offset];
            $code = ord($escaped);
            // ? RFC 9110 §5.6.4 quoted-pair: HTAB / SP / VCHAR / obs-text
            if ($code !== 0x09 && ($code < 0x20 || $code === 0x7F)) {
               return null;
            }
            $value .= $escaped;
            $offset++;

            continue;
         }

         $code = ord($char);
         // ? qdtext excludes C0 (except HTAB) and DEL
         if ($code !== 0x09 && ($code < 0x20 || $code === 0x7F)) {
            return null;
         }
         $value .= $char;
         $offset++;
      }

      // : Unterminated quoted-string
      return null;
   }

   /**
    * Advance `$offset` past OWS (`SP` / `HTAB`).
    */
   private static function skip (string $input, int $offset, int $length): int
   {
      while ($offset < $length && ($input[$offset] === ' ' || $input[$offset] === "\t")) {
         $offset++;
      }

      return $offset;
   }

   /**
    * Verify the header string carries no C0 control characters (except HTAB) or DEL.
    */
   private static function clean (string $input): bool
   {
      return preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $input) !== 1;
   }
}
