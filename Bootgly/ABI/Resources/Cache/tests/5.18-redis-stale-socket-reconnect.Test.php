<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Cache;


use const DIRECTORY_SEPARATOR;
use const OPENSSL_KEYTYPE_RSA;
use const PHP_BINARY;
use function assert;
use function bin2hex;
use function escapeshellarg;
use function extension_loaded;
use function file_put_contents;
use function function_exists;
use function is_array;
use function json_decode;
use function json_encode;
use function mkdir;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export_to_file;
use function openssl_pkey_new;
use function openssl_x509_export_to_file;
use function random_bytes;
use function rmdir;
use function shell_exec;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function unlink;

use Bootgly\ACI\Tests\Suite\Test;


$PHP = PHP_BINARY;
$probe = @shell_exec(
   'PHP_INI_SCAN_DIR= ' . escapeshellarg($PHP)
      . ' -r ' . escapeshellarg(
         'echo extension_loaded("redis") ? "1" : "0",'
            . ' function_exists("pcntl_fork") ? "1" : "0";'
      ) . ' 2>/dev/null'
);
$native = trim((string) $probe) === '01';

return new Test(
   description: 'Cache(Redis): native lane reconnects transparently after an idle server disconnect with zero double-increment',
   skip: DIRECTORY_SEPARATOR === '\\'
      || function_exists('shell_exec') === false
      || $native === false,
   test: function () use ($PHP) {
      $dir = sys_get_temp_dir() . '/bootgly-redis-stale-' . bin2hex(random_bytes(4));
      $cnf = "{$dir}/openssl.cnf";
      $certificate = "{$dir}/cert.pem";
      $key = "{$dir}/key.pem";
      $hasTls = extension_loaded('openssl');

      try {
         $caArg = '';
         if ($hasTls) {
            @mkdir($dir, 0700);
            @file_put_contents(
               $cnf,
               "[req]\ndistinguished_name = dn\nx509_extensions = v3\n[dn]\n"
                  . "[v3]\nsubjectAltName = IP:127.0.0.1\n"
            );
            $options = ['config' => $cnf, 'x509_extensions' => 'v3', 'digest_alg' => 'sha256'];
            $Key = @openssl_pkey_new([
               'private_key_bits' => 2048,
               'private_key_type' => OPENSSL_KEYTYPE_RSA,
               'config' => $cnf,
            ]);
            $Request = $Key === false
               ? false
               : @openssl_csr_new(['commonName' => '127.0.0.1'], $Key, $options);
            $Certificate = $Request === false
               ? false
               : @openssl_csr_sign($Request, null, $Key, 2, $options);
            $minted = $Certificate !== false
               && @openssl_x509_export_to_file($Certificate, $certificate) === true
               && @openssl_pkey_export_to_file($Key, $key, null, ['config' => $cnf]) === true;
            yield assert(
               assertion: $minted === true,
               description: 'ext-openssl is loaded and must mint a test certificate cleanly'
            );
            if ($minted === false) {
               return;
            }
            $caArg = ' -d ' . escapeshellarg("openssl.cafile={$certificate}");
         }

         $script = __DIR__ . '/redis-stale.php';
         $output = @shell_exec(
            'unset BOOTGLY_STORAGE_DIR; PHP_INI_SCAN_DIR= ' . escapeshellarg($PHP)
               . $caArg
               . ' -r ' . escapeshellarg('require $_SERVER["argv"][1] ?? "";')
               . ' ' . escapeshellarg($script)
               . ' ' . escapeshellarg($hasTls ? $certificate : '')
               . ' ' . escapeshellarg($hasTls ? $key : '') . ' 2>/dev/null'
         );
         $observed = json_decode(trim((string) $output), true);

         yield assert(
            assertion: is_array($observed) && isset($observed['tcp'], $observed['persistent'], $observed['shared_persistent']),
            description: 'The stale-socket probe produced readable JSON: ' . substr((string) $output, 0, 400)
         );

         if (is_array($observed) === false) {
            return;
         }

         foreach (['tcp', 'persistent', 'shared_persistent', ...($hasTls ? ['tls'] : [])] as $lane) {
            $Lane = is_array($observed[$lane] ?? null) ? $observed[$lane] : [];
            yield assert(
               assertion: ($Lane['values'] ?? null) === [1, 2, 3, 4]
                  && ($Lane['errors'] ?? null) === []
                  && ($Lane['connections'] ?? null) === 2,
               description: "Native Redis ({$lane}) reconnects transparently on idle drop without double-increment or spurious reconnects: "
                  . json_encode($Lane)
            );
         }
      }
      finally {
         @unlink($cnf);
         @unlink($certificate);
         @unlink($key);
         @rmdir($dir);
      }
   }
);
