<?php

declare(strict_types=1);
namespace App\Cloud;

/** Per-environment registry for registered Apps. */
final class Platform
{
    /** Highest daily request allowance of one app (D1: about 20,000 installs need 60,000 to 100,000 a day, with headroom). */
    public const DAILY_MAX = 1000000;   // 0 = no daily cap (Gateway::dailyLimit); the per-minute budget still applies
    public const EXTRA=['objects.read','objects.write','notices.read','events.write','crash.write','push.register','ai.use','mail.send','flags.read','feedback.write','backup.use','sync.use'];
    public const PLATFORMS=['android','ios','web','macos','windows','linux','server','other'];

    public function __construct(private Db $db,private string $secret) {}

    public function installed(): bool
    {
        return $this->db->has('index','usage_range');
    }

    public function install(): void
    {
        if ($this->installed()) return;
        $this->db->atomic(function () {
            foreach (explode(';',file_get_contents(__DIR__.'/platform.sql')) as $sql) {
                if (trim($sql)!=='') $this->db->query($sql);
            }
        });
    }

    public static function number(array $in,string $key,int $min,int $max): int
    {
        $n=$in[$key] ?? null;
        Fault::check(is_int($n) && $n>=$min && $n<=$max,'invalid_limit');
        return $n;
    }

    public function app(string $pid,string $slug,bool $active=true): array
    {
        Fault::check($this->installed(),'unknown_app',404);
        [$lm,$lj]=StorageBudget::limitSql($this->db);
        $row=$this->db->one("SELECT a.*,s.allowed_backends,s.default_storage,$lm FROM apps a
            LEFT JOIN app_storage s ON s.pid=a.pid AND s.app=a.slug$lj WHERE a.pid=? AND a.slug=?",[$pid,Fault::slug($slug)]);
        Fault::check((bool)$row,'unknown_app',404);
        if ($active && !$row['enabled']) {
            // An archived app answers with its own code, so a client can tell it from a mistyped App ID or a paused app.
            Fault::check(AppLifecycle::state($this->db,$pid,$row['slug'])===null,'app_archived',410);
            throw new Fault('unknown_app',404);
        }
        return StoragePolicy::decode($row);
    }

    public function view(string $pid,string $section): array
    {
        [$lm,$lj]=StorageBudget::limitSql($this->db);
        $out=['apps'=>$this->db->rows("SELECT a.*,s.allowed_backends,s.default_storage,$lm FROM apps a
            LEFT JOIN app_storage s ON s.pid=a.pid AND s.app=a.slug$lj WHERE a.pid=? ORDER BY a.slug",[$pid]),
            'allowed_scopes'=>[...Projects::SCOPES,...self::EXTRA]];
        $out['apps']=array_map([StoragePolicy::class,'decode'],$out['apps']);
        if ($this->db->has('table','app_lifecycle')) {
            $life=[];
            foreach ($this->db->rows('SELECT slug,state,changed,purge_after FROM app_lifecycle WHERE pid=?',[$pid]) as $r) $life[$r['slug']]=$r;
            foreach ($out['apps'] as &$a) $a['lifecycle']=$life[$a['slug']] ?? null;
            unset($a);
        }
        if (in_array($section,['overview','ai','providers','security','objects','email','notifications'],true)) {
            $out['providers']=$this->db->rows('SELECT service,settings,enabled,updated FROM connectors WHERE pid=?',[$pid]);
            foreach ($out['providers'] as &$row) $row['settings']=json_decode($row['settings'],true);
        }
        if ($section==='email') $out+=TransactionalMail::view($this->db,$pid);
        if ($section==='ai') $out['routes']=$this->db->rows('SELECT * FROM ai_routes WHERE pid=? ORDER BY app,alias',[$pid]);
        if ($section==='notifications') {
            $out['notices']=$this->db->rows('SELECT * FROM notices WHERE pid=? ORDER BY id DESC LIMIT 50',[$pid]);
        }
        // The console always sends `report` with Analytics, which turns the section into `analytics-report` (B1).
        if ($section==='analytics' || $section==='analytics-report') $out['crashes']=Crashes::list($this->db,$pid);
        if ($section==='objects') $out['objects']=$this->db->rows('SELECT id,app,name,bytes,mime,state,created FROM remote_files WHERE pid=? ORDER BY created DESC LIMIT 100',[$pid]);
        if (in_array($section,['overview','apps','analytics','ai','providers','objects'],true)) {
            $since=gmdate('Y-m-d',time()-($section==='analytics'?29:0)*86400);
            $out['usage']=$this->db->rows('SELECT app,day,metric,count,units_in,units_out,cost,failures FROM usage_daily WHERE pid=? AND day>=? ORDER BY day DESC,app,metric LIMIT 1500',[$pid,$since]);
            $out['remote']=$this->db->rows("SELECT app,sum(bytes) bytes,count(*) files FROM remote_files WHERE pid=? GROUP BY app",[$pid]);
        }
        if (in_array($section,['overview','security'],true)) {
            $out['keys_active']=$this->db->one('SELECT count(*) n FROM keys k JOIN app_keys a ON k.id=a.kid WHERE k.pid=? AND revoked IS NULL',[$pid])['n'];
            $out['audit']=$this->db->rows('SELECT action,created FROM audit WHERE pid=? ORDER BY id DESC LIMIT 20',[$pid]);
        }
        return $out;
    }

    public function change(string $pid,string $action,array $in): array
    {
        if ($action==='connector') {
            (new Connectors($this->db,$this->secret))->save($pid,$in);
            return [];
        }
        if ($action==='withdraw') {
            $notice=filter_var($in['id']??0,FILTER_VALIDATE_INT);
            Fault::check($notice!==false && $this->db->query('UPDATE notices SET active=0 WHERE pid=? AND id=?',[$pid,$notice])->rowCount(),'not_found',404);
            return [];
        }
        $app=Fault::slug($in['app']??'');

        $this->app($pid,$app,false);
        AppLifecycle::requireLive($this->db,$pid,$app);
        if ($action==='email-settings') {
            TransactionalMail::save($this->db,$pid,$app,$in);
        } elseif ($action==='ai-route') {
            Ai::save($this->db,$pid,$app,$in);
        } elseif ($action==='notify') {
            $expires=time()+self::number($in,'days',1,90)*86400;
            $this->db->query('DELETE FROM notices WHERE pid=? AND expires<?',[$pid,time()-86400*30]);
            Fault::check($this->db->one('SELECT count(*) n FROM notices WHERE pid=?',[$pid])['n']<500,'notice_limit');
            $this->db->query('INSERT INTO notices(pid,app,title,body,created,expires,active) VALUES(?,?,?,?,?,?,1)',
                [$pid,$app,Fault::text($in['title']??'',120),Fault::text($in['body']??'',1500),time(),$expires]);
        } else throw new Fault('unknown_action',404);
        return [];
    }

    public function saveApp(string $pid,string $slug,array $in): void
    {
        $existing=$this->db->one('SELECT * FROM apps WHERE pid=? AND slug=?',[$pid,$slug]);
        Fault::check((bool)$existing===($in['edit']??false),'duplicate',409);
        Fault::check($existing || $this->db->one('SELECT count(*) n FROM apps WHERE pid=?',[$pid])['n']<16,'app_limit');
        $scopes=$in['scopes']??null;
        Fault::check(is_array($scopes) && array_is_list($scopes) && count($scopes)<=20,'invalid_scope');
        foreach ($scopes as $scope) Fault::check(in_array($scope,[...Projects::SCOPES,...self::EXTRA],true),'invalid_scope');
        $origin=Fault::text($in['origin']??'',180,true);
        $platform=$in['platform']??'';
        $client=Fault::text($in['client']??'',180);
        if ($platform==='web') {
            Fault::check(preg_match('~^https://[a-z0-9.-]+(:[0-9]{1,5})?$~D',$origin) && filter_var($origin,FILTER_VALIDATE_URL),'invalid_origin');
        } else {
            Fault::check($origin==='','native_origin');
        }
        if ($platform==='android') Fault::check(preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/D',$client),'invalid_package');
        if ($platform==='ios') Fault::check(preg_match('/^[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$/D',$client),'invalid_bundle');
        $shareAuth=$in['share_auth']??false;
        $shareData=$in['share_data']??false;
        Fault::check(is_bool($shareAuth) && is_bool($shareData) && (!$shareData || $shareAuth),'sharing_requires_auth');
        if ($existing) {
            Fault::check($existing['platform']===$platform && $existing['client']===$client
                && $existing['share_auth']===(int)$shareAuth && $existing['share_data']===(int)$shareData,'immutable_identity',409);
        }
        Fault::check(!$this->db->one('SELECT slug FROM apps WHERE pid=? AND platform=? AND client=? AND slug<>?',[$pid,$platform,$client,$slug]),'duplicate',409);

        Fault::check(in_array($in['platform']??'',self::PLATFORMS,true) && is_bool($in['enabled']??null));
        $this->db->query('INSERT INTO apps VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(pid,slug) DO UPDATE SET name=excluded.name,platform=excluded.platform,
            client=excluded.client,origin=excluded.origin,enabled=excluded.enabled,scopes=excluded.scopes,
            daily=excluded.daily,storage_mb=excluded.storage_mb,ai_daily=excluded.ai_daily,
            ai_budget=excluded.ai_budget,mail_daily=excluded.mail_daily',[
            $pid,$slug,Fault::text($in['name']??'',80),$in['platform'],Fault::text($in['client']??'',180,true),$origin,
            (int)$in['enabled'],json_encode(array_values(array_unique($scopes))),
            self::number($in,'daily',0,self::DAILY_MAX),self::number($in,'storage_mb',0,10240),
            self::number($in,'ai_daily',0,5000),self::number($in,'ai_budget',0,100000000),
            self::number($in,'mail_daily',0,500),(int)$shareAuth,(int)$shareData]);
        StoragePolicy::save($this->db,$pid,$slug,$in);
    }
}
