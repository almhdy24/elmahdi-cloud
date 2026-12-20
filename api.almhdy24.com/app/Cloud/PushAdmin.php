<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Owner side of push: compose and send, history, devices, purge, provider test.
 *
 * Time. The host allows 30 s per request, so a send is a series of calls. Each call claims a short lease on the message,
 * sends at most CHUNK tokens (50 at a time in parallel) and stops starting new batches after BUDGET seconds, so a call
 * stays under 25 s even when FCM is slow. The message row keeps a cursor (resume_id: the highest device id handled), so
 * "Continue" picks up exactly where the last call stopped. A call that dies mid-way can repeat at most one batch.
 * The audience is fixed when the send starts (devices with an id above `upto` are not included).
 */
final class PushAdmin
{
    public const ACTIONS=['push-send','push-list','push-devices','push-purge','push-test'];
    public const TITLE=160;          // bytes, UTF-8
    public const BODY=1200;          // bytes, UTF-8
    public const DATA_KEYS=20;
    public const DATA_KEY=40;        // characters
    public const DATA_BYTES=1800;    // all keys and values together, bytes
    public const LINK=400;           // bytes
    public const TTL_MIN=60;
    public const TTL_MAX=2419200;    // 28 days, the FCM maximum
    public const TTL_DEFAULT=86400;
    public const MAX_AUDIENCE=Push::MAX_DEVICES;
    public const CHUNK=200;          // tokens per request
    public const BATCH=50;           // tokens per parallel round
    public const BUDGET=18;          // seconds after which no new batch starts
    public const DEADLINE=22;        // seconds: no round or retry starts after this, so a call ends before 25 s (a round has a 2 to 10 s timeout)
    public const RETRIES=2;
    public const SENDS_PER_DAY=50;           // messages per app per UTC day
    public const RECIPIENTS_PER_DAY=20000;   // tokens per app per UTC day
    public const KEEP_DAYS=90;               // sent history
    private const RESERVED=['from','message_type','notification','link'];

    private $clock;
    private $sleep;

    public function __construct(private Db $db,private array $project,private Platform $platform,private Connectors $vault,private ProviderHttp $http,?callable $clock=null,?callable $sleep=null)
    {
        $this->clock=$clock ?? 'microtime';
        $this->sleep=$sleep ?? static fn(float $s)=>usleep((int)($s*1000000));
    }

    private function now(): float
    {
        return (float)($this->clock)(true);
    }

    public static function limits(): array
    {
        return ['title_bytes'=>self::TITLE,'body_bytes'=>self::BODY,'data_keys'=>self::DATA_KEYS,'data_bytes'=>self::DATA_BYTES,'link_bytes'=>self::LINK,
            'ttl_min'=>self::TTL_MIN,'ttl_max'=>self::TTL_MAX,'ttl_default'=>self::TTL_DEFAULT,'max_audience'=>self::MAX_AUDIENCE,'chunk'=>self::CHUNK,
            'sends_per_day'=>self::SENDS_PER_DAY,'recipients_per_day'=>self::RECIPIENTS_PER_DAY,'tokens_per_installation'=>Push::MAX_TOKENS,'topics_per_installation'=>Push::MAX_TOPICS];
    }

    private function app(array $in,bool $active=false): array
    {
        return $this->platform->app($this->project['id'],Fault::slug($in['app'] ?? ''),$active);
    }

    // ----- audience -----------------------------------------------------------------------------------------------

    /** @return array<string,mixed> the normalized audience (type plus its own parameters only) */
    public static function audience(mixed $a): array
    {
        Fault::check(is_array($a) && !array_is_list($a),'invalid_audience');
        $type=$a['type'] ?? null;
        $keys=['all'=>[],'topic'=>['topic'],'platform'=>['platform'],'version'=>['min','max','platform'],'account'=>['account'],'installation'=>['installation']];
        Fault::check(is_string($type) && isset($keys[$type]) && !array_diff(array_keys($a),['type',...$keys[$type]]),'invalid_audience');
        $out=['type'=>$type];
        if ($type==='topic') {
            try { $out['topic']=Push::topicName($a['topic'] ?? null); } catch (Fault) { throw new Fault('invalid_audience'); }
        }
        if ($type==='platform' || ($type==='version' && isset($a['platform']))) {
            Fault::check(is_string($a['platform'] ?? null) && in_array($a['platform'],Push::PLATFORMS,true),'invalid_audience');
            $out['platform']=$a['platform'];
        }
        if ($type==='version') {
            foreach (['min','max'] as $end) {
                if (isset($a[$end]) && $a[$end]!=='') {
                    Fault::check(is_string($a[$end]),'invalid_audience');
                    try { Push::versionKey($a[$end]); } catch (Fault) { throw new Fault('invalid_audience'); }
                    $out[$end]=$a[$end];
                }
            }
            Fault::check(isset($out['min']) || isset($out['max']),'invalid_audience');
            if (isset($out['min'],$out['max'])) Fault::check(Push::versionKey($out['min'])<=Push::versionKey($out['max']),'invalid_audience');
        }
        if ($type==='account') {
            Fault::check(is_string($a['account'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$a['account']),'invalid_audience');
            $out['account']=$a['account'];
        }
        if ($type==='installation') {
            Fault::check(is_string($a['installation'] ?? null) && preg_match('/^[a-f0-9]{64}$/D',$a['installation']),'invalid_audience');
            $out['installation']=$a['installation'];
        }
        return $out;
    }

    /** @return array{0:string,1:array} SQL condition on alias d (without the enabled flag) and its values */
    private function where(string $app,array $a): array
    {
        $w='d.pid=? AND d.app=?';
        $v=[$this->project['id'],$app];
        switch ($a['type']) {
            case 'topic':
                $w.=' AND d.installation IN (SELECT t.installation FROM push_topics t WHERE t.pid=? AND t.app=? AND t.topic=?)';
                array_push($v,$this->project['id'],$app,$a['topic']);
                break;
            case 'platform':
                $w.=' AND d.platform=?';
                $v[]=$a['platform'];
                break;
            case 'version':
                if (isset($a['platform'])) { $w.=' AND d.platform=?'; $v[]=$a['platform']; }
                $w.=" AND d.vkey<>''";   // a device that never reported its version is outside every range
                if (isset($a['min'])) { $w.=' AND d.vkey>=?'; $v[]=Push::versionKey($a['min']); }
                if (isset($a['max'])) { $w.=' AND d.vkey<=?'; $v[]=Push::versionKey($a['max']); }
                break;
            case 'account':
                $w.=' AND d.subject=?';
                $v[]=$a['account'];
                break;
            case 'installation':
                $w.=' AND d.installation=?';
                $v[]=$a['installation'];
                break;
        }
        return [$w,$v];
    }

    /** @return array{devices:int,installations:int,opted_out:int,top:int} */
    private function count(string $app,array $a): array
    {
        [$w,$v]=$this->where($app,$a);
        $on=$this->db->one("SELECT count(*) n,count(DISTINCT d.installation) i,coalesce(max(d.id),0) m FROM push_devices d WHERE $w AND d.enabled=1",$v);
        $off=$this->db->one("SELECT count(*) n FROM push_devices d WHERE $w AND d.enabled=0",$v);
        return ['devices'=>(int)$on['n'],'installations'=>(int)$on['i'],'opted_out'=>(int)$off['n'],'top'=>(int)$on['m']];
    }

    // ----- message ------------------------------------------------------------------------------------------------

    private static function text(mixed $v,int $bytes,bool $multiline,bool $optional=false): string
    {
        Fault::check(is_string($v) && mb_check_encoding($v,'UTF-8'),'invalid_push');
        $v=trim($v);
        Fault::check(($optional || $v!=='') && strlen($v)<=$bytes,'invalid_push');
        Fault::check(!preg_match($multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/',$v),'invalid_push');
        return $v;
    }

    /** @return array{title:string,body:string,data:array<string,string>,link:string,ttl:int,priority:string} */
    public static function message(array $in): array
    {
        $title=self::text($in['title'] ?? null,self::TITLE,false);
        $body=self::text($in['body'] ?? null,self::BODY,true);
        $data=$in['data'] ?? [];
        if ($data instanceof \stdClass) $data=(array)$data;
        Fault::check(is_array($data) && count($data)<=self::DATA_KEYS,'invalid_push_data');
        $size=0;
        foreach ($data as $k=>$value) {
            Fault::check(is_string($k) && preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,'.(self::DATA_KEY-1).'}$/D',$k) && !in_array($k,self::RESERVED,true)
                && !preg_match('/^(google|gcm)/i',$k) && is_string($value) && mb_check_encoding($value,'UTF-8') && !str_contains($value,"\0"),'invalid_push_data');
            $size+=strlen($k)+strlen($value);
        }
        Fault::check($size<=self::DATA_BYTES,'invalid_push_data');
        $link=self::text($in['link'] ?? '',self::LINK,false,true);
        Fault::check($link==='' || preg_match('~^[a-z][a-z0-9+.-]{1,30}://\S+$~D',$link),'invalid_push_link');
        $ttl=$in['ttl'] ?? self::TTL_DEFAULT;
        Fault::check(is_int($ttl) && $ttl>=self::TTL_MIN && $ttl<=self::TTL_MAX,'invalid_push');
        $priority=$in['priority'] ?? 'normal';
        Fault::check(in_array($priority,['normal','high'],true),'invalid_push');
        return ['title'=>$title,'body'=>$body,'data'=>$data,'link'=>$link,'ttl'=>$ttl,'priority'=>$priority];
    }

    private function summary(array $m): array
    {
        return ['id'=>$m['id'],'app'=>$m['app'],'created'=>(int)$m['created'],'title'=>$m['title'],'body'=>$m['body'],'data'=>(object)json_decode($m['data'],true),
            'link'=>$m['link'],'ttl'=>(int)$m['ttl'],'priority'=>$m['priority'],'audience'=>json_decode($m['audience'],true),'state'=>$m['state'],
            'total'=>(int)$m['total'],'targeted'=>(int)$m['targeted'],'accepted'=>(int)$m['accepted'],'failed'=>(int)$m['failed'],'removed'=>(int)$m['removed'],
            'finished'=>isset($m['finished']) ? (int)$m['finished'] : null,'error'=>$m['error']];
    }

    // ----- version rule -------------------------------------------------------------------------------------------

    /** Same rule as every owner action: the project version must match; a change bumps it and writes an audit row. */
    private function guard(array $in,bool $bump,string $audit,?callable $inside=null): mixed
    {
        return $this->db->atomic(function () use ($in,$bump,$audit,$inside) {
            $row=$this->db->one('SELECT version FROM projects WHERE id=?',[$this->project['id']]);
            Fault::check($row && $row['version']===($in['version'] ?? null),'stale',409);
            $out=$inside ? $inside() : null;
            if ($bump) $this->db->query('UPDATE projects SET version=version+1 WHERE id=?',[$this->project['id']]);
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$this->project['id'],$audit,time()]);
            return $out;
        });
    }

    public function handle(string $action,array $in): array
    {
        Push::install($this->db);
        return match($action) {
            'push-send'=>$this->send($in),
            'push-list'=>$this->listing($in),
            'push-devices'=>$this->devices($in),
            'push-purge'=>$this->purge($in),
            'push-test'=>$this->test(),
        };
    }

    // ----- send ---------------------------------------------------------------------------------------------------

    private function send(array $in): array
    {
        if (isset($in['message'])) return $this->continue($in);
        Fault::check(is_bool($in['dry_run'] ?? false),'invalid_input');
        $dry=($in['dry_run'] ?? false)===true;
        $app=$this->app($in,true);
        $audience=self::audience($in['audience'] ?? null);
        $count=$this->count($app['slug'],$audience);
        $over=$count['devices']>self::MAX_AUDIENCE;
        if ($dry) {
            // A read: no version needed and the message is not validated yet, so the composer can show the audience while typing.
            return ['dry_run'=>true,'audience'=>$count['devices'],'installations'=>$count['installations'],'opted_out'=>$count['opted_out'],
                'allowed'=>$count['devices']>0 && !$over,'limits'=>self::limits()];
        }
        Fault::check($this->project['version']===($in['version'] ?? null),'stale',409);
        $message=self::message($in);
        Fault::check($count['devices']>0,'empty_audience');
        Fault::check(!$over,'audience_too_large');
        $this->vault->read($this->project['id'],'fcm');   // connector_disabled 503 before anything is recorded
        $this->quota($app,$count['devices']);
        $id=bin2hex(random_bytes(16));
        $now=time();
        $this->guard($in,true,'push-send',function () use ($id,$app,$audience,$message,$count,$now) {
            $this->db->query("DELETE FROM push_messages WHERE pid=? AND created<? AND state<>'sending'",[$this->project['id'],$now-self::KEEP_DAYS*86400]);
            $this->db->query("INSERT INTO push_messages(id,pid,app,created,audience,title,body,data,link,ttl,priority,state,upto,resume_id,total,targeted,accepted,failed,removed,lease,finished,error)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,'sending',?,0,?,0,0,0,0,0,NULL,NULL)",
                [$id,$this->project['id'],$app['slug'],$now,json_encode($audience),$message['title'],$message['body'],json_encode((object)$message['data'],JSON_UNESCAPED_UNICODE),
                 $message['link'],$message['ttl'],$message['priority'],$count['top'],$count['devices']]);
        });
        return $this->run($id);
    }

    /** Daily caps per app: messages, and tokens contacted. Counted in usage_daily (metric push). */
    private function quota(array $app,int $devices): void
    {
        $row=$this->db->one("SELECT count,units_in FROM usage_daily WHERE pid=? AND app=? AND day=? AND metric='push'",[$app['pid'],$app['slug'],gmdate('Y-m-d')]);
        if ($row && $row['units_in']+$devices>self::RECIPIENTS_PER_DAY) throw new Fault('daily_limit',429,['retry_after'=>86400-time()%86400]);
        (new Meter($this->db,$app))->reserve('push',self::SENDS_PER_DAY);
    }

    private function continue(array $in): array
    {
        $id=$in['message'];
        Fault::check(is_string($id) && preg_match('/^[a-f0-9]{32}$/D',$id)===1,'push_not_found',404);
        $m=$this->db->one('SELECT * FROM push_messages WHERE id=? AND pid=?',[$id,$this->project['id']]);
        Fault::check($m,'push_not_found',404);
        if (($in['cancel'] ?? false)===true) {
            $this->guard($in,false,'push-cancel',function () use ($id) {
                $this->db->query("UPDATE push_messages SET state='cancelled',finished=?,lease=0 WHERE id=? AND state='sending'",[time(),$id]);
            });
            return ['message'=>$this->summary($this->db->one('SELECT * FROM push_messages WHERE id=?',[$id])),'more'=>false];
        }
        Fault::check(($in['continue'] ?? false)===true,'invalid_input');
        $this->guard($in,false,'push-continue');
        return $this->run($id);
    }

    /** One call's worth of sending for a message in state sending. */
    private function run(string $id): array
    {
        $started=$this->now();
        $now=(int)$started;
        $m=$this->db->atomic(function () use ($id,$now) {
            $m=$this->db->one('SELECT * FROM push_messages WHERE id=?',[$id]);
            Fault::check($m,'push_not_found',404);
            Fault::check($m['state']==='sending','push_finished',409);
            Fault::check($m['lease']<=$now,'in_progress',409);
            $this->db->query('UPDATE push_messages SET lease=? WHERE id=?',[$now+35,$id]);
            return $m;
        });
        $app=$this->platform->app($this->project['id'],$m['app'],false);
        $abort=null;
        $tally=['targeted'=>0,'accepted'=>0,'failed'=>0,'removed'=>0];
        $last=(int)$m['resume_id'];
        $more=false;
        try {
            $fcm=new Fcm($this->db,$this->vault,$this->http);
            $cred=$fcm->credential($this->project['id']);
            $token=$fcm->accessToken($this->project['id'],$cred);
            [$w,$v]=$this->where($m['app'],json_decode($m['audience'],true));
            $rows=$this->db->rows("SELECT d.id,d.token FROM push_devices d WHERE $w AND d.enabled=1 AND d.id>? AND d.id<=? ORDER BY d.id LIMIT ".self::CHUNK,
                [...$v,$last,(int)$m['upto']]);
            $payload=['title'=>$m['title'],'body'=>$m['body'],'data'=>json_decode($m['data'],true),'link'=>$m['link'],'ttl'=>(int)$m['ttl'],'priority'=>$m['priority']];
            $batches=array_chunk($rows,self::BATCH);
            foreach ($batches as $n=>$batch) {
                if ($n>0 && $this->now()-$started>self::BUDGET) break;   // out of time: the rest is for Continue
                $result=$this->deliver($fcm,$cred,$token,$payload,$batch,$started+self::DEADLINE);
                $gone=[];
                foreach ($batch as $i=>$row) {
                    $outcome=$result['outcomes'][$i] ?? 'failed';
                    $tally['targeted']++;
                    if ($outcome==='ok') $tally['accepted']++;
                    elseif ($outcome==='invalid_token') { $tally['removed']++; $gone[]=$row['id']; }
                    else $tally['failed']++;
                }
                if ($gone) $this->db->query('DELETE FROM push_devices WHERE id IN ('.implode(',',array_fill(0,count($gone),'?')).')',$gone);
                $last=(int)end($batch)['id'];
                if ($result['abort']!==null) { $abort=$result['abort']; break; }
            }
            if ($abort===null) {
                $more=(bool)$this->db->one("SELECT 1 x FROM push_devices d WHERE $w AND d.enabled=1 AND d.id>? AND d.id<=? LIMIT 1",[...$v,$last,(int)$m['upto']]);
            }
        } catch (\Throwable $e) {
            // A failure before anything was sent keeps the message resumable; free the lease so Continue works at once.
            $this->db->query('UPDATE push_messages SET lease=0 WHERE id=?',[$id]);
            throw $e;
        }
        $state=$abort!==null ? 'failed' : ($more ? 'sending' : 'done');
        $this->db->query('UPDATE push_messages SET targeted=targeted+?,accepted=accepted+?,failed=failed+?,removed=removed+?,resume_id=?,lease=0,state=?,finished=?,error=? WHERE id=?',
            [$tally['targeted'],$tally['accepted'],$tally['failed'],$tally['removed'],$last,$state,$state==='sending' ? null : time(),$abort,$id]);
        if ($tally['targeted']>0) (new Meter($this->db,$app))->finish('push',$tally['failed']>0,$tally['targeted'],$tally['accepted']);
        $out=['message'=>$this->summary($this->db->one('SELECT * FROM push_messages WHERE id=?',[$id])),'more'=>$state==='sending','processed'=>$tally['targeted']];
        return $out;
    }

    /**
     * Sends one batch with bounded retries. 429 and 5xx wait for Retry-After (at most 8 s, never past the deadline); an
     * expired access token is renewed once. Nothing here stores or logs a token or a provider answer.
     * @return array{outcomes:array<int,string>,abort:?string}
     */
    private function deliver(Fcm $fcm,array $cred,string &$token,array $payload,array $batch,float $deadline): array
    {
        $outcomes=[];
        $pending=array_keys($batch);
        $abort=null;
        $renewed=false;
        for ($attempt=0;$pending;$attempt++) {
            $requests=array_map(fn($i)=>['url'=>Fcm::url($cred),'method'=>'POST','body'=>Fcm::payload($batch[$i]['token'],$payload),
                'headers'=>['Authorization: Bearer '.$token,'Content-Type: application/json; charset=UTF-8']],$pending);
            $timeout=(int)max(2,min(10,ceil($deadline-$this->now())));
            $answers=$this->http->exchangeMany($requests,$timeout);
            $retry=[];
            $wait=0.0;
            $expired=false;
            foreach ($pending as $k=>$i) {
                $a=$answers[$k] ?? ['status'=>0,'body'=>'','retry_after'=>null];
                $class=Fcm::classify($a['status'],$a['body']);
                if ($class==='ok' || $class==='invalid_token' || $class==='failed') $outcomes[$i]=$class;
                elseif ($class==='retry') { $retry[]=$i; $wait=max($wait,min(8.0,(float)($a['retry_after'] ?? (2**$attempt)))); }
                elseif ($class==='auth') { $retry[]=$i; $expired=true; }
                elseif ($class==='denied') { $outcomes[$i]='failed'; $abort='fcm_denied'; }
                else { $outcomes[$i]='failed'; $abort='fcm_rejected'; }
            }
            if ($abort!==null) { foreach ($retry as $i) $outcomes[$i]='failed'; break; }
            if ($expired) {
                if ($renewed) { foreach ($retry as $i) $outcomes[$i]='failed'; $abort='fcm_auth'; break; }
                $renewed=true;
                $token=$fcm->accessToken($this->project['id'],$cred,true);
                $wait=0.0;
            }
            $pending=$retry;
            if ($pending) {
                if ($attempt>=self::RETRIES+($expired?1:0) || $this->now()+$wait>=$deadline) { foreach ($pending as $i) $outcomes[$i]='failed'; break; }
                if ($wait>0) ($this->sleep)($wait);
            }
        }
        return ['outcomes'=>$outcomes,'abort'=>$abort];
    }

    // ----- history, devices, purge, test --------------------------------------------------------------------------

    private function listing(array $in): array
    {
        $limit=$in['limit'] ?? 25;
        Fault::check(is_int($limit) && $limit>=1 && $limit<=50,'invalid_limit');
        $before=$in['before'] ?? null;
        Fault::check($before===null || (is_int($before) && $before>0),'invalid_input');
        $w='pid=?';
        $v=[$this->project['id']];
        if (isset($in['app'])) { $w.=' AND app=?'; $v[]=Fault::slug($in['app']); }
        if ($before!==null) { $w.=' AND created<?'; $v[]=$before; }
        $rows=$this->db->rows("SELECT * FROM push_messages WHERE $w ORDER BY created DESC,id DESC LIMIT ".($limit+1),$v);
        $more=count($rows)>$limit;
        $rows=array_slice($rows,0,$limit);
        return ['messages'=>array_map([$this,'summary'],$rows),'more'=>$more,'next_before'=>$more ? (int)end($rows)['created'] : null,'limits'=>self::limits()];
    }

    private function devices(array $in): array
    {
        $app=$this->app($in);
        $pid=$this->project['id'];
        $slug=$app['slug'];
        $limit=$in['limit'] ?? 25;
        $offset=$in['offset'] ?? 0;
        Fault::check(is_int($limit) && $limit>=1 && $limit<=50 && is_int($offset) && $offset>=0 && $offset<=100000,'invalid_limit');
        $totals=$this->db->one('SELECT count(*) n,coalesce(sum(CASE WHEN enabled=1 THEN 1 ELSE 0 END),0) e,count(DISTINCT installation) i FROM push_devices WHERE pid=? AND app=?',[$pid,$slug]);
        $platforms=[];
        foreach ($this->db->rows('SELECT platform,count(*) n FROM push_devices WHERE pid=? AND app=? GROUP BY platform ORDER BY platform',[$pid,$slug]) as $r) $platforms[$r['platform']]=(int)$r['n'];
        $w='pid=? AND app=?';
        $v=[$pid,$slug];
        $platform=$in['platform'] ?? null;
        if ($platform!==null) { Fault::check(is_string($platform) && in_array($platform,Push::PLATFORMS,true),'invalid_audience'); $w.=' AND platform=?'; $v[]=$platform; }
        $search=$in['search'] ?? '';
        Fault::check(is_string($search) && mb_strlen($search)<=64,'invalid_input');
        $search=trim($search);
        if ($search!=='') {
            // An installation id (or its first characters), an account id, an exact app version or an exact topic.
            $w.=' AND (subject=? OR app_version=?'.(preg_match('/^[a-f0-9]{4,64}$/D',$search) ? ' OR substr(installation,1,?)=?' : '')
                .' OR installation IN (SELECT installation FROM push_topics WHERE pid=? AND app=? AND topic=?))';
            array_push($v,$search,$search);
            if (preg_match('/^[a-f0-9]{4,64}$/D',$search)) array_push($v,strlen($search),$search);
            array_push($v,$pid,$slug,$search);
        }
        $rows=$this->db->rows("SELECT id,installation,platform,app_version,locale,subject,enabled,created,seen,token FROM push_devices WHERE $w ORDER BY seen DESC,id DESC LIMIT ".($limit+1)." OFFSET $offset",$v);
        $more=count($rows)>$limit;
        $devices=array_map(static fn($r)=>['id'=>(int)$r['id'],'installation'=>$r['installation'],'platform'=>$r['platform'],'app_version'=>$r['app_version'],'locale'=>$r['locale'],
            'account'=>$r['subject'],'enabled'=>(bool)$r['enabled'],'created'=>(int)$r['created'],'seen'=>(int)$r['seen'],'token_tail'=>substr($r['token'],-6)],array_slice($rows,0,$limit));
        return ['app'=>$slug,'total'=>(int)$totals['n'],'enabled'=>(int)$totals['e'],'opted_out'=>(int)$totals['n']-(int)$totals['e'],'installations'=>(int)$totals['i'],
            'platforms'=>(object)$platforms,'topics'=>array_map(static fn($r)=>['topic'=>$r['topic'],'count'=>(int)$r['n']],
                $this->db->rows('SELECT topic,count(*) n FROM push_topics WHERE pid=? AND app=? GROUP BY topic ORDER BY n DESC,topic LIMIT 20',[$pid,$slug])),
            'devices'=>$devices,'more'=>$more,'limits'=>self::limits()];
    }

    private function purge(array $in): array
    {
        $app=$this->app($in);
        $pid=$this->project['id'];
        $slug=$app['slug'];
        $what=$in['what'] ?? '';
        $days=$in['days'] ?? ($what==='history' ? self::KEEP_DAYS : 270);
        Fault::check(in_array($what,['stale','opted_out','all','history'],true) && is_int($days) && $days>=($what==='history' ? 7 : 30) && $days<=3650,'invalid_input');
        $removed=0;
        $this->guard($in,true,'push-purge',function () use ($what,$days,$pid,$slug,&$removed) {
            if ($what==='history') {
                $removed=$this->db->query("DELETE FROM push_messages WHERE pid=? AND app=? AND created<? AND state<>'sending'",[$pid,$slug,time()-$days*86400])->rowCount();
                return;
            }
            $removed=match($what) {
                'stale'=>$this->db->query('DELETE FROM push_devices WHERE pid=? AND app=? AND seen<?',[$pid,$slug,time()-$days*86400])->rowCount(),
                'opted_out'=>$this->db->query('DELETE FROM push_devices WHERE pid=? AND app=? AND enabled=0',[$pid,$slug])->rowCount(),
                'all'=>$this->db->query('DELETE FROM push_devices WHERE pid=? AND app=?',[$pid,$slug])->rowCount(),
            };
            // Topics of installations that no longer have a token.
            $this->db->query('DELETE FROM push_topics WHERE pid=? AND app=? AND installation NOT IN (SELECT installation FROM push_devices WHERE pid=? AND app=?)',[$pid,$slug,$pid,$slug]);
        });
        return ['removed'=>$removed,'what'=>$what];
    }

    /** Proves the stored service account: gets an access token and asks FCM to validate (not deliver) a message to a topic. */
    private function test(): array
    {
        $fcm=new Fcm($this->db,$this->vault,$this->http);
        $cred=$fcm->credential($this->project['id']);
        $body=json_encode(['validate_only'=>true,'message'=>['topic'=>'ec-validate','notification'=>['title'=>'Test','body'=>'Test']]]);
        for ($try=0;$try<2;$try++) {
            $token=$fcm->accessToken($this->project['id'],$cred,$try===1);
            $a=$this->http->exchange(Fcm::url($cred),'POST',$body,['Authorization: Bearer '.$token,'Content-Type: application/json; charset=UTF-8'],10);
            $class=Fcm::classify($a['status'],$a['body']);
            if ($class!=='auth') break;
        }
        Fault::check($class==='ok','fcm_'.match($class) {'denied'=>'denied','auth'=>'auth','retry'=>'unreachable',default=>'rejected'},502);
        return ['validated'=>true,'project_id'=>$cred['project_id'],'client_email'=>$cred['client_email']];
    }
}
