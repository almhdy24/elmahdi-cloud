<?php

declare(strict_types=1);
if (PHP_SAPI!=='cli-server' || $_SERVER['REMOTE_ADDR']!=='127.0.0.1' || $_SERVER['HTTP_HOST']!=='127.0.0.1:8790') {
    http_response_code(403);
    exit;
}
umask(0077);
const API='http://127.0.0.1:8788/api/v1/projects/playground/envs/dev/apps/demo/';
const LOCAL=__DIR__.'/../../private/local/';
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'");
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
session_name('ec_demo');
session_save_path(LOCAL.'sessions');
session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true,'use_only_cookies'=>true]);
header('Cache-Control: no-store');
$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
$_SESSION['installation_key'] ??= bin2hex(random_bytes(32));
// The demo simulates a fingerprint, without collecting hardware identifiers.
$_SESSION['hardware'] ??= hash('sha256',"playground/dev/".random_bytes(32));
function h(mixed $s):string {return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function field(string $key):string {return is_string($_POST[$key] ?? null)?$_POST[$key]:'';}
function token(string $action):string {
    return '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'"><input type="hidden" name="action" value="'.h($action).'">';
}
function callApi(string $path,?array $payload=null,bool $multipart=false):array {
    $headers=['X-Project-Key: '.trim(file_get_contents(LOCAL.'demo-app.key'))];
    if (str_starts_with($path,'licenses/') || str_starts_with($path,'database/') || $path==='storage') {
        $headers[]='X-Installation-Key: '.$_SESSION['installation_key'];
        $headers[]='X-Hardware-Fingerprint: '.$_SESSION['hardware'];
    }
    if (isset($_SESSION['access'])) $headers[]='Authorization: Bearer '.$_SESSION['access'];
    $c=curl_init(API.$path);
    curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_PROXY=>'']);
    if ($payload!==null) {
        if (!$multipart) $headers[]='Content-Type: application/json';
        curl_setopt($c,CURLOPT_POSTFIELDS,$multipart?$payload:json_encode((object)$payload,JSON_THROW_ON_ERROR));
    }
    curl_setopt($c,CURLOPT_HTTPHEADER,$headers);
    $raw=curl_exec($c);
    $status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);
    if ($status===200 && $path==='storage' && ($payload['op'] ?? '')==='download') {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="demo-download"');
        echo $raw;
        exit;
    }
    $body=json_decode($raw ?: '{}',true);
    $op=isset($payload['op'])?' · '.$payload['op']:'';
    $line=($payload===null?'GET ':'POST ').explode('?',$path)[0].$op.' → '.$status;
    $_SESSION['trace']=array_slice([...($_SESSION['trace'] ?? []),$line],-8);
    if (!($body['ok'] ?? false)) throw new RuntimeException($body['code'] ?? 'connection_error');
    return $body;
}
function remember(array $result):void {
    session_regenerate_id(true);
    $_SESSION['csrf']=bin2hex(random_bytes(24));
    foreach (['access','refresh','expires','id'] as $key) $_SESSION[$key]=$result[$key];
}
function forget():void {
    $_SESSION=['installation_key'=>$_SESSION['installation_key'],'hardware'=>$_SESSION['hardware'],'csrf'=>bin2hex(random_bytes(24)),'trace'=>$_SESSION['trace'] ?? []];
    session_regenerate_id(true);
}
function friendly(Throwable $e):string {
    return match($e->getMessage()){
        'license_required'=>'تحتاج إلى ترخيص لهذه الخدمة. راجع تبويب الترخيص.',
        'private_download_required'=>'الملفات محمية بالترخيص. استخدم التنزيل المباشر.',
        'invalid_invite'=>'الرمز غير صالح أو استُخدم أو لا يخص هذا الحساب.',
        'hardware_mismatch'=>'بصمة هذا التثبيت لا تطابق البصمة المحددة.',
        'already_bound'=>'هذا الجهاز مرتبط بالترخيص مسبقاً.',
        'auth_required'=>'سجّل الدخول بحساب التطبيق لاستخدام هذا الترخيص.',
        'duplicate'=>'البريد مسجّل. جرّب تسجيل الدخول.',
        'credentials'=>'تحقق من البريد وكلمة المرور.',
        'invalid_password'=>'اختر كلمة مرور بين 10 و72 بايت.',
        'disabled','denied'=>'تحقق من الخدمة وصلاحيات مفتاح المختبر في لوحة المالك.',
        'quota'=>'امتلأت مساحة الملفات. احذف ملفاً أو ارفع الحصة من لوحة المالك.',
        'too_many'=>'انتظر دقيقة ثم أعد المحاولة.',
        'unsupported_type','too_large'=>'نوع الملف غير مدعوم أو حجمه أكبر من 1 MiB.',
        'mail_not_configured'=>'البريد غير مهيأ على الخادم المحلي.',
        'unauthorized'=>'انتهت الجلسة. سجّل الدخول مجدداً.',
        'stale'=>'تغيّر المستند. راجع أحدث نسخة.',
        default=>'تعذر إتمام العملية. '.(preg_match('/^[a-z_]+$/D',$e->getMessage())?$e->getMessage():'')
    };
}
$tabs=['config'=>'الإعدادات','notes'=>'ملاحظاتي','files'=>'ملفاتي','license'=>'الترخيص','account'=>'حسابي'];
$tab=array_key_exists($_GET['tab'] ?? '',$tabs)?$_GET['tab']:'config';
$flash=$_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$ctx=$_SESSION['ctx'] ?? ['platform'=>'web','version'=>'1.0','installation'=>bin2hex(random_bytes(8))];
$_SESSION['ctx']=$ctx;
$rights=null;
$post=$_SERVER['REQUEST_METHOD']==='POST';
if ($post && !hash_equals($_SESSION['csrf'],field('csrf'))) {http_response_code(403); exit;}
$notes=$files=$sessions=[];$config=null;$profile=null;$link=null;
try {
    $action=field('action');
    if (isset($_SESSION['refresh']) && $_SESSION['expires']<=time()+5 && $action!=='refresh') {
        remember(callApi('auth/refresh',['refresh'=>$_SESSION['refresh']]));
    }
    if ($post) {
        $message='تم الحفظ';
        $id=field('id');
        switch ($action) {
            case 'redeem':
                callApi('licenses/redeem',['code'=>field('code'),'name'=>'PHP Demo']);
                $message='تم تفعيل الترخيص';break;
            case 'download':
                callApi('storage',['op'=>'download','id'=>$id]);break;
            case 'target':
                $new=['platform'=>field('platform'),'version'=>field('version'),'installation'=>field('installation')];
                callApi('config?'.http_build_query($new));
                $_SESSION['ctx']=$new;
                $message='تم تطبيق الاستهداف';break;
            case 'login':case 'register':
                remember(callApi('auth/'.$action,['name'=>field('name'),'email'=>field('email'),'password'=>field('password'),'device'=>'PHP demo']));
                $tab='notes';$message='تم تسجيل الدخول';break;
            case 'logout':case 'logout-all':
                try {callApi('auth/'.$action,[]);} finally {forget();}
                $message='تم تسجيل الخروج';break;
            case 'refresh':
                remember(callApi('auth/refresh',['refresh'=>$_SESSION['refresh'] ?? '']));
                $message='تم تدوير الرموز';break;
            case 'profile':callApi('auth/profile',['name'=>field('name')]);break;
            case 'revoke':callApi('auth/revoke',['id'=>$id]);break;
            case 'request-verification':case 'request-reset':
                callApi('auth/'.$action,['email'=>field('email')]);$message='راجع بريدك';break;
            case 'verify':case 'reset':
                callApi('auth/'.$action,['code'=>field('code'),'password'=>field('password')]);break;
            case 'create':case 'edit':case 'delete':
                $title=trim(field('title'));
                if ($action!=='delete' && $title==='') throw new RuntimeException('empty_title');
                callApi('database/notes',['op'=>$action,'id'=>$id,'revision'=>(int)field('revision'),
                    'data'=>['title'=>$title,'done'=>isset($_POST['done'])]]);
                $message=$action==='delete'?'تم حذف الملاحظة':'تم حفظ الملاحظة';break;
            case 'upload':
                $f=$_FILES['file'] ?? null;
                if (!$f || $f['error']!==UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new RuntimeException('upload_failed');
                if ($f['size']>1048576) throw new RuntimeException('too_large');
                callApi('storage',['file'=>new CURLFile($f['tmp_name'],'application/octet-stream',basename($f['name'])),
                    'folder'=>field('folder'),'public'=>isset($_POST['public'])?'1':'0'],true);$message='تم رفع الملف';break;
            case 'remove':case 'update':
                callApi('storage',['op'=>$action==='remove'?'delete':'update','id'=>$id,'folder'=>field('folder'),'public'=>isset($_POST['public'])]);break;
            case 'link':
                $data=callApi('storage',['op'=>'link','id'=>$id]);
                $_SESSION['download']=API.'files/'.$data['id'].$data['query'];$message='رابط صالح لخمس دقائق';break;
            default:throw new RuntimeException('unknown_action');
        }
        $_SESSION['flash']=[true,$message];
    } else {
        if ($tab==='license') $rights=callApi('licenses/check',[]);
        try {$config=callApi('config?'.http_build_query($ctx));}
        catch(Throwable $e) {$flash=[false,friendly($e)];}
        $values=$config['values'] ?? [];
        if ($tab==='files' && ($values['show_files'] ?? true)===false) $tab='config';
        $after=(string)($_GET['after'] ?? '');
        if (isset($_SESSION['access'])) {
            if ($tab==='notes') {
                $query=['op'=>'list','after'=>$after];
                if (in_array($_GET['done'] ?? '',['0','1'],true)) $query+=['field'=>'done','equals'=>$_GET['done']==='1'];
                $notes=callApi('database/notes',$query);
            } elseif ($tab==='files') {
                $files=callApi('storage',['op'=>'list','after'=>$after]);
                $link=$_SESSION['download'] ?? null; unset($_SESSION['download']);
            } elseif ($tab==='account') {
                $profile=callApi('auth/me',[])['user'];
                $sessions=callApi('auth/sessions',[])['sessions'];
            }
        }
    }
} catch(Throwable $e) {
    if ($e->getMessage()==='unauthorized') forget();
    $flash=[false,friendly($e)];
    if ($post) $_SESSION['flash']=$flash;
}
if ($post) {header('Location: /?tab='.$tab,true,303);exit;}
$logged=isset($_SESSION['access']);
$values=$config['values'] ?? [];
$showFiles=($values['show_files'] ?? true)!==false;
require __DIR__.'/../view.php';
