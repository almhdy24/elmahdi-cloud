# Elmahdi Cloud

لوحة مالك واحدة مبنية بـ Vue 3 وTypeScript وVite. تعمل API على CodeIgniter 4 وSQLite. تملك كل بيئة إعداداتها ومفاتيحها وحساباتها ومواردها الخاصة.

## التشغيل المحلي

- افتح [لوحة المالك](http://127.0.0.1:8787/) و[حالة API](http://127.0.0.1:8788/api/v1/health) و[تطبيق PHP](http://127.0.0.1:8790/) على الجهاز نفسه. استخدم 127.0.0.1.
- شغّل `php ~/projects/elmahdi-fresh/tools/local.php` في Termux لعرض بيانات الدخول المحلية ورمز TOTP المتغير. لا تشارك مخرجاته.
- لإعداد تثبيت جديد فقط، شغّل `php tools/init.php local example Example` ثم `php tools/demo.php` من مجلد elmahdi-fresh. يرفض المثبّت الكتابة فوق بيئة موجودة. يمكن إنشاء بيئة اختبار منفصلة بـ `php tools/init.php test sandbox Sandbox`.
- للبناء، نفّذ `npm ci` ثم `npm run build` داخل panel.almhdy24.com. بعد إيقاف أي خوادم محلية على نفس المنافذ، شغّل `sh tools/serve.sh` من جذر المشروع. يقدّم مجلد dist فقط.
- لاختبار Remote Config اختر playground / dev وعدّل show_files. احفظ المسودة وانشرها ثم أعد تحميل التطبيق. جرّب تسجيل حساب وتعديل مستند ورفع ملف صغير. يرتبط تطبيق التجربة بـ App اسمه demo.

## إعداد Project جديد

1. اختر إضافة Project من القائمة، وأدخل الاسم وProject ID وEnvironment. كرر المعرّف مع dev أو prod لإنشاء بيئة منفصلة.
2. من الإعدادات فعّل الخدمات المطلوبة فقط. اختر Apps ثم تسجيل App. حدّد Package name لـ Android أو Bundle ID لـ iOS أو Client ID وWeb Origin بصيغة HTTPS لـ Web.
3. حسابات App وبياناتها خاصة افتراضياً. عند التسجيل يمكن مشاركة الحسابات فقط، أو الحسابات والبيانات معاً داخل البيئة. هذه الخيارات دائمة. حصة Local مقيدة أيضاً بحد قاعدة البيانات. عيّن Default Storage من Allowed Backends وحدّد صلاحيات القراءة والكتابة لكل نوع.
4. انسخ Public Key عند إصداره. من API Keys أصدر مفاتيح محدودة إضافية أو ألغها. التدوير يوقف المفتاح السابق فوراً. لا تضع Server Key في عميل Web أو الهاتف.
5. راجع [دليل الخدمات والاختبارات](SERVICES.md) و[التراخيص](LICENSING.md) و[SDK](sdk/dart/README.md).

تم إيقاف مسارات العملاء دون App. لا تُقبل مفاتيح Project غير المرتبطة. تبقى السجلات القديمة في قواعدها دون حذف. لا تنقل إعدادات المشاركة ملفات قائمة.

## تجهيز الإصدار

1. احتفظ بنسخة مشفرة خارج الخادم من الملفات الخاصة وقاعدة البيانات مع إيقاف الكتابة. اختبر نسخة معزولة قبل تبديل الجذور. شغّل `python3 tools/package.py` بعد بناء Vue ثم `cd release && sha256sum -c SHA256SUMS`.
2. استخرج api.almhdy24.com.zip في مجلد مستقل واضبط Document Root على public فقط. يلزم PHP 8.3+ وintl وmbstring وfileinfo وopenssl وPDO SQLite وSQLite 3.27+ مع JSON. يلزم cURL للاتصالات الخارجية وSigV4 لـ R2. تحقّق من دعم الخادم للاتصالات والمهلات وحصة القرص.
3. للتثبيت الأول حصراً، جهّز بيانات المالك الخاصة باستخدام `php tools/init.php production example Example` إذا لم توجد من قبل. انقل محتويات private/production/cloud إلى writable/cloud بقناة آمنة ولا تستبدل قاعدة موجودة. امنح مجلد cloud صلاحية 0700 وملفاته 0600. احتفظ ببيانات الدخول خارج جذر الموقع. لا ترفع private أو test أو أدوات التطوير.
4. شغّل `php preflight.php` من جذر API الخاص. تأكد من عدم إمكانية الوصول إلى writable وapp وvendor عبر الويب. اختبر HTTPS وCORS وملفات SQLite وقفل الملفات على الاستضافة نفسها.
5. استخرج panel.almhdy24.com.zip مباشرة في جذر موقع اللوحة المستقل. يجب أن يظهر index.html وassets و.htaccess في الجذر. لا يلزم Node.js على الاستضافة. مجلد المصدر لا يصلح للنشر.
6. راجع حالة API ثم سجل الدخول واختبر App مخصصاً للاختبار قبل أي استخدام فعلي. عند الرجوع استعد الملفات والبيانات المتطابقة. راجع صلاحيات الوصول والتراخيص والمفاتيح بعد أي استعادة شاملة.

لا تتضمن الحزم بيانات المالك أو العملاء أو أسرار Providers. الاختبارات المحلية لا تثبت إعدادات HelioHost الفعلية أو تسليم رسائل خارجية.


## Branches

The repository is private on GitHub (`almhdy24/elmahdi-cloud`). `main` is the reviewed baseline. Branches that are not merged into `main`:

| Branch | Purpose |
|---|---|
| `audit/fixes` | Security audit fixes and findings (`docs/AUDIT/`): app lifecycle, push step-up, backup download, sign-in throttling, release guard. Not reviewed yet: do not merge blindly. |
| `fix/gateway-cors` | Owner CORS handling in the gateway and its smoke test (`docs/CORS_TEST_PLAN.md`); run the plan on a server first. |
| `feat/admin-remove-trials` | Removes the Trials pages from license-admin. |
| `feat/lab` | Local Lab (`lab/`): loopback test bench for apps against the API. |

Branches already merged into `main` were removed locally; their commits stay in `main` and in the archive bundle. See `docs/BRANCHES.md`.
