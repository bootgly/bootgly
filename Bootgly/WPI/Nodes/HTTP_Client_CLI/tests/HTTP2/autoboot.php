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
      '1.1-preface_settings',
      '1.2-open_streams',
      '1.3-encode_roundtrip',
      '1.4-response_assembly',
      '1.5-flow_control',
      '1.6-goaway_rst',
      '1.7-negatives',
      // # Control budget: peer-forced answers are bounded by the quota
      '1.8-control_budget',
      // # 1.6.0: HCLI-26 upload offset/cap, HCLI-27 early CL/head charge, H-HCLI-5 1xx bounds
      '1.9-upload_pump_and_limits',
      // # 1.6.0: streaming sink flow control, streaming source writes, response trailers
      '1.10-streaming_and_trailers',
      // # 1.6.0: early 2xx finishes upload (+ confirmWrite, RST_STREAM(NO_ERROR)); early 3xx/4xx/5xx resets
      '1.11-early_response_upload',
      // # 1.7.0: RPC_Client_CLI prerequisites (multi-value headers, abortEarly, requireHTTP2, step/push)
      '1.12-rpc_prerequisites'
   ]
);
