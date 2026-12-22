# Sync relay: contract notes for rc.2

Contract: `almhdy24/waraqatak-sync` tag `v1.0.0-rc.1` (`docs/SYNC_CONTRACT.md`, `conformance/`, package `relay/`). The contract
was **not** changed. Where it is silent, ambiguous, in conflict with the task or with the reference relay
(`mailbox.dart`, `http_server.dart`), the relay takes the reading below. Each is a candidate for rc.2.

## Conflicts

1. **Pairing slot lifetime.** Contract 6.5 and 8.5 (and `RelayLimits.pairTtlMs`): 5 minutes. Task: 2 minutes. Chosen:
   **2 minutes** (stricter; the QR itself expires after 120 s, and each slot's clock starts when that slot is written, so an
   answer posted later still lives 2 minutes). rc.2: settle one value.
2. **Kill switches on every route.** The reference checks them only on create, add, push, pull, snapshot put and pair post;
   contract 11 says the relay enforces them; the task says every request. Chosen: every route **except `sync/status`**, which
   only reports `flags` and `limits` (so an app can learn why it is refused). `pair/get` is refused too.
3. **Unlink "deletes the device's registration"** (8.4, 13) vs `device_revoked` for a revoked device (6.7, 8.6,
   `relay_cases.json`). Chosen: a tombstone stays (device id, public key, revoked flag); ack cursor and last-seen are cleared,
   its unfinished uploads and **any snapshot it authored are deleted** (the reference only hides it). Effect: an active device can
   then upload a snapshot with a lower cursor.

## Ambiguities and chosen readings

4. **`sync/status` is in the 8.3 table but not in the reference server.** Implemented from the table: signed by a registered
   device of the group; `{server_time_ms, flags, limits}`.
5. **Status codes not given in 8.6**: `protocol_mismatch`, `schema_mismatch`, `group_mismatch`, `invalid_group`,
   `invalid_input` answer **422** (the reference server's default for engine errors). `protocol_mismatch` is also the answer on
   every route when `sync_min_protocol` is above this relay's protocol (1) or is not a whole number (fail closed).
6. **group/create**: signed with the key in the body (as the reference), and additionally the `X-Sync-Device` header must be
   the id derived from that key (`bad_signature` 401) and `X-Sync-Group` must equal the body `group` (`group_mismatch` 422).
   The reference accepts any device header there.
7. **Licence**: literal reading of 11: checked at `group/create`, `devices/add` and `hello` only. At `devices/add` the relay can
   only check the **caller's** installation (the admin's), not the joining device's. `X-Installation-Key` missing, or the
   Licenses service off, is `licence_required` 402. "Confirmed" = an active licence or trial in the existing licence service.
   **Risk:** a modified client can skip `hello` and keep pushing and pulling after its licence ended. Gating `pull` as well would
   break the `relay_cases.json` step "carol pulls ... after retention" (carol never says hello). rc.2: require a licence
   confirmed within 24 h on data routes and update the vector.
8. **Flags per app**: the switches are environment-wide Remote Config keys, resolved with the app slug and the app's
   **registered** platform (as `/config`), not the device's platform, which the relay cannot know before the signature.
9. **Groups are per app**: (project, environment, app, group id). The same group id under two apps is two separate groups. A
   Windows build and an Android build must therefore use the **same app slug** to share a group.
10. **Snapshot parts** (8.5 names only `part`, `parts`, `sha256`). Chosen design: `part` 0-based, `parts` 1..16, `sha256` of the
    whole snapshot (hex), each part at most 4 MiB; parts in any order, re-sending a part is idempotent; a new upload by the
    same device replaces its unfinished one; verification (hash, type `s`, group, author = caller, signature, cursor) runs when
    the last part arrives; unfinished uploads are dropped after 1 hour. `snapshot/put` answers `{complete, received}`.
    `snapshot/get` with `part` returns that part plus `parts`, `bytes`, `sha256`, `part`; **without `part` a multi-part
    snapshot answers 413 `too_large`** with those details (a v1 client cannot hold it; returning null would look like "no
    snapshot"). One-part uploads (the v1 package) work unchanged up to the 9 MiB body limit.
11. **Pull page size**: besides `limit` ≤ 200, a page stops at 6 MiB of envelopes (PHP `memory_limit` 128M); `more` is then
    true. The contract allows 200 envelopes of 1 MiB per page, which no PHP worker here could answer.
12. **Quota per app** (not in the contract; disk protection, 512 MiB default): exceeding it is reported with the existing
    per-batch code `group_quota`; a snapshot over quota answers `409 group_quota`. Snapshots count toward the app quota, not the
    group quota (the reference counts only batches per group).
13. **Rate-limit codes**: the relay's own limits (device, group, pairing, creations) answer `rate_limited` 429. The gateway's
    pre-existing outer limits keep their codes (`too_many` 429 per address or app budget, `daily_limit` 429).
14. **Missing app key** answers the gateway's existing `denied` 403 (8.6 lists `invalid_key`, which this gateway never used).
15. **Extra guards not in the contract**: 500 groups per app (`group_quota` 409), 500 live pairing slots per app and the
    per-rendezvous and per-installation pairing limits (8.5 names the dimensions, not the numbers), outer per-address guard of
    3000 a minute, `Retry-After: 3600` on the switched-off 503s, `.env` brake `sync.disabled`.
16. **`hello` body**: `protocol`, `min_protocol`, `schema`, `time_ms` must be numbers and `group` must equal the header group;
    `device` and `replica` are not checked (the reference checks nothing).
17. **ack**: a cursor that is not a number is `invalid_cursor` 422; one beyond the head or behind the current ack is ignored
    (as the reference).
18. **Envelopes**: only the canonical byte spelling is accepted (4.2), including canonical base64url (no padding, no stray bits
    in the last character); `v` must be 1; `s` ≥ 1; `e` ≥ 0; both at most 2^53−1. A snapshot (`t:"s"`) pushed as a batch is
    `group_mismatch` (as the reference).
19. **Idempotency-Key on push**: the gateway's existing support (24 h, stored answer replayed with `Idempotent-Replay: true`).
    Without a key a retry is still idempotent by (replica, seq).
20. **Retention with no scheduler**: the relay purges itself at most every 15 minutes during traffic; `sync-purge.php` for an
    optional Scheduled Task.
21. **Revoking the last admin** is allowed (the contract is silent; the group then cannot admit devices until it is recreated).
22. **Blob routes** (reserved, Prompt 2/4) answer 404.
