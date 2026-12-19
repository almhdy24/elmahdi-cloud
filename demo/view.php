<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>مختبر الويب · Elmahdi Cloud</title>
<link rel="stylesheet" href="/app.css">
</head>
<body>
<header><div><strong>مختبر الويب</strong> <code>playground / dev</code><a href="http://127.0.0.1:8787/" target="_blank" rel="noopener">لوحة المالك ↗</a></div></header>
<main>
<nav>
<?php foreach ($tabs as $key=>$label): if ($key==='files'&&!$showFiles) continue;?>
<a href="?tab=<?=$key?>" <?=$key===$tab?'aria-current="page"':''?>><?=$label?></a>
<?php endforeach?>
</nav>
<?php if ($flash):?><p role="status" class="<?=$flash[0]?'success':'error'?>"><?=h($flash[1])?></p><?php endif?>
<?php if ($tab==='config'):?>
<section class="line"><h1>إعدادات التطبيق</h1><a href="?tab=config">جلب آخر إصدار ↻</a></section>
<p><?=h(is_string($values['welcome'] ?? null)?$values['welcome']:'')?></p>
<p>في لوحة المالك اختر <b>مختبر الويب</b> ثم غيّر <code>show_files</code> وانشر المسودة. حدّث هذه الصفحة لمشاهدة ظهور تبويب الملفات أو اختفائه.</p>
<h2>الإصدار <?=h($config['revision'] ?? '—')?></h2>
<?php foreach ($values as $key=>$v):?>
<section class="entry"><code><?=h($key)?></code><code><?=h(json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?></code></section>
<?php endforeach?>
<details><summary>محاكاة جهاز وإصدار مختلف</summary>
<form method="post"><?=token('target')?>
<label>المنصة<select name="platform"><?php foreach(['web','android','ios','windows','macos','linux'] as $os):?><option <?=$ctx['platform']===$os?'selected':''?>><?=$os?></option><?php endforeach?></select></label>
<label>الإصدار<input name="version" dir="ltr" required value="<?=h($ctx['version'])?>"></label>
<label>معرّف التثبيت<input name="installation" dir="ltr" value="<?=h($ctx['installation'])?>"></label>
<button>تطبيق</button></form></details>
<?php if(!$logged):?><a href="?tab=account">جرّب حساباً وملاحظات وملفات خاصة ←</a><?php endif?>
<?php elseif ($tab==='license'):?>
<div class="line"><h1>ترخيص التطبيق</h1><a href="?tab=license">تحقّق مجدداً ↻</a></div>
<p><?=$logged?'الحساب الحالي وهذا التثبيت':'هذا التثبيت فقط. سجّل الدخول لاختبار ربط الحساب.'?></p>
<?php if ($rights):?>
<p class="<?=$rights['active']?'success':''?>"><?=$rights['active']?'الوصول متاح':'لا يوجد ترخيص نشط لهذا السياق'?></p>
<?php foreach($rights['grants'] as $grant):?>
<div class="entry"><strong><?=h($grant['mode'])?></strong><code><?=h(implode(', ',$grant['features']))?></code>
<small><?=$grant['expires']?gmdate('Y-m-d H:i',$grant['expires']).' UTC':'دائم'?></small></div>
<?php endforeach?>
<?php endif?>
<form method="post"><?=token('redeem')?>
<label>رمز الاستخدام الواحد<input name="code" required dir="ltr" type="password" autocomplete="off" placeholder="lic_…" maxlength="52"></label>
<button>تفعيل الترخيص</button></form>
<details><summary>بصمة الجهاز التجريبية</summary>
<p>هذه قيمة عشوائية لمحاكاة جهاز داخل جلسة المتصفح. انسخها إلى حقل البصمة المحددة عند إصدار ترخيص من اللوحة. نافذة خاصة جديدة تمثل جهازاً آخر.</p>
<pre id="demo-hardware"><?=h($_SESSION['hardware'])?></pre></details>
<?php elseif (!$logged):?>
<h1>حساب المختبر</h1>
<p>استخدم بيانات تجريبية فقط. حساب المختبر مستقل عن حساب المالك وورقتك.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
<label>البريد الإلكتروني<input type="email" required name="email" dir="ltr" autocomplete="username"></label>
<label>كلمة المرور<input type="password" name="password" required minlength="10" maxlength="72" dir="ltr" autocomplete="current-password" placeholder="10 أحرف على الأقل"></label>
<div class="line"><button name="action" value="register">إنشاء حساب تجريبي</button><button class="quiet" name="action" value="login">دخول</button></div></form>
<details><summary>نسيت كلمة المرور</summary>
<p>يتطلب إعداد البريد في API.</p>
<form method="post"><?=token('request-reset')?><label>البريد<input name="email" required type="email"></label><button>إرسال رمز</button></form>
<form method="post"><?=token('reset')?><label>الرمز<input name="code" required></label><label>كلمة مرور جديدة<input name="password" type="password" minlength="10" required></label><button>تعيين</button></form></details>
<?php elseif ($tab==='notes'):?>
<h1>ملاحظاتي</h1>
<form method="post" class="line"><?=token('create')?><input name="title" aria-label="عنوان الملاحظة" required maxlength="200" placeholder="اكتب ملاحظة خاصة"><button>إضافة</button></form>
<div class="line"><a href="?tab=notes">الكل</a><a href="?tab=notes&done=0">قيد العمل</a><a href="?tab=notes&done=1">مكتملة</a></div>
<?php $docs=$notes['documents'] ?? []; $size=max(1,min(20,(int)($values['page_size'] ?? 10)));$visible=array_slice($docs,0,$size);
foreach ($visible as $doc):?>
<form class="item" method="post">
<input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="id" value="<?=h($doc['id'])?>"><input type="hidden" name="revision" value="<?=h($doc['revision'])?>">
<input name="title" aria-label="الملاحظة" required maxlength="200" value="<?=h($doc['data']['title'] ?? '')?>">
<div class="line"><label><input type="checkbox" name="done" <?=!empty($doc['data']['done'])?'checked':''?>> مكتملة</label>
<small>v<?=h($doc['revision'])?></small>
<button name="action" value="edit" class="quiet">حفظ</button><button class="danger" name="action" value="delete">حذف</button></div></form>
<?php endforeach; if (!$visible):?><p>لا توجد ملاحظات هنا.</p><?php endif?>
<?php if(count($docs)>$size || !empty($notes['next'])):?><a href="?tab=notes&done=<?=urlencode((string)($_GET['done'] ?? ''))?>&after=<?=h(end($visible)['id'])?>">الصفحة التالية</a><?php endif?>
<?php elseif ($tab==='files'):?>
<h1>ملفاتي</h1>
<p>صورة PNG أو JPEG أو WebP أو ملف PDF أو نص. الحد الأقصى 1 MiB.</p>
<?php if($link):?><a id="download" href="<?=h($link)?>">تنزيل الملف برابط مؤقت</a><?php endif?>
<form method="post" enctype="multipart/form-data"><?=token('upload')?>
<input type="file" name="file" required aria-label="الملف"><label>المجلد<input name="folder" maxlength="120"></label>
<div class="line"><label><input type="checkbox" name="public"> عام لأي شخص لديه الرابط</label><button>رفع الملف</button></div></form>
<?php foreach ($files['files'] ?? [] as $f):?>
<form class="item" method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="id" value="<?=h($f['id'])?>">
<div class="line"><strong><?=h($f['name'])?></strong><small><?=h($f['bytes'])?> B</small>
<?php if($f['public']):?><a href="<?=h(API.'files/'.$f['id'])?>">رابط عام</a><?php endif?></div>
<label>المجلد<input name="folder" maxlength="120" value="<?=h($f['folder'])?>"></label>
<div class="line"><label><input type="checkbox" name="public" <?=$f['public']?'checked':''?>> عام</label><button name="action" value="update" class="quiet">حفظ</button><button name="action" value="download">تنزيل</button><button name="action" value="link">رابط مؤقت</button><button class="danger" name="action" value="remove">حذف</button></div></form>
<?php endforeach; if(!empty($files['next'])):?><a href="?tab=files&after=<?=h($files['next'])?>">الصفحة التالية</a><?php endif?>
<?php elseif ($tab==='account' && $profile):?>
<h1>حسابي</h1><p><?=h($profile['email'])?> · <?=$profile['verified']?'مؤكد':'غير مؤكد'?></p>
<form method="post"><?=token('profile')?><label>الاسم<input name="name" required value="<?=h($profile['name'])?>"></label><button>تحديث الاسم</button></form>
<details><summary>تأكيد البريد الإلكتروني</summary><p>يتطلب إعداد البريد في API.</p>
<form method="post"><?=token('request-verification')?><input type="hidden" name="email" value="<?=h($profile['email'])?>"><button>طلب رمز</button></form>
<form method="post"><?=token('verify')?><label>رمز التأكيد<input name="code" required></label><button>تأكيد</button></form></details>
<h2>الأجهزة</h2>
<?php foreach ($sessions as $row):?><form class="line" method="post"><?=token('revoke')?><input type="hidden" name="id" value="<?=h($row['id'])?>"><?=h($row['device'])?> · <?=gmdate('Y-m-d',$row['until_at'])?><button class="quiet">إنهاء الجلسة</button></form><?php endforeach?>
<form method="post" class="line"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><button name="action" value="refresh">تجديد الجلسة</button><button class="quiet" name="action" value="logout">خروج</button><button class="danger" name="action" value="logout-all">خروج من الكل</button></form>
<?php endif?>
<details><summary>آخر طلبات API</summary><pre><?=h(implode("\n",array_reverse($_SESSION['trace'] ?? [])))?></pre></details>
</main></body></html>
