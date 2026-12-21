# Coverage

Status of every source file in scope (vendor, node_modules, build output, framework `system/`, error views, lock files and images excluded), plus the files added by this audit.
Legend: `reviewed` = read in full, line by line (long lines wrapped, not cut). `verified identical to the framework template` = not read, but a comment-stripped token comparison with the framework's own file found no difference. `partial` = only the named part was read. `skimmed` = style, text, fixtures, harnesses and stubs: looked at, not read line by line.

Totals (262 files): **181 read in full**, **28 identical to the framework template**, **2 partial**, **51 skimmed** (styles, text, fixtures, test harnesses, stubs).

Correction of the previous coverage table: it listed many server files as partial or not read although they had been read in full (a file-name matching error in the generator). They are marked correctly here, and the 27 files read with truncated long lines and the 47 pattern-search-only files were read in full in this pass.

| File | Status |
|---|---|
| `api.almhdy24.com/.gitignore` | reviewed |
| `api.almhdy24.com/LICENSE` | skimmed (framework stub, licence text or empty placeholder) |
| `api.almhdy24.com/app/.htaccess` | reviewed |
| `api.almhdy24.com/app/Cloud/Ai.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Analytics.php` | reviewed |
| `api.almhdy24.com/app/Cloud/AppBackup.php` | reviewed |
| `api.almhdy24.com/app/Cloud/AppLifecycle.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Budget.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Connectors.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Control.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Crashes.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Data.php` | reviewed |
| `api.almhdy24.com/app/Cloud/DatabaseAdapter.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Db.php` | reviewed |
| `api.almhdy24.com/app/Cloud/DiskMeasurement.php` | reviewed |
| `api.almhdy24.com/app/Cloud/DiskUsage.php` | reviewed |
| `api.almhdy24.com/app/Cloud/EmailAdapter.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Fault.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Fcm.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Feedback.php` | reviewed |
| `api.almhdy24.com/app/Cloud/FeedbackAdmin.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Flags.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Health.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Idempotency.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Identity.php` | reviewed |
| `api.almhdy24.com/app/Cloud/LicenseAdmin.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Licensing.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Meter.php` | reviewed |
| `api.almhdy24.com/app/Cloud/MysqlStore.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Objects.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Owner.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Passwords.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Platform.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Projects.php` | reviewed |
| `api.almhdy24.com/app/Cloud/ProviderHttp.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Push.php` | reviewed |
| `api.almhdy24.com/app/Cloud/PushAdmin.php` | reviewed |
| `api.almhdy24.com/app/Cloud/ResendAdapter.php` | reviewed |
| `api.almhdy24.com/app/Cloud/ResendWebhook.php` | reviewed |
| `api.almhdy24.com/app/Cloud/SmtpAdapter.php` | reviewed |
| `api.almhdy24.com/app/Cloud/SqliteDatabase.php` | reviewed |
| `api.almhdy24.com/app/Cloud/StoragePolicy.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Store.php` | reviewed |
| `api.almhdy24.com/app/Cloud/TransactionalMail.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Trash.php` | reviewed |
| `api.almhdy24.com/app/Cloud/Trials.php` | reviewed |
| `api.almhdy24.com/app/Cloud/control-mysql.sql` | partial: header, first 11 tables, the app_lifecycle block; every table with a pid column is cross-checked against the Trash wipe list by a script and test/trash.php |
| `api.almhdy24.com/app/Cloud/control.sql` | reviewed |
| `api.almhdy24.com/app/Cloud/licensing.sql` | reviewed |
| `api.almhdy24.com/app/Cloud/platform.sql` | reviewed |
| `api.almhdy24.com/app/Cloud/project.sql` | reviewed |
| `api.almhdy24.com/app/Common.php` | reviewed |
| `api.almhdy24.com/app/Config/App.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Autoload.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Boot/development.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Boot/production.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Boot/testing.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/CURLRequest.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Cache.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Constants.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/ContentSecurityPolicy.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Cookie.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Cors.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Database.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/DocTypes.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Email.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Encryption.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Events.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Exceptions.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Feature.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Filters.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/ForeignCharacters.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Format.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Generators.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Honeypot.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Hostnames.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Images.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Kint.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Logger.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Migrations.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Mimes.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Modules.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Optimize.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Pager.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Paths.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Publisher.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Routes.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Routing.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Security.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Services.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Session.php` | reviewed (read in full; differs from or is checked against the framework template) |
| `api.almhdy24.com/app/Config/Toolbar.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/UserAgents.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/Validation.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/View.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Config/WorkerMode.php` | verified identical to the framework template (comment-stripped token diff against vendor/codeigniter4/framework/app/Config) |
| `api.almhdy24.com/app/Controllers/BaseController.php` | reviewed |
| `api.almhdy24.com/app/Controllers/Gateway.php` | reviewed |
| `api.almhdy24.com/app/Filters/.gitkeep` | skimmed (framework stub, licence text or empty placeholder) |
| `api.almhdy24.com/app/Helpers/.gitkeep` | skimmed (framework stub, licence text or empty placeholder) |
| `api.almhdy24.com/app/Language/.gitkeep` | skimmed (framework stub, licence text or empty placeholder) |
| `api.almhdy24.com/app/Language/en/Validation.php` | reviewed |
| `api.almhdy24.com/app/Libraries/.gitkeep` | skimmed (framework stub, licence text or empty placeholder) |
| `api.almhdy24.com/app/Models/.gitkeep` | skimmed (framework stub, licence text or empty placeholder) |
| `api.almhdy24.com/app/ThirdParty/.gitkeep` | skimmed (framework stub, licence text or empty placeholder) |
| `api.almhdy24.com/app/index.html` | skimmed (framework stub, licence text or empty placeholder) |
| `api.almhdy24.com/composer.json` | reviewed |
| `api.almhdy24.com/preflight.php` | reviewed |
| `api.almhdy24.com/public/.htaccess` | reviewed |
| `api.almhdy24.com/public/.user.ini` | reviewed |
| `api.almhdy24.com/public/index.php` | reviewed |
| `api.almhdy24.com/public/robots.txt` | reviewed |
| `api.almhdy24.com/spark` | skimmed (framework stub, licence text or empty placeholder) |
| `license-admin/.env.example` | reviewed |
| `license-admin/.gitignore` | reviewed |
| `license-admin/README.md` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/package.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/public/app.css` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/public/app.js` | reviewed |
| `license-admin/run-local.sh` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/scripts/check-syntax.js` | reviewed |
| `license-admin/scripts/gen-secret.js` | reviewed |
| `license-admin/scripts/hash-password.js` | reviewed |
| `license-admin/server.js` | reviewed |
| `license-admin/src/app.js` | reviewed |
| `license-admin/src/config.js` | reviewed |
| `license-admin/src/env.js` | reviewed |
| `license-admin/src/errors.js` | reviewed |
| `license-admin/src/format.js` | reviewed |
| `license-admin/src/forms.js` | reviewed |
| `license-admin/src/html.js` | reviewed |
| `license-admin/src/password.js` | reviewed |
| `license-admin/src/security.js` | reviewed |
| `license-admin/src/upstream.js` | reviewed |
| `license-admin/src/views.js` | reviewed |
| `license-admin/test/config.test.js` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/test/fake-upstream.js` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/test/helpers.js` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/test/live-check.js` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/test/mutations.test.js` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/test/pages.test.js` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/test/security.test.js` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `license-admin/test/smoke.test.js` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/package.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/src/Shell.vue` | reviewed |
| `panel.almhdy24.com/src/api.ts` | reviewed |
| `panel.almhdy24.com/src/appBackup.ts` | reviewed |
| `panel.almhdy24.com/src/cloudConfig.ts` | reviewed |
| `panel.almhdy24.com/src/components/AddAppWizard.vue` | reviewed |
| `panel.almhdy24.com/src/components/AuditList.vue` | reviewed |
| `panel.almhdy24.com/src/components/CodeBlock.vue` | reviewed |
| `panel.almhdy24.com/src/components/CommandPalette.vue` | reviewed |
| `panel.almhdy24.com/src/components/ConfigFiles.vue` | reviewed |
| `panel.almhdy24.com/src/components/CopyValue.vue` | reviewed |
| `panel.almhdy24.com/src/components/Dialog.vue` | reviewed |
| `panel.almhdy24.com/src/components/ErrorChip.vue` | reviewed |
| `panel.almhdy24.com/src/components/Grid.vue` | reviewed |
| `panel.almhdy24.com/src/components/Meter.vue` | reviewed |
| `panel.almhdy24.com/src/components/NavIcon.vue` | reviewed |
| `panel.almhdy24.com/src/components/OwnerSessions.vue` | reviewed |
| `panel.almhdy24.com/src/components/PushPanel.vue` | reviewed |
| `panel.almhdy24.com/src/components/Relogin.vue` | reviewed |
| `panel.almhdy24.com/src/components/ScopePicker.vue` | reviewed |
| `panel.almhdy24.com/src/components/Scopes.vue` | reviewed |
| `panel.almhdy24.com/src/components/SdkSnippets.vue` | reviewed |
| `panel.almhdy24.com/src/components/SecretDialog.vue` | reviewed |
| `panel.almhdy24.com/src/components/TrashPanel.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/Badge.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/Button.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/Card.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/CodeSnippet.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/EmptyState.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/Field.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/Icon.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/Illustration.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/InlineBanner.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/SegmentedControl.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/Sheet.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/Skeleton.vue` | reviewed |
| `panel.almhdy24.com/src/components/ui/Toast.vue` | reviewed |
| `panel.almhdy24.com/src/components/useSheetFocus.ts` | reviewed |
| `panel.almhdy24.com/src/disk.ts` | reviewed |
| `panel.almhdy24.com/src/feedback.ts` | reviewed |
| `panel.almhdy24.com/src/firebase.css` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/src/format.ts` | reviewed |
| `panel.almhdy24.com/src/index.html` | reviewed |
| `panel.almhdy24.com/src/labels.ts` | skimmed (text tables of labels and messages; scanned for markup, links and secrets) |
| `panel.almhdy24.com/src/main.ts` | reviewed |
| `panel.almhdy24.com/src/messages.ts` | skimmed (text tables of labels and messages; scanned for markup, links and secrets) |
| `panel.almhdy24.com/src/pages/Activity.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Ai.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Analytics.vue` | reviewed |
| `panel.almhdy24.com/src/pages/AppBackups.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Apps.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Config.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Database.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Email.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Feedback.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Keys.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Licenses.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Login.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Notifications.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Overview.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Providers.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Resources.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Settings.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Usage.vue` | reviewed |
| `panel.almhdy24.com/src/push.ts` | reviewed |
| `panel.almhdy24.com/src/style.css` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/src/theme.ts` | reviewed |
| `panel.almhdy24.com/src/ui.css` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/static/.htaccess` | reviewed |
| `panel.almhdy24.com/static/404.css` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/static/404.html` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/static/OFL.txt` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/static/robots.txt` | reviewed |
| `panel.almhdy24.com/test/ui/fixtures/empty-project.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/test/ui/fixtures/errors-warnings.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/test/ui/fixtures/full.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/test/ui/fixtures/minimal.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/test/ui/fixtures/missing-fields.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/test/ui/fixtures/no-apps.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/test/ui/fixtures/paused.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/test/ui/run.mjs` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/test/ui/text.mjs` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/tsconfig.json` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `panel.almhdy24.com/vite.config.ts` | reviewed |
| `sdk/dart/README.md` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/lib/elmahdi_cloud.dart` | reviewed |
| `sdk/dart/lib/elmahdi_cloud_app.dart` | reviewed |
| `sdk/dart/lib/elmahdi_cloud_auth.dart` | reviewed |
| `sdk/dart/lib/elmahdi_cloud_backup.dart` | reviewed |
| `sdk/dart/lib/elmahdi_cloud_feedback.dart` | reviewed |
| `sdk/dart/lib/elmahdi_cloud_push.dart` | reviewed |
| `sdk/dart/pubspec.yaml` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/test/app.dart` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/test/auth.dart` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/test/backup.dart` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/test/config.dart` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/test/feedback.dart` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/test/licenses.dart` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/test/live.dart` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/test/push.dart` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `sdk/dart/test/storage.dart` | skimmed (style, text, fixture, lock or test file; license-admin tests were run, 42 pass) |
| `api.almhdy24.com/app/Cloud/ClientInfo.php` | reviewed (written in this audit; covered by its own test) |
| `api.almhdy24.com/app/Cloud/BackupDownload.php` | reviewed (written in this audit; covered by its own test) |
| `api.almhdy24.com/app/Cloud/migrations/2026-12-21-app-lifecycle.mysql.sql` | reviewed (written in this audit; covered by its own test) |
| `api.almhdy24.com/app/Cloud/migrations/2026-12-21-app-lifecycle.rollback.mysql.sql` | reviewed (written in this audit; covered by its own test) |
| `tools/backup-source.sh` | reviewed (written in this audit; covered by its own test) |
| `test/client-info.php` | reviewed (written in this audit; covered by its own test) |
| `test/backup-download.php` | reviewed (written in this audit; covered by its own test) |
| `test/migrations.php` | reviewed (written in this audit; covered by its own test) |
| `test/backup-source.sh` | reviewed (written in this audit; covered by its own test) |
| `tools/zip-guard.py` | reviewed (written in this audit; covered by its own test) |
| `tools/split-plesk-release.py` | reviewed (written in this audit; covered by its own test) |
| `tools/recover-owner.php` | reviewed (written in this audit; covered by its own test) |
| `tools/purge-idempotency.php` | reviewed (written in this audit; covered by its own test) |
| `test/zip-guard.py` | reviewed (written in this audit; covered by its own test) |
| `test/recover-owner.php` | reviewed (written in this audit; covered by its own test) |
| `docs/RECOVERY.md` | reviewed (written in this audit; covered by its own test) |
| `tools/make-plesk-release` | partial: read with lines cut at 200 to 220 columns; the longest line is 314 |
| `tools/init.php` | reviewed |
