<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client;


use const OPENSSL_KEYTYPE_EC;
use const OPENSSL_KEYTYPE_RSA;
use function base64_decode;
use function file_put_contents;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function openssl_csr_export;
use function openssl_csr_new;
use function openssl_pkey_export;
use function openssl_pkey_get_details;
use function openssl_pkey_get_private;
use function openssl_pkey_new;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use OpenSSLAsymmetricKey;
use OpenSSLCertificateSigningRequest;
use RuntimeException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\Security\JWT\Segments;


/**
 * Certificate Signing Request with SAN — the ACME order finalize payload.
 *
 * A fresh RSA key pair is generated per request by default (the certificate
 * key is never the account key), or an existing private key (PEM string or
 * `OpenSSLAsymmetricKey`) may be supplied when resuming a pending order. The
 * SAN extension is injected through a temporary openssl.cnf (the only way
 * PHP's openssl binding accepts extensions).
 */
class CSR
{
   use Redactable;


   // * Config
   /**
    * SAN domain set; `domains[0]` is the Common Name.
    * @var array<int,string>
    */
   public private(set) array $domains;
   /**
    * Key size in bits.
    */
   public private(set) int $bits;

   // * Metadata
   /**
    * Whether an existing private key was supplied at construction.
    */
   private bool $provided = false;
   /**
    * The certificate private key PEM (fresh per CSR unless supplied) — masked
    * in a debug dump, which never runs this hook.
    */
   #[Secret]
   public private(set) string $key {
      get {
         if (isSet($this->key) === false) {
            $this->build();
         }

         return $this->key;
      }
   }
   /**
    * The OpenSSL CSR handle.
    */
   public private(set) OpenSSLCertificateSigningRequest $Request {
      get {
         if (isSet($this->Request) === false) {
            $this->build();
         }

         return $this->Request;
      }
   }
   /**
    * base64url-encoded DER — the RFC 8555 §7.4 `csr` finalize field.
    */
   public private(set) string $DER {
      get {
         if (isSet($this->DER) === false) {
            $this->DER = $this->export();
         }

         return $this->DER;
      }
   }


   /**
    * @param array<int,string> $domains
    */
   public function __construct (
      array $domains,
      int $bits = 2048,
      #[SensitiveParameter] null|string|OpenSSLAsymmetricKey $key = null
   )
   {
      if ($domains === []) {
         throw new RuntimeException('ACME CSR requires at least one domain.');
      }
      if ($key === null && $bits < 2048) {
         throw new RuntimeException('ACME CSR RSA keys must be at least 2048 bits.');
      }
      // ? This public helper validates independently of the AutoTLS facade —
      //   the domains are interpolated into an OpenSSL configuration
      //   (the exact facade grammar: total length, label sizes and edges)
      foreach ($domains as $domain) {
         if (
            preg_match(
               '/^(?=.{1,253}$)([a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?$/i',
               $domain
            ) !== 1
         ) {
            throw new RuntimeException(
               "ACME CSR domain `{$domain}` is not a valid hostname."
            );
         }
      }

      // ? Optional existing private key — validate upfront and seat in the
      //   existing `#[Secret]` backing property so dumps mask it immediately
      $providedPEM = null;
      $providedBits = $bits;
      if ($key !== null) {
         if ($key instanceof OpenSSLAsymmetricKey) {
            $Loaded = $key;
         }
         else {
            // ? Never pass `file://` URIs, NUL bytes or non-PEM strings into
            //   `openssl_pkey_get_private()` — OpenSSL interprets `file://` as
            //   a local filesystem read and throws ValueError on NUL bytes.
            if (
               $key === ''
               || str_contains($key, "\0")
               || str_starts_with(strtolower(ltrim($key)), 'file://')
               || preg_match('/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----/', $key) !== 1
            ) {
               throw new RuntimeException('ACME CSR private key could not be loaded.');
            }
            $Loaded = @openssl_pkey_get_private($key);
            if ($Loaded === false) {
               throw new RuntimeException('ACME CSR private key could not be loaded.');
            }
         }

         $exported = '';
         if (@openssl_pkey_export($Loaded, $exported) === false || is_string($exported) === false || $exported === '') {
            throw new RuntimeException('ACME CSR private key could not be exported.');
         }
         $providedPEM = $exported;

         $details = openssl_pkey_get_details($Loaded);
         $keyType = is_array($details) ? ($details['type'] ?? null) : null;
         $keyBits = is_array($details) && is_int($details['bits'] ?? null) ? $details['bits'] : 0;
         if ($keyType === OPENSSL_KEYTYPE_RSA) {
            if ($keyBits < 2048) {
               throw new RuntimeException('ACME CSR RSA keys must be at least 2048 bits.');
            }
            $providedBits = $keyBits;
         }
         else if ($keyType === OPENSSL_KEYTYPE_EC) {
            if ($keyBits < 256) {
               throw new RuntimeException('ACME CSR EC keys must be at least 256 bits.');
            }
            $providedBits = $keyBits;
         }
         else {
            throw new RuntimeException('ACME CSR private key must be RSA or EC.');
         }
      }

      // * Config
      $this->domains = $domains;
      $this->bits = $providedBits;

      // * Metadata
      if ($providedPEM !== null) {
         $this->provided = true;
         $this->key = $providedPEM;
      }
   }

   /**
    * Generate the key pair (when none was supplied) and build the SAN request.
    */
   private function build (): void
   {
      if ($this->provided) {
         // ! Reuse the existing validated certificate private key
         $Generated = @openssl_pkey_get_private($this->key);
         if ($Generated === false) {
            throw new RuntimeException('ACME CSR private key could not be loaded.');
         }
         $PEM = $this->key;
      }
      else {
         // ! Fresh certificate key pair
         $Generated = openssl_pkey_new([
            'private_key_bits' => $this->bits,
            'private_key_type' => OPENSSL_KEYTYPE_RSA
         ]);
         $PEM = '';
         if ($Generated === false || openssl_pkey_export($Generated, $PEM) === false) {
            throw new RuntimeException('ACME certificate key generation failed.');
         }
      }

      // ! Temporary openssl.cnf carrying the SAN extension
      $names = [];
      foreach ($this->domains as $domain) {
         $names[] = "DNS:{$domain}";
      }
      $SAN = implode(',', $names);

      $configuration = tempnam(sys_get_temp_dir(), 'bootgly-acme-csr-');
      if ($configuration === false) {
         throw new RuntimeException('ACME CSR temporary configuration could not be created.');
      }

      try {
         $written = file_put_contents(
            $configuration,
            <<<INI
            [req]
            distinguished_name = req_distinguished_name
            req_extensions = v3_req
            [req_distinguished_name]
            [v3_req]
            subjectAltName = {$SAN}
            INI
         );
         if ($written === false) {
            throw new RuntimeException('ACME CSR temporary configuration could not be written.');
         }

         // ! CN only when it fits OpenSSL's 64-byte limit — SAN carries the
         //   identity; a longer primary name must not fail the request
         $subject = strlen($this->domains[0]) <= 64
            ? ['commonName' => $this->domains[0]]
            : [];

         $Request = openssl_csr_new(
            $subject,
            $Generated,
            [
               'digest_alg' => 'sha256',
               'config' => $configuration,
               'req_extensions' => 'v3_req'
            ]
         );
         if ($Request instanceof OpenSSLCertificateSigningRequest === false) {
            throw new RuntimeException('ACME CSR generation failed.');
         }

         // * Metadata
         $this->key = $PEM;
         $this->Request = $Request;
      }
      finally {
         unlink($configuration);
      }
   }

   /**
    * Export the request as base64url DER.
    */
   private function export (): string
   {
      $exported = '';
      if (openssl_csr_export($this->Request, $exported) === false || is_string($exported) === false) {
         throw new RuntimeException('ACME CSR export failed.');
      }

      // @ PEM armor → raw DER
      $base64 = preg_replace('/-----[^-]+-----|\s/', '', $exported);
      $DER = $base64 !== null ? base64_decode($base64, true) : false;
      if ($DER === false) {
         throw new RuntimeException('ACME CSR DER decoding failed.');
      }

      // :
      return new Segments()->pack($DER);
   }
}
