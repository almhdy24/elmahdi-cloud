// One place for every repeated user-facing word. English, sentence case, terse.
// Identifiers (scopes, paths, codes) are rendered in monospace by the components that show them.
export const L=(text:string)=>text

/** Service and page names. */
export const svc={
 overview:'Overview',apps:'Apps',config:'Remote Config',auth:'Authentication',database:'Database',storage:'Storage',objects:'Storage',
 licenses:'Licenses',email:'Email',notifications:'Notifications',feedback:'Feedback',appbackups:'App data backups',sync:'Sync',analytics:'Analytics',ai:'AI Gateway',providers:'Providers',keys:'API keys',
 usage:'Usage and disk',activity:'Activity and backups',settings:'Project settings',security:'Security and sessions',recovery:'Backups and history'
} as const
export const titles:Record<string,string>={...svc}

export const envNames:Record<string,string>={prod:'Production',test:'Test',dev:'Dev'}
export const platforms:Record<string,string>={android:'Android',ios:'iOS',web:'Web',macos:'macOS',windows:'Windows',linux:'Linux',server:'Server',other:'Other'}
/** Status words. `Grid.vue` colours a cell by these exact words. */
export const states:Record<string,string>={ready:'Ready',pending:'Pending',failed:'Failed',active:'Active',disabled:'Disabled',deleted:'Deleted'}
export const purposes:Record<string,string>={verify:'Verify email',reset:'Reset password',message:'Message'}
export const mailStates:Record<string,string>={accepted:'accepted',delivered:'delivered',failed:'failed',bounced:'bounced',complained:'complained',limited:'limited',queued:'queued'}
export const flagTypes:Record<string,string>={boolean:'Boolean',number:'Number',string:'String',json:'JSON'}

/** Every scope the API knows (`Projects::SCOPES`, `Platform::EXTRA`). */
export const scopeInfo:Record<string,string>={
 'config.read':'Read Remote Config','flags.read':'Read flags','notices.read':'Read in-app messages from /notices',
 'events.write':'Send event counters to /events','crash.write':'Send crash reports to /crash',
 'auth.start':'Register and sign in users','documents.read':'Read documents','documents.write':'Create, edit and delete documents',
 'licenses.use':'Redeem and check licenses','licenses.manage':'Manage licenses and trials from a server (server keys only)','files.read':'Read Local files','files.write':'Upload and delete Local files',
 'objects.read':'Read R2 files','objects.write':'Upload and delete R2 files','ai.use':'Call AI routes','mail.send':'Send email from a server (server keys only)','push.register':'Register devices and topics for push notifications',
 'feedback.write':'Send feedback and bug reports, and read the replies','backup.use':'Back up and restore one signed-in user\'s app data (needs Authentication)',
 'sync.use':'Sync a business\'s devices through the relay (public keys only; needs Licenses)'
}

/** Toast after a successful owner action. */
export const done:Record<string,string>={
 'key-delete':'Key deleted.',
 'alert-settings':'Alert email saved.',
 'app-archive':'App archived. Its keys stopped working; restore brings them back.','app-restore':'App restored. Its keys work again.','app-delete':'App scheduled for deletion. It is erased after the retention period.','app-purge':'App erased permanently.','sync-link':'Sync link saved.','key-label':'Label saved.',
 draft:'Draft saved. Apps do not see it until you publish.',publish:'Published. Apps read it now.',rollback:'Rolled back. The previous revision is live.',
 settings:'Settings saved.',application:'App saved.',revoke:'Key revoked. It stopped working immediately.',backup:'Backup created.',
 restore:'Backup restored. Resume the environment when you have checked it.',user:'User updated.',file:'File deleted permanently.',document:'Document updated.',
 collection:'Schema saved.',notify:'Message published.',withdraw:'Message withdrawn.',license:'License updated.',
 'license-policy':'License policy saved.','trial-settings':'Trial settings saved.','trial-reset':'Trial reset. The device or account can start a new one.',connector:'Provider saved.','email-settings':'Email settings saved.',
 'ai-route':'Route saved.','disk-settings':'Quota saved.','storage-budget-settings':'Storage budget saved.','push-purge':'Push data removed.','backup-settings':'Backup settings saved.','sync-settings':'Sync settings saved.','sync-switches':'Sync switches published.','sync-group-delete':'Sync group deleted.',
 trash:'Moved to Trash. Apps can no longer reach it.','trash-restore':'Restored from Trash.','trash-purge':'Deleted permanently.'
}
/** License timeline wording, the same as license-admin (license-admin/src/views.js EVENTS). */
export const licenseEvents:Record<string,string>={issued:'Issued',invited:'Code issued',redeemed:'Redeemed',extend:'Extended',revoke:'Revoked',release:'Device released',cancel:'Code canceled'}
/** Audit log wording. */
export const actions:Record<string,string>={
 'key-delete':'Delete key',
 'provider-test':'Test provider',
 'alert-settings':'Change alert email',
 'app-archive':'Archive app','app-restore':'Restore app','app-delete':'Delete app','app-purge':'Erase app permanently','sync-link':'Change sync link','license-api':'License admin API',
 create:'Create environment',application:'Save app',settings:'Update environment settings',issue:'Issue key',rotate:'Rotate key',revoke:'Revoke key','key-label':'Label key',
 draft:'Save draft',publish:'Publish config',rollback:'Roll back config',user:'Change user status or sessions',file:'Change files',
 collection:'Save collection',document:'Edit document',license:'License action','license-policy':'Update license policy','trial-settings':'Update trial settings','trial-reset':'Reset a trial',backup:'Create backup',
 restore:'Restore backup',connector:'Update provider','email-settings':'Save email settings','ai-route':'Save AI route',notify:'Publish message',
 withdraw:'Withdraw message','disk-settings':'Update disk quota','storage-budget-settings':'Update storage budget','owner-login':'Owner signed in','owner-login-failed':'Failed sign-in',
 trash:'Move to Trash','trash-restore':'Restore from Trash','trash-purge':'Delete permanently','trash-auto-purge':'Deleted automatically after 30 days in Trash','trash-purge-abandoned':'Deleted permanently (cloud files left in the bucket)',
 'backup-download':'Download backup','push-send':'Send push message','push-continue':'Continue push send','push-cancel':'Cancel push send','push-purge':'Remove push devices or history','feedback-update':'Update feedback','feedback-reply':'Reply to feedback','feedback-delete':'Delete feedback','backup-settings':'Save app backup settings','backup-purge-user':'Remove a user\'s app backups','sync-settings':'Save sync settings','sync-switches':'Publish sync switches','sync-group-delete':'Delete a sync group','owner-logout':'Owner signed out','owner-logout-all':'Signed out everywhere','owner-disconnect-session':'Disconnected a session'
}

export const pageInfo:Record<string,{about:string;help:string}>={
 overview:{about:'Status of the current environment.',help:'Shows what needs attention, usage today, service state and recent changes. Refresh reads everything again.'},
 config:{about:'Values and flags your app reads without a new release.',help:'Edit the draft, then publish. Apps read the last published revision only, and you can roll back.'},
 auth:{about:'Accounts of your app users.',help:'Users register from the app through auth/*. Here you can find an account, suspend it or end its sessions.'},
 database:{about:'Collections and documents of your apps.',help:'Each collection has a fixed schema. Fields cannot change after the first document is saved.'},
 storage:{about:'App files on this host (Local).',help:'Files are limited to 1 MiB. Larger files need R2.'},
 objects:{about:'App files on Cloudflare R2.',help:'Needs an R2 provider and the objects.read or objects.write scope on the app.'},
 licenses:{about:'Activation keys for your apps.',help:'A license binds to a device or an account. The code is shown once when you issue it. The app needs the licenses.use scope.'},
 notifications:{about:'In-app messages and push notifications.',help:'In-app messages are read from /notices (scope notices.read). Push messages go to devices through Firebase Cloud Messaging (scope push.register, provider in Providers).'},
 feedback:{about:'Bug reports, ideas and questions sent from your apps.',help:'Apps send feedback with the feedback.write scope. Each ticket has a status, tags and an internal note. A reply is public: the person sees it in the app, and gets an email only if they left an address and the app has email on.'},
 appbackups:{about:'Per-user cloud backup of an app\'s own data.',help:'Signed-in users store encrypted blobs made by the app (scope backup.use, needs Authentication). The server never reads them. Set size, versions kept and quotas per app. This is not the environment backup in Activity.'},
 sync:{about:'Device sync relay for Waraqatak.',help:'Devices of one business exchange encrypted batches through the relay (scope sync.use, needs Licenses). The relay cannot read them. Here you see counts, sizes and truncated group ids, set retention and quotas, and switch sync off at once.'},
 email:{about:'Verification and reset emails from your apps.',help:'Each app has a provider, a per-minute rate limit and templates. Accepted means the provider took the request, not that it was delivered.'},
 analytics:{about:'Requests, events and crashes.',help:'Daily counts in UTC for the last 30 days.'},
 ai:{about:'Routes to AI models.',help:'Each route has a model and a price. The platform caps requests and cost per app. Zero means disabled.'},
 apps:{about:'Apps registered in this environment.',help:'Each app has an identity, scopes and daily limits. Issue its key from API keys.'},
 providers:{about:'Connect external services: R2, Resend, OpenAI, Gemini, Firebase Cloud Messaging.',help:'Secrets are encrypted and never shown again after you save.'},
 keys:{about:'Keys your apps use to connect.',help:'The public key (ecp_) goes inside the app. The secret key (ecs_) is for servers only and never ships in an app.'},
 activity:{about:'Audit log, sessions and backups.',help:'Create a backup before any large change. Restore needs the environment paused.'},
 usage:{about:'Disk space on the host.',help:'Measurement covers platform files only. Enter the quota from Plesk to get warnings.'},
 settings:{about:'Settings of the project and environment.',help:'Pause and open registration are in the danger zone at the bottom.'}
}
export const sectionTabs:Record<string,{to:string;label:string}[]>={
 storage:[{to:'storage',label:'Local'},{to:'objects',label:'R2'}],
 objects:[{to:'storage',label:'Local'},{to:'objects',label:'R2'}]
}
