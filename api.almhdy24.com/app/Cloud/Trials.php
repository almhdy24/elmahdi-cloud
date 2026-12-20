<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Server-enforced free trial, one per app. A trial is claimed by up to three identities: the installation key, the
 * hardware fingerprint and the signed-in account. Any claim that already exists returns that trial, so reinstalling,
 * clearing data or signing in with another account on the same device never starts a second one. The client never
 * sends time: start, expiry and remaining seconds all come from the server clock. State is kept in the control
 * database (outside restorable app snapshots), and the tables are created on first use like Crashes.
 * The MySQL equivalents live in control-mysql.sql with the same column order.
 */
final class Trials
{
    public const MAX_DAYS=90;

    public function __construct(private Db $db,private array $project,private string $secret) {}

    private function table(): void
    {
        if ($this->db->has('table','trials')) return;
        $this->db->query('CREATE TABLE IF NOT EXISTS trial_settings(pid TEXT NOT NULL,app TEXT NOT NULL,enabled INTEGER NOT NULL,days INTEGER NOT NULL,features TEXT NOT NULL,updated INTEGER NOT NULL,PRIMARY KEY(pid,app))');
        $this->db->query('CREATE TABLE IF NOT EXISTS trials(id TEXT PRIMARY KEY,pid TEXT NOT NULL,app TEXT NOT NULL,installation TEXT NOT NULL,fingerprint TEXT,subject TEXT,features TEXT NOT NULL,started INTEGER NOT NULL,expires INTEGER NOT NULL,cleared INTEGER)');
        $this->db->query('CREATE INDEX IF NOT EXISTS trial_list ON trials(pid,app,started)');
        $this->db->query('CREATE TABLE IF NOT EXISTS trial_claims(pid TEXT NOT NULL,app TEXT NOT NULL,kind TEXT NOT NULL,digest TEXT NOT NULL,trial TEXT NOT NULL,PRIMARY KEY(pid,app,kind,digest))');
        $this->db->query('CREATE INDEX IF NOT EXISTS trial_claim_owner ON trial_claims(trial)');
    }

    private function digest(string $kind,string $value): string
    {
        return hash_hmac('sha256','trial/v1/'.$kind.'/'.$this->project['id'].'/'.$value,$this->secret);
    }

    /** Owner setting for one app. Disabled until the owner turns it on. */
    public function settings(string $app): array
    {
        $row=$this->db->has('table','trial_settings')
            ? $this->db->one('SELECT enabled,days,features FROM trial_settings WHERE pid=? AND app=?',[$this->project['id'],$app]) : null;
        return $row ? ['enabled'=>(bool)$row['enabled'],'days'=>(int)$row['days'],'features'=>json_decode($row['features'],true)]
            : ['enabled'=>false,'days'=>7,'features'=>[]];
    }

    public function configure(string $app,array $in): void
    {
        $enabled=$in['enabled'] ?? null;
        $days=$in['days'] ?? null;
        $features=$in['features'] ?? null;
        Fault::check(is_bool($enabled) && is_int($days) && $days>=1 && $days<=self::MAX_DAYS,'invalid_trial');
        Fault::check(is_array($features) && array_is_list($features) && count($features)<=16 && (!$enabled || $features),'invalid_features');
        foreach ($features as $v) Fault::check(is_string($v) && preg_match('/^[a-z][a-z0-9_]{0,39}$/D',$v),'invalid_features');
        $this->table();
        $this->db->query('INSERT INTO trial_settings VALUES(?,?,?,?,?,?)
            ON CONFLICT(pid,app) DO UPDATE SET enabled=excluded.enabled,days=excluded.days,features=excluded.features,updated=excluded.updated',
            [$this->project['id'],$app,(int)$enabled,$days,json_encode(array_values(array_unique($features))),time()]);
    }

    /** @return list<array<string,mixed>> trials this identity already claimed, oldest first */
    private function matching(string $app,?string $subject,string $key,string $hardware): array
    {
        $claims=$this->claims($subject,$key,$hardware);
        if (!$claims) return [];
        $clause=implode(' OR ',array_fill(0,count($claims),'(c.kind=? AND c.digest=?)'));
        $args=[$this->project['id'],$app];
        foreach ($claims as [$kind,$digest]) array_push($args,$kind,$digest);
        return $this->db->rows("SELECT DISTINCT t.id,t.installation,t.fingerprint,t.subject,t.features,t.started,t.expires FROM trial_claims c
            JOIN trials t ON t.id=c.trial WHERE c.pid=? AND c.app=? AND ($clause) AND t.cleared IS NULL ORDER BY t.started,t.id",$args);
    }

    private function claims(?string $subject,string $key,string $hardware): array
    {
        $claims=[];
        if ($key!=='') $claims[]=['installation',$this->digest('installation',$key)];
        if ($hardware!=='') $claims[]=['hardware',$this->digest('hardware',$hardware)];
        if ($subject!==null && $subject!=='') $claims[]=['account',$this->digest('account',$subject)];
        return $claims;
    }

    private function shape(?array $trial,array $settings,array $licenseFeatures,?bool $licensed=null): array
    {
        $now=time();
        $features=[];
        if ($licensed) $state='converted';
        elseif ($trial) $state=$trial['expires']>$now?'active':'expired';
        else $state=$settings['enabled']?'eligible':'disabled';
        if ($state==='converted') $features=$licenseFeatures;
        elseif ($state==='active') $features=json_decode($trial['features'],true);
        elseif ($state==='eligible') $features=$settings['features'];
        return ['state'=>$state,'started'=>$trial ? (int)$trial['started'] : null,'expires'=>$trial ? (int)$trial['expires'] : null,
            'features'=>array_values($features),'remaining_seconds'=>$trial && $state==='active' ? (int)$trial['expires']-$now : 0,
            'days'=>$settings['days'],'server_time'=>$now];
    }

    /** Read only. $licenseFeatures is null when no paid or issued license is active for this identity. */
    public function status(string $app,?string $subject,string $key,string $hardware,?array $licenseFeatures): array
    {
        $trial=$this->db->has('table','trials') ? ($this->matching($app,$subject,$key,$hardware)[0] ?? null) : null;
        return $this->shape($trial,$this->settings($app),$licenseFeatures ?? [],$licenseFeatures!==null);
    }

    /**
     * Starts the trial or returns the one this identity already has. $reserve runs once, outside any transaction,
     * and only when a new trial is about to be created (the caller uses it for the daily meter).
     */
    public function start(string $app,?string $subject,string $key,string $hardware,?array $licenseFeatures,?callable $reserve=null): array
    {
        Fault::check($key!=='','installation_required');
        $settings=$this->settings($app);
        if ($licenseFeatures!==null) return $this->status($app,$subject,$key,$hardware,$licenseFeatures)+['created'=>false];
        $this->table();
        $existing=$this->matching($app,$subject,$key,$hardware);
        if (!$existing) {
            Fault::check($settings['enabled'] && $settings['features'],'trial_disabled',403);
            if ($reserve) $reserve();
        }
        $created=false;
        $trial=$this->db->atomic(function () use ($app,$subject,$key,$hardware,$settings,&$created) {
            $found=$this->matching($app,$subject,$key,$hardware)[0] ?? null;
            if (!$found) {
                Fault::check($settings['enabled'] && $settings['features'],'trial_disabled',403);
                $now=time();
                $found=['id'=>bin2hex(random_bytes(16)),'features'=>json_encode($settings['features']),'started'=>$now,'expires'=>$now+$settings['days']*86400];
                $this->db->query('INSERT INTO trials VALUES(?,?,?,?,?,?,?,?,?,NULL)',[$found['id'],$this->project['id'],$app,
                    $this->digest('installation',$key),$hardware===''?null:$this->digest('hardware',$hardware),
                    $subject===''?null:$subject,$found['features'],$found['started'],$found['expires']]);
                $created=true;
            }
            // Link every identity presented now, so the next reinstall with any one of them finds this trial.
            foreach ($this->claims($subject,$key,$hardware) as [$kind,$digest]) {
                $this->db->query('INSERT OR IGNORE INTO trial_claims VALUES(?,?,?,?,?)',[$this->project['id'],$app,$kind,$digest,$found['id']]);
            }
            return $found;
        });
        return $this->shape($trial,$settings,[],false)+['created'=>$created];
    }

    /** The active trial grant for the access check, or null. */
    public function grant(string $app,?string $subject,string $key,string $hardware): ?array
    {
        if (!$this->db->has('table','trials')) return null;
        $now=time();
        foreach ($this->matching($app,$subject,$key,$hardware) as $trial) {
            if ($trial['expires']>$now) return ['id'=>$trial['id'],'mode'=>'trial','features'=>json_decode($trial['features'],true),'expires'=>(int)$trial['expires']];
        }
        return null;
    }

    /** Frees an installation or account to start over. The old row stays as history and loses its claims. Runs inside the caller's transaction. */
    public function reset(array $in): array
    {
        $this->table();
        $id=Fault::text($in['trial'] ?? '',32,true);
        $subject=Fault::text($in['subject'] ?? '',32,true);
        Fault::check(($id==='')!==($subject===''),'invalid_input');
        {
            $ids=$id!=='' ? array_column($this->db->rows('SELECT id FROM trials WHERE pid=? AND id=? AND cleared IS NULL',[$this->project['id'],$id]),'id')
                : array_column($this->db->rows("SELECT DISTINCT t.id FROM trial_claims c JOIN trials t ON t.id=c.trial
                    WHERE c.pid=? AND c.kind='account' AND c.digest=? AND t.cleared IS NULL",[$this->project['id'],$this->digest('account',$subject)]),'id');
            Fault::check($ids,'unknown_trial',404);
            foreach ($ids as $one) {
                $this->db->query('UPDATE trials SET cleared=? WHERE id=?',[time(),$one]);
                $this->db->query('DELETE FROM trial_claims WHERE trial=?',[$one]);
            }
            return ['reset'=>count($ids)];
        }
    }

    /** Newest first. Never exposes the installation or hardware digests in full. */
    public function page(?string $app,string $status,int $offset,int $limit): array
    {
        if (!$this->db->has('table','trials')) return ['more'=>false,'trials'=>[]];
        $now=time();
        $where='pid=?';
        $args=[$this->project['id']];
        if ($app!==null) { $where.=' AND app=?'; $args[]=$app; }
        if ($status==='active') { $where.=' AND cleared IS NULL AND expires>?'; $args[]=$now; }
        elseif ($status==='expired') { $where.=' AND cleared IS NULL AND expires<=?'; $args[]=$now; }
        elseif ($status==='reset') $where.=' AND cleared IS NOT NULL';
        else Fault::check($status==='','invalid_input');
        $rows=$this->db->rows("SELECT id,app,installation,fingerprint,subject,features,started,expires,cleared FROM trials WHERE $where
            ORDER BY started DESC,id LIMIT ".($limit+1)." OFFSET $offset",$args);
        $out=[];
        foreach (array_slice($rows,0,$limit) as $row) {
            $out[]=['id'=>$row['id'],'app'=>$row['app'],'device'=>substr($row['installation'],0,8),'hardware'=>$row['fingerprint']!==null,
                'subject'=>$row['subject'],'features'=>json_decode($row['features'],true),'started'=>(int)$row['started'],'expires'=>(int)$row['expires'],
                'status'=>$row['cleared']!==null?'reset':($row['expires']>$now?'active':'expired')];
        }
        return ['more'=>count($rows)>$limit,'trials'=>$out];
    }

    /** Console view: per-app settings plus the newest trials. */
    public function view(): array
    {
        $settings=$this->db->has('table','trial_settings')
            ? $this->db->rows('SELECT app,enabled,days,features FROM trial_settings WHERE pid=? ORDER BY app',[$this->project['id']]) : [];
        foreach ($settings as &$row) { $row['enabled']=(bool)$row['enabled']; $row['features']=json_decode($row['features'],true); }
        return ['trial_settings'=>$settings,'trials'=>$this->page(null,'',0,50)['trials']];
    }
}
