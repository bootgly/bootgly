<?php


use Bootgly\ACI\Tests\Suite;


return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   suiteName: __NAMESPACE__,
   // * Data
   tests: [
      '1.1-frame_pack',
      '1.2-settings_parse',
      '1.3-settings_pack',
      '2.1-hpack_decode_literals',
      '2.2-hpack_decode_requests',
      '2.3-hpack_decode_responses',
      '2.4-hpack_edges',
      '2.5-hpack_encode',
      // # 1.5.0: Huffman padding/EOS errors, an oracle over every 1- and 2-octet
      //   input, multi-octet integers, dynamic-table accounting and eviction,
      //   never-indexed literals
      '2.6-hpack_huffman_padding',
      '2.7-hpack_huffman_oracle',
      '2.8-hpack_integers',
      '2.9-hpack_dynamic_table',
      '2.10-hpack_never_indexed',
      // # 1.5.0: the header-list octets the decode reports (HPACK::$total)
      '2.11-hpack_list_total',
      // # 1.5.0: the byte-wide Huffman table, its emit column copied once per process
      '2.12-hpack_huffman_table',
      // # 1.5.0: a repeated Huffman `:path` without indexing answered from a one-slot memo
      '2.13-hpack_path_memo',
      // # 1.7.0: outbound HPACK dynamic table encoder (allowlist, never-indexed secrets, RFC 7541 §4.2, memos)
      '2.14-hpack_outbound_table'
   ]
);
