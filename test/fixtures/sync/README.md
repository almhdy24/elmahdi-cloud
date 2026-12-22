# Sync conformance vectors

Copied unchanged from the private contract repository `almhdy24/waraqatak-sync`, tag `v1.0.0-rc.1`
(commit `197170e3e8a444bcf70e1ed40b8cd882f14c8ffc`), folder `conformance/`, so the relay tests also run where that
repository is not checked out (CI). Never edit them here: regenerate in the contract repository and copy again.

| File | SHA-256 |
|---|---|
| `crypto.json` | `08ef60cc9d10ebfa4a572924b6040187f390e7e5889935892af99ad0ba66ef05` |
| `relay_cases.json` | `33ee8fe6a7afbea9b43ef632ada3a19f69b42cee77d6cbeff7bae60f4bd7a02f` |
| `request_signing.json` | `f435e9189d2222300d38c86fcc9d370baa7d054f623753d130212dc12d0038b9` |

The seeds in `crypto.json` are public test keys from the contract, not secrets.
`test/sync-relay.php` checks these digests before using the files, and compares them with the contract repository when
`~/projects/waraqatak-sync` (or `$WARAQATAK_SYNC`) is present at that tag.
