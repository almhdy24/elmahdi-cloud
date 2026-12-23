<?php

declare(strict_types=1);
namespace App\Controllers;

use App\Cloud\{Operations,EventInsights,Ed25519,SyncAdmin,SyncDb,SyncRelay,StorageBudget,BackupDownload,ClientInfo,AppBackup,Feedback,FeedbackAdmin,Push,PushAdmin,Control,Crashes,Idempotency,LicenseAdmin,Ai,ResendWebhook,Connectors,Meter,Objects,ProviderHttp,TransactionalMail,Budget,Data,Fault,Flags,Identity,Licensing,Owner,Projects,StoragePolicy,Store};

final class Gateway extends BaseController
{
    private ?string $service=null;
    private bool $local = false;
    private Projects $projects;
    private array $auth;
    private $lock=null;
    /** The app a 429 is counted against (Meter::refused), once the request has named a real app. */
    private ?array $refusedApp=null;

    /** Signed sync requests per app per day, on their own `sync` counter (A2: sync never uses the shared allowance). */
    public const SYNC_DAILY=100000;
    /** Unsigned pairing calls (pair/post, pair/get) per app per day, on `sync.pair`. A flood can only delay pairing. */
    public const SYNC_PAIR_DAILY=2000;
    /**
     * Requests per minute for one app across all its users (D2): 10 times its average rate, at least 1,200 (the old fixed value,
     * so small apps are unchanged) and at most 20,000. An app allowed 1,000,000 a day gets about 6,900 a minute for peaks.
     */
    public static function appMinute(array $app): int
    {
        if ((int)$app['daily'] === 0) return 20000;   // no daily cap: the per-minute budget stays, at its maximum
        return max(1200, min(20000, intdiv((int)$app['daily'] * 10, 1440)));
    }

    /** The daily request cap of an app; 0 in the console means no daily cap (sync, AI, mail and minute limits still apply). */
    public static function dailyLimit(array $app): int
    {
        return (int)$app['daily'] === 0 ? PHP_INT_MAX : (int)$app['daily'];
    }

    /**
     * Reset and verification mail a minute (C14): 2 per email address, 6 per client address and 60 per app. The old single
     * platform-wide bucket of 6 let one person block resets for every app; the app's own daily mail limit still applies.
     */
    public static function mailBudget(string $root,string $ip,string $app,string $email): void
    {
        Budget::check($root,'mail',$email,2);
        Budget::check($root,'mail-ip',$ip,6);
        Budget::check($root,'mail-app',$app,60);
    }

    /** Sync requests per address and minute that may fail before the device signature is accepted. */
    public const SYNC_FAIL_PER_MINUTE=30;

    public function health()
    {
        header_remove('X-Powered-By');
        return $this->response->setJSON(['service'=>'Elmahdi Cloud','version'=>'2','status'=>'online']);
    }

    /**
     * Readiness (B5): the console database opens and answers, and the data folder is writable. Cached for 3 seconds in the data
     * folder so a monitor polling it costs almost nothing; 503 on failure; never any detail about what failed.
     */
    public function ready()
    {
        header_remove('X-Powered-By');
        $this->response->setHeader('Cache-Control','no-store');
        $local=PHP_SAPI==='cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '')==='127.0.0.1' && in_array(getenv('EC_PREVIEW'),['local','test'],true);
        $root=$local ? ROOTPATH.'../private/'.getenv('EC_PREVIEW').'/cloud/' : WRITEPATH.'cloud/';
        $ok=\App\Cloud\Health::ready($root);
        return $this->response->setStatusCode($ok?200:503)->setJSON(['ok'=>$ok,'status'=>$ok?'ready':'unavailable']);
    }

    public function missing()
    {
        header_remove('X-Powered-By');
        return $this->response->setStatusCode(404)->setJSON(['ok'=>false,'code'=>'not_found','message_key'=>'not_found']);
    }

    private function run(callable $work, bool $exclusive = false, bool $storage = true)
    {
        umask(0077);
        header_remove('X-Powered-By');
        $this->response->setHeader('Cache-Control','no-store')->setHeader('X-Content-Type-Options','nosniff')
            ->setHeader('Vary','Origin')->setHeader('Referrer-Policy','no-referrer');
        try {
            $this->local = PHP_SAPI==='cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '')==='127.0.0.1'
                && in_array(getenv('EC_PREVIEW'),['local','test'],true);
            $root = $this->local ? ROOTPATH.'../private/'.getenv('EC_PREVIEW').'/cloud/' : WRITEPATH.'cloud/';
            Fault::check(is_file($root.'owner.php'),'not_initialized',503);
            $lock = fopen($root.'gate.lock','c');
            Fault::check($lock && flock($lock,($exclusive ? LOCK_EX : LOCK_SH)|LOCK_NB),'busy',503);
            $this->lock=$lock;
            if ($this->local) {
                Fault::check($_SERVER['HTTP_HOST']===('127.0.0.1:'.$_SERVER['SERVER_PORT']), 'origin',403);
            }
            $this->auth = require $root.'owner.php';
            $http=new ProviderHttp();
            // tools/gateway-smoke only: under `php -S` (never Apache or FastCGI) a file named by EC_TEST_PROVIDER may supply a fake provider.
            $fake=PHP_SAPI==='cli-server' ? getenv('EC_TEST_PROVIDER') : false;
            if (is_string($fake) && $fake!=='' && is_file($fake)) $http=require $fake;
            $this->projects = new Projects(Control::open($root),$root,$this->auth['sign'],$http);
            if ($storage) StorageBudget::apply($this->projects->db);
            $out = $work();
            return is_array($out) ? $this->response->setJSON(['ok'=>true]+$out) : $out;
        } catch (\Throwable $e) {
            if ($e instanceof \PDOException && in_array((int)($e->errorInfo[1]??0),[5,6],true)) Operations::count($root,'sqlite_busy');
            if ($e instanceof \PDOException && str_contains($e->getMessage(),'database is locked')) $e = new Fault('busy',503);
            if (!$e instanceof Fault) {
                log_message('error','Cloud failure {type} at {file} line {line}',[
                    'type'=>get_class($e),'file'=>basename($e->getFile()),'line'=>$e->getLine()]);
                $e = new Fault('unavailable',503);
            }
            if ($e->getCode()===429 && $this->refusedApp!==null && isset($this->projects)) {
                (new Meter($this->projects->db,$this->refusedApp))->refused($e->getMessage());
                (new \App\Cloud\OwnerAlerts($this->projects->db,$this->auth['sign']))->refused($this->refusedApp,$e->getMessage());
            }
            if ($e->getCode()===429) $this->response->setHeader('Retry-After',(string)($e instanceof Fault ? ($e->details['retry_after'] ?? 60) : 60));
            if ($e->getCode()===503) $this->response->setHeader('Retry-After',(string)($e instanceof Fault ? ($e->details['retry_after'] ?? 3) : 3));
            return $this->response->setStatusCode($e->getCode())->setJSON(['ok'=>false,'code'=>$e->getMessage(),'message_key'=>$e->getMessage()]
                +($e->details?['details'=>$e->details]:[]));
        } finally {
            if ($this->service!==null && $this->refusedApp!==null) {
                try {
                    (new Meter($this->projects->db,$this->refusedApp))->response($this->service,$this->response->getStatusCode());
                } catch (\Throwable) {
                    // Best effort, including when the database that failed is the console.
                }
            }
            if (isset($lock) && is_resource($lock)) fclose($lock);
        }
    }

    private function cors(string $origin, bool $admin): bool
    {
        $sent = $this->request->getHeaderLine('Origin');
        if ($admin || $sent!=='') {
            Fault::check($origin!=='' && $sent===$origin,'origin',403);
            $this->response->setHeader('Access-Control-Allow-Origin',$origin)
                ->setHeader('Access-Control-Allow-Headers','Content-Type, Idempotency-Key, X-Cloud-Console, X-Project-Key, X-Installation-Key, X-Hardware-Fingerprint, Authorization, If-None-Match, X-Sync-Group, X-Sync-Device, X-Sync-Timestamp, X-Sync-Nonce, X-Sync-Signature')
                ->setHeader('Access-Control-Allow-Methods','GET, POST, OPTIONS')
                ->setHeader('Access-Control-Expose-Headers','ETag, Retry-After, Idempotent-Replay')->setHeader('Access-Control-Max-Age','600');
            if ($admin) $this->response->setHeader('Access-Control-Allow-Credentials','true');
        }
        return $this->request->getMethod()==='OPTIONS';
    }

    /** Mutations accept an Idempotency-Key header. Without one the work simply runs. */
    private function once(string $scope,string $route,array $in,callable $work): mixed
    {
        $key=$this->request->getHeaderLine('Idempotency-Key');
        if ($key==='') return $work();
        [$result,$replay]=Idempotency::run($this->projects->db,$scope,$key,$route,$in,$work);
        if ($replay) $this->response->setHeader('Idempotent-Replay','true');
        return $result;
    }

    private function limit(string $group,int $n): void
    {
        Budget::check($this->projects->root,$group,$this->request->getIPAddress(),$n);
    }

    /** Largest JSON body in bytes per app service. Anything not listed gets the default. File uploads are capped separately. */
    public const BODY_LIMITS=['auth'=>8192,'licenses'=>4096,'events'=>16384,'crash'=>8192,'ai'=>40000,'push'=>16384,'feedback'=>16384,'backup'=>7340032,'sync'=>SyncRelay::BODY_LARGE];   // backup: a 5 MiB blob as base64 plus the envelope; sync: see SyncRelay::bodyLimit (push and snapshot/put only)
    public const BODY_DEFAULT=98304;
    public const UPLOAD_LIMIT=1114112;   // 1 MiB file plus multipart framing
    public const FORM_LIMITS=['feedback'=>3211264,'backup'=>5373952];   // multipart bodies: 3 x 1 MiB, 5 MiB, plus framing

    private function input(int $max=self::BODY_DEFAULT): array
    {
        Fault::check(strtolower(trim(explode(';',$this->request->getHeaderLine('Content-Type'))[0]))==='application/json','json_required',415);
        $declared=(int)$this->request->getHeaderLine('Content-Length');
        Fault::check($declared<=$max,'too_large',413);
        $body = (string)$this->request->getBody();
        Fault::check(strlen($body)<=$max,'too_large',413);
        $in = json_decode($body,true,32);
        Fault::check(is_array($in) && str_starts_with(ltrim($body),'{'),'invalid_json',400);
        // Retain the distinction between JSON objects and lists in config and documents.
        $raw = json_decode($body,false,32);
        if (isset($raw->data)) $in['data'] = $raw->data;
        if (is_array($raw->draft ?? null)) {
            foreach ($raw->draft as $i=>$flag) {
                if (isset($flag->default)) $in['draft'][$i]['default'] = $flag->default;
                if (is_array($flag->rules ?? null)) foreach ($flag->rules as $j=>$rule) {
                    if (isset($rule->value)) $in['draft'][$i]['rules'][$j]['value']=$rule->value;
                }
            }
        }
        return $in;
    }

    public function owner(string $action)
    {
        return $this->run(function () use ($action) {
            if ($this->cors($this->local?'http://127.0.0.1:8787':'https://panel.almhdy24.com',true)) return $this->response->setStatusCode(204);
            Fault::check($this->request->getHeaderLine('X-Cloud-Console')==='1','request',403);
            $this->limit('owner',120);
            $in = $this->input();
            if ($action==='login' || isset($in['password'])) {
                $this->limit('credentials',10);
                // Shared soft cap (audit F-12): above 30 attempts a minute every attempt is slowed, never refused; only a flood far beyond what
                // per-address limits allow (600 a minute) is refused. An attacker from a few addresses cannot keep the owner out.
                $wait=Budget::soft($this->projects->root,'owner-credentials','all',30,600);
                if ($wait>0) usleep($wait*1000);
            }
            $owner = new Owner($this->projects->db,$this->auth,$this->local,$this->projects->root.'owner.php');
            $done=$owner->handle($action,$in);
            if ($done!==null) return $done;
            // Signed-in owner only: old CodeIgniter log files are removed lazily, at most once a day (no scheduler on the host).
            \App\Cloud\Logs::prune(WRITEPATH.'logs');
            if (in_array($action,['restore','trash-purge'],true)) {
                // Replacing or erasing data files must not overlap app requests. The exclusive lock is taken only now, after the
                // session and the password were accepted (A5): an anonymous flood can no longer make every app answer busy.
                $this->exclusive();
            }
            if ($action==='backup-download') {   // the password was checked by Owner::handle; the answer is the file, not JSON
                $file=$this->projects->backupDownload($in);
                $this->response->setStatusCode(200)->setHeader('Content-Type','application/octet-stream')->setHeader('Content-Length',(string)$file['bytes'])
                    ->setHeader('Content-Disposition','attachment; filename="'.$file['name'].'"')->setHeader('X-Backup-SHA256',$file['digest'])->sendHeaders();
                while (ob_get_level()>0) ob_end_clean();
                BackupDownload::stream($file['handle']);
                return $this->response->setBody('');
            }
            if ($action==='client-info') {   // owner session only (Owner::handle ran above); never writes
                $ip=$this->request->getIPAddress();
                return ClientInfo::describe($_SERVER,$ip,config('App')->proxyIPs,'owner',120,Budget::peek($this->projects->root,'owner',$ip));
            }
            if (in_array($action,['push-send','push-purge'],true) && ($in['dry_run'] ?? false)!==true) {
                // Sending and purging are not repeatable by accident: a key is required, and a replay returns the stored answer.
                $key=$this->request->getHeaderLine('Idempotency-Key');
                Fault::check($key!=='','idempotency_required',400);
                // The password is checked above and must never reach the idempotency hash stored in the database.
                return $this->once('owner/'.hash('sha256',json_encode([$in['project'] ?? null,$in['env'] ?? null])).'/'.$action,
                    'owner/'.$action,array_diff_key($in,['password'=>1]),fn()=>$this->projects->handle($action,$in));
            }
            if (in_array($action,['feedback-reply','backup-purge-user'],true) && $this->request->getHeaderLine('Idempotency-Key')!=='') {
                return $this->once('owner/'.hash('sha256',json_encode([$in['project'] ?? null,$in['env'] ?? null])).'/'.$action,'owner/'.$action,$in,fn()=>$this->projects->handle($action,$in));
            }
            if ($this->projects->trash()->due()>0 && $this->lock) {
                // Erasing files must not overlap app requests; when one is running the sweep waits for a later owner request.
                if (flock($this->lock,LOCK_EX|LOCK_NB)) $this->projects->trash()->auto();
                else Fault::check(flock($this->lock,LOCK_SH|LOCK_NB),'busy',503);   // a failed upgrade may have released the shared lock
            }
            if (in_array($action,['trash','trash-restore'],true)) {   // trash-purge is idempotent by itself; a stored `purged:false` must never be replayed
                $key=$this->request->getHeaderLine('Idempotency-Key');
                if ($key!=='') return $this->once('owner/'.hash('sha256',json_encode([$in['project'] ?? null,$in['env'] ?? null])).'/'.$action,'owner/'.$action,$in,fn()=>$this->projects->handle($action,$in));
            }
            return $this->projects->handle($action,$in);
        });
    }

    /** Upgrades the shared gateway lock to exclusive, or answers busy (and keeps the shared lock) while app requests run. */
    private function exclusive(): void
    {
        Fault::check($this->lock!==null,'busy',503);
        if (flock($this->lock,LOCK_EX|LOCK_NB)) return;
        flock($this->lock,LOCK_SH|LOCK_NB);   // a failed upgrade may have released the shared lock
        throw new Fault('busy',503);
    }

    public function webhook(string $project,string $env)
    {
        return $this->run(function () use ($project,$env) {
            $this->limit('webhook',90);
            $p=$this->projects->find($project,$env);
            Fault::check($this->projects->platform()->installed(),'not_found',404);
            $db=$this->projects->db;
            $vault=new Connectors($db,$this->auth['sign']);
            return (new ResendWebhook($db,$vault))->receive($p['id'],(string)$this->request->getBody(),
                $this->request->getHeaderLine('svix-id'),$this->request->getHeaderLine('svix-timestamp'),
                $this->request->getHeaderLine('svix-signature'));
        });
    }

    public function appClient(string $project,string $env,string $slug,string $service,string $part='')
    {
        $token = $this->request->getHeaderLine('Authorization');
        $token = str_starts_with($token,'Bearer ') ? substr($token,7) : '';
        $licenseRead=$service==='licenses' && $part==='check' && $token==='';
        $storage=!$licenseRead && !in_array($service,['config','flags'],true);
        return $this->run(function () use ($project,$env,$service,$part,$slug,$licenseRead,$token) {
            $p = $this->projects->find($project,$env);
            $registry=$this->projects->platform();
            $app=$registry->app($p['id'],$slug);
            $this->refusedApp=$app;
            $this->service=$service;
            if ($this->cors($app['origin'],false)) return $this->response->setStatusCode(204);
            if ($service==='sync') return $this->sync($p,$app,$slug,$part);
            $core=in_array($service,['config','flags'],true) ||
                ($service==='licenses' && in_array($part,['check','trial-status'],true));
            $prefix=$core?'core-':'';
            // B6: behind a carrier or office NAT many phones share one address. With an installation key the limit is that
            // installation's (120 a minute) and the address only has a 10 times higher guard; without one, 120 per address.
            $installation=$this->request->getHeaderLine('X-Installation-Key');
            if (preg_match('/^[a-f0-9]{64}$/D',$installation)===1) {
                $this->limit($prefix.'public-guard',1200);
                Budget::check($this->projects->root,$prefix.'public-installation',$p['id'].'/'.$slug.'/'.$installation,120);
            } else {
                $this->limit($prefix.'public',120);
            }
            $upload = in_array($service,['storage','objects','app-storage'],true) && str_starts_with($this->request->getHeaderLine('Content-Type'),'multipart/form-data');
            $form = isset(self::FORM_LIMITS[$service]) && $this->request->getMethod()==='POST' && str_starts_with($this->request->getHeaderLine('Content-Type'),'multipart/form-data');
            $in = $this->request->getMethod()==='GET' ? ['op'=>'list']+$this->request->getGet() :
                ($upload ? ['op'=>'upload']+$this->request->getPost() : ($form ? $this->request->getPost() : $this->input(self::BODY_LIMITS[$service] ?? self::BODY_DEFAULT)));
            if ($upload) Fault::check((int)$this->request->getHeaderLine('Content-Length')<=self::UPLOAD_LIMIT,'too_large',413);
            if ($form) Fault::check((int)$this->request->getHeaderLine('Content-Length')<=self::FORM_LIMITS[$service],'too_large',413);
            $read = in_array($in['op'] ?? '',['list','get','changes','link','download'],true);
            $unified=$service==='app-storage';
            if ($unified) {
                $backend=StoragePolicy::resolve($app,$in);
                $service=$backend==='r2'?'objects':'storage';
                if ($service==='objects') Fault::check(empty($in['public']) && empty($in['folder']) &&
                    !in_array($in['op']??'',['link','update'],true),'unsupported_operation');
            } elseif (in_array($service,['storage','objects'],true)) {
                StoragePolicy::resolve($app,['backend'=>$service==='objects'?'r2':'local']);
            }
            $scope = match($service) {
                'objects'=>$read?'objects.read':'objects.write','notices'=>'notices.read','events'=>'events.write','crash'=>'crash.write',
                'mail'=>'mail.send','push'=>'push.register','ai'=>'ai.use','flags'=>'flags.read',
                'licenses'=>str_starts_with($part,'admin-')?'licenses.manage':'licenses.use', 'auth'=>'auth.start', 'config'=>'config.read',
                'storage'=>$read?'files.read':'files.write',
                'database'=>$read?'documents.read':'documents.write',
                'feedback'=>'feedback.write','backup'=>'backup.use'
            };
            $kind = $this->projects->authorize($p,$this->request->getHeaderLine('X-Project-Key'),$service,$scope,$app);
            if ($kind==='server') Fault::check($this->request->getHeaderLine('Origin')==='','server_only',403);
            if ($app['platform']==='web' && $kind==='public') Fault::check($this->request->getHeaderLine('Origin')===$app['origin'],'origin',403);
            $meter=new Meter($this->projects->db,$app);
            Budget::check($this->projects->root,$prefix.'app',$p['id'].'/'.$slug,self::appMinute($app));
            if (in_array($service,['licenses','config','flags'],true) && !str_starts_with($part,'admin-')) $meter->reserveCore(self::dailyLimit($app));
            else $meter->reserve('requests',self::dailyLimit($app));
            if ($service==='events') {
                // D5 to D8: names (as before) or {name, props}; an optional app version. The meter counts first; insights
                // record only what it counted and never fail the request.
                [$names,$events,$version]=EventInsights::parse($in);
                $counted=$meter->events(['events'=>$names]);
                (new EventInsights($this->projects->db,$this->auth['sign']))->record($app,$events,$this->request->getHeaderLine('X-Installation-Key'),$version);
                return $counted;
            }
            if ($service==='crash') return (new Crashes($this->projects->db))->report($app,$in);
            if ($service==='notices') return ['notifications'=>$this->projects->db->rows(
                'SELECT id,title,body,created,expires FROM notices WHERE pid=? AND app=? AND active=1 AND expires>? AND id>? ORDER BY id LIMIT 30',
                [$p['id'],$slug,time(),max(0,(int)($in['after']??0))])];
            if ($service==='config'||$service==='flags') {
                $in['app']=$slug;
                $in['platform']=$app['platform'];
                $data = ['revision'=>$p['revision'],'values'=>Flags::resolve($p['id'],$this->projects->published($p),$in)];
                if ($service==='config') $data['status']=Flags::gate($data['values'],(string)($in['version'] ?? ''));
                if ($service==='flags') $data['values']=(object)array_filter((array)$data['values'],'is_bool');
                $etag = '"'.hash('sha256',json_encode($data)).'"';
                $this->response->setHeader('ETag',$etag)->setHeader('Cache-Control','private, max-age=60')->setHeader('Vary','Origin, X-Project-Key');
                // Proxies may weaken the validator (W/"...") or send a list; any entry that matches is a hit.
                $seen=array_map(static fn($t)=>preg_replace('/^W\//','',trim($t)),explode(',',$this->request->getHeaderLine('If-None-Match')));
                return in_array($etag,$seen,true) ? $this->response->setStatusCode(304) : $data;
            }
            $vault=new Connectors($this->projects->db,$this->auth['sign']);
            $transport=new ProviderHttp();
            if ($service==='mail') {
                Fault::check($kind==='server','server_only',403);
                return (new TransactionalMail($this->projects->db,$vault,$transport,$this->auth['sign']))->send($app,$in);
            }
            $db = $licenseRead ? null : $this->projects->storeFor($p,$app,'auth');
            $key=$this->request->getHeaderLine('X-Installation-Key');
            $fp=$this->request->getHeaderLine('X-Hardware-Fingerprint');
            if ($service==='push') {
                // Public keys only: a server key has no installation and nothing to register.
                Fault::check($kind==='public','denied',403);
                $this->limit('push',60);
                Fault::check(preg_match('/^[a-f0-9]{64}$/D',$key)===1,'installation_required');
                Budget::check($this->projects->root,'push-installation',$p['id'].'/'.$slug.'/'.$key,30);
                if ($token!=='') Fault::check(in_array('auth',$p['services'],true),'auth_required',403);
                $subject=$token==='' ? null : Identity::subject($db,$token);
                $push=new Push($this->projects->db,$p,$app,$this->auth['sign']);
                return $this->once($p['id'].'/'.$slug.'/push-'.$key,'push/'.$part,$in,fn()=>$push->handle($part,$in,$key,$subject));
            }
            if ($service==='feedback') {
                // Public keys only: a server key has no installation and nothing to report.
                Fault::check($kind==='public','denied',403);
                $send=in_array($part,['send','attach'],true);
                $this->limit($send?'feedback-send':'feedback',$send?10:60);
                Fault::check(preg_match('/^[a-f0-9]{64}$/D',$key)===1,'installation_required');
                Budget::check($this->projects->root,'feedback-installation',$p['id'].'/'.$slug.'/'.$key,20);
                if ($token!=='') Fault::check(in_array('auth',$p['services'],true),'auth_required',403);
                $subject=$token==='' ? null : Identity::subject($db,$token);
                $uploads=$form ? $this->uploads() : [];
                $feedback=new Feedback($this->projects->db,$p,$app,$this->auth['sign'],fn()=>$this->projects->storeFor($p,$app,'data'));
                $run=fn()=>$feedback->handle($part,$in,$key,$subject,$uploads);
                if (!$send) return $run();
                return $this->once($p['id'].'/'.$slug.'/feedback-'.$key,'feedback/'.$part,$in+['files_sha256'=>$this->digest($uploads)],$run);
            }
            if ($service==='backup') {
                // Public keys with an account token: every backup belongs to one person of one app.
                Fault::check($kind==='public','denied',403);
                Fault::check(in_array('auth',$p['services'],true),'auth_required',403);
                Fault::check($token!=='','unauthorized',401);
                $subject=Identity::subject($db,$token);
                $write=in_array($part,['put','delete'],true);
                $this->limit($write?'backup-write':'backup',$write?30:90);
                Budget::check($this->projects->root,'backup-user',$p['id'].'/'.$slug.'/'.$subject,$write?10:60);
                $uploads=$form ? $this->uploads() : [];
                Fault::check(count($uploads)<=1,'invalid_backup');
                $backup=new AppBackup($this->projects->db,$p,fn(array $a)=>$this->projects->storeFor($p,$a,'data'));
                $run=fn()=>$backup->handle($part,$app,$subject,$in,$uploads[0] ?? null);
                if (!$write) return $run();
                $keyed=isset($in['payload']) && is_string($in['payload']) ? ['payload'=>hash('sha256',$in['payload'])]+$in : $in;
                return $this->once($p['id'].'/'.$slug.'/backup-'.$subject,'backup/'.$part,$keyed+['files_sha256'=>$this->digest($uploads)],$run);
            }
            if ($service==='licenses') {
                if (str_starts_with($part,'admin-')) return $this->licenseAdmin($p,$app,$slug,$kind,substr($part,6),$in,$db);
                Fault::check($kind==='public','denied',403);
                if ($token!=='') Fault::check(in_array('auth',$p['services'],true),'auth_required',403);
                $subject=$token===''?null:Identity::subject($db,$token);
                Fault::check($key==='' || preg_match('/^[a-f0-9]{64}$/D',$key),'installation_required');
                Fault::check($fp==='' || preg_match('/^[a-f0-9]{64}$/D',$fp),'fingerprint_required');
                $licenses=new Licensing($this->projects->db,$p,$this->auth['sign']);
                if ($part==='redeem') {
                    $this->limit('license-redeem',12);
                    return $this->once($p['id'].'/'.$slug.'/'.($subject ?? 'k'.$key),'redeem',$in,fn()=>$licenses->redeem($in,$subject,$key,$fp));
                }
                if ($part==='trial-start') {
                    $this->limit('trial-start',6);
                    Budget::check($this->projects->root,'trial-app',$p['id'].'/'.$slug,60);
                    return $licenses->trialStart($slug,$subject,$key,$fp,fn()=>$meter->reserve('trial_start',300));
                }
                if ($part==='trial-status') {
                    $this->limit('trial-status',60);
                    return $licenses->trialStatus($slug,$subject,$key,$fp);
                }
                Fault::check($part==='check','unknown_action',404);
                return $licenses->access($subject,$key,$fp,$slug);
            }
            if ($service==='auth') {
                // B6: refresh is frequent and harmless to repeat, so it does not share the sign-in budget. Account calls get 30 a
                // minute per address (shared addresses); sign-in keeps its limit of 10 a minute per account, from any address.
                if ($part==='refresh') {
                    $this->limit('identity-refresh',120);
                } else {
                    $this->limit('identity',30);   // sign-in also has its per-account limit (login-email, below)
                }
                if ($part==='register') {
                    Fault::check(!in_array('closed_registration',$p['services'],true),'registration_closed',403);
                    Budget::check($this->projects->root,'registration',$p['id'],15);
                }
                if (in_array($part,['request-reset','request-verification'],true)) {
                    self::mailBudget($this->projects->root,$this->request->getIPAddress(),$p['id'].'/'.$slug,strtolower(Fault::text($in['email'] ?? '',254)));
                }
                $mailer=null;
                if (in_array($part,['request-reset','request-verification'],true)) {
                    $mail=new TransactionalMail($this->projects->db,$vault,$transport,$this->auth['sign']);
                    $mailer=static fn($email,$purpose,$code)=>$mail->send($app,[
                        'request_id'=>bin2hex(random_bytes(16)),'to'=>$email,'code'=>$code],$purpose);
                }
                if ($part==='login' && is_string($in['email'] ?? null)) {
                    // Per account, on top of the per-IP limit: guessing one password from many addresses is slowed down too.
                    Budget::check($this->projects->root,'login-email',$p['id'].'/'.strtolower(mb_substr(trim($in['email']),0,254)),10);
                }
                if ($part==='delete-account') {
                    return Identity::delete($db,$this->projects->storeFor($p,$app,'data'),$token,$in,
                        fn($id)=>$this->projects->purgeAccount($p,$app,$id,
                            fn($each)=>(new Objects($this->projects->db,$vault,$transport))->purgeSubject($each,$id)));
                }
                return Identity::handle($db,$part,$in,$token,$mailer);
            }
            Fault::check($kind==='server' || in_array('auth',$p['services'],true),'auth_required',403);
            $subject = $kind==='server' ? 'server' : Identity::subject($db,$token);
            // Per-person and per-app ceilings, kept in files so they survive restarts and are shared by all workers.
            Budget::check($this->projects->root,'user',$p['id'].'/'.$slug.'/'.$subject,$subject==='server'?1200:240);
            if ($service==='ai') {
                if ($kind==='public') {
                    Fault::check(in_array('licenses',$p['services'],true),'license_required',403);
                    $access=(new Licensing($this->projects->db,$p,$this->auth['sign']))->access($subject,$key,$fp,$slug);
                    Fault::check(in_array('ai',$access['features'],true),'license_required',403);
                }
                $this->limit('ai',10);
                // A retry with the same Idempotency-Key returns the stored answer instead of buying a second completion.
                return $this->once($p['id'].'/'.$slug.'/'.$subject,'ai',$in,fn()=>(new Ai($this->projects->db,$vault,$transport))->generate($app,$in));
            }
            $objects=$service==='objects';
            if ($objects) $service='storage';
            $protected=in_array('require_'.$service,$p['services'],true);
            if ($kind!=='server' && $protected) {
                $access=(new Licensing($this->projects->db,$p,$this->auth['sign']))->access($subject,$key,$fp,$slug);
                Fault::check(in_array($service,$access['features'],true),'license_required',403);
            }
            if ($objects) {
                $objectWork=fn()=>(new Objects($this->projects->db,$vault,$transport))->handle($app,$subject,$in);
                $result=in_array($in['op'] ?? '',['upload','delete'],true)
                    ? $this->once($p['id'].'/'.$slug.'/'.$subject,'objects',$in+['file_sha256'=>isset($_FILES['file']['tmp_name']) && is_file($_FILES['file']['tmp_name']) ? hash_file('sha256',$_FILES['file']['tmp_name']) : ''],$objectWork)
                    : $objectWork();
                return isset($result['body'])?$this->fileResponse($result):($unified?['backend'=>$backend]+$result:$result);
            }
            if ($app['share_auth']!==$app['share_data']) $db=$this->projects->storeFor($p,$app,'data');
            if ($service==='database') {
                $principal=$kind==='server'?'server:'.$slug:$subject;
                $documents=fn()=>$this->projects->database($db,$principal)->documents($part,$in);
                return in_array($in['op'] ?? '',['create','edit','delete'],true)
                    ? $this->once($p['id'].'/'.$slug.'/'.$principal,'documents/'.$part,$in,$documents) : $documents();
            }
            if (($in['op'] ?? '')==='download') {
                $id=Fault::text($in['id'] ?? '',32);
                $row=$db->one("SELECT name,mime,body FROM files WHERE id=? AND (subject=? OR ?='server')",[$id,$subject,$subject]);
                return $this->fileResponse($row);
            }
            if ($protected) {
                Fault::check(($in['op'] ?? '')!=='link' && !in_array($in['public'] ?? false,[true,'1',1],true),'private_download_required',403);
            }
            $out = in_array($in['op'] ?? '',['upload','update','delete'],true)
                ? $this->once($p['id'].'/'.$slug.'/'.$subject,'files',$in+['file_sha256'=>isset($_FILES['file']['tmp_name']) && is_file($_FILES['file']['tmp_name']) ? hash_file('sha256',$_FILES['file']['tmp_name']) : ''],fn()=>Data::files($db,$subject,$in,$p['quota'],$app))
                : Data::files($db,$subject,$in,$p['quota'],$app);
            if ($unified) $out['backend']=$backend;
            if (($in['op'] ?? '')==='link') {
                $expires = time()+300;
                $out['query'] = '?expires='.$expires.'&sig='.hash_hmac('sha256',$p['id'].'/'.$slug.'/'.$out['id'].'/'.$expires,$this->auth['sign']);
            }
            return $out;
        },storage:$storage);
    }

    /**
     * Waraqatak sync relay (docs/SYNC_RELAY.md). The usual gateway checks run first: outer per-address guard, JSON and size,
     * public key with the `sync.use` scope, web origin, daily request meter and app budget. SyncRelay then applies the kill
     * switches, the device signature, group membership and the per-device and per-group limits. Bodies are never logged.
     */
    private function sync(array $p,array $app,string $slug,string $part)
    {
        $registry=$this->projects->platform();
        // Behind a proxy every client may share one address, so this is only an outer guard (contract 8.5).
        $this->limit('sync',3000);
        // Requests that never got past the device signature are cheap to send, so an address that keeps failing it is stopped
        // early (A2). A signed request is never counted here.
        $ip=$this->request->getIPAddress();
        $failing=Budget::peek($this->projects->root,'sync-fail',$ip);
        if ($failing!==null && $failing['used']>=self::SYNC_FAIL_PER_MINUTE) throw new Fault('too_many',429,['retry_after'=>max(1,$failing['resets_in'])]);
        $path=(string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''),PHP_URL_PATH);
        Fault::check(in_array($part,SyncRelay::PARTS,true) && str_ends_with($path,'/sync/'.str_replace('-','/',$part)),'not_found',404);
        Fault::check(strtolower(trim(explode(';',$this->request->getHeaderLine('Content-Type'))[0]))==='application/json','json_required',415);
        $max=SyncRelay::bodyLimit($part);
        Fault::check((int)$this->request->getHeaderLine('Content-Length')<=$max,'too_large',413);
        $kind=$this->projects->authorize($p,$this->request->getHeaderLine('X-Project-Key'),'sync','sync.use',$app);
        Fault::check($kind==='public','denied',403);
        if ($app['platform']==='web') Fault::check($this->request->getHeaderLine('Origin')===$app['origin'],'origin',403);
        // Sync is metered on its own counters, and only once SyncRelay has accepted the device signature (or, for the
        // unsigned pairing routes, on a small separate counter): it never uses the app's shared daily allowance (A2).
        $metered=false;
        $meter=function (bool $signed) use ($app,$p,$slug,&$metered): void {
            $metered=true;
            Budget::check($this->projects->root,'app',$p['id'].'/'.$slug,self::appMinute($app));
            (new Meter($this->projects->db,$app))->reserve($signed ? 'sync' : 'sync.pair',$signed ? self::SYNC_DAILY : self::SYNC_PAIR_DAILY);
        };
        Fault::check(Ed25519::available(),'unavailable',503);
        $body=(string)$this->request->getBody();
        Fault::check(strlen($body)<=$max,'too_large',413);
        $key=$this->request->getHeaderLine('X-Installation-Key');
        $key=preg_match('/^[a-f0-9]{64}$/D',$key)===1 ? $key : '';
        $fp=$this->request->getHeaderLine('X-Hardware-Fingerprint');
        $fp=preg_match('/^[a-f0-9]{64}$/D',$fp)===1 ? $fp : '';
        $flags=SyncAdmin::effective($p['id'],$this->projects->published($p),$app);
        // Emergency brake for when the console cannot be reached: `sync.disabled = true` in .env stops every sync route (docs/SYNC_RELAY.md).
        if (in_array(env('sync.disabled'),[true,'true','1',1],true)) $flags['sync_enabled']=false;
        $db=SyncDb::open($this->projects->root);
        // Sync space (contract 8.0): resolved here from the authenticated app, never from the request. A linked app also obeys
        // its host's switches; a host that is archived, disabled or gone stops every linked app.
        $space=SyncRelay::spaceOf($db,$p['id'],$slug);
        $hostFlags=null;
        if ($space!==$slug) {
            try {
                $hostFlags=SyncAdmin::effective($p['id'],$this->projects->published($p),$registry->app($p['id'],$space));
            } catch (Fault) {
                $hostFlags=['sync_enabled'=>false,'relay_enabled'=>false,'min_protocol'=>1];
            }
        }
        $relay=new SyncRelay($db,$p['id'],$slug,[
            'root'=>$this->projects->root,'secret'=>$this->auth['sign'],'installation'=>$key,'ip'=>$this->request->getIPAddress(),
            'flags'=>$flags,'space'=>$space,'host_flags'=>$hostFlags,
            // A server-confirmed licence or active trial of this installation (contract 11), from the existing licence service.
            'licence'=>fn()=>$key!=='' && in_array('licenses',$p['services'],true)
                && (new Licensing($this->projects->db,$p,$this->auth['sign']))->access(null,$key,$fp,$slug)['active']===true,
            'once'=>fn(string $scope,array $in,callable $work)=>$this->once($p['id'].'/'.$slug.'/'.$scope,'sync/push',$in,$work),
            'meter'=>$meter,
        ]);
        $headers=[];
        foreach (['x-sync-group','x-sync-device','x-sync-timestamp','x-sync-nonce','x-sync-signature'] as $h) $headers[$h]=$this->request->getHeaderLine($h);
        $failed=true;
        try {
            $out=$relay->handle($part,$path,$headers,$body);
            $failed=false;
            return $out;
        } catch (Fault $e) {
            // Refused before it was metered (bad body, bad or replayed signature, unknown device): count it against the address.
            if (!$metered && $e->getCode()>=400 && $e->getCode()<500 && $e->getCode()!==429) {
                try { Budget::check($this->projects->root,'sync-fail',$ip,PHP_INT_MAX); } catch (Fault) {}
            }
            throw $e;
        } finally {
            // Sizes and outcome only. Then, at most every 15 minutes, the bounded idempotent purge (no scheduler is needed).
            try {
                $db->usage($p['id'],$slug,strlen($body),$relay->bytesOut(),$failed);
                $now=(int)floor(microtime(true)*1000);
                if ($now-(int)($db->meta('last_purge_ms') ?? 0)>900000) {
                    $db->meta('last_purge_ms',(string)$now);
                    SyncRelay::purge($db,$now,fn(string $pid,string $slug)=>(bool)$this->projects->db->one('SELECT 1 FROM apps WHERE pid=? AND slug=?',[$pid,$slug]),2000);
                }
            } catch (\Throwable $e) {
                log_message('error','Sync bookkeeping failed: {type}',['type'=>get_class($e)]);
            }
        }
    }

    /** Uploaded files of a multipart request, flattened. Every one must be a real upload; an error code refuses the call. */
    private function uploads(): array
    {
        $out=[];
        $walk=function (array $f) use (&$out,&$walk) {
            if (is_array($f['name'] ?? null)) {
                foreach (array_keys($f['name']) as $i) $walk(['name'=>$f['name'][$i],'tmp_name'=>$f['tmp_name'][$i],'size'=>$f['size'][$i],'error'=>$f['error'][$i]]);
                return;
            }
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) return;
            Fault::check($f['error']===UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']),'upload_failed');
            $out[]=['name'=>(string)$f['name'],'tmp_name'=>$f['tmp_name'],'size'=>(int)$f['size']];
        };
        foreach ($_FILES as $f) $walk($f);
        Fault::check(count($out)<=Feedback::FILES+1,'attachment_limit',409);
        return $out;
    }

    private function digest(array $uploads): string
    {
        return hash('sha256',implode('|',array_map(static fn($u)=>$u['name'].':'.hash_file('sha256',$u['tmp_name']),$uploads)));
    }

    /** Server-key license administration. See docs/LICENSING.md. */
    private function licenseAdmin(array $p,array $app,string $slug,string $kind,string $op,array $in,Store $users)
    {
        Fault::check($kind==='server','denied',403);
        Fault::check(LicenseAdmin::known($op),'unknown_action',404);
        $write=LicenseAdmin::mutation($op);
        $this->limit($write?'license-admin-write':'license-admin',$write?30:120);
        Budget::check($this->projects->root,'license-admin-key',$p['id'].'/'.$slug,$write?60:240);
        $actor=$this->projects->keyId($p,$slug,$this->request->getHeaderLine('X-Project-Key'));
        Fault::check($actor!=='','denied',403);
        $admin=new LicenseAdmin($this->projects->db,$p,$this->auth['sign'],$slug,$users);
        [$out,$replay]=$admin->handle($op,$in,$actor,$this->request->getHeaderLine('Idempotency-Key'));
        if ($replay) $this->response->setHeader('Idempotent-Replay','true');
        if (in_array($op,LicenseAdmin::CREATED,true) && !$replay) $this->response->setStatusCode(201);
        return $out;
    }

    public function download(string $project,string $env,string $id,string $slug)
    {
        return $this->run(function () use ($project,$env,$id,$slug) {
            $this->limit('download',45);
            $p = $this->projects->find($project,$env);
            Fault::check($p['enabled'] && in_array('storage',$p['services'],true),'disabled',403);
            Fault::check(!in_array('require_storage',$p['services'],true),'private_download_required',403);
            $expires = (int)$this->request->getGet('expires');
            $sig = hash_hmac('sha256',$p['id'].'/'.$slug.'/'.$id.'/'.$expires,$this->auth['sign']);
            $signed = $expires>=time() && hash_equals($sig,(string)$this->request->getGet('sig'));
            $app=$this->projects->platform()->app($p['id'],$slug);
            $this->refusedApp=$app;
            $this->service='files';
            StoragePolicy::resolve($app,['backend'=>'local']);
            Fault::check(in_array('files.read',$app['scopes'],true),'denied',403);
            (new Meter($this->projects->db,$app))->reserve('requests',self::dailyLimit($app));
            $row = $this->projects->storeFor($p,$app,'data')->one('SELECT name,mime,body FROM files WHERE id=? AND (public=1 OR CAST(? AS INTEGER)=1)',[$id,(int)$signed]);
            return $this->fileResponse($row);
        });
    }

    /** Signed, 5 minute link to one feedback attachment (made by the owner's `feedback-get`). The signature is the only credential. */
    public function feedbackFile(string $project,string $env,string $id,string $slug)
    {
        return $this->run(function () use ($project,$env,$id,$slug) {
            $this->limit('download',45);
            $p=$this->projects->find($project,$env);
            Feedback::install($this->projects->db);
            $expires=(int)$this->request->getGet('expires');
            Fault::check($expires>=time() && $expires<=time()+FeedbackAdmin::LINK_SECONDS+5 && hash_equals(FeedbackAdmin::sign($this->auth['sign'],$p['id'],$slug,$id,$expires),(string)$this->request->getGet('sig')),'not_found',404);
            $meta=$this->projects->db->one('SELECT id FROM feedback_files WHERE id=? AND pid=? AND app=?',[$id,$p['id'],$slug]);
            Fault::check($meta,'not_found',404);
            $app=$this->projects->platform()->app($p['id'],$slug,false);
            $this->refusedApp=$app;
            $this->service='feedback-files';
            $row=$this->projects->storeFor($p,$app,'data')->one('SELECT name,mime,body FROM files WHERE id=? AND subject LIKE ?',[$id,'fb:%']);
            return $this->fileResponse($row);
        });
    }

    private function fileResponse(?array $row)
    {
        Fault::check($row,'not_found',404);
        return $this->response->setHeader('Content-Disposition',"attachment; filename*=UTF-8''".rawurlencode($row['name']))
            ->setHeader('Content-Security-Policy',"default-src 'none'; sandbox")->setContentType($row['mime'])->setBody($row['body']);
    }
}
