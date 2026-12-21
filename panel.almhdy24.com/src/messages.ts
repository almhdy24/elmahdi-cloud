// Error code -> "what happened. How to fix it." The raw code and HTTP status are shown next to it as a chip (ErrorChip.vue).
export const errors:Record<string,string>={
 // session and request
 credentials:'Wrong password or one-time code. Use a fresh code and try again.',session:'Your session expired. Sign in again.',
 request:'The server rejected the request. Refresh the page and try again.',origin:'This origin is not allowed. Open the console from its own domain.',
 too_many:'Rate limit reached. Wait a minute and try again.',busy:'The server is busy. Try again in a few seconds.',unavailable:'The server is temporarily unavailable. Try again shortly.',
 not_initialized:'The platform is not set up on the server. Run php tools/init.php there, then reload.',unknown_action:'Unknown action. Refresh the page and try again.',
 too_large:'The request is larger than the limit. Reduce its size and try again.',invalid_json:'The JSON is not valid. Check its syntax.',invalid_input:'A value is missing or invalid. Check the fields.',
 budget_max:'That is above the maximum allowed for this app. The maximum is computed from your hosting quota in Usage and disk, Storage budget.',disk_low:'The server disk is almost full, so uploads are refused for now. Free space or move files to Cloudflare R2.',quota_required:'Enter a hosting quota (or set one in Usage and disk) before turning the budget on.',budget_schema_outdated:'The console database needs the storage budget migration (migrations/2026-12-22-storage-budget.mysql.sql in phpMyAdmin). Nothing else is affected.',stale:'This revision is out of date. Refresh the page and try again.',duplicate:'That ID is already in use. Choose another.',not_found:'Not found. Refresh the page.',
 invalid_operation:'This operation is not supported here.',invalid_version:'The version is not valid. Use a format like 1.2.0.',
 // ids and projects
 invalid_id:'An ID uses lowercase letters, digits and hyphens, and starts with a letter.',unknown_project:'The project or environment does not exist. Pick one from the list.',
 app_archived:'This app is archived. Restore it in Apps first.',not_archived:'This app is not archived.',archive_first:'Archive the app first.',delete_first:'Request the deletion first, then wait for the retention period.',confirmation_mismatch:'The App ID you typed does not match. Type it exactly.',retention_not_over:'The 7 day retention period is not over yet.',remote_files_remain:'This app still has files at a storage provider. Delete them in Objects first.',
 project_limit:'You reached the limit of 12 environments. Delete one before adding another.',unknown_app:'The app does not exist or is suspended.',app_limit:'You reached the limit of 16 apps.',
 invalid_origin:'The origin must be HTTPS with no path.',native_origin:'Origin applies to Web apps only. Leave it empty for other platforms.',
 invalid_package:'The package name is not valid. Example: com.example.app.',invalid_bundle:'The bundle ID is not valid. Example: com.example.app.',
 invalid_limit:'A limit is not valid. Check the values and ranges.',sharing_requires_auth:'Sharing Database requires sharing Authentication.',
 // keys and scopes
 invalid_scope:'This scope is not allowed for this key type. Pick from the list.',key_limit:'You reached the limit of 64 keys. Revoke an old one.',unknown_key:'The key does not exist or is already revoked.',
 denied:'The app does not have the required scope. Add it in Apps.',disabled:'This service is off in this environment. Turn it on in Project settings.',
 // config
 invalid_flags:'The flag list is not valid: up to 100 flags, each with a key, type and default.',invalid_key:'A key uses lowercase letters, digits and underscores, and must not hold secrets.',
 invalid_rule:'The targeting rule is not valid. Check platform, versions and percentage.',invalid_type:'The value does not match the type.',unknown_revision:'This revision does not exist.',
 // database
 invalid_schema:'The schema is not valid. Check field names and types.',invalid_document:'The document does not match the schema.',invalid_index:'The index is not valid: up to 4 fields of a simple type.',
 invalid_filter:'The filter does not match the collection fields.',schema_in_use:'A schema cannot change once documents exist. Create a new collection.',
 unknown_collection:'The collection does not exist.',collection_limit:'You reached the limit of 100 collections.',
 // licenses
 invalid_features:'Feature names use lowercase letters. Separate them with commas.',invalid_user:'The user does not exist or is suspended.',seat_limit:'All seats are taken. Free a device first.',
 invalid_seats:'Seats must be from 1 to 25.',pin_single_device:'Pinning needs a single device (seats = 1).',fingerprint_required:'Enter the fingerprint: 64 lowercase hex characters.',
 remove_guards:'Remove the license policy in Licenses first.',auth_required:'Turn on Authentication first.',inactive_license:'The license is expired or revoked.',
 invalid_duration:'Duration must be from 1 to 3650 days.',
 trial_disabled:'Free trials are off for this app. Turn them on in Licenses, Free trials.',invalid_trial:'The trial length must be a whole number from 1 to 90 days.',
 unknown_trial:'That trial does not exist or was already reset.',unknown_license:'That license does not exist in this app.',
 idempotency_required:'Send an Idempotency-Key header (8 to 64 letters, digits, _ or -) with this request.',invalid_idempotency_key:'The Idempotency-Key is not valid. Use 8 to 64 letters, digits, _ or -.',
 idempotency_mismatch:'That Idempotency-Key was already used with a different request. Use a new key.',in_progress:'A request with that Idempotency-Key is still running. Retry in a few seconds.',
 claimed:'This license already belongs to a user, so it has no code to issue.',permanent:'A permanent license cannot be extended.',already_bound:'This device is already bound to the license.',
 invalid_invite:'The code is wrong, used, expired or replaced. Ask for a new code.',hardware_mismatch:'This device does not match the fingerprint the license is pinned to.',
 installation_required:'The installation key is missing or not 64 lowercase hex characters.',license_required:'A license with the needed feature is required.',daily_limit:'A daily limit for this app was reached (requests, or push messages and recipients). Try again after 00:00 UTC.',
 server_only:'Use a server key from your server, not from a browser.',
 // backup and disk
 pause_first:'Pause the environment before restoring.',wrong_digest:'The digest does not match any saved backup.',backup_failed:'Backup failed. Nothing changed.',
 restore_failed:'Restore failed. The current data is unchanged.',checksum_mismatch:'The checksum does not match. Nothing was restored.',
 backup_exists:'A backup with that name exists. Try again.',below_usage:'The quota is below current usage. Raise it or delete files.',
 invalid_budget:'The budget is not valid. The critical level must be above the warning level.',disk_busy:'A disk measurement is running. Try again shortly.',
 store_missing:'The data of this environment is missing on the server. If you just set up the console database, import control-mysql.sql in Plesk, Databases, phpMyAdmin, Import. Otherwise restore a backup in Activity and backups.',invalid_store:'The data of this environment is damaged or from another version. Restore a backup in Activity and backups.',
 invalid_range:'The range must fall within the last 30 days (UTC).',
 // providers, mail, ai
 vault_unavailable:'The secret vault is unavailable. Check openssl and the secret key on the server.',missing_secret:'Enter the provider secret.',secret_required:'Enter the provider credentials.',
 invalid_secret:'The secret is not valid. Paste the whole value exactly as given. For Firebase, paste the whole JSON file.',invalid_provider:'The provider settings are not valid.',connector_disabled:'The provider is disabled. Turn it on in Providers.',
 invalid_bucket:'Check the account ID (32 hex characters) and the bucket name.',bucket_in_use:'Do not change the bucket while it holds files.',invalid_email:'The email address is not valid.',
 invalid_template:'The template variables are not valid. Put {{code}} in the text only.',route_limit:'You reached the limit of AI routes.',notice_limit:'You reached the limit of 500 messages.',
 provider_unavailable:'Could not reach the provider. Try again shortly.',provider_transient:'The provider is busy. Try again.',
 provider_response:'The provider reply was not understood. Check its settings.',curl_unavailable:'The curl extension is not enabled on the server.',
 sigv4_unavailable:'curl on the server has no SigV4 support, so R2 cannot work. Update PHP or curl.',mail_failed:'Sending the email failed. Check the provider settings.',
 invalid_backends:'The allowed storage backends are not valid.',invalid_storage_default:'The default storage must be one of the allowed backends.',
 refresh_reuse:'A refresh token was reused, so every session of that account was ended.',
 // trash
 project_trashed:'This environment is in Trash. Restore it from Project settings, Trash.',trashed:'That name belongs to an environment in Trash. Restore it or delete it permanently first.',
 already_trashed:'It is already in Trash. Open Project settings, Trash to restore it.',not_trashed:'It is not in Trash. Move it to Trash before deleting it permanently.',too_soon:'It was moved to Trash less than a minute ago. Wait a moment, then delete it permanently.',
 purging:'A permanent delete already started for this item. Finish it; it cannot be restored.',wrong_confirmation:'The typed name does not match. Type it exactly as shown.',
 schema_outdated:'The console database needs one change before Trash works. In Plesk, Databases, phpMyAdmin, SQL tab, run the ALTER TABLE projects statement from docs/DEPLOY-PLESK.md step 3b (it is also shown in Project settings, Trash), then try again.',purge_failed:'A file could not be removed. Nothing else was deleted. Try again.',
 // push
 invalid_token:'The push token is not valid.',invalid_platform:'The platform must be android, ios, web or macos.',invalid_locale:'The locale is not valid. Example: ar-SD.',
 invalid_topic:'A topic uses lowercase letters, digits, hyphens and underscores, starts with a letter and holds no personal data or long numbers.',
 topic_limit:'An installation can follow at most 20 topics.',not_registered:'This device has no registered push token yet.',device_limit:'This app reached its limit of 5000 push devices. Remove stale devices in Push, Devices.',
 invalid_audience:'The audience is not valid. Check the type and its value.',invalid_push:'The message is not valid. Check the title, body, lifetime and priority against their limits.',
 invalid_push_data:'The data is not valid: up to 20 keys, text values, 1800 bytes in total, and no reserved keys.',invalid_push_link:'The link must look like https://example.com/page or myapp://page.',
 empty_audience:'No device matches this audience, so nothing was sent.',audience_too_large:'This audience is larger than one send can cover (5000 devices). Narrow it with a topic, platform or version range.',
 push_not_found:'That message does not exist.',push_finished:'That send already finished or was cancelled.',
 fcm_auth:'Firebase refused the service account. Upload a new key in Providers and use Test.',fcm_denied:'Firebase denied the request. Enable the Firebase Cloud Messaging API for the project and check the service account role.',
 fcm_rejected:'Firebase rejected the message. Check the title, body and data.',fcm_unreachable:'Firebase could not be reached. Try again shortly.',
 // feedback
 invalid_feedback:'The message is empty or contains characters that are not allowed.',message_too_long:'The message is longer than 4000 bytes.',invalid_contact:'The contact must be a valid email address of at most 254 characters.',
 invalid_extra:'The extra details are not valid: up to 10 keys, text values, 500 bytes in total.',invalid_attachment:'An attachment is empty or its file name is not valid.',
 attachment_limit:'A ticket holds at most 3 attachments.',feedback_limit:'Too much feedback was sent from this device or app today. Try again tomorrow.',
 feedback_not_found:'That feedback does not exist. It may have been deleted. Refresh the list.',invalid_labels:'Tags use lowercase letters, digits, hyphens and underscores (up to 24 characters, at most 10 tags).',
 invalid_note:'The note is not valid. It can hold up to 2000 bytes and no control characters.',invalid_reply:'The reply is empty, longer than 2000 bytes or contains characters that are not allowed.',
 upload_failed:'The upload failed. Try again.',unsupported_type:'This file type is not allowed.',
 // app data backups
 invalid_backup:'The backup request is not valid. Check the name, version, checksum and payload.',backup_checksum:'The checksum does not match the data.',backup_too_large:'The backup is larger than the size allowed for this app.',
 version_conflict:'Another device saved a newer version. Read it before saving again.',backup_user_quota:'This user reached their backup quota.',backup_app_quota:'This app reached its total backup quota.',
 backup_names:'A user can keep at most 20 named backups.',backup_not_found:'That backup does not exist.',backup_disabled:'App backups are turned off for this app.',
 backup_corrupt:'The stored backup no longer matches its checksum.',invalid_backup_settings:'Each limit must fit the next: size per backup, then quota per user, then quota per app.'
}
for(const k of Object.keys(errors))errors[k]=errors[k].replace(/`([^`]+)`/g,'$1')
