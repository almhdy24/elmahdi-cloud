# Panel update on Plesk

This is a static panel update for an existing compatible API. A first installation also needs API provisioning following docs/DEPLOY-PLESK.md. Keep the existing API, credentials and data untouched.

## Before uploading

1. Verify the checksum below with sha256sum. Back up the current panel root including hidden .htaccess, index.html, assets and any hosting-specific files to private storage outside the web root. Save the current Plesk domain and cache settings. Verify the backup opens.
2. Confirm HTTPS for panel.almhdy24.com and api.almhdy24.com. Under Websites & Domains → panel.almhdy24.com → Hosting Settings set Document root to panel.almhdy24.com. The absolute directory is /home/almhdy24.com/panel.almhdy24.com/.
3. In Apache & nginx Settings disable Smart static files processing and Serve static files directly by nginx if present, then apply. Alternatively preserve the equivalent nginx directives in section 7 of docs/DEPLOY-PLESK.md. Apache must honor .htaccess for CSP, HSTS, cache and dotfile denial.

## Upload

1. In Websites & Domains → Files open the panel directory. Upload only the named ZIP. Choose Extract Files into that directory and allow replacement of the panel files. Keep unrelated hosting files intact. Delete the uploaded ZIP immediately afterwards.
2. Confirm index.html, .htaccess and assets/ are directly in the panel root. Use directories 755 and files 644. No Node process, subfolder or hash rewrite is needed.
3. Purge cached HTML at any proxy. Check that / and index.html return Cache-Control no-cache and hashed JS, CSS and WOFF2 fonts return public, max-age=31536000, immutable. The shipped Apache rule also covers 404.css and leaves fallback WOFF caching to server defaults. Check CSP, HSTS, JS MIME type, denied .htaccess and absence of source maps.

## Smoke test

- Sign in over HTTPS, open Overview and refresh a bookmarked hash URL. Check the selected project and environment.
- In a test environment only, open Feedback, inspect a sample ticket and send a reply to your own test ticket. Verify the reply after reopening. Avoid notifying real users.
- Open Notifications → Push → Devices and copy a full installation ID. Open In-app messages → Publish message, focus the body, then cancel.
- Check the last control above the phone navigation. Confirm the production warning without making production changes.

## Rollback

If loading, login or smoke checks fail, restore the previous panel files including assets and hidden files from the backup, remove files unique to this upload, and restore previous Plesk settings. Purge cached HTML, hard reload and repeat login and Overview checks. A static rollback cannot undo a sent reply.

## Verified Plesk upload

Use `release/plesk/panel.almhdy24.com-plesk.zip` (289,256 bytes, 44 files). Its files match the original build. The archive stores files as 644 and the assets directory as 755. Verify with `cd release/plesk && sha256sum -c SHA256SUMS`.

SHA-256 `72a2cfcfb576624a5e01b1f164913145b056a388ae76ed616fe0155a927ff2d0`

## Original build archive

- File `panel-almhdy24-20261221-0248.zip`
- Size 289,077 bytes
- 44 files
- SHA-256 `8b4deee90179d7b2f80a800e1e1f60e5f9c3fd51a9562abaf1a98fa05bb5edf9`
