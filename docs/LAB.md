# Elmahdi Cloud Lab

A private, loopback-only API explorer. Follow [setup](LAB_SETUP.md) for offline PHP and console creation. [Route inventory](LAB_PLAN.md) lists the accepted paths and fields. [Findings](LAB_FINDINGS.md) explains unavailable actions.

## First 10 minutes

1. Start the local API and run `node lab/server.js` from the repository root. Open http://127.0.0.1:8787/.
2. Check **Local · waraqatak-lab** and project **waraqatak**. Enter the local owner password and TOTP, then **Owner login**.
3. Select **Seed Local**. Registration supplies the public key. Choose **Create server key**. If reusing an app, load its existing keys or issue the missing kinds. Keep the password field populated for rechecks. Save the profile.
4. Leave R2 and AI off. Select **Run full smoke test** once. Keep the page open until it finishes.
5. Scroll to **Report & history**. Expand rows for the request fields and response. PASS means the expected status was observed, including deliberate error cases. Check FAIL and skipped steps individually. The latest response may contain a one-time credential. Keep it private.
6. Use **Clean up lab data** on the same profile before reloading or changing keys. Retry failed operations after resolving rate limits. Check remaining tasks. Use **Forget all** when done.

## Targets, profiles and safety

* Local uses test on a loopback PHP preview. Remote Test and Production use test and prod on HTTPS. Confirm the origin before pasting anything. Only add servers you control. The proxy permits public IPv4 over HTTPS and explicit HTTP 127.0.0.1 ports in Local. It does not follow redirects. It accepts same-origin JSON POSTs and only catalog paths. It has no network authentication against other local processes. Use a trusted device.
* Select the origin, then type or choose the project and app. **List apps & environments** calls owner/view on the current environment. The returned projects list includes other environments. A nonexistent environment needs setup first. Changing target clears the active fields. Re-select a profile by name. **Save profile** stores session, keys, bearer and installation information in sessionStorage by default. Successful login, key creation and manual account login also update it. Password and OTP are never saved by the Lab. Remember switches that profile to localStorage on save. Both stores are readable by scripts on the same origin. Do not use remembered profiles on shared devices. Forget clears Lab storage and reloads the current tab. Close other tabs and use owner/logout to invalidate a session on the API.
* Profiles are target-specific. The proxy remembers digests of newly issued and successfully used app keys until restart. An unknown paste can only be checked against the selected app. Verify with config.read before mutations. A 403 can mean a wrong scope, revoked key, missing service or mismatch. A public web key also needs Origin. Never test a suspected live key on another host.
* Production shows a red warning and blocks even reads until unlocked. Writes also need the write toggle and typing the selected app each time. Keep both off. Login creates a session. Automatic tests, seed, bursts and cleanup are disabled in Production. Owner changes such as settings, connector changes, restore, trash and licenses may affect the entire environment. Test blocks global disk settings and disconnecting other sessions. Whole-project trash, broadcast notices, push continuations and feedback email are blocked. The underlying API can still perform housekeeping.
* The proxy has no storage or request logging. Browser history rows are transient. Export contains only the catalog route, partial app key (first four and last two), time, duration and status. It omits raw paths, query strings, bodies, headers and sessions. Saved requests, raw responses and cleanup records stay in tab memory until reload. Do not put secrets in names or arbitrary text. Protect the screen, clipboard and downloads. The Lab cannot control API logs, OS backups, browser persistence or custom endpoints.

## Guided exercises

**Keys and scopes.** List keys and copy the correct ID. Save a separate profile before issuing or rotating because the new key replaces that kind in the current profile. Type the desired space-separated scopes and issue. Verify with config.read and expect 200. Rotate or revoke, load the old profile and verify 403. A missing account bearer on auth/me should give 401. Use **Edit app limits** to load a full application update in the builder, edit daily, mail_daily, ai_daily, local_mb or storage_mb, review and send. Scope tests issue config-only and flags-only keys, check rotation, expect 403 denied across app routes and revoke the probes. Positive coverage comes from smoke and individual examples. Signed, provider and owner paths have different authentication. Email requests always require a typed recipient and are excluded from automatic probes.

**Analytics.** Edit the names, then send the first or a batch. Use lowercase letters, digits and underscores, starting with a letter, 2–40 characters. Use **Analytics** for the selected app or **Crashes & counters** for the environment. **Probe 40-name cap** deliberately sends up to 41 generated names over three calls. Run it last on a disposable app. An over-limit batch rolls back, and event_limit lasts until the UTC day changes for names that would exceed the cap. Counters cannot be cleaned. A fake crash contains only synthetic text.

**Database.** Choose Owner → collection and send the lab-notes definition once. Under database select server, POST, and send the following objects one at a time. Replace the ID and revision with the returned values. A list limit of 21 should fail with 422. Use next as after to paginate. A stale edit should fail with 409.

```json
{"op":"create","data":{"title":"lab-one"}}
{"op":"get","id":"ID"}
{"op":"edit","id":"ID","revision":1,"data":{"title":"lab-two"}}
{"op":"list","field":"title","equals":"lab-two","limit":1}
{"op":"changes","after":0}
{"op":"delete","id":"ID","revision":2}
```

**Files.** Select app-storage, server, and body `{"backend":"local"}`. Attach a small text file and send. Check backend and id. Clear the file before sending list, download and delete operations with the same backend and id. Use **Download bytes** to save a download. Try r2 only with a test connector, quota and objects scopes. Direct storage and objects endpoints select their fixed driver. Local files above 1 MiB or unsupported types should give 413 or 415. Lab caps uploads and responses at 16 MiB and requests at 24 MiB. Multipart sends a single file with scalar fields. Use simple ASCII filenames.

**Email, feedback and notifications.** Check delivery and rates, type one recipient, preview subject and text locally, then confirm. Preview does no network I/O and does not render provider templates. Check the latest delivery summaries. Reset and verification requests must match the typed email too. For feedback, submit, list owner tickets, reply and fetch **My replies** without changing installation key. For push, register a fake token, list devices, copy your installation digest, then preview its audience. Actual delivery needs your own real test token registered via push/register and a configured FCM provider. Confirm the digest and device count before sending. Never target a shared installation. In-app notices are readable only.

**Licenses.** Use the server key on licenses/admin/issue. Copy code and license.id immediately. Use the public key with licenses/redeem, then check and trial/status. For a transfer get the license with admin/get, release its seat using id and seat, then admin/invite, **New fake device** and redeem the fresh code. Revoke by ID and read admin/events. For natural expiry leave a one-day test license unrevoked until its expiry and check again. Trials need an enabled trial policy. Keep all real accounts and licenses out of the Lab.

**Other services.** For flags and remote settings, inspect owner/view section config. Draft replaces the entire draft. Publish affects all apps in the environment. Try config or flags with a version query and then an If-None-Match header. Use auth/register to get an account bearer for backup/list. Use backup/put with a name, base64 payload and SHA-256 checksum of the original bytes. Test AI only with a configured route and budget. Burst repeats an eligible request up to three times and stops at 429. For a deliberate quota test first lower the app's corresponding limit, then restore the original setting. AI can cost money. Check Retry-After and wait at least a minute between full runs. Daily quotas reset on UTC boundaries.

**Builder and reports.** Select a service and route. Edit the path, supported headers, JSON fields or file. The client supplies credentials, environment, project version when indicated and an idempotency key on POST. Override Idempotency-Key to test replay. Other permitted extra headers are Origin, If-None-Match, X-Installation-Key, X-Hardware-Fingerprint and the three Svix signature headers. GET parameters belong in the path. Use the exact original JSON for signed webhooks. Save and load requests in this tab, reselect files manually. Copy as curl creates a redacted template without the query string. It is disabled for delivery, broadcasts and Production. Review all fields before sharing. Compare the last two full runs by ordered route, status and time. Manual requests are outside the cleanup journal.

## Cleanup boundaries

The runner uses lab- labels, lab_ events, synthetic device identifiers, server-generated IDs and an isolated lab-notes collection. It cleans tracked documents, files, feedback, push tokens, backups and accounts in reverse order. Temporary keys and licenses are revoked. The collection, trial claims, analytics, crash groups, audit, change history, provider usage and revoked rows remain. Seeded apps, user-created keys and settings remain for reuse. A lost response or closed tab can require inspecting the console manually. Never delete a shared environment for cleanup. See [findings](LAB_FINDINGS.md).
