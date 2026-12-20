<?php

declare(strict_types=1);
namespace App\Cloud;

/** License state is excluded from project restores, including spent invitations. */
final class Licensing
{
    public function __construct(private Db $db, private array $project, private string $secret) {}

    public static function install(Db $db): void
    {
        if ($db->has('table','licenses')) return;   // MySQL imports the schema up front
        // Only on explicit owner opt-in, inside the project settings transaction.
        foreach (explode(';',file_get_contents(__DIR__.'/licensing.sql')) as $sql) {
            if (trim($sql)!=='') $db->query($sql);
        }
    }

    private function fingerprint(mixed $fingerprint): string
    {
        Fault::check(is_string($fingerprint) && preg_match('/^[a-f0-9]{64}$/D',$fingerprint),'fingerprint_required');
        return hash_hmac('sha256','hardware/v1/'.$this->project['id'].'/'.$fingerprint,$this->secret);
    }

    private function installation(string $key): string
    {
        Fault::check(preg_match('/^[a-f0-9]{64}$/D',$key),'installation_required');
        return hash_hmac('sha256','installation/v1/'.$this->project['id'].'/'.$key,$this->secret);
    }

    private function event(string $id,string $action,?string $seat=null): void
    {
        $this->db->query('INSERT INTO license_events(license,action,seat,created) VALUES(?,?,?,?)',[$id,$action,$seat,time()]);
    }

    private function invite(string $id): array
    {
        $raw='lic_'.bin2hex(random_bytes(24));
        $until=time()+86400;
        $this->db->query('UPDATE licenses SET code_hash=?,code_until=? WHERE id=?',[hash('sha256',$raw),$until,$id]);
        $this->event($id,'invited');
        return ['id'=>$id,'secret'=>$raw,'until'=>$until];
    }

    private function days(mixed $value): int
    {
        Fault::check(is_int($value) && $value>=1 && $value<=3650,'invalid_duration');
        return $value*86400;
    }

    private function issue(array $in,Store $users): array
    {
        $mode=$in['mode'] ?? null;
        $hardware=$in['hardware'] ?? 'off';
        Fault::check(in_array($mode,['account','device','combined'],true)
            && in_array($hardware,['off','required','pinned'],true));
        $subject=Fault::text($in['subject'] ?? '',32,true);
        if ($mode!=='device') {
            Fault::check(in_array('auth',$this->project['services'],true),'auth_required');
            if ($subject!=='') {
                Fault::check($users->one('SELECT id FROM users WHERE active=1 AND id=?',[$subject]),'invalid_user');
            }
        } else Fault::check($subject==='');
        $seats=$in['seats'] ?? 0;
        Fault::check(is_int($seats) && ($mode==='account' ? ($seats===0 && $hardware==='off') : ($seats>=1 && $seats<=25)), 'invalid_seats');
        Fault::check($hardware!=='pinned' || $seats===1,'pin_single_device');
        $pin=$hardware==='pinned'?$this->fingerprint($in['fingerprint'] ?? null):null;
        $features=$in['features'] ?? [];
        Fault::check(is_array($features) && array_is_list($features) && count($features)>0 && count($features)<=16,'invalid_features');
        foreach ($features as $v) Fault::check(is_string($v) && preg_match('/^[a-z][a-z0-9_]{0,39}$/D',$v),'invalid_features');
        $id=bin2hex(random_bytes(16));
        $expires=($in['days'] ?? null)===0 ? null : time()+$this->days($in['days'] ?? null);
        $this->db->query('INSERT INTO licenses(id,pid,label,mode,subject,features,seats,hardware,pin,created,expires)
            VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$id,$this->project['id'],Fault::text($in['label'] ?? '',80),$mode,
            $subject===''?null:$subject,json_encode(array_values(array_unique($features))),$seats,$hardware,$pin,time(),$expires]);
        $this->event($id,'issued');
        if ($mode==='account' && $subject!=='') return ['id'=>$id];
        return $this->invite($id);
    }

    // Called within the same BEGIN IMMEDIATE as the project version check and audit.
    public function manage(array $in,Store $users): array
    {
        $op=$in['op'] ?? '';
        if ($op==='issue') return $this->issue($in,$users);
        $id=Fault::text($in['id'] ?? '',32);
        $lic=$this->db->one('SELECT * FROM licenses WHERE pid=? AND id=?',[$this->project['id'],$id]);
        Fault::check($lic && !$lic['revoked'],'inactive_license',409);
        $seat=null;
        switch ($op) {
            case 'invite':
                Fault::check(!$lic['expires'] || $lic['expires']>time(),'inactive_license',409);
                if ($lic['mode']==='account') Fault::check(!$lic['subject'],'claimed',409);
                else $this->capacity($lic);
                return $this->invite($id);
            case 'extend':
                Fault::check($lic['expires']!==null,'permanent',409);
                $expires=max(time(),$lic['expires'])+$this->days($in['days'] ?? null);
                $this->db->query('UPDATE licenses SET expires=? WHERE id=?',[$expires,$id]);
                break;
            case 'revoke':
                $this->db->query('UPDATE licenses SET revoked=?,code_hash=NULL,code_until=NULL WHERE id=?',[time(),$id]);
                $this->db->query('DELETE FROM installations WHERE license=?',[$id]);
                break;
            case 'release':
                $seat=Fault::text($in['seat'] ?? '',32);
                Fault::check($this->db->query('DELETE FROM installations WHERE license=? AND id=?',[$id,$seat])->rowCount(),'stale',409);
                $this->clearCode($id);
                break;
            case 'cancel':
                $this->clearCode($id);
                break;
            default: throw new Fault('invalid_operation',400);
        }
        $this->event($id,$op,$seat);
        return ['id'=>$id];
    }

    private function clearCode(string $id): void
    {
        $this->db->query('UPDATE licenses SET code_hash=NULL,code_until=NULL WHERE id=?',[$id]);
    }

    private function capacity(array $lic): void
    {
        $used=$this->db->one('SELECT count(*) n FROM installations WHERE license=?',[$lic['id']])['n'];
        Fault::check($used<$lic['seats'],'seat_limit',409);
    }

    public function redeem(array $in,?string $subject,string $key,string $hardware): array
    {
        $digest=hash('sha256',Fault::text($in['code'] ?? '',64));
        $this->db->atomic(function () use ($digest,$subject,$key,$hardware,$in) {
            $lic=$this->db->one('SELECT * FROM licenses WHERE pid=? AND code_hash=? AND code_until>?
                AND revoked IS NULL AND (expires IS NULL OR expires>?)',[$this->project['id'],$digest,time(),time()]);
            Fault::check($lic,'invalid_invite',403);
            $id=$lic['id'];
            if ($lic['mode']!=='device') {
                Fault::check($subject!==null,'auth_required',401);
                Fault::check(!$lic['subject'] || hash_equals($lic['subject'],$subject),'invalid_invite',403);
                $this->db->query('UPDATE licenses SET subject=? WHERE id=?',[$subject,$id]);
            }
            $seat=null;
            if ($lic['mode']!=='account') {
                $credential=$this->installation($key);
                $fp=$lic['hardware']==='off'?null:$this->fingerprint($hardware);
                Fault::check($lic['hardware']!=='pinned' || hash_equals($lic['pin'],$fp),'hardware_mismatch',403);
                $this->capacity($lic);
                $seat=bin2hex(random_bytes(12));
                $changed=$this->db->query('INSERT OR IGNORE INTO installations VALUES(?,?,?,?,?,?)',
                    [$seat,$id,$credential,$fp,Fault::text($in['name'] ?? 'Device',60),time()])->rowCount();
                Fault::check($changed,'already_bound',409);
            }
            $this->clearCode($id);
            $this->event($id,'redeemed',$seat);
        });
        return $this->access($subject,$key,$hardware);
    }

    /** Licenses only: redeemed or admin-issued grants that apply to this identity right now. */
    private function grants(?string $subject,string $key,string $hardware): array
    {
        $credential=$key===''?null:$this->installation($key);
        $fp=$hardware===''?null:$this->fingerprint($hardware);
        $rows=$this->db->rows("SELECT l.id,l.mode,l.features,l.expires FROM licenses l
            LEFT JOIN installations i ON i.license=l.id AND i.credential=?
            WHERE l.pid=? AND l.revoked IS NULL AND (l.expires IS NULL OR l.expires>?)
            AND (l.mode='device' OR l.subject=?)
            AND (l.mode='account' OR (i.id IS NOT NULL AND (l.hardware='off' OR i.fingerprint=?)))",
            [$credential,$this->project['id'],time(),$subject,$fp]);
        foreach ($rows as &$row) $row['features']=json_decode($row['features'],true);
        return $rows;
    }

    /** $app, when given, also counts an active free trial of that app. */
    public function access(?string $subject,string $key,string $hardware,?string $app=null): array
    {
        $rows=$this->grants($subject,$key,$hardware);
        $trial=$app===null ? null : (new Trials($this->db,$this->project,$this->secret))->grant($app,$subject,$key,$hardware);
        if ($trial) $rows[]=$trial;
        $all=[];
        foreach ($rows as $row) foreach ($row['features'] as $value) $all[$value]=true;
        return ['active'=>(bool)$rows,'features'=>array_keys($all),'grants'=>$rows,'server_time'=>time()];
    }

    private function licensedFeatures(?string $subject,string $key,string $hardware): ?array
    {
        $rows=$this->grants($subject,$key,$hardware);
        if (!$rows) return null;
        return array_values(array_unique(array_merge(...array_column($rows,'features'))));
    }

    public function trialStatus(string $app,?string $subject,string $key,string $hardware): array
    {
        return (new Trials($this->db,$this->project,$this->secret))->status($app,$subject,$key,$hardware,$this->licensedFeatures($subject,$key,$hardware));
    }

    public function trialStart(string $app,?string $subject,string $key,string $hardware,?callable $reserve=null): array
    {
        return (new Trials($this->db,$this->project,$this->secret))->start($app,$subject,$key,$hardware,$this->licensedFeatures($subject,$key,$hardware),$reserve);
    }

    public function trials(): Trials
    {
        return new Trials($this->db,$this->project,$this->secret);
    }

    /**
     * One page of licenses with devices and a computed status. Filters: search (label, id or subject), status
     * (active, pending, expired, revoked), mode, and an exact id. Shared by the console and the admin API.
     */
    public function page(array $in,int $limit,?string $id=null): array
    {
        $args=[$this->project['id']];
        $filter='';
        $now=time();
        if ($id!==null) { $filter.=' AND id=?'; $args[]=$id; }
        $search=Fault::text($in['search'] ?? '',80,true);
        if ($search!=='') {
            $filter.=' AND (instr(lower(label),lower(?))>0 OR id=? OR subject=?)';
            array_push($args,$search,$search,$search);
        }
        $mode=$in['mode'] ?? '';
        if ($mode!=='') {
            Fault::check(in_array($mode,['account','device','combined'],true));
            $filter.=' AND mode=?';
            $args[]=$mode;
        }
        $status=$in['status'] ?? '';
        if ($status!=='') {
            Fault::check(in_array($status,['active','pending','expired','revoked'],true));
            $bound="((mode='account' AND subject IS NOT NULL) OR (mode<>'account' AND EXISTS(SELECT 1 FROM installations i WHERE i.license=licenses.id)))";
            $live='revoked IS NULL AND (expires IS NULL OR expires>?)';
            if ($status==='revoked') $filter.=' AND revoked IS NOT NULL';
            elseif ($status==='expired') { $filter.=' AND revoked IS NULL AND expires IS NOT NULL AND expires<=?'; $args[]=$now; }
            elseif ($status==='active') { $filter.=" AND $live AND $bound"; $args[]=$now; }
            else { $filter.=" AND $live AND NOT $bound"; $args[]=$now; }
        }
        $offset=max(0,min(100000,(int)($in['offset'] ?? 0)));
        $rows=$this->db->rows("SELECT id,label,mode,subject,features,seats,hardware,created,expires,revoked,code_until
            FROM licenses WHERE pid=? $filter ORDER BY created DESC,id LIMIT ".($limit+1)." OFFSET $offset",$args);
        $out=['more'=>count($rows)>$limit,'licenses'=>array_slice($rows,0,$limit)];
        if ($out['licenses']) {
            $ids=array_column($out['licenses'],'id');
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $devices=$this->db->rows("SELECT id,license,name,created FROM installations WHERE license IN ($marks) ORDER BY created,id",$ids);
            $group=[];
            foreach ($devices as $device) $group[$device['license']][]=$device;
            foreach ($out['licenses'] as &$row) {
                $row['devices']=$group[$row['id']] ?? [];
                $row['features']=json_decode($row['features'],true);
                $row['status']=$row['revoked']?'revoked':($row['expires'] && $row['expires']<=$now?'expired':
                    (($row['mode']==='account'?$row['subject']:$row['devices'])?'active':'pending'));
            }
        }
        return $out;
    }

    public function view(Store $users,array $in): array
    {
        $out=$this->page($in,25)+['users'=>$users->rows('SELECT id,name,email,verified FROM users WHERE active=1 ORDER BY created DESC LIMIT 100')];
        $out['events']=$this->db->rows('SELECT e.action,e.created,e.seat,l.label,l.id FROM license_events e
            JOIN licenses l ON l.id=e.license WHERE l.pid=? ORDER BY e.id DESC LIMIT 25',[$this->project['id']]);
        return $out+$this->trials()->view();
    }

    /** Timeline of one license, newest first, cursor by event id. */
    public function timeline(string $id,int $before,int $limit): array
    {
        $rows=$this->db->rows('SELECT id,action,seat,created FROM license_events WHERE license=?'.($before>0?' AND id<'.$before:'').' ORDER BY id DESC LIMIT '.($limit+1),[$id]);
        return ['more'=>count($rows)>$limit,'events'=>array_slice($rows,0,$limit)];
    }
}
