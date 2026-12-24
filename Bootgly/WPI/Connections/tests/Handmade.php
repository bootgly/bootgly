<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Connections\tests;


use const OPENSSL_ALGO_SHA256;
use const OPENSSL_KEYTYPE_EC;
use const OPENSSL_KEYTYPE_X25519;
use const OPENSSL_RAW_DATA;
use const SO_RCVBUF;
use const SO_SNDBUF;
use const SOL_SOCKET;
use function base64_decode;
use function base64_encode;
use function chr;
use function fread;
use function fwrite;
use function hash;
use function hash_hmac;
use function hex2bin;
use function hrtime;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_decrypt;
use function openssl_encrypt;
use function openssl_pkey_derive;
use function openssl_pkey_get_details;
use function openssl_pkey_new;
use function openssl_sign;
use function openssl_x509_export;
use function ord;
use function pack;
use function preg_replace;
use function random_bytes;
use function rtrim;
use function socket_import_stream;
use function socket_set_option;
use function str_repeat;
use function stream_socket_sendto;
use function strlen;
use function strpos;
use function substr;
use function unpack;
use function usleep;
use Closure;
use OpenSSLAsymmetricKey;
use RuntimeException;


/**
 * One end of a TLS 1.3 connection made by hand over a plain stream (RFC 8446:
 * X25519, AES-128-GCM, SHA-256; the server signs with ECDSA P-256), for what
 * PHP's own streams cannot send: a key update, an alert, a record cut in two.
 *
 * It opens the handshake flight of the other end only to follow the transcript,
 * verifies nothing, and never reads application data.
 *
 * Required (not autoloaded) by each spec that uses it, so the class is declared
 * once across the suite run.
 */
final class Handmade
{
   private const string PUBLIC_KEY = '302a300506032b656e032100';

   // * Config
   /** @var resource */
   public private(set) mixed $Stream;

   // * Metadata
   /** The traffic secret this end seals with. */
   private string $secret = '';
   private int $sequence = 0;


   /**
    * @param resource $Stream A nonblocking TCP stream, without TLS.
    */
   public function __construct (mixed $Stream)
   {
      $this->Stream = $Stream;
   }

   /**
    * Keep the buffers of a connection small, both ends of it: `fill()` is then
    * exact, while buffers that tune themselves still grow after they refused.
    *
    * @param resource $Stream A TCP stream, before TLS.
    * @param int $size The smallest buffers empty slowly: the kernel waits for an
    *        acknowledgment, or for a window, at every turn.
    */
   public static function shrink (mixed $Stream, int $size = 4_096): void
   {
      $Socket = socket_import_stream($Stream);
      socket_set_option($Socket, SOL_SOCKET, SO_RCVBUF, $size);
      socket_set_option($Socket, SOL_SOCKET, SO_SNDBUF, $size);
   }
   /**
    * Fill a socket under its TLS session, which knows nothing of it. The last
    * room comes with an acknowledgment that the other end delays (40 ms).
    *
    * @param resource $Socket
    */
   public static function fill (mixed $Socket): void
   {
      foreach ([65_536, 1] as $size) {
         $refused = 0;
         while ($refused < 6) {
            if ((int) @stream_socket_sendto($Socket, str_repeat('.', $size)) > 0) {
               $refused = 0;
               continue;
            }
            $refused++;
            usleep(10_000);
         }
      }
   }

   /**
    * Do the handshake as the client.
    *
    * @param Closure(): void $Advance Lets the other end take a step.
    */
   public function connect (Closure $Advance): void
   {
      $Key = $this->generate();
      $share = "\x00\x1d\x00\x20" . openssl_pkey_get_details($Key)['x25519']['pub_key'];
      $extensions = $this->extend(0x002b, "\x02\x03\x04")             // supported_versions: 1.3
         . $this->extend(0x000a, "\x00\x02\x00\x1d")                  // supported_groups: X25519
         . $this->extend(0x000d, "\x00\x04\x08\x04\x04\x03")          // signature_algorithms: RSA-PSS and ECDSA P-256
         . $this->extend(0x0033, pack('n', strlen($share)) . $share); // key_share
      $hello = $this->frame(1, "\x03\x03" . random_bytes(32) . "\x00\x00\x02\x13\x01\x01\x00" . pack('n', strlen($extensions)) . $extensions);
      fwrite($this->Stream, "\x16\x03\x01" . pack('n', strlen($hello)) . $hello);

      // @ ServerHello, then its sealed flight, up to the Finished
      [, $answer] = $this->receive($Advance);
      $shared = substr($answer, strpos($answer, "\x00\x33\x00\x24\x00\x1d\x00\x20") + 8, 32);
      $transcript = "{$hello}{$answer}";
      [$handshake, $client, $server] = $this->agree($Key, $shared, $transcript);
      $flight = '';
      $sequence = 0;
      do {
         [$type, $sealed] = $this->receive($Advance);
         if ($type === 23) {
            $flight .= $this->open($server, $sequence++, $sealed);
         }
      }
      while ($this->end($flight) === false);
      $transcript .= $flight;

      $this->secret = $client;
      $finished = $this->frame(20, hash_hmac('sha256', hash('sha256', $transcript, true), $this->expand($client, 'finished'), true));
      fwrite($this->Stream, $this->seal($finished, 22));
      $this->secret = $this->expand($this->ascend($handshake), 'c ap traffic', $transcript);
      $this->sequence = 0;
   }
   /**
    * Do the handshake as the server, with a certificate of its own.
    *
    * @param Closure(): void $Advance Lets the other end take a step.
    */
   public function accept (Closure $Advance): void
   {
      // ! Certificate
      $Signer = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
      $CSR = openssl_csr_new(['commonName' => 'localhost'], $Signer, ['digest_alg' => 'sha256']);
      openssl_x509_export(openssl_csr_sign($CSR, null, $Signer, 1, ['digest_alg' => 'sha256']), $PEM);
      $certificate = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s/', '', $PEM));
      $entry = substr(pack('N', strlen($certificate)), 1) . "{$certificate}\x00\x00";

      // @ ClientHello: its session id is echoed, its X25519 share is the last bytes of one
      [, $hello] = $this->receive($Advance);
      $session = substr($hello, 39, ord($hello[38]));
      $shared = substr($hello, strpos($hello, "\x00\x1d\x00\x20") + 4, 32);

      // @ ServerHello
      $Key = $this->generate();
      $extensions = $this->extend(0x002b, "\x03\x04")
         . $this->extend(0x0033, "\x00\x1d\x00\x20" . openssl_pkey_get_details($Key)['x25519']['pub_key']);
      $answer = $this->frame(2, "\x03\x03" . random_bytes(32) . chr(strlen($session)) . "{$session}\x13\x01\x00" . pack('n', strlen($extensions)) . $extensions);
      $transcript = "{$hello}{$answer}";
      [$handshake, , $server] = $this->agree($Key, $shared, $transcript);

      // @ EncryptedExtensions, Certificate, CertificateVerify, Finished
      $flight = $this->frame(8, "\x00\x00") . $this->frame(11, "\x00" . substr(pack('N', strlen($entry)), 1) . $entry);
      openssl_sign(
         str_repeat(' ', 64) . "TLS 1.3, server CertificateVerify\x00" . hash('sha256', "{$transcript}{$flight}", true),
         $signature,
         $Signer,
         OPENSSL_ALGO_SHA256
      );
      $flight .= $this->frame(15, "\x04\x03" . pack('n', strlen($signature)) . $signature);
      $flight .= $this->frame(20, hash_hmac('sha256', hash('sha256', "{$transcript}{$flight}", true), $this->expand($server, 'finished'), true));
      $this->secret = $server;
      fwrite($this->Stream, "\x16\x03\x03" . pack('n', strlen($answer)) . $answer . $this->seal($flight, 22));

      $this->secret = $this->expand($this->ascend($handshake), 's ap traffic', "{$transcript}{$flight}");
      $this->sequence = 0;
      $Advance();
   }

   /** Seal one record: application data (23), or a handshake message (22) or alert (21). */
   public function seal (string $data, int $type = 23): string
   {
      $data .= chr($type);
      $head = "\x17\x03\x03" . pack('n', strlen($data) + 16);
      $sealed = openssl_encrypt($data, 'aes-128-gcm', $this->expand($this->secret, 'key', length: 16), OPENSSL_RAW_DATA, $this->number($this->secret, $this->sequence++), $tag, $head);

      return "{$head}{$sealed}{$tag}";
   }
   /** Seal a key update that asks for one in return, and take the next keys. */
   public function renew (): string
   {
      $record = $this->seal($this->frame(24, "\x01"), 22);
      $this->secret = $this->expand($this->secret, 'traffic upd');
      $this->sequence = 0;

      return $record;
   }

   /**
    * Seal a key update that asks for nothing in two records, the first of them
    * the head of the message alone, and take the next keys. A session that got
    * only that one, while a part of a record of its own still has to leave, has
    * to read before it writes on.
    *
    * @return array{string,string}
    */
   public function halve (): array
   {
      $message = $this->frame(24, "\x00");
      $records = [$this->seal(substr($message, 0, 4), 22), $this->seal(substr($message, 4), 22)];
      $this->secret = $this->expand($this->secret, 'traffic upd');
      $this->sequence = 0;

      return $records;
   }

   private function generate (): OpenSSLAsymmetricKey
   {
      return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_X25519]);
   }
   private function frame (int $type, string $body): string
   {
      return chr($type) . substr(pack('N', strlen($body)), 1) . $body;
   }
   private function extend (int $type, string $body): string
   {
      return pack('nn', $type, strlen($body)) . $body;
   }
   /** HKDF-Expand-Label (RFC 8446 §7.1); with a transcript, Derive-Secret. */
   private function expand (string $secret, string $label, null|string $transcript = null, int $length = 32): string
   {
      $context = $transcript === null ? '' : hash('sha256', $transcript, true);
      $label = "tls13 {$label}";

      return substr(hash_hmac('sha256', pack('nC', $length, strlen($label)) . $label . chr(strlen($context)) . "{$context}\x01", $secret, true), 0, $length);
   }
   /**
    * The handshake secret, and the traffic secrets of the client and the server.
    *
    * @return array{string,string,string}
    */
   private function agree (OpenSSLAsymmetricKey $Key, string $shared, string $transcript): array
   {
      $label = 'PUBLIC KEY';
      $PEM = "-----BEGIN {$label}-----\n" . base64_encode(hex2bin(self::PUBLIC_KEY) . $shared) . "\n-----END {$label}-----\n";
      $zeros = str_repeat("\x00", 32);
      $secret = hash_hmac('sha256', (string) openssl_pkey_derive($PEM, $Key), $this->expand(hash_hmac('sha256', $zeros, $zeros, true), 'derived', ''), true);

      return [$secret, $this->expand($secret, 'c hs traffic', $transcript), $this->expand($secret, 's hs traffic', $transcript)];
   }
   /** The master secret, from the handshake secret. */
   private function ascend (string $handshake): string
   {
      return hash_hmac('sha256', str_repeat("\x00", 32), $this->expand($handshake, 'derived', ''), true);
   }
   private function number (string $secret, int $sequence): string
   {
      return $this->expand($secret, 'iv', length: 12) ^ ("\x00\x00\x00\x00" . pack('J', $sequence));
   }
   private function open (string $secret, int $sequence, string $sealed): string
   {
      $data = openssl_decrypt(substr($sealed, 0, -16), 'aes-128-gcm', $this->expand($secret, 'key', length: 16), OPENSSL_RAW_DATA, $this->number($secret, $sequence), substr($sealed, -16), "\x17\x03\x03" . pack('n', strlen($sealed)));

      return substr(rtrim((string) $data, "\x00"), 0, -1);
   }
   /** Whether the handshake messages end with a whole Finished. */
   private function end (string $flight): bool
   {
      $offset = 0;
      while ($offset + 4 <= strlen($flight)) {
         $type = ord($flight[$offset]);
         $offset += 4 + unpack('N', "\x00" . substr($flight, $offset + 1, 3))[1];
         if ($type === 20) {
            return $offset === strlen($flight);
         }
      }

      return false;
   }
   /**
    * Read one record of the handshake.
    *
    * @param Closure(): void $Advance
    *
    * @return array{int,string} Its type and its body.
    */
   private function receive (Closure $Advance): array
   {
      $record = '';
      $length = 5;
      $deadline = hrtime(true) + 2_000_000_000;
      while (strlen($record) < $length) {
         $Advance();
         $record .= (string) fread($this->Stream, $length - strlen($record));
         if (strlen($record) === 5) {
            $length = 5 + unpack('n', $record, 3)[1];
         }
         if (hrtime(true) > $deadline) {
            throw new RuntimeException('The other end did not answer the handshake.');
         }
      }

      return [ord($record[0]), substr($record, 5)];
   }
}
