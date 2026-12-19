// One place for every repeated user-facing word. "Developer Arabic": Arabic glue, English technical terms.
// Identifiers (scopes, paths, codes) are wrapped in LTR isolates so punctuation never jumps around them.
export const L=(text:string)=>'⁦'+text+'⁩'

/** Service and page names. English product terms stay English. */
export const svc={
 overview:'نظرة عامة',apps:'Apps',config:'Remote Config',auth:'Authentication',database:'Database',storage:'Storage',objects:'Storage',
 licenses:'Licenses',email:'Email',notifications:'Notifications',analytics:'Analytics',ai:'AI Gateway',providers:'Providers',keys:'Keys',
 usage:'المساحة',activity:'النشاط',settings:'الإعدادات',security:'الأمان والجلسات',recovery:'Backup والسجل'
} as const
export const titles:Record<string,string>={...svc}

export const envNames:Record<string,string>={prod:'Production',test:'Test',dev:'Dev'}
export const platforms:Record<string,string>={android:'Android',ios:'iOS',web:'Web',macos:'macOS',windows:'Windows',linux:'Linux',server:'Server',other:'Other'}
/** Status words. `Grid.vue` colours a cell by these exact words. */
export const states:Record<string,string>={ready:'جاهز',pending:'قيد التنفيذ',failed:'فشل',active:'نشط',disabled:'متوقف',deleted:'محذوف'}
export const purposes:Record<string,string>={verify:'Verify email',reset:'Reset password',message:'Message'}
export const mailStates:Record<string,string>={accepted:'accepted',delivered:'delivered',failed:'failed',bounced:'bounced',complained:'complained',limited:'limited',queued:'queued'}
export const flagTypes:Record<string,string>={boolean:'Boolean',number:'Number',string:'String',json:'JSON'}

/** Every scope the API knows (`Projects::SCOPES`, `Platform::EXTRA`). */
export const scopeInfo:Record<string,string>={
 'config.read':'قراءة الـ Remote Config','flags.read':'قراءة الـ flags','notices.read':'قراءة الـ In-app messages من '+L('/notices'),
 'events.write':'إرسال Event counters إلى '+L('/events'),'crash.write':'إرسال Crash reports إلى '+L('/crash'),
 'auth.start':'تسجيل الحسابات والدخول','documents.read':'قراءة الـ documents','documents.write':'إنشاء وتعديل وحذف الـ documents',
 'licenses.use':'تفعيل الـ License والتحقق منه','files.read':'قراءة ملفات Local','files.write':'رفع وحذف ملفات Local',
 'objects.read':'قراءة ملفات R2','objects.write':'رفع وحذف ملفات R2','ai.use':'استدعاء الـ AI Routes','mail.send':'إرسال Email من الخادم (server Key فقط)'
}

/** Toast after a successful owner action. */
export const done:Record<string,string>={
 draft:'تم حفظ الـ Draft. الـ Apps ما تشوفه قبل Publish.',publish:'تم Publish. الـ Apps تقرأه الآن.',rollback:'تم Rollback ونشر الإصدار.',
 settings:'تم حفظ الإعدادات.',application:'تم حفظ الـ App.',revoke:'تم Revoke للـ Key. توقف فوراً.',backup:'تم إنشاء الـ Backup.',
 restore:'تم Restore. شغّل الـ Environment بعد ما تتأكد.',user:'تم تحديث الحساب.',file:'تم حذف الملف نهائياً.',document:'تم تحديث المستند.',
 collection:'تم حفظ الـ schema.',notify:'تم نشر الرسالة.',withdraw:'تم سحب الرسالة.',license:'تم تنفيذ العملية على الـ License.',
 'license-policy':'تم حفظ شروط الـ Licenses.',connector:'تم حفظ الـ Provider.','email-settings':'تم حفظ إعدادات Email.',
 'ai-route':'تم حفظ الـ Route.','disk-settings':'تم حفظ الـ Quota.'
}
/** Audit log wording. */
export const actions:Record<string,string>={
 create:'إنشاء Environment',application:'حفظ App',settings:'تعديل إعدادات الـ Environment',issue:'إصدار Key',rotate:'Rotate للـ Key',revoke:'Revoke للـ Key',
 draft:'حفظ Draft',publish:'Publish للـ Config',rollback:'Rollback للـ Config',user:'تغيير حالة حساب أو جلساته',file:'تغيير في الملفات',
 collection:'حفظ Collection',document:'تعديل مستند',license:'عملية على License','license-policy':'تعديل شروط Licenses',backup:'إنشاء Backup',
 restore:'Restore من Backup',connector:'تعديل Provider','email-settings':'حفظ إعدادات Email','ai-route':'حفظ AI Route',notify:'نشر رسالة',
 withdraw:'سحب رسالة','disk-settings':'تعديل Quota المساحة','owner-login':'دخول المالك','owner-login-failed':'محاولة دخول فاشلة',
 'owner-logout':'خروج المالك','owner-logout-all':'خروج من كل الأجهزة','owner-disconnect-session':'فصل جلسة'
}

export const pageInfo:Record<string,{about:string;help:string}>={
 overview:{about:'حالة الـ Environment الحالي.',help:'الصفحة تجمع ما يحتاج انتباه، استهلاك اليوم، حالة الـ services وآخر العمليات. زر التحديث يعيد القراءة.'},
 config:{about:'قيم وflags يقرأها الـ App بدون نشر تحديث.',help:'عدّل الـ Draft ثم Publish. الـ App يقرأ آخر Publish فقط، والـ Rollback متاح.'},
 auth:{about:'حسابات مستخدمي الـ Apps.',help:'التسجيل من الـ App نفسه عبر '+L('auth/*')+'. من هنا ابحث عن حساب، علّقه، أو أنهِ جلساته.'},
 database:{about:'Collections ومستندات الـ Apps.',help:'لكل Collection schema ثابت. لا تعديل للحقول بعد حفظ أول مستند.'},
 storage:{about:'ملفات الـ Apps على نفس الاستضافة (Local).',help:'الحد 1 MiB للملف. الأكبر يحتاج R2.'},
 objects:{about:'ملفات الـ Apps على Cloudflare R2.',help:'يحتاج Provider R2 والـ scope '+L('objects.read')+' أو '+L('objects.write')+' للـ App.'},
 licenses:{about:'مفاتيح تفعيل التطبيقات.',help:'الـ License يرتبط بجهاز أو حساب. الكود يظهر مرة واحدة عند الإصدار. الـ App يحتاج الـ scope '+L('licenses.use')+'.'},
 notifications:{about:'رسائل داخل الـ App.',help:'الـ App يقرأ الرسائل النشطة من '+L('/notices')+' (الـ scope '+L('notices.read')+'). Withdraw في أي وقت.'},
 email:{about:'رسائل Verify وReset من الـ Apps.',help:'لكل App: Provider، rate limit في الدقيقة، وقوالب. الحالة accepted تعني أن الـ Provider قبل الطلب، وما تعني التسليم.'},
 analytics:{about:'الطلبات والـ Events والـ Crashes.',help:'الأرقام يومية بـ UTC لآخر 30 يوم.'},
 ai:{about:'Routes لنماذج الـ AI.',help:'لكل Route نموذج وسعر. المنصة تحدّ الطلبات والتكلفة لكل App، والصفر = معطّل.'},
 apps:{about:'الـ Apps المسجّلة في هذا الـ Environment.',help:'لكل App هوية، Scopes وحدود يومية. أصدر له Key من صفحة Keys.'},
 providers:{about:'ربط خدمات خارجية: R2، Resend، OpenAI، Gemini.',help:'الأسرار مشفّرة ولا تظهر بعد الحفظ.'},
 keys:{about:'Keys اتصال الـ Apps.',help:'الـ Key العام ('+L('ecp_')+') داخل الـ App. الـ Key السري ('+L('ecs_')+') للخادم فقط ولا يدخل App أبداً.'},
 activity:{about:'سجل العمليات والجلسات والـ Backups.',help:'اعمل Backup قبل أي تغيير كبير. الـ Restore يحتاج إيقاف الـ Environment.'},
 usage:{about:'المساحة على الاستضافة.',help:'القياس يشمل ملفات المنصة فقط. أدخل الـ Quota من Plesk للتنبيهات.'},
 settings:{about:'إعدادات الـ Project والـ Environment.',help:'الإيقاف والتسجيل المفتوح في Danger zone أسفل الصفحة.'}
}
export const sectionTabs:Record<string,{to:string;label:string}[]>={
 storage:[{to:'storage',label:'Local'},{to:'objects',label:'R2'}],
 objects:[{to:'storage',label:'Local'},{to:'objects',label:'R2'}]
}
