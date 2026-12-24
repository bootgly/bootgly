<?php
/*
 * A self-signed certificate for a TLS origin on `127.0.0.1`.
 *
 * Returns a closure: `() => string` — the path of a new PEM file (certificate
 * and key) in the system's temporary directory. The caller unlinks it.
 */


return static function (): string {
   $Key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
   $CSR = openssl_csr_new(['commonName' => '127.0.0.1'], $Key, ['digest_alg' => 'sha256']);
   $Certificate = openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']);
   openssl_x509_export($Certificate, $certificate);
   openssl_pkey_export($Key, $key);

   $file = (string) tempnam(sys_get_temp_dir(), 'hcli');
   file_put_contents($file, "{$certificate}{$key}");

   // :
   return $file;
};
