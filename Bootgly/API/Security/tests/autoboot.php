<?php

namespace Bootgly\API\Security\Tests;

use Bootgly\ACI\Tests\Suite;

return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      '1.1-jwt_hs256',
      '1.2-jwt_keyset',
      '1.3-jwt_rs256',
      '1.4-jwt_jwks',
      '1.5-jwt_claim_policies',
      '1.6-jwt_jwks_remote',
      '1.7-jwt_lifecycle',
      '1.8-authorization',
      '1.9-authorization_rbac',
      '1.10-authorization_rbac_cache',
      '1.11-jwt_vault_storage',
      '1.12-encrypter_roundtrip',
      '1.13-encrypter_tamper',
      '1.14-encrypter_aad',
      '1.15-encrypter_keyring',
      '1.16-password_hash',
      '1.17-password_policy',
      '1.18-tokens_lifecycle',
      '1.19-trust_lifecycle',
      '1.20-users_credentials',
      '1.21-auth_flows',
      '1.22-jwt_remote_ttl_bounds',
      '1.23-jwt_remote_cache_policy',
      '1.24-jwt_remote_redirect_chain',
      '1.25-jwt_remote_redirect_downgrade',
      '1.26-jwt_remote_redirect_references',
      '1.27-security_store_unrecorded_failure',
      '1.28-users_wait_interruption_live',
      '1.29-tokens_wait_interruption_live',
      '1.30-trust_rotation_grace',
      '1.31-security_primary_verdicts',
      '1.32-trust_rotation_grace_live',
      '1.33-security_transaction_snapshot_live',
      '1.34-security_transaction_snapshot_sqlite',
      '1.35-security_transaction_snapshot_pgsql_live',
      '1.36-tokens_supersede_failure',
      '1.37-tokens_atomic_supersede_live',
      '1.38-tokens_upsert_mysql_live',
      '1.39-tokens_expired_supersede_race',
      '1.40-jwt_vault_fleet_atomicity_live',
      '1.41-users_store_failure_distinction',
      '1.42-users_enroll_transaction_pgsql_live',
      // # 1.0.x (M3): the shared URI resolver refuses an opaque redirect target
      '1.43-jwt_remote_redirect_opaque_target',
      // # 1.0.x (API-SEC-1): the remote JWKS resolver bounds its origin fetches per process
      '1.44-jwt_remote_origin_floor',
      // # 1.0.x (M8): an unknown identifier costs the work of a wrong password
      '1.45-users_decoy_uniform_cost',
      // # 1.0.x (M12/JWT-4/JWT-10): a consumed refresh token stays detectable on every host of one store
      '1.46-jwt_rotate_tombstone_visibility',
      // # 1.0.x (H6C-4/USR-11): a reset or upgrade committed during a login wins over its rehash write
      '1.47-users_rehash_compare_and_set',
      // # 1.0.x (H6C-5/AUTH-3): an RBAC invalidate() inside a check's window is never undone by that check
      '1.48-authorization_rbac_cache_generation',
      // # 1.0.x (AUTH-1/AUTH-2): RBAC resolvers sharing a cache store stay within their own realm
      '1.49-authorization_rbac_cache_scope',
      // # 1.0.x (API-SEC-3): a remote JWKS redirect never crosses from a public to a non-public address
      '1.50-jwt_remote_destination_policy',
      // # 1.1.0: token time and the remote JWKS origin floor read an injected Clock
      '1.51-security_clock_seams',
      // # 1.2.0: account rows and refresh records keep their scalar shapes
      '1.52-security_row_casts',
      // # 1.3.0: crypt-family hashes from other stacks keep verifying natively, with or without verifiers
      '1.53-password_crypt_family_pins',
      // # 1.3.0: Password legacy verifiers — the gate, the upgrade, the shipped PBKDF2, a verifier that throws, the sign-in, the surface
      '1.54-password_verifiers_gate',
      '1.55-password_verifiers_legacy',
      '1.56-password_verifier_pbkdf2',
      '1.57-password_verifier_throwing',
      '1.58-users_legacy_upgrade',
      '1.59-password_verifiers_surface',
      // # 1.4.0: secrets stay out of debug dumps and exception traces
      '1.60-security_dump_redaction',
      '1.61-jwt_trace_redaction',
      '1.62-credentials_trace_redaction',
      '1.63-encrypter_key_sealed',
      // # 1.4.0: name resolution through the shared ABI ladder keeps every answer
      '1.64-jwt_remote_name_resolution',
      // # 1.4.0: a negative RBAC cache lifetime is refused at construction
      '1.65-authorization_rbac_lifetime_floor',
      // # 1.4.8: a shared JWKS cache that throws counts as a miss, never a verdict
      '1.66-jwt_remote_cache_outage',
      // # 1.5.0: default JWT\Vault isolates directory, prefix, secret and records per project
      '1.67-jwt_vault_project_isolation',
      // # 1.5.6: logins of unknown e-mails do not kill the process under the tracing JIT of PHP 8.5
      '1.68-users_unknown_login_jit',
   ]
);
