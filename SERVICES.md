# تشغيل الخدمات وربط Apps

## نطاق العمل

كل مسار عميل يبدأ بـ `/api/v1/projects/{project}/envs/{env}/apps/{app}`. أرسل `X-Project-Key` لكل طلب خدمة. تحتاج العمليات الخاصة بمستخدم إلى `Authorization: Bearer <access>`. مفاتيح Public تعرّف App ولا تثبت هوية المستخدم. يراجع الخادم الحالة وصلاحيات App والمفتاح والخدمة وشروط الترخيص. يُقبل Web Origin المطابق مع Web فقط. لا تُرسل مفاتيح Server من المتصفح. تستخدم الإدارة مسار owner منفصلاً، وجلسة HttpOnly وTOTP والتحقق من Origin وترويسة X-Cloud-Console. تعيد طلبات JSON الناجحة ok=true، وعند الفشل ok=false مع code. أعد تحميل السجل عند stale، واحترم Retry-After عند 429 و503.

### Authentication

- أرسل POST إلى `/auth/register` أو `/auth/login` مع email وpassword وdevice اختياري. صلاحية المفتاح auth.start. يحصل المستخدم على access صالح 15 دقيقة وrefresh صالح حتى 30 يوماً. يستبدل `/auth/refresh` الرمزين. تتوفر me وprofile وsessions وrevoke وlogout وlogout-all.
- التسجيل لا يرسل رمز تحقق تلقائياً. أرسل email إلى request-verification أو request-reset ثم code إلى verify أو code وpassword إلى reset. الرمز لمرة واحدة لمدة 15 دقيقة. ينهي تغيير كلمة المرور جلسات الحساب. تعيد طلبات إرسال الرموز إجابة عامة لتقليل كشف وجود الحساب. راجع Delivery Logs عند تعذر الاستلام.
- الحسابات الخاصة تُحفظ في قاعدة App. مشاركة الحسابات تستخدم قاعدة البيئة للمصادقة. لا تتغيّر قاعدة المستندات إلا عند تفعيل مشاركة البيانات صراحة. لا تسمح لوحة التسجيل بتغيير الهوية أو نمط المشاركة بعد الإنشاء.

### Database

- اختر App من قائمة نطاق البيانات. حدّد Schema مثل `{"title":"string","done":"boolean"}`. الحقول كلها مطلوبة، وتدعم string وnumber وboolean وjson. اجعل رقم unique مثلاً فريداً بالنسبة إلى صاحبه بإضافة اسم حقل بسيط إلى Unique. تدعم كل Collection أربعة حقول مفهرسة كحد أقصى، بما فيها Unique. لا يدعم JSON المركّب الفهرسة المخصصة. تتراجع العملية عند وجود قيم مكررة.
- مثال طلب POST إلى `/database/notes` بمفتاح documents.write وجلسة مستخدم.
  
  ```json
  {"op":"create","schema_version":1,"data":{"title":"Review","done":false}}
  ```
- مع documents.read استخدم `{"op":"list","field":"done","equals":false,"limit":20}`. مرّر next إلى after في الطلب التالي. الحد 20 لكل صفحة وشرط مساواة واحد. الحقل غير المفهرس قد يتطلب فحص مستندات المستخدم داخل Collection. يدعم get مع id. لتعديل مستند أرسل edit مع id وrevision وdata كاملة. للحذف أرسل delete مع id وrevision. الحجم الأقصى 12 KiB. إدخال subject في الجسم لا يمنح أي صلاحية.
- ينفذ SqliteDatabase واجهة DatabaseAdapter. يفصل الخادم بين مستخدمي App ويخصص لمفاتيح Server هوية كتابة داخل App. يتاح فحص كل الصفوف للمالك من اللوحة. تتحقق عمليات الكتابة داخل BEGIN IMMEDIATE. عند تعارض revision يفشل أحد التعديلين. تُحفظ إصدارات Schema في collection_versions. تغيير الحقول يتطلب Collection فارغة. يمكن تغيير الفهارس على البيانات الحالية. في قواعد قديمة دون سجل، يبدأ الإصدار من 1.
- يستعمل التطبيق الخاص قاعدة SQLite مستقلة. مشاركة الحسابات والبيانات معاً تعني أن نفس المستخدم يرى مستنداته في التطبيقات المشاركة داخل نفس البيئة فقط. لا تدعم الخدمة قواعد مخصصة قابلة للبرمجة أو عمليات join عبر التطبيقات.

### Storage

- من Apps اختر Allowed Backends ثم Default Storage وحدّد القراءة والكتابة لكل نوع. يتطلب Local صلاحيات files.read وfiles.write بحسب العملية. يتطلب R2 صلاحيات objects.read وobjects.write وProvider نشطاً للاتصال البعيد. بعد إضافة صلاحية أصدر مفتاحاً يشملها. يوقف حذف صلاحية من App استخدامها حتى مع مفتاح أقدم.
- استخدم POST إلى `/app-storage` مع backend اختياري بقيمة local أو r2. بدونه يحسم الخادم الاختيار لكل طلب. احتفظ بـ backend وid معاً واستخدم نفس backend للصفحات اللاحقة. لا يوجد fallback أو نسخ تلقائي. تظل `/storage` و`/objects` تحت مسار App للاختيار المباشر. ينطبق المنع أيضاً على روابط Local.
- استخدم multipart بالحقل file للرفع، وJSON بالعمليات list وdownload وdelete. المستندات المدعومة JPEG وPNG وWebP وPDF وtext/plain حتى 1 MiB. يعيد list حتى 50 صفاً. يدعم Local الحقول folder وpublic وعمليتي update وlink. الروابط الخاصة الموقعة مدتها خمس دقائق وتستخدم `/files/{id}`. عند فرض ترخيص storage يلزم التنزيل المباشر. مفاتيح Server للملفات تملك وصولاً أوسع داخل نطاق التخزين، لذا امنحها فقط لجهة موثوقة.
- الحدّ المحلي لكل App مستقل مع سقف إضافي للقاعدة حتى 20 MiB من الملفات. تُنسب ملفات القاعدة المشتركة الجديدة إلى App الذي رفعها ولا تتغير ملكية المستخدم. الملفات المشتركة الأقدم دون نسبة تبقى ضمن السقف المشترك. تحسب حصة R2 الخاصة بـ App الملفات المعلّقة أيضاً. راجع pending بعد انقطاع الاتصال قبل الحذف أو تكرار الرفع. لا تشمل نسخة SQLite المحلية محتوى R2. راجع [توافق R2 مع S3](https://developers.cloudflare.com/r2/api/s3/api/) و[دعم SigV4 في cURL](https://curl.se/libcurl/c/CURLOPT_AWS_SIGV4.html).

### Email

- اختر Resend أو SMTP أو إيقافاً لكل App. اضبط الحصة اليومية من Apps، والحد بالدقيقة والمرسل والقوالب من Email. يتوفر قالبان للمصادقة وقالب لرسائل التطبيق. استخدم {{code}} داخل نص التحقق والاستعادة فقط. يدعم قالب الرسالة {{subject}} و{{text}} وتدعم جميع القوالب {{project}} و{{app}}. تُرسل رسائل نصية فقط.
- أضف مفتاح Resend وعنوان مرسل معتمداً في Providers. تحفظ بيانات الاتصال مشفرة على الخادم وترتبط بالبيئة والخدمة. عند استخدام SMTP اضبط إعدادات CodeIgniter في ملف .env الخاص خارج public. استخدم email.protocol بقيمة smtp وemail.SMTPHost وemail.SMTPUser وemail.SMTPPass وemail.fromEmail. اضبط email.SMTPPort وemail.SMTPCrypto على 465 مع ssl أو 587 مع tls. تحقّق من السماح بالاتصال على الاستضافة. لا يوجد تبديل تلقائي بين المزودين.
- أرسل POST إلى `/mail` بمفتاح Server وصلاحية mail.send مع to وsubject وtext وrequest_id فريد بين 12 و96 حرفاً. استخدم نفس المعرّف لنفس الطلب فقط. يحجز الخادم الحصة قبل الإرسال. يحتفظ بسجل محدود لمدة 30 يوماً مع تنظيف تدريجي. لا يتضمن السجل نص الرسالة أو العنوان الصريح أو رمز المصادقة. عند تفعيل إعادة المحاولة، تُعاد محاولة Resend مرة واحدة فقط لـ HTTP 408 أو 5xx بنفس [Idempotency Key](https://resend.com/docs/dashboard/emails/idempotency-keys). لا يعاد SMTP آلياً. لا توجد طوابير دائمة.
- أضف Webhook لكل بيئة في Resend إلى `/api/v1/projects/{project}/envs/{env}/webhooks/resend` واحفظ Signing Secret في Providers. يستخدم [التحقق من توقيع Resend](https://resend.com/docs/webhooks/verify-webhooks-requests) الجسم الخام وترويسات Svix مع نافذة زمنية خمس دقائق ومنع تكرار الحدث. لا يحدث السجل إلا عند تطابق معرّف الرسالة في هذه البيئة. يشمل ذلك delivered وdelivery_delayed وfailed وbounced وcomplained وsuppressed. تُحظر الوجهة عند الارتداد الدائم أو الشكوى أو الحظر. لا يوجد إلغاء للحظر من الواجهة حالياً. حالة accepted تعني قبول المزوّد، ولا يؤكد SMTP التسليم النهائي.

### Analytics

- امنح App ومفتاحه events.write. أرسل POST إلى `/events` مع `{"events":["app_open","screen_view","screen_view"]}`. تُحسب المشاهدتان مرتين. الحد 25 حدثاً في الدفعة و40 اسماً مختلفاً لكل App في اليوم. استخدم أسماء عامة بحروف صغيرة وأرقام وشرطة سفلية. لا ترسل عناوين بريد أو رموزاً أو بيانات مستخدمين.
- في Analytics اختر الفترة وApp ثم تطبيق. الافتراضي سبعة أيام من أصل 30 يوماً متاحة بالتوقيت UTC. تقتصر تفاصيل الأحداث والطلبات والتكلفة على البيئة المحددة. يعرض جدول Environments إجمالي كل التطبيقات في كل بيئة لنفس Project. اضغط يومياً لمعرفة توزيع حدث حسب اليوم وApp. تُعرض الأيام النشطة فقط.
- الطلبات هي الطلبات المحجوزة بعد فحص المفتاح، بما فيها بعض العمليات التي تفشل لاحقاً. قد ينتج عن طلب واحد عدة أحداث. لا يعاد جمع صفوف route عند جمع تكلفة ai. تقارن اللوحة أرصدة تقديرية تشمل الحجز عند عدم وصول بيانات الفوترة. تقرير المالك يستخدم POST /api/v1/owner/view مع section=analytics وreport يحوي from وto وapp وoffset وevent اختيارياً. تبقى صيغة usage السابقة متاحة عند حذف report. تُحسب المجاميع قبل تقسيم أسماء الأحداث إلى صفحات من 50 صفاً.
- لا تُجمع معرّفات للمستخدمين أو الجلسات من الأحداث. لا تتوفر DAU أو Retention أو Crash Reporting. الأخيرة خدمة مخطط لها منفصلة.

### بقية الخدمات

- Remote Config وFeature Flags عبر GET إلى `/config` و`/flags` بصلاحية config.read أو flags.read. اختر إصدار العميل بواسطة version ومعرّف تثبيت مستعار بواسطة installation. يحدد التسجيل App وPlatform. الأولوية لأول قاعدة مطابقة. يدعم الخادم ETag. لا تنشر أسراراً أو قرارات تفويض في القيم.
- Notifications رسائل داخل التطبيق. اقرأ `GET /notices?after=0` بمفتاح notices.read. الترتيب حسب id بحد أقصى 30. لا يوجد Push عبر نظام التشغيل.
- AI Gateway يستخدم POST إلى `/ai` مع route وprompt وصلاحية ai.use. حدّد Provider وModel وسعر الإدخال والإخراج بالسنت لكل مليون Token. الميزانية اليومية بوحدة µUSD. المسارات تدعم [OpenAI Chat Completions](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create) و[واجهة Gemini المتوافقة](https://ai.google.dev/gemini-api/docs/openai). يلزم للعميل العام حساب وترخيص بميزة ai. تحقّق من حدود الفوترة لدى المزوّد. الحجز تقدير وقد تختلف الفاتورة.
- راجع [Licenses](LICENSING.md) لاختيار وضع account أو device أو combined. الترخيص على مستوى البيئة. يؤثر اختيار App في مصدر قائمة الحسابات.

## الاستعادة والاختبارات

تكتب Backups نسخة واحدة من قاعدة البيانات المحددة وتستبدل سابقتها. احتفظ بالبصمة الظاهرة. أوقف البيئة قبل الاستعادة. تُستعاد البيانات المحلية وتُرفع مراجعات المستندات وتُحذف رموز الجلسات الموجودة في القاعدة المستعادة. عند فصل الحسابات المشتركة عن البيانات الخاصة، لا تستبدل استعادة البيانات الخاصة قاعدة الحسابات المشتركة. تشمل النسخة المحلية البيانات الحساسة ويجب تأمينها. احتفظ بنسخة مشفرة منفصلة من مجلد cloud بالكامل ومن ملفات R2.

من جذر المشروع شغّل اختبارات PHP المستقلة test/database.php وtest/analytics.php وtest/providers.php وtest/race.php. تختبر fixtures المزوّدين دون نقل بيانات خارجية. لا تثبت وصول بريد فعلي أو توافق حساب Google أو OpenAI أو R2. شغّل `sh tools/test-server.sh` على 8789 لبيئة test منفصلة، ثم test/platform.py وtest/storage.py وtest/api.py وtest/licenses.py عبر Python. انتظر انقضاء نافذة حدّ الطلبات بين الاختبارات. تعتمد اختبارات المتصفح على Chromium وPlaywright المحليين في _snapshots، وعلى تقديم dist على 8787. ينفّذ `node test/browser.mjs` الاختبارات على بيانات test بعد تهيئة sandbox/dev ببرنامج platform.py. شغّل `dart analyze` و`dart test/storage.dart` داخل sdk/dart. لا تستخدم بيانات الإنتاج في هذه الاختبارات.
## Owner backup metadata

A recovery view includes backup.digest, the SHA-256 digest of the current SQLite snapshot for the selected scope. Restore still requires the digest, owner password and paused environment.
The owner overview view also returns used (local file bytes), collection_count, published, and backup metadata for the selected scope. Only recovery includes the digest. Usage counters for requests, mail and AI are environment-wide UTC totals grouped by App.

## Owner usage and activity

The recovery section of `POST /api/v1/owner/view` includes `keys_active` for the selected environment. The Activity page combines that view with existing session and backup operations.

Both disk actions use the console cookie, origin and console-header checks. Supply `project` and `env` for context and audit attribution. The totals and budget cover the installation across all projects and environments.

- `POST /api/v1/owner/disk` reads a cached snapshot, measuring on the first request. Set `refresh: true` to remeasure after the 60-second cooldown. A competing measurement returns `disk_busy` (503). With `cached_only: true`, Overview gets a small summary or `{"cached":false}` without a scan.
- `POST /api/v1/owner/disk-settings` accepts integer fields `budget_mb` (1–1048576), `external_mb` (0–1048576), `warn_pct` (50–99), `crit_pct` (above warning through 100), and the current `version` (initially 0). A successful save returns updated settings and records an audit event. A version conflict returns `stale` (409). Invalid bounds return `invalid_budget` (422).

The owner supplies the budget and external allowance in MiB. Neither represents a hard limit enforced by the host. `total_bytes` adds that allowance to measured `local_bytes`. The scan covers managed storage and API logs, skips symlinks and reports R2 metadata separately in `remote`. Partition values may be unavailable and do not describe account quota. Category and project breakdowns allocate SQLite space without counting file blobs twice. Per-app table shares are estimates and shared overhead can be unattributed. The scanner checks a five-second budget between work units. A single slow SQLite call can exceed that budget. Check `partial`, `timeout`, `errors` and `measured_at` before comparing results. Only complete measurements update the UTC daily history, retained for up to 90 days. No scheduled job is required.
