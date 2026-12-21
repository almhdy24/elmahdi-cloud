# Lab setup

**Already configured on api.almhdy24.com?** Run `node lab/server.js` and open http://127.0.0.1:8787/. Follow [Test your existing remote app](LAB.md#test-your-existing-remote-app). Skip the sandbox instructions below.

Run from ~/projects/elmahdi-fresh. Use Node 22.12+ or 24 and the repo's PHP dependencies with SQLite, mbstring and fileinfo installed. No npm install, build, dotenv or config edit. All commands here are for local development.

## Offline API

1. Check whether private/local/cloud/owner.php already exists without printing it. Only on a fresh installation, run `php tools/init.php local sandbox Sandbox`. The existing initializer creates private local login material and an unused project named sandbox with a prod slug in the local database (tools/init.php:10–24). Lab never selects that slug. Never delete an existing private directory to repeat setup.
2. In one Termux session start only the API portion of tools/serve.sh. The full script also starts the console on the Lab port.

```sh
cd ~/projects/elmahdi-fresh/api.almhdy24.com
umask 077
EC_PREVIEW=local env 'app.baseURL=http://127.0.0.1:8788/' 'app.forceGlobalSecureRequests=false' php -S 127.0.0.1:8788 -t public public/index.php
```

3. In another session run the following commands.

```sh
cd ~/projects/elmahdi-fresh
node lab/server.js
```

4. Open http://127.0.0.1:8787/advanced on this phone. An alternative port is `node lab/server.js 8791` or `LAB_PORT=8791 node lab/server.js`. Use 127.0.0.1 exactly. If the console is running on 8787 use the alternative. Do not share the origin with another app when saving credentials.
5. In a private terminal at the repo root, run `php tools/local.php` for the existing local password and rotating code. Stop it with Ctrl+C. In Lab keep **Local**, **waraqatak**, **waraqatak-lab**. Enter the password and fresh code, then **Owner login**. Wait for a new code if the console already consumed this one. Owner authentication uses a session, with password rechecks for sensitive operations. A known raw session value can also be entered in **Owner session value**. No independent admin API key exists.
6. Press **Seed Local**. The browser seed script lab/public/seed.mjs uses only HTTP 127.0.0.1 and test. It creates the missing test environment with core services, then one isolated Android app and a one-day trial policy for a newly created app with licenses enabled. Registration issues its public key. It leaves existing apps and existing environment settings alone. A missing initial view is expected only for 404 unknown_project. For existing apps supply the public key yourself or issue a fresh one. See the keys section below.
7. Press **Create server key** and confirm. Creation and login update the current profile. Save a copy under another profile name before replacing credentials. Keep R2 unchecked and AI blank for offline runs. SQLite stores both app data and local files. No external provider is needed for the offline paths.

## Console setup on an authorized Test installation

No remote service is assumed to exist. Do not point the Lab at a live deployment for setup. Confirm the API origin and that the console belongs to the intended test installation.

1. Sign in to the owner console with password and authenticator code. In the project picker select **waraqatak**. Select **Test** if present. If missing, click **Add environment**, choose project **waraqatak**, environment **test · experiments**, fill the optional description, then **Add environment**. Confirm the selected slug is test. See panel.almhdy24.com/src/components/ScopePicker.vue:22–30 and Shell.vue:190–198.
2. Open **Project settings**. In **Services**, enable **Authentication**, **Remote Config**, **Database**, **Storage** and **Licenses** on this dedicated test environment. Set local quota to 5 MiB or higher. Click **Save changes** and confirm. Keep the environment enabled and registration open for disposable accounts. Do not change a shared environment without reviewing its other apps.
3. Open **Apps**. If waraqatak-lab exists, reuse it. Otherwise click **Add app** (or **Add your first app**) → **Use the full form**. Enter name and ID **waraqatak-lab**, platform **Android**, package **com.waraqatak.lab**. Keep enabled and leave both sharing options off. Set daily requests to 1500, mail to 3, AI requests to 3 and AI budget to 1000 in API units, or keep AI off. Enable local storage with 5 MiB and select local as default. Enable R2 with 5 MiB only if wanted. Tick both read/write permissions of each enabled backend.
4. Select the remaining app permissions listed below. Enter the owner password and click **Register app**. Copy the one-time public key before closing. The app form lives in pages/Apps.vue:45–68. No SDK file is needed.
5. For trials, in Lab use **Owner → trial-settings** on this Test app with its prefilled example and confirm. Skip if trials should remain disabled.

## Keys

App permissions for a full setup include the following public scopes.

```text
config.read flags.read notices.read events.write crash.write auth.start
documents.read documents.write files.read files.write licenses.use
push.register feedback.write backup.use ai.use
```

Also enable mail.send and licenses.manage at app level for the server key. Add objects.read and objects.write only for R2. The Lab seed allows R2 scopes but installs no connector.

In **API keys → Create key** choose **waraqatak-lab**, **Public** or **Server (secret)**, tick the permitted scopes, enter the owner password and press **Create key**. For server select documents.read, documents.write, files.read, files.write, licenses.manage, mail.send, ai.use and config.read plus objects.read and objects.write if enabled. Copy the result immediately (pages/Keys.vue:24–33). In Lab select the exact target before pasting. Use **Apps & keys → Issue key** to customize the list if the full server preset exceeds the app permissions. A server key belongs only in a private test environment. A public key cannot manage licenses or send mail.

The remote presets share the repo's documented API origin and select different URL slugs. For another trusted HTTPS origin, use **Add an API origin**, approve it and select it. An added origin lasts until the Node process stops. A remote owner endpoint must accept the console Origin configured in Gateway.php:129. Web app keys require their registered HTTPS Origin. Server calls omit it.
