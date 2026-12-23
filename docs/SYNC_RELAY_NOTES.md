# Sync relay: the 22 rc.1 readings, resolved in contract rc.2

Contract: `almhdy24/waraqatak-sync` tag `v1.0.0-rc.2` (`docs/SYNC_CONTRACT.md` appendix A, `conformance/`). Under rc.1 the relay
had to choose 22 readings where the contract was silent, ambiguous or in conflict. rc.2 settles every one: **accepted** means the
relay's reading became contract text (and the reference relay `mailbox.dart` follows it where it applies); **changed** means
the relay was changed. Nothing is left as a relay-only interpretation.

| # | rc.1 reading | rc.2 | Relay change in this branch |
|---|---|---|---|
| 1 | Pairing slot 2 minutes (contract said 5) | **Changed** | Slots live 5 minutes from the moment they are written (`pair_ttl_ms` 300000). The QR stays 2 minutes, judged by the inviter, single use; the joiner refuses a QR more than 5 minutes past its expiry; approval within 5 minutes |
| 2 | Kill switches on every route except `status` | Accepted | none |
| 3 | Unlink keeps a tombstone, deletes the snapshot it authored | Accepted | plus `snapshot_wanted` in `hello` and the client's `snapshot_unavailable` state, so a lagging device is never stranded |
| 4 | `sync/status` signed `{server_time_ms, flags, limits}` | Accepted | `limits` also reports `licence_ms`, `snapshot_parts`, `pull_bytes` |
| 5 | 422 for the protocol/schema/group/input codes; fail closed on a bad `sync_min_protocol` | Accepted | none |
| 6 | `group/create` header checks | Accepted | none |
| 7 | Licence checked only at create, add, hello | **Changed** | Data routes need a licence confirmation younger than 24 h: `428 hello_required`; the client says hello and retries once |
| 8 | Switches per app with the registered platform | Accepted | with a sync link, the host's switches apply too |
| 9 | Groups per app: Windows and Android could never share one | **Changed** | Owner-managed sync link (one space for two apps of one environment), origin app per device |
| 10 | Snapshot parts | Accepted and completed | `snapshot/put` answers `missing[]` (resume) and `kept`; the client reads part by part |
| 11 | Pull page capped at 6 MiB | Accepted | none |
| 12 | App quota 512 MiB incl. snapshots | Accepted | counted per space (the host's settings) |
| 13 | `rate_limited` for relay limits, gateway codes kept | Accepted | none |
| 14 | Missing key is `denied` 403 | Accepted | none |
| 15 | Extra guards | Accepted as documented relay guards | none |
| 16 | `hello` body checks | Accepted | `hello` also answers `snapshot_wanted` |
| 17 | `ack` semantics | Accepted | none |
| 18 | Canonical envelope strictness | Accepted | none |
| 19 | `Idempotency-Key` replay | Accepted | none |
| 20 | Purge on traffic, optional task | Accepted | the purge also cleans links of deleted apps |
| 21 | Revoking the last admin allowed | Accepted | none |
| 22 | Blob routes 404 | Accepted until defined | none |

## New in rc.2 (beyond the readings)

* **Key delivery** (contract 6.7.1): `sync/keys/put` (admin) and `sync/keys/get` (own slot). Found by the rc.2 tests: after a
  key rotation, a device that was away longer than the retention could never open the newest snapshot (its key wrap sits in
  a batch held behind a purged gap). The admin now leaves each remaining device its keyring sealed to that device.
* **Unlink carries the rotation** (`devices/revoke` with up to 4 `batches`), never needing a fresh licence, and the client
  attaches its own batches only without a gap (found by the rc.2 tests: attaching only the newest batch let the relay's
  vector hide an unsent older one, so it was never pushed).
* **Migration 2** of `sync.sqlite`: `sync_links`, `sync_keys`, `sync_devices.origin`, `sync_devices.licence_ms`,
  `sync_uploads.done_ms`. Additive, re-runnable; existing devices get the origin of their group's app.
