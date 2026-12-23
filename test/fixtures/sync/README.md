# Sync conformance vectors

Copied unchanged from the private contract repository `almhdy24/waraqatak-sync`, tag `v1.0.0-rc.2`
(branch `contract/rc2`), folder `conformance/`, so the relay tests also run where that repository is not checked out (CI).
Never edit them here: regenerate in the contract repository and copy again.

| File | SHA-256 |
|---|---|
| `crypto.json` | `08ef60cc9d10ebfa4a572924b6040187f390e7e5889935892af99ad0ba66ef05` |
| `relay_cases.json` | `e320bed19605d40372e72a13670ebbee0d8639610337d5cc41b23d9176b8ad44` |
| `request_signing.json` | `f435e9189d2222300d38c86fcc9d370baa7d054f623753d130212dc12d0038b9` |
| `snapshot_parts.json` | `ef855221d3a4183730d4737a3aba49c4d805cac7dda813399a90572c77ac5f3b` |

The seeds in `crypto.json` are public test keys from the contract, not secrets.
`test/sync-relay.php` checks these digests before using the files, and compares them with the contract repository when
`~/projects/waraqatak-sync` (or `$WARAQATAK_SYNC`) is present and has the tag (`$WARAQATAK_SYNC_REF`, default `v1.0.0-rc.2`).
