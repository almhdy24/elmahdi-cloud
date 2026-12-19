// Error code -> "cause. fix." in developer Arabic. The raw code is always shown next to it as a chip (ErrorChip.vue).
export const errors:Record<string,string>={
 // session and request
 credentials:'الـ password أو الـ OTP غلط. استخدم OTP جديد.',session:'انتهت الـ session. سجّل الدخول من جديد.',
 request:'الخادم رفض الطلب. حدّث الصفحة وأعد المحاولة.',origin:'الـ Origin غير مسموح. افتح الـ Console من نفس الـ domain.',
 too_many:'تجاوزت الـ rate limit. انتظر دقيقة وأعد المحاولة.',busy:'الخادم مشغول. أعد المحاولة بعد ثواني.',unavailable:'الخادم غير متاح مؤقتاً. أعد المحاولة بعد قليل.',
 not_initialized:'قاعدة المنصة غير مجهّزة. شغّل `php tools/init.php` على الخادم.',unknown_action:'Action غير معروف. حدّث الصفحة وأعد المحاولة.',
 too_large:'الطلب أكبر من الحد المسموح. صغّره وأعد المحاولة.',invalid_json:'الـ JSON غير صالح. راجع الصيغة.',invalid_input:'قيمة ناقصة أو غير صالحة. راجع الحقول.',
 stale:'الـ revision قديم. حدّث الصفحة وأعد المحاولة.',duplicate:'الـ ID مستخدم من قبل. اختر غيره.',not_found:'العنصر غير موجود. حدّث الصفحة.',
 invalid_operation:'العملية غير مدعومة هنا.',invalid_version:'رقم الإصدار غير صالح. استخدم صيغة مثل `1.2.0`.',
 // ids and projects
 invalid_id:'الـ ID: حروف إنجليزية صغيرة وأرقام و `-`، يبدأ بحرف.',unknown_project:'الـ Project أو الـ Environment غير موجود. اختر من القائمة.',
 project_limit:'وصلت حد الـ Environments (12). احذف واحداً قبل الإضافة.',unknown_app:'الـ App غير موجود أو متوقف.',app_limit:'وصلت حد الـ Apps (16).',
 invalid_origin:'الـ Origin لازم يكون HTTPS بدون path.',native_origin:'الـ Origin لتطبيقات Web فقط. اتركه فاضياً لغيرها.',
 invalid_package:'اسم الـ package غير صالح. مثال: `com.example.app`.',invalid_bundle:'الـ bundle ID غير صالح. مثال: `com.example.app`.',
 invalid_limit:'حد غير صالح. راجع القيم والحدود.',sharing_requires_auth:'مشاركة الـ Database تحتاج مشاركة الـ Authentication.',
 // keys and scopes
 invalid_scope:'Scope غير مسموح لهذا النوع من الـ Key. اختر من القائمة.',key_limit:'وصلت حد الـ Keys (64). اعمل Revoke لقديم.',unknown_key:'الـ Key غير موجود أو تم Revoke من قبل.',
 denied:'الـ App ما عنده الـ scope المطلوب. أضفه من Apps.',disabled:'الخدمة غير مفعّلة في هذا الـ Environment. فعّلها من الإعدادات.',
 // config
 invalid_flags:'قائمة الـ flags غير صالحة: حتى 100 flag، لكل واحد key وtype وdefault.',invalid_key:'اسم الـ key: حروف صغيرة وأرقام و `_`، وبدون أسرار.',
 invalid_rule:'قاعدة الاستهداف غير صالحة. راجع platform والإصدارات والنسبة.',invalid_type:'القيمة لا تطابق الـ type.',unknown_revision:'هذا الـ revision غير موجود.',
 // database
 invalid_schema:'الـ schema غير صالح. راجع أسماء الحقول وأنواعها.',invalid_document:'المستند لا يطابق الـ schema.',invalid_index:'Index غير صالح: حتى 4 حقول من نوع بسيط.',
 invalid_filter:'الـ filter لا يطابق حقول الـ Collection.',schema_in_use:'لا تعديل للـ schema بعد حفظ مستندات. أنشئ Collection جديدة.',
 unknown_collection:'الـ Collection غير موجودة.',collection_limit:'وصلت حد الـ Collections (100).',
 // licenses
 invalid_features:'أسماء الـ features: حروف إنجليزية صغيرة، افصل بفاصلة.',invalid_user:'الحساب غير موجود أو معلّق.',seat_limit:'اكتملت الأجهزة. حرّر جهازاً أولاً.',
 invalid_seats:'عدد الأجهزة من 1 إلى 25.',pin_single_device:'الـ pin يحتاج جهازاً واحداً (seats = 1).',fingerprint_required:'أدخل الـ fingerprint: 64 خانة hex صغيرة.',
 remove_guards:'أزل شروط الـ License من صفحة Licenses أولاً.',auth_required:'فعّل Authentication أولاً.',inactive_license:'الـ License منتهي أو ملغي.',
 invalid_duration:'المدة من 1 إلى 3650 يوم.',
 // backup and disk
 pause_first:'أوقف الـ Environment قبل الـ Restore.',wrong_digest:'الـ digest لا يطابق أي Backup محفوظ.',backup_failed:'فشل إنشاء الـ Backup. لم يتغير شيء.',
 restore_failed:'فشل الـ Restore. البيانات الحالية بقيت كما هي.',checksum_mismatch:'الـ checksum لا يطابق. ما تم الـ Restore.',
 backup_exists:'يوجد Backup بنفس الاسم. أعد المحاولة.',below_usage:'الـ Quota أقل من الاستخدام الحالي. ارفعها أو احذف ملفات.',
 invalid_budget:'الميزانية غير صالحة. الـ critical لازم يكون أعلى من الـ warning.',disk_busy:'قياس المساحة شغّال. أعد المحاولة بعد قليل.',
 store_missing:'ملف بيانات هذا الـ Environment غير موجود على الخادم.',invalid_store:'ملف بيانات هذا الـ Environment تالف أو من إصدار آخر.',
 invalid_range:'الفترة لازم تكون ضمن آخر 30 يوم (UTC).',
 // providers, mail, ai
 vault_unavailable:'خزنة الأسرار غير متاحة. تحقق من `openssl` والـ secret على الخادم.',missing_secret:'أدخل الـ secret للـ Provider.',secret_required:'أدخل بيانات الـ Provider.',
 invalid_secret:'الـ secret غير صالح. الصق القيمة كاملة بدون مسافات.',invalid_provider:'إعدادات الـ Provider غير صالحة.',connector_disabled:'الـ Provider معطّل. فعّله من Providers.',
 invalid_bucket:'راجع الـ account ID (32 hex) واسم الـ bucket.',bucket_in_use:'لا تغيّر الـ bucket وفيه ملفات.',invalid_email:'عنوان Email غير صالح.',
 invalid_template:'متغيرات القالب غير صالحة. ضع `{{code}}` في النص فقط.',route_limit:'وصلت حد الـ AI Routes.',notice_limit:'وصلت حد الرسائل (500).',
 provider_unavailable:'تعذّر الاتصال بالـ Provider. أعد المحاولة بعد قليل.',provider_transient:'الـ Provider مشغول مؤقتاً. أعد المحاولة.',
 provider_response:'ردّ الـ Provider غير مفهوم. راجع إعداداته.',curl_unavailable:'إضافة `curl` غير مفعّلة على الخادم.',
 sigv4_unavailable:'الـ curl على الخادم بدون SigV4، فلا يعمل R2. حدّث PHP/curl.',mail_failed:'فشل إرسال Email. راجع إعدادات الـ Provider.',
 invalid_backends:'أماكن التخزين المسموحة غير صالحة.',invalid_storage_default:'الـ Storage الافتراضي لازم يكون من الأماكن المسموحة.',
 refresh_reuse:'وصل طلب بـ refresh token مستخدم من قبل، فأنهينا كل sessions الحساب.'
}
// Identifiers written between backticks become LTR isolates, so punctuation never jumps around them.
for(const k of Object.keys(errors))errors[k]=errors[k].replace(/`([^`]+)`/g,(_m,x:string)=>'\u2066'+x+'\u2069')
