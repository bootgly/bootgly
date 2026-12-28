<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Tests;


use const OPENSSL_KEYTYPE_EC;
use const OPENSSL_KEYTYPE_RSA;
use function assert;
use function base64_decode;
use function base64_encode;
use function chunk_split;
use function file_put_contents;
use function ini_get;
use function ini_set;
use function is_array;
use function ob_get_clean;
use function ob_start;
use function openssl_csr_get_public_key;
use function openssl_csr_get_subject;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_get_details;
use function openssl_pkey_get_public;
use function openssl_pkey_new;
use function openssl_x509_export;
use function print_r;
use function str_contains;
use function str_repeat;
use function strlen;
use function strtr;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function var_dump;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\CSR;


return new Test(
   description: 'ACME CSR: reuse existing private key (PEM or OpenSSLAsymmetricKey), validate strength, and redact dumps/traces',
   test: function () {
      // @ Existing RSA PEM string — CSR signs with that exact key
      $Existing = openssl_pkey_new([
         'private_key_bits' => 2048,
         'private_key_type' => OPENSSL_KEYTYPE_RSA
      ]);
      $existingPEM = '';
      openssl_pkey_export($Existing, $existingPEM);
      $existingDetails = openssl_pkey_get_details($Existing);
      $existingPublic = is_array($existingDetails) ? ($existingDetails['key'] ?? '') : '';

      $FromPEM = new CSR(['resume.test', 'alt.resume.test'], key: $existingPEM);
      $CSRPublic = openssl_csr_get_public_key($FromPEM->Request);
      $CSRDetails = $CSRPublic !== false ? openssl_pkey_get_details($CSRPublic) : false;
      $CSRPublicPEM = is_array($CSRDetails) ? ($CSRDetails['key'] ?? '') : '';

      // @ DER round-trip matches subject and public key
      $base64 = strtr($FromPEM->DER, '-_', '+/');
      $remainder = strlen($base64) % 4;
      if ($remainder !== 0) {
         $base64 .= str_repeat('=', 4 - $remainder);
      }
      $DER = base64_decode($base64, true);
      $PEMRequest = "-----BEGIN CERTIFICATE REQUEST-----\n"
         . chunk_split(base64_encode((string) $DER), 64)
         . "-----END CERTIFICATE REQUEST-----\n";
      $subject = openssl_csr_get_subject($PEMRequest);

      yield assert(
         assertion: $FromPEM->key === $existingPEM
            && $FromPEM->bits === 2048
            && $CSRPublicPEM !== ''
            && $CSRPublicPEM === $existingPublic
            && ($subject['CN'] ?? null) === 'resume.test',
         description: 'CSR with an existing RSA PEM string reuses that exact key and exports a matching DER request'
      );

      // @ Existing OpenSSLAsymmetricKey handle
      $FromHandle = new CSR(['handle.test'], key: $Existing);
      $HandlePub = openssl_csr_get_public_key($FromHandle->Request);
      $handleDetails = $HandlePub !== false ? openssl_pkey_get_details($HandlePub) : false;

      yield assert(
         assertion: $FromHandle->key !== ''
            && is_array($handleDetails)
            && ($handleDetails['key'] ?? '') === $existingPublic,
         description: 'CSR with an OpenSSLAsymmetricKey handle reuses that key and exports its PEM'
      );

      // @ Existing EC (P-256) key — including explicit bits: 256 (L1-05)
      $ECKey = openssl_pkey_new([
         'private_key_type' => OPENSSL_KEYTYPE_EC,
         'curve_name' => 'prime256v1'
      ]);
      $ecOK = false;
      $ecExplicitBitsOK = false;
      if ($ECKey !== false) {
         $ECDetails = openssl_pkey_get_details($ECKey);
         $ecPub = is_array($ECDetails) ? ($ECDetails['key'] ?? '') : '';
         $FromEC = new CSR(['ec.test'], key: $ECKey);
         $ECPubOut = openssl_csr_get_public_key($FromEC->Request);
         $ecOutDetails = $ECPubOut !== false ? openssl_pkey_get_details($ECPubOut) : false;
         $ecOK = $FromEC->bits === 256
            && is_array($ecOutDetails)
            && ($ecOutDetails['key'] ?? '') === $ecPub;

         $FromECBits = new CSR(['ec.test'], bits: 256, key: $ECKey);
         $ecExplicitBitsOK = $FromECBits->bits === 256 && $FromECBits->DER !== '';
      }

      yield assert(
         assertion: $ecOK && $ecExplicitBitsOK,
         description: 'CSR accepts an existing P-256 EC private key with default or explicit bits: 256'
      );

      // @ Canonical PEM normalization: combined cert+key PEM strips certificate & trailing junk (L1-01)
      $SelfReq = openssl_csr_new(['commonName' => 'combined.test'], $Existing, ['digest_alg' => 'sha256']);
      $SelfCert = $SelfReq !== false ? openssl_csr_sign($SelfReq, null, $Existing, 30, ['digest_alg' => 'sha256']) : false;
      $selfCertPEM = '';
      if ($SelfCert !== false) {
         openssl_x509_export($SelfCert, $selfCertPEM);
      }
      $Combined = new CSR(['combined.test'], key: "{$selfCertPEM}{$existingPEM}\ntrailing-junk\n");

      yield assert(
         assertion: $selfCertPEM !== ''
            && $Combined->key === $existingPEM
            && str_contains($Combined->key, 'BEGIN CERTIFICATE') === false
            && str_contains($Combined->key, 'trailing-junk') === false
            && $Combined->DER !== '',
         description: 'CSR normalizes combined cert+key PEM strings to canonical private-key PEM bytes only'
      );

      // @ Rejections: empty PEM, garbage PEM, file:// URI, NUL-byte PEM, public-key handle, weak 1024-bit RSA, weak 224-bit EC
      $Weak = openssl_pkey_new([
         'private_key_bits' => 1024,
         'private_key_type' => OPENSSL_KEYTYPE_RSA
      ]);
      $weakPEM = '';
      if ($Weak !== false) {
         openssl_pkey_export($Weak, $weakPEM);
      }
      $WeakEC = @openssl_pkey_new([
         'private_key_type' => OPENSSL_KEYTYPE_EC,
         'curve_name' => 'secp224r1'
      ]);
      $PublicOnly = openssl_pkey_get_public($existingPublic);
      $victimFile = (string) tempnam(sys_get_temp_dir(), 'bootgly-csr-uri-');
      file_put_contents($victimFile, $existingPEM);
      $pemLabel = 'PRIVATE KEY';

      try {
         $rejections = [
            'empty key string' => static fn (): CSR => new CSR(['a.test'], key: ''),
            'garbage PEM' => static fn (): CSR => new CSR(['a.test'], key: 'not-a-private-key'),
            'file:// URI' => static fn (): CSR => new CSR(['a.test'], key: "file://{$victimFile}"),
            'padded uppercase FILE:// URI' => static fn (): CSR => new CSR(['a.test'], key: "  FILE://{$victimFile}"),
            'NUL-byte PEM string' => static fn (): CSR => new CSR(['a.test'], key: "-----BEGIN {$pemLabel}-----\0corrupt"),
            'weak RSA PEM' => static fn (): CSR => new CSR(['a.test'], key: $weakPEM),
            'weak RSA handle' => static fn (): CSR => new CSR(['a.test'], key: $Weak !== false ? $Weak : ''),
            'public-key handle' => static fn (): CSR => new CSR(['a.test'], key: $PublicOnly !== false ? $PublicOnly : ''),
         ];
         if ($WeakEC !== false) {
            $rejections['weak EC key (secp224r1)'] = static fn (): CSR => new CSR(['a.test'], key: $WeakEC);
         }
         foreach ($rejections as $label => $Build) {
            $threw = false;
            try {
               $Build();
            }
            catch (RuntimeException) {
               $threw = true;
            }
            yield assert(
               assertion: $threw,
               description: "CSR rejects invalid existing key: {$label}"
            );
         }
      }
      finally {
         @unlink($victimFile);
      }

      // @ Dump redaction when initialized with an existing key
      $Dumper = new Dumper('plain');
      $Dumper->depth = 16;
      $Dumper->strings = 1_000_000;
      $Prebuilt = new CSR(['redacted.test'], key: $existingPEM);
      ob_start();
      var_dump($Prebuilt);
      $varDump = (string) ob_get_clean();
      $printR = print_r($Prebuilt, true);
      $dumped = $Dumper->dump($Prebuilt);
      $needle = substr($existingPEM, 40, 32);

      yield assert(
         assertion: $needle !== ''
            && str_contains($varDump, $needle) === false
            && str_contains($printR, $needle) === false
            && str_contains($dumped, $needle) === false
            && str_contains($varDump, Secret::MASK)
            && str_contains($printR, Secret::MASK)
            && str_contains($dumped, Secret::MASK),
         description: 'CSR initialized with an existing key masks it across every debug dump channel'
      );

      // @ Trace redaction: CSR::__construct() marks $key #[SensitiveParameter]
      $Parameter = new ReflectionParameter([CSR::class, '__construct'], 'key');
      $hasAttr = $Parameter->getAttributes(SensitiveParameter::class) !== [];

      $ignore = ini_get('zend.exception_ignore_args');
      $length = ini_get('zend.exception_string_param_max_len');
      ini_set('zend.exception_ignore_args', '0');
      ini_set('zend.exception_string_param_max_len', '1000000');
      $traceClean = false;
      try {
         $secretMarker = 'SYNTH-CSR-KEY-PARAM-4.3';
         try {
            new CSR(['a.test'], key: $secretMarker);
         }
         catch (Throwable $Thrown) {
            $Frame0 = $Thrown->getTrace()[0] ?? [];
            $isSensitive = ($Frame0['args'][2] ?? null) instanceof SensitiveParameterValue;
            $traceText = $Thrown->getTraceAsString() . print_r($Thrown->getTrace(), true);
            $traceClean = $isSensitive && str_contains($traceText, $secretMarker) === false;
         }
      }
      finally {
         ini_set('zend.exception_ignore_args', (string) $ignore);
         ini_set('zend.exception_string_param_max_len', (string) $length);
      }

      yield assert(
         assertion: $hasAttr && $traceClean,
         description: 'CSR::__construct() $key carries #[SensitiveParameter] and stays out of exception traces'
      );
   }
);
