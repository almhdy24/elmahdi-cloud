# Lab implementation plan and route inventory

Build a zero-dependency Node loopback server and a static phone UI. The table below doubles as the builder catalog. Use node:http and node:https with a pinned public IPv4 address, no redirects, fixed Host and Origin checks and an explicit custom-origin registry. Use browser storage for profiles and only structural metadata for export. Use node:test with local fakes. No changes to PHP, console, SDK or release. Examples follow tools/gateway-smoke:115–139,215–225,262–294,401–410, sdk/dart/lib and panel.almhdy24.com/src/api.ts:145,165,181.

## Routing and credentials

Sources relative to api.almhdy24.com/app. Config/Routes.php:3–27 is exhaustive. G means Controllers/Gateway.php, other names are Cloud/*.php. O is /api/v1/owner/, E is /api/v1/projects/{project}/envs/{env}/ and A is E + apps/{app}/. Local HTTP preview 8788 uses test on SQLite. Remote Test uses test and Production uses prod on HTTPS. These are slugs, not deployment guarantees. Default to Local, bind profiles to origin/project/env/app, reject known mismatches and require explicit unlock and typed app per production write. Never run scenarios in prod.

O uses POST JSON, X-Cloud-Console 1 and exact panel Origin. Login exchanges password and six-digit otp for ec_preview or __Host-ec session cookie. Forward its value from a private Lab header, never relay Set-Cookie. Plus means password recheck (Owner:65–119). P means project,env, V adds integer version from view, target selects app data. O has no scope. A uses X-Project-Key, ecp_ public or ecs_ server. Both are opaque and project/env/app-bound via digest (Projects:101–125,330–352). Public web also needs registered Origin. U requires public, S server, B either, T public with Bearer access or server, I adds X-Installation-Key, H optional X-Hardware-Fingerprint (64 lowercase hex each). Optional bearer on feedback, push and licenses. Public AI needs entitled account. See G:177–390,417–431. Use Idempotency-Key for mutations, mandatory for license admin writes and live push/purge. JSON responses add ok, errors have ok=false,code,message_key,details? (G:51–62). Binary and 304 exceptions below. GET supplies query fields with op=list. OPTIONS on O and A except files gives CORS preflight 204. Unsupported segments fall through to errors. All listed actions use the builder unless safety-blocked, common flows get presets and ordered smoke steps.

|Verb|Base|Suffix|Auth|Scope|Input fields or variants|Output fields|Source|
|---|---|---|---|---|---|---|---|
|GET|Root|/,/api/v1/health|open|-|none|service,version,status|G:15|
|POST|O|login|open|-|password,otp,remember?|expires,session cookie|Owner:69|
|POST|O|sessions,disconnect-session,logout,logout-all|owner|-|id for disconnect|sessions or ack|Owner:91|
|POST|O|health|owner|-|none|checks|Projects:207|
|POST|O|create|owner|-|P name,description|ack|Projects:240|
|POST|O|view|owner|-|P section,target?,report?,collection?,after?,search?,offset?|projects,selected,apps,allowed_scopes and section keys,history,usage,report,crashes,notices,providers,logs or records|Projects:141 Platform:45|
|POST|O|settings|owner|-|V name,description,enabled,services[],quota,registration|ack|Projects:299|
|POST|O|application|owner+|-|V app,edit,name,platform,client,origin,enabled,scopes[],share_auth,share_data,daily,storage_mb,local_mb,ai_daily,ai_budget,mail_daily,allowed_backends?,default_storage?|secret on creation with public scopes|Projects:267 Platform:104|
|POST|O|issue|owner+|-|V app,kind,scopes[]|secret|Projects:330|
|POST|O|rotate|owner+|-|V key_id|secret|Projects:331|
|POST|O|revoke|owner|-|V key_id|ack|Projects:332|
|POST|O|draft,publish,rollback|owner|-|V draft[] or reason,revision for rollback|ack|Projects:353|
|POST|O|collection,document,file,user|owner|-|V target,name/schema/indexes/unique/schema_version or collection and document fields or file op,id or user id,op enable/disable/disconnect. File delete needs password|schema,documents,files or ack|Projects:434|
|POST|O|backup|owner|-|V target|digest,kept,dropped|Projects:365|
|POST|O|restore|owner+|-|V target,digest|ack|Projects:366|
|POST|O|connector,ai-route,email-settings|owner+|-|V service,enabled,secret,account/bucket/access/from or app and route alias/provider/model/price_in/price_out/max_output/enabled or provider/sender/templates/per_minute/retries|ack|Platform:74|
|POST|O|notify,withdraw|owner|-|V app,title,body,days (publish blocked) or id|ack|Platform:80|
|POST|O|license,license-policy|owner+|-|V op and license fields or policy guards|secret?,id? or ack|Projects:289|
|POST|O|trial-settings,trial-reset|owner+|-|V app,enabled,days,features or trial/subject|settings or ack|Projects:282|
|POST|O|disk,disk-settings|owner|-|P refresh?,cached_only? or disk version,budget_mb,external_mb,warn_pct,crit_pct (global)|measurement or settings|Projects:215 DiskUsage:37|
|POST|O|trash-list,trash-restore|owner|-|none or P|items[],retention_days or ack|Projects:208|
|POST|O|trash,trash-purge|owner+|-|V (P for purge) confirm=project/env,abandon_remote? (whole project blocked)|trashed,purge_after or purged,remote_remaining?|Projects:209|
|POST|O|feedback-list,feedback-export,feedback-get|owner|-|P filters,limit or id|tickets,more,counts or export or ticket|FeedbackAdmin:12|
|POST|O|feedback-update,feedback-reply|owner|-|P id,status,labels,note or body,notify=false|ticket,mail?|FeedbackAdmin:208|
|POST|O|feedback-delete|owner+|-|P id|deleted,files?|FeedbackAdmin:12|
|POST|O|backup-settings,backup-stats|owner|-|V app,enabled,max_bytes,versions,user_quota,app_quota or P app|settings or stats|Projects:227|
|POST|O|backup-purge-user|owner+|-|P app,user|removed|AppBackup:17|
|POST|O|push-devices,push-list,push-test|owner|-|P app,limit,offset/search or before or provider test|devices/messages or test result|PushAdmin:17|
|POST|O|push-send|owner|-|V app,title,body,audience type installation and installation digest,dry_run? (continuations blocked)|preview or message,more,processed|PushAdmin:218|
|POST|O|push-purge|owner+|-|V app,what,days|removed,what|PushAdmin:434|
|GET|A|config|B|config.read|context?,If-None-Match?|revision,values,status or 304|G:220|
|GET|A|flags|B|flags.read|context?,If-None-Match?|revision,values or 304|G:223|
|GET|A|notices|B|notices.read|none|notifications[]|G:217|
|POST|A|events|B|events.write|events[1..25],40 distinct per UTC day per app|accepted or 429 event_limit|Meter:51|
|POST|A|crash|B|crash.write|message,version,stack?|accepted,new|G:216|
|POST|A|mail|S|mail.send|request_id,to,subject,text|id|G:234 TransactionalMail:57|
|POST|A|ai|T|ai.use|route,prompt|route,text,input_tokens,output_tokens,estimated_micro_usd|G:342|
|POST|A|auth/register,auth/login|U|auth.start|email,password,device,name?|id,access,refresh,expires|Identity:43|
|POST|A|auth/request-reset,auth/request-verification|U|auth.start|email|ack|Identity:66|
|POST|A|auth/reset,auth/verify|U|auth.start|code,password for reset|ack|Identity:78|
|POST|A|auth/refresh|U|auth.start|refresh,device?|access,refresh,id,expires|Identity:94|
|POST|A|auth/me,auth/profile,auth/sessions,auth/revoke,auth/logout,auth/logout-all,auth/delete-account|U Bearer|auth.start|name for profile,id for revoke,password for removed|user,sessions or ack|Identity:121 G:331|
|GET/POST|A|database/{collection}|T|documents.read/write|list field,equals,after,limit or get id or changes after,limit or create/edit data,edit/delete id,revision|documents,next or changes or id,revision|SqliteDatabase:149|
|POST|A|storage,objects,app-storage|T|files.read/write or objects.read/write|backend local/r2 for unified, op list after,download/delete id,local link/update id,name,folder,public or multipart file|files,next or id,bytes,query? or binary. Unified JSON adds backend|G:191 Data:17 Objects:94|
|POST|A|feedback/send,feedback/attach,feedback/mine|UI|feedback.write|message,kind,contact?,extra? or ticket and multipart files or cursor|id,status,attachments or tickets with replies|G:254|
|POST|A|push/register,push/unregister,push/topics,push/preferences|UI|push.register|token,platform,app_version?,locale?,topics? or token or subscribe[],unsubscribe[] or enabled|registered,enabled,tokens,topics or removed or enabled|G:243|
|POST|A|backup/put,backup/list,backup/get,backup/delete|U Bearer|backup.use|name,version? or put checksum,payload base64 or multipart file,expected_version?|backup,kept or backups,limits or removed|G:270|
|POST|A|licenses/redeem,licenses/check,licenses/trial/start,licenses/trial/status|UIH|licenses.use|code,name for redeem, otherwise empty|access/features or trial state|G:287|
|POST|A|licenses/admin/list,licenses/admin/get,licenses/admin/events,licenses/admin/users-search,licenses/admin/trials|S|licenses.manage|search,offset,limit or id|licenses,license,events,users or trials|LicenseAdmin:14|
|POST|A|licenses/admin/issue,licenses/admin/invite,licenses/admin/extend,licenses/admin/revoke,licenses/admin/release,licenses/admin/cancel,licenses/admin/trial-reset|S|licenses.manage|label,mode,features,seats,days,hardware? or id and days/seat as needed or trial/subject|license,code?,code_until? or reset result|LicenseAdmin:15 Licensing:85|
|GET|A|files/{id}|signed|files.read app|expires,sig or public|bytes|G:433|
|GET|E|feedback-files/{id}/{app}|signed|-|expires,sig|bytes|G:453|
|POST|E|webhooks/resend|provider|-|signed event JSON and svix headers|ack or rejection|G:163|

Config/Routes.php:13–20 also accepts GET for all feedback and backup suffixes (including mutations), and one-segment trial- and admin- aliases for licenses. Normalize aliases and apply identical guards. Read ops are list/get/changes/link/download. See G:191–209. Owner view section analytics with report={} gives aggregates, omit report for crashes. Password rate 10/min, public and owner 120/min each, AI 10/min, identity 12/min, trials 6 starts/min plus service and app quotas (G:92–101,131–135,184,212–214,246–348). Keep bursts bounded. Never infer auth success from a provider error. Report prerequisites, retained records and safety skips separately.
