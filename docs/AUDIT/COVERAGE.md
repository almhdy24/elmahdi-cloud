# Coverage

Status of every source file in scope (vendor, node_modules, build output, framework `system/`, error views, lock files and images excluded).
`reviewed` = read in full; `partial` = only the named part was read; `not started` = not read. Findings are in `FINDINGS.md` (the file column there is the proof).

Totals: **17 reviewed**, **17 partial**, **210 not started** of 244 files.

The audit is therefore **not complete**: see `PROGRESS.md` for the order to continue.

| File | Status |
|---|---|
| `api.almhdy24.com/.gitignore` | not started |
| `api.almhdy24.com/LICENSE` | not started |
| `api.almhdy24.com/app/.htaccess` | not started |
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
| `api.almhdy24.com/app/Cloud/control-mysql.sql` | not started |
| `api.almhdy24.com/app/Cloud/control.sql` | not started |
| `api.almhdy24.com/app/Cloud/licensing.sql` | not started |
| `api.almhdy24.com/app/Cloud/platform.sql` | not started |
| `api.almhdy24.com/app/Cloud/project.sql` | not started |
| `api.almhdy24.com/app/Common.php` | not started |
| `api.almhdy24.com/app/Config/App.php` | partial: proxyIPs, baseURL, forceGlobalSecureRequests |
| `api.almhdy24.com/app/Config/Autoload.php` | not started |
| `api.almhdy24.com/app/Config/Boot/development.php` | not started |
| `api.almhdy24.com/app/Config/Boot/production.php` | not started |
| `api.almhdy24.com/app/Config/Boot/testing.php` | not started |
| `api.almhdy24.com/app/Config/CURLRequest.php` | not started |
| `api.almhdy24.com/app/Config/Cache.php` | not started |
| `api.almhdy24.com/app/Config/Constants.php` | not started |
| `api.almhdy24.com/app/Config/ContentSecurityPolicy.php` | not started |
| `api.almhdy24.com/app/Config/Cookie.php` | not started |
| `api.almhdy24.com/app/Config/Cors.php` | not started |
| `api.almhdy24.com/app/Config/Database.php` | not started |
| `api.almhdy24.com/app/Config/DocTypes.php` | not started |
| `api.almhdy24.com/app/Config/Email.php` | not started |
| `api.almhdy24.com/app/Config/Encryption.php` | not started |
| `api.almhdy24.com/app/Config/Events.php` | not started |
| `api.almhdy24.com/app/Config/Exceptions.php` | not started |
| `api.almhdy24.com/app/Config/Feature.php` | not started |
| `api.almhdy24.com/app/Config/Filters.php` | partial: forcehttps only |
| `api.almhdy24.com/app/Config/ForeignCharacters.php` | not started |
| `api.almhdy24.com/app/Config/Format.php` | not started |
| `api.almhdy24.com/app/Config/Generators.php` | not started |
| `api.almhdy24.com/app/Config/Honeypot.php` | not started |
| `api.almhdy24.com/app/Config/Hostnames.php` | not started |
| `api.almhdy24.com/app/Config/Images.php` | not started |
| `api.almhdy24.com/app/Config/Kint.php` | not started |
| `api.almhdy24.com/app/Config/Logger.php` | not started |
| `api.almhdy24.com/app/Config/Migrations.php` | not started |
| `api.almhdy24.com/app/Config/Mimes.php` | not started |
| `api.almhdy24.com/app/Config/Modules.php` | not started |
| `api.almhdy24.com/app/Config/Optimize.php` | not started |
| `api.almhdy24.com/app/Config/Pager.php` | not started |
| `api.almhdy24.com/app/Config/Paths.php` | not started |
| `api.almhdy24.com/app/Config/Publisher.php` | not started |
| `api.almhdy24.com/app/Config/Routes.php` | reviewed |
| `api.almhdy24.com/app/Config/Routing.php` | not started |
| `api.almhdy24.com/app/Config/Security.php` | not started |
| `api.almhdy24.com/app/Config/Services.php` | not started |
| `api.almhdy24.com/app/Config/Session.php` | not started |
| `api.almhdy24.com/app/Config/Toolbar.php` | not started |
| `api.almhdy24.com/app/Config/UserAgents.php` | not started |
| `api.almhdy24.com/app/Config/Validation.php` | not started |
| `api.almhdy24.com/app/Config/View.php` | not started |
| `api.almhdy24.com/app/Config/WorkerMode.php` | not started |
| `api.almhdy24.com/app/Controllers/BaseController.php` | not started |
| `api.almhdy24.com/app/Controllers/Gateway.php` | reviewed |
| `api.almhdy24.com/app/Filters/.gitkeep` | not started |
| `api.almhdy24.com/app/Helpers/.gitkeep` | not started |
| `api.almhdy24.com/app/Language/.gitkeep` | not started |
| `api.almhdy24.com/app/Language/en/Validation.php` | not started |
| `api.almhdy24.com/app/Libraries/.gitkeep` | not started |
| `api.almhdy24.com/app/Models/.gitkeep` | not started |
| `api.almhdy24.com/app/ThirdParty/.gitkeep` | not started |
| `api.almhdy24.com/app/index.html` | not started |
| `api.almhdy24.com/composer.json` | not started |
| `api.almhdy24.com/preflight.php` | reviewed |
| `api.almhdy24.com/public/.htaccess` | not started |
| `api.almhdy24.com/public/.user.ini` | not started |
| `api.almhdy24.com/public/index.php` | not started |
| `api.almhdy24.com/public/robots.txt` | not started |
| `api.almhdy24.com/spark` | not started |
| `license-admin/.env.example` | not started |
| `license-admin/.gitignore` | not started |
| `license-admin/README.md` | not started |
| `license-admin/package.json` | not started |
| `license-admin/public/app.css` | not started |
| `license-admin/public/app.js` | not started |
| `license-admin/run-local.sh` | not started |
| `license-admin/scripts/check-syntax.js` | not started |
| `license-admin/scripts/gen-secret.js` | not started |
| `license-admin/scripts/hash-password.js` | not started |
| `license-admin/server.js` | not started |
| `license-admin/src/app.js` | not started |
| `license-admin/src/config.js` | not started |
| `license-admin/src/env.js` | not started |
| `license-admin/src/errors.js` | not started |
| `license-admin/src/format.js` | not started |
| `license-admin/src/forms.js` | not started |
| `license-admin/src/html.js` | not started |
| `license-admin/src/password.js` | not started |
| `license-admin/src/security.js` | not started |
| `license-admin/src/upstream.js` | not started |
| `license-admin/src/views.js` | not started |
| `license-admin/test/config.test.js` | not started |
| `license-admin/test/fake-upstream.js` | not started |
| `license-admin/test/helpers.js` | not started |
| `license-admin/test/live-check.js` | not started |
| `license-admin/test/mutations.test.js` | not started |
| `license-admin/test/pages.test.js` | not started |
| `license-admin/test/security.test.js` | not started |
| `license-admin/test/smoke.test.js` | not started |
| `panel.almhdy24.com/package.json` | not started |
| `panel.almhdy24.com/src/Shell.vue` | not started |
| `panel.almhdy24.com/src/api.ts` | partial: change() |
| `panel.almhdy24.com/src/appBackup.ts` | not started |
| `panel.almhdy24.com/src/cloudConfig.ts` | not started |
| `panel.almhdy24.com/src/components/AddAppWizard.vue` | not started |
| `panel.almhdy24.com/src/components/AuditList.vue` | not started |
| `panel.almhdy24.com/src/components/CodeBlock.vue` | not started |
| `panel.almhdy24.com/src/components/CommandPalette.vue` | not started |
| `panel.almhdy24.com/src/components/ConfigFiles.vue` | not started |
| `panel.almhdy24.com/src/components/CopyValue.vue` | not started |
| `panel.almhdy24.com/src/components/Dialog.vue` | partial: script block |
| `panel.almhdy24.com/src/components/ErrorChip.vue` | not started |
| `panel.almhdy24.com/src/components/Grid.vue` | not started |
| `panel.almhdy24.com/src/components/Meter.vue` | not started |
| `panel.almhdy24.com/src/components/NavIcon.vue` | not started |
| `panel.almhdy24.com/src/components/OwnerSessions.vue` | not started |
| `panel.almhdy24.com/src/components/PushPanel.vue` | not started |
| `panel.almhdy24.com/src/components/Relogin.vue` | not started |
| `panel.almhdy24.com/src/components/ScopePicker.vue` | not started |
| `panel.almhdy24.com/src/components/Scopes.vue` | not started |
| `panel.almhdy24.com/src/components/SdkSnippets.vue` | not started |
| `panel.almhdy24.com/src/components/SecretDialog.vue` | not started |
| `panel.almhdy24.com/src/components/TrashPanel.vue` | not started |
| `panel.almhdy24.com/src/components/ui/Badge.vue` | not started |
| `panel.almhdy24.com/src/components/ui/Button.vue` | not started |
| `panel.almhdy24.com/src/components/ui/Card.vue` | not started |
| `panel.almhdy24.com/src/components/ui/CodeSnippet.vue` | not started |
| `panel.almhdy24.com/src/components/ui/EmptyState.vue` | not started |
| `panel.almhdy24.com/src/components/ui/Field.vue` | not started |
| `panel.almhdy24.com/src/components/ui/Icon.vue` | not started |
| `panel.almhdy24.com/src/components/ui/Illustration.vue` | not started |
| `panel.almhdy24.com/src/components/ui/InlineBanner.vue` | not started |
| `panel.almhdy24.com/src/components/ui/SegmentedControl.vue` | not started |
| `panel.almhdy24.com/src/components/ui/Sheet.vue` | not started |
| `panel.almhdy24.com/src/components/ui/Skeleton.vue` | not started |
| `panel.almhdy24.com/src/components/ui/Toast.vue` | not started |
| `panel.almhdy24.com/src/components/useSheetFocus.ts` | not started |
| `panel.almhdy24.com/src/disk.ts` | not started |
| `panel.almhdy24.com/src/feedback.ts` | not started |
| `panel.almhdy24.com/src/firebase.css` | not started |
| `panel.almhdy24.com/src/format.ts` | not started |
| `panel.almhdy24.com/src/index.html` | not started |
| `panel.almhdy24.com/src/labels.ts` | not started |
| `panel.almhdy24.com/src/main.ts` | not started |
| `panel.almhdy24.com/src/messages.ts` | partial: first 30 lines |
| `panel.almhdy24.com/src/pages/Activity.vue` | not started |
| `panel.almhdy24.com/src/pages/Ai.vue` | not started |
| `panel.almhdy24.com/src/pages/Analytics.vue` | not started |
| `panel.almhdy24.com/src/pages/AppBackups.vue` | not started |
| `panel.almhdy24.com/src/pages/Apps.vue` | reviewed |
| `panel.almhdy24.com/src/pages/Config.vue` | not started |
| `panel.almhdy24.com/src/pages/Database.vue` | not started |
| `panel.almhdy24.com/src/pages/Email.vue` | not started |
| `panel.almhdy24.com/src/pages/Feedback.vue` | not started |
| `panel.almhdy24.com/src/pages/Keys.vue` | not started |
| `panel.almhdy24.com/src/pages/Licenses.vue` | not started |
| `panel.almhdy24.com/src/pages/Login.vue` | not started |
| `panel.almhdy24.com/src/pages/Notifications.vue` | not started |
| `panel.almhdy24.com/src/pages/Overview.vue` | not started |
| `panel.almhdy24.com/src/pages/Providers.vue` | not started |
| `panel.almhdy24.com/src/pages/Resources.vue` | not started |
| `panel.almhdy24.com/src/pages/Settings.vue` | not started |
| `panel.almhdy24.com/src/pages/Usage.vue` | not started |
| `panel.almhdy24.com/src/push.ts` | not started |
| `panel.almhdy24.com/src/style.css` | not started |
| `panel.almhdy24.com/src/theme.ts` | not started |
| `panel.almhdy24.com/src/ui.css` | not started |
| `panel.almhdy24.com/static/.htaccess` | not started |
| `panel.almhdy24.com/static/404.css` | not started |
| `panel.almhdy24.com/static/404.html` | not started |
| `panel.almhdy24.com/static/OFL.txt` | not started |
| `panel.almhdy24.com/static/robots.txt` | not started |
| `panel.almhdy24.com/test/ui/fixtures/empty-project.json` | not started |
| `panel.almhdy24.com/test/ui/fixtures/errors-warnings.json` | not started |
| `panel.almhdy24.com/test/ui/fixtures/full.json` | not started |
| `panel.almhdy24.com/test/ui/fixtures/minimal.json` | not started |
| `panel.almhdy24.com/test/ui/fixtures/missing-fields.json` | not started |
| `panel.almhdy24.com/test/ui/fixtures/no-apps.json` | not started |
| `panel.almhdy24.com/test/ui/fixtures/paused.json` | not started |
| `panel.almhdy24.com/test/ui/run.mjs` | not started |
| `panel.almhdy24.com/test/ui/text.mjs` | not started |
| `panel.almhdy24.com/tsconfig.json` | not started |
| `panel.almhdy24.com/vite.config.ts` | not started |
| `sdk/dart/README.md` | not started |
| `sdk/dart/lib/elmahdi_cloud.dart` | not started |
| `sdk/dart/lib/elmahdi_cloud_app.dart` | not started |
| `sdk/dart/lib/elmahdi_cloud_auth.dart` | not started |
| `sdk/dart/lib/elmahdi_cloud_backup.dart` | not started |
| `sdk/dart/lib/elmahdi_cloud_feedback.dart` | not started |
| `sdk/dart/lib/elmahdi_cloud_push.dart` | not started |
| `sdk/dart/pubspec.yaml` | not started |
| `sdk/dart/test/app.dart` | not started |
| `sdk/dart/test/auth.dart` | not started |
| `sdk/dart/test/backup.dart` | not started |
| `sdk/dart/test/config.dart` | not started |
| `sdk/dart/test/feedback.dart` | not started |
| `sdk/dart/test/licenses.dart` | not started |
| `sdk/dart/test/live.dart` | not started |
| `sdk/dart/test/push.dart` | not started |
| `sdk/dart/test/storage.dart` | not started |
