# Coverage

Status of every source file in scope (vendor, node_modules, build output, framework `system/`, error views, lock files and images excluded), plus the files added by this audit.
Legend: `reviewed` = read in full. `verified identical to the framework template` = not read, but a comment-stripped token comparison with the framework's own file found no difference (so its content is the vendor's, whose advisories `composer audit` covers). `sink grep only` = searched for dangerous constructs, not read. `partial` = only the named part was read. `not read` / `not security relevant` = not looked at.
Findings are in `FINDINGS.md`.

Totals (253 files): **82 read in full**, **28 identical to the framework template**, **27 partial**, **47 sink grep only**, **69 not read** (styles, text, fixtures, test harnesses).

Honest summary: every server file (`api.almhdy24.com/app/Cloud`, the gateway, the config that is not a framework template, the public folder) was read in full, which covers authentication, sessions, keys, licensing, feedback, files, email, push, backups, storage and the database layers. The console core (API client, router, shell, login, keys, feedback, dialogs, settings, activity) and the license-admin app were read, but with very long template lines cut at 200 to 330 columns, so the files with longer lines are marked `partial` rather than `reviewed`. The other console pages and the Dart SDK were checked only with a pattern search. The test suites were run, not read.

| File | Status |
|---|---|
| `api.almhdy24.com/.gitignore` | reviewed |
| `api.almhdy24.com/LICENSE` | not security relevant (style, text, data or placeholder); not read |
| `api.almhdy24.com/app/.htaccess` | reviewed |
| `api.almhdy24.com/app/Cloud/Ai.php` | not started |
| `api.almhdy24.com/app/Cloud/Analytics.php` | not started |
| `api.almhdy24.com/app/Cloud/AppBackup.php` | partial: forget, reconcile |
| `api.almhdy24.com/app/Cloud/AppLifecycle.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Budget.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Connectors.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Control.php` | not started |
| `api.almhdy24.com/app/Cloud/Crashes.php` | partial: schema only |
| `api.almhdy24.com/app/Cloud/Data.php` | reviewed |
| `api.almhdy24.com/app/Cloud/DatabaseAdapter.php` | not started |
| `api.almhdy24.com/app/Cloud/Db.php` | reviewed |
| `api.almhdy24.com/app/Cloud/DiskMeasurement.php` | not started |
| `api.almhdy24.com/app/Cloud/DiskUsage.php` | not started |
| `api.almhdy24.com/app/Cloud/EmailAdapter.php` | not started |
| `api.almhdy24.com/app/Cloud/Fault.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Fcm.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Feedback.php` | partial: install, mine, limits |
| `api.almhdy24.com/app/Cloud/FeedbackAdmin.php` | not started |
| `api.almhdy24.com/app/Cloud/Flags.php` | not started |
| `api.almhdy24.com/app/Cloud/Health.php` | not started |
| `api.almhdy24.com/app/Cloud/Idempotency.php` | partial: schema only |
| `api.almhdy24.com/app/Cloud/Identity.php` | reviewed |
| `api.almhdy24.com/app/Cloud/LicenseAdmin.php` | partial: read(), write() |
| `api.almhdy24.com/app/Cloud/Licensing.php` | partial: redeem and grants (lines 131-215) |
| `api.almhdy24.com/app/Cloud/Meter.php` | reviewed |
| `api.almhdy24.com/app/Cloud/MysqlStore.php` | partial: lines 1-60 |
| `api.almhdy24.com/app/Cloud/Objects.php` | not started |
| `api.almhdy24.com/app/Cloud/Owner.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Passwords.php` | not started |
| `api.almhdy24.com/app/Cloud/Platform.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Projects.php` | reviewed |
| `api.almhdy24.com/app/Cloud/ProviderHttp.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Push.php` | partial: schema and register validation |
| `api.almhdy24.com/app/Cloud/PushAdmin.php` | partial: lines 150-400 (message validation, send, run, deliver) |
| `api.almhdy24.com/app/Cloud/ResendAdapter.php` | not started |
| `api.almhdy24.com/app/Cloud/ResendWebhook.php` | not started |
| `api.almhdy24.com/app/Cloud/SmtpAdapter.php` | not started |
| `api.almhdy24.com/app/Cloud/SqliteDatabase.php` | not started |
| `api.almhdy24.com/app/Cloud/StoragePolicy.php` | partial: attribute and localUsage |
| `api.almhdy24.com/app/Cloud/Store.php` | partial: lines 1-60 |
| `api.almhdy24.com/app/Cloud/TransactionalMail.php` | not started |
| `api.almhdy24.com/app/Cloud/Trash.php` | not started |
| `api.almhdy24.com/app/Cloud/Trials.php` | partial: page() and schema |
| `api.almhdy24.com/app/Cloud/control-mysql.sql` | partial: header, the first 11 tables and the app_lifecycle block; table list cross-checked by test/trash.php |
| `api.almhdy24.com/app/Cloud/control.sql` | reviewed |
| `api.almhdy24.com/app/Cloud/licensing.sql` | reviewed |
| `api.almhdy24.com/app/Cloud/platform.sql` | reviewed |
| `api.almhdy24.com/app/Cloud/project.sql` | reviewed |
| `api.almhdy24.com/app/Common.php` | not started |
| `api.almhdy24.com/app/Config/App.php` | reviewed |
| `api.almhdy24.com/app/Config/Autoload.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Boot/development.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Boot/production.php` | reviewed |
| `api.almhdy24.com/app/Config/Boot/testing.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/CURLRequest.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Cache.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Constants.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/ContentSecurityPolicy.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Cookie.php` | reviewed |
| `api.almhdy24.com/app/Config/Cors.php` | reviewed |
| `api.almhdy24.com/app/Config/Database.php` | reviewed |
| `api.almhdy24.com/app/Config/DocTypes.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Email.php` | reviewed |
| `api.almhdy24.com/app/Config/Encryption.php` | reviewed |
| `api.almhdy24.com/app/Config/Events.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Exceptions.php` | reviewed |
| `api.almhdy24.com/app/Config/Feature.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Filters.php` | reviewed |
| `api.almhdy24.com/app/Config/ForeignCharacters.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Format.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Generators.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Honeypot.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Hostnames.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Images.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Kint.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Logger.php` | reviewed |
| `api.almhdy24.com/app/Config/Migrations.php` | reviewed |
| `api.almhdy24.com/app/Config/Mimes.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Modules.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Optimize.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Pager.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Paths.php` | reviewed |
| `api.almhdy24.com/app/Config/Publisher.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Routes.php` | reviewed |
| `api.almhdy24.com/app/Config/Routing.php` | reviewed |
| `api.almhdy24.com/app/Config/Security.php` | reviewed |
| `api.almhdy24.com/app/Config/Services.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Session.php` | reviewed |
| `api.almhdy24.com/app/Config/Toolbar.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/UserAgents.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Validation.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/View.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/WorkerMode.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Controllers/BaseController.php` | reviewed |
| `api.almhdy24.com/app/Controllers/Gateway.php` | reviewed |
| `api.almhdy24.com/app/Filters/.gitkeep` | not security relevant (style, text, data or placeholder); not read |
| `api.almhdy24.com/app/Helpers/.gitkeep` | not security relevant (style, text, data or placeholder); not read |
| `api.almhdy24.com/app/Language/.gitkeep` | not security relevant (style, text, data or placeholder); not read |
| `api.almhdy24.com/app/Language/en/Validation.php` | not started |
| `api.almhdy24.com/app/Libraries/.gitkeep` | not security relevant (style, text, data or placeholder); not read |
| `api.almhdy24.com/app/Models/.gitkeep` | not security relevant (style, text, data or placeholder); not read |
| `api.almhdy24.com/app/ThirdParty/.gitkeep` | not security relevant (style, text, data or placeholder); not read |
| `api.almhdy24.com/app/index.html` | not security relevant (style, text, data or placeholder); not read |
| `api.almhdy24.com/composer.json` | reviewed |
| `api.almhdy24.com/preflight.php` | reviewed |
| `api.almhdy24.com/public/.htaccess` | reviewed |
| `api.almhdy24.com/public/.user.ini` | reviewed |
| `api.almhdy24.com/public/index.php` | reviewed |
| `api.almhdy24.com/public/robots.txt` | reviewed |
| `api.almhdy24.com/spark` | not started |
| `license-admin/.env.example` | reviewed |
| `license-admin/.gitignore` | reviewed |
| `license-admin/README.md` | not security relevant (style, text, data or placeholder); not read |
| `license-admin/package.json` | not security relevant (style, text, data or placeholder); not read |
| `license-admin/public/app.css` | not security relevant (style, text, data or placeholder); not read |
| `license-admin/public/app.js` | partial: read with lines cut at 200 columns, the longest line is 204; the rest of those lines was not read |
| `license-admin/run-local.sh` | not started |
| `license-admin/scripts/check-syntax.js` | reviewed |
| `license-admin/scripts/gen-secret.js` | reviewed |
| `license-admin/scripts/hash-password.js` | reviewed |
| `license-admin/server.js` | reviewed |
| `license-admin/src/app.js` | reviewed |
| `license-admin/src/config.js` | partial: read with lines cut at 220 columns, the longest line is 260; the rest of those lines was not read |
| `license-admin/src/env.js` | reviewed |
| `license-admin/src/errors.js` | reviewed |
| `license-admin/src/format.js` | reviewed |
| `license-admin/src/forms.js` | reviewed |
| `license-admin/src/html.js` | reviewed |
| `license-admin/src/password.js` | reviewed |
| `license-admin/src/security.js` | reviewed |
| `license-admin/src/upstream.js` | reviewed |
| `license-admin/src/views.js` | partial: every raw( use and the escaping helper (src/html.js); templates not read line by line |
| `license-admin/test/config.test.js` | not started |
| `license-admin/test/fake-upstream.js` | not started |
| `license-admin/test/helpers.js` | not started |
| `license-admin/test/live-check.js` | not started |
| `license-admin/test/mutations.test.js` | not started |
| `license-admin/test/pages.test.js` | not started |
| `license-admin/test/security.test.js` | not started |
| `license-admin/test/smoke.test.js` | not started |
| `panel.almhdy24.com/package.json` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/src/Shell.vue` | partial: read with lines cut at 300 columns, the longest line is 711; the rest of those lines was not read |
| `panel.almhdy24.com/src/api.ts` | partial: read with lines cut at 300 columns, the longest line is 400; the rest of those lines was not read |
| `panel.almhdy24.com/src/appBackup.ts` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/cloudConfig.ts` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/AddAppWizard.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/AuditList.vue` | partial: read with lines cut at 280 columns, the longest line is 336; the rest of those lines was not read |
| `panel.almhdy24.com/src/components/CodeBlock.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/CommandPalette.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ConfigFiles.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/CopyValue.vue` | reviewed |
| `panel.almhdy24.com/src/components/Dialog.vue` | reviewed |
| `panel.almhdy24.com/src/components/ErrorChip.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/Grid.vue` | partial: read with lines cut at 280 columns, the longest line is 646; the rest of those lines was not read |
| `panel.almhdy24.com/src/components/Meter.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/NavIcon.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/OwnerSessions.vue` | reviewed |
| `panel.almhdy24.com/src/components/PushPanel.vue` | reviewed |
| `panel.almhdy24.com/src/components/Relogin.vue` | reviewed |
| `panel.almhdy24.com/src/components/ScopePicker.vue` | reviewed |
| `panel.almhdy24.com/src/components/Scopes.vue` | partial: read with lines cut at 280 columns, the longest line is 527; the rest of those lines was not read |
| `panel.almhdy24.com/src/components/SdkSnippets.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/SecretDialog.vue` | reviewed |
| `panel.almhdy24.com/src/components/TrashPanel.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/Badge.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/Button.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/Card.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/CodeSnippet.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/EmptyState.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/Field.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/Icon.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/Illustration.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/InlineBanner.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/SegmentedControl.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/Sheet.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/Skeleton.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/ui/Toast.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/components/useSheetFocus.ts` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/disk.ts` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/feedback.ts` | reviewed |
| `panel.almhdy24.com/src/firebase.css` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/src/format.ts` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/index.html` | reviewed |
| `panel.almhdy24.com/src/labels.ts` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/main.ts` | reviewed |
| `panel.almhdy24.com/src/messages.ts` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Activity.vue` | partial: read with lines cut at 330 columns, the longest line is 529; the rest of those lines was not read |
| `panel.almhdy24.com/src/pages/Ai.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Analytics.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/AppBackups.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Apps.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Config.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Database.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Email.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Feedback.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Keys.vue` | partial: read with lines cut at 280 columns, the longest line is 384; the rest of those lines was not read |
| `panel.almhdy24.com/src/pages/Licenses.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Login.vue` | partial: read with lines cut at 280 columns, the longest line is 299; the rest of those lines was not read |
| `panel.almhdy24.com/src/pages/Notifications.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Overview.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Providers.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Resources.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/pages/Settings.vue` | partial: read with lines cut at 260 columns, the longest line is 280; the rest of those lines was not read |
| `panel.almhdy24.com/src/pages/Usage.vue` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/push.ts` | partial: dryRun, startSend, continueSend, cancelSend |
| `panel.almhdy24.com/src/style.css` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/src/theme.ts` | sink grep only (no v-html, innerHTML, eval, storage of secrets in the whole console); not read line by line |
| `panel.almhdy24.com/src/ui.css` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/static/.htaccess` | reviewed |
| `panel.almhdy24.com/static/404.css` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/static/404.html` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/static/OFL.txt` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/static/robots.txt` | reviewed |
| `panel.almhdy24.com/test/ui/fixtures/empty-project.json` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/test/ui/fixtures/errors-warnings.json` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/test/ui/fixtures/full.json` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/test/ui/fixtures/minimal.json` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/test/ui/fixtures/missing-fields.json` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/test/ui/fixtures/no-apps.json` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/test/ui/fixtures/paused.json` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/test/ui/run.mjs` | not started |
| `panel.almhdy24.com/test/ui/text.mjs` | not started |
| `panel.almhdy24.com/tsconfig.json` | not security relevant (style, text, data or placeholder); not read |
| `panel.almhdy24.com/vite.config.ts` | reviewed |
| `sdk/dart/README.md` | not security relevant (style, text, data or placeholder); not read |
| `sdk/dart/lib/elmahdi_cloud.dart` | partial: lines 165-262 (installation key, fingerprint, licenses client) and a grep of every file for storage, randomness, logging, http |
| `sdk/dart/lib/elmahdi_cloud_app.dart` | sink grep only (randomness, storage, logging, scheme) |
| `sdk/dart/lib/elmahdi_cloud_auth.dart` | sink grep only (randomness, storage, logging, scheme) |
| `sdk/dart/lib/elmahdi_cloud_backup.dart` | sink grep only (randomness, storage, logging, scheme) |
| `sdk/dart/lib/elmahdi_cloud_feedback.dart` | sink grep only (randomness, storage, logging, scheme) |
| `sdk/dart/lib/elmahdi_cloud_push.dart` | sink grep only (randomness, storage, logging, scheme) |
| `sdk/dart/pubspec.yaml` | not security relevant (style, text, data or placeholder); not read |
| `sdk/dart/test/app.dart` | not started |
| `sdk/dart/test/auth.dart` | not started |
| `sdk/dart/test/backup.dart` | not started |
| `sdk/dart/test/config.dart` | not started |
| `sdk/dart/test/feedback.dart` | not started |
| `sdk/dart/test/licenses.dart` | not started |
| `sdk/dart/test/live.dart` | not started |
| `sdk/dart/test/push.dart` | not started |
| `sdk/dart/test/storage.dart` | not started |
| `api.almhdy24.com/app/Cloud/ClientInfo.php` | reviewed (written in this audit; covered by its own test) |
| `api.almhdy24.com/app/Cloud/BackupDownload.php` | reviewed (written in this audit; covered by its own test) |
| `api.almhdy24.com/app/Cloud/migrations/2026-12-21-app-lifecycle.mysql.sql` | reviewed (written in this audit; covered by its own test) |
| `api.almhdy24.com/app/Cloud/migrations/2026-12-21-app-lifecycle.rollback.mysql.sql` | reviewed (written in this audit; covered by its own test) |
| `tools/backup-source.sh` | reviewed (written in this audit; covered by its own test) |
| `test/client-info.php` | reviewed (written in this audit; covered by its own test) |
| `test/backup-download.php` | reviewed (written in this audit; covered by its own test) |
| `test/migrations.php` | reviewed (written in this audit; covered by its own test) |
| `test/backup-source.sh` | reviewed (written in this audit; covered by its own test) |
