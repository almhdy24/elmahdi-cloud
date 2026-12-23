<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Trash for environments. "Move to Trash" only stamps `projects.trashed_at`; every app route then answers 410
 * `project_trashed` (see Projects::find) and nothing is deleted. Permanent delete removes the console rows, the
 * per-environment SQLite files and, first, every R2 object (through the remote_cleanup retry queue).
 * See docs/TRASH.md.
 */
class Trash
{
    public const RETENTION=30*86400;
    public const MIN_AGE=60;           // a trashed item cannot be erased in its first minute
    public const BUDGET=20.0;          // seconds a purge may spend on R2 before it reports "not finished, call again"
    public const AUTO_BUDGET=12.0;     // seconds one owner request may spend erasing expired items
    public const COLUMNS=['trashed_at','purge_after','purge_started'];

    private ?bool $ready=null;

    public function __construct(private Db $db,private string $root,private string $secret,private ?ProviderHttp $http=null) {}

    /** True when the console database has the three Trash columns. SQLite gains them here (forward-only); MySQL needs the owner to apply the ALTER from docs/DEPLOY-PLESK.md. */
    public function ready(): bool
    {
        if ($this->ready!==null) return $this->ready;
        $has=fn()=>$this->db->hasColumn('projects','trashed_at') && $this->db->hasColumn('projects','purge_after') && $this->db->hasColumn('projects','purge_started');
        if ($has()) return $this->ready=true;
        if (!$this->db instanceof Store) return $this->ready=false;
        foreach (self::COLUMNS as $column) {
            if ($this->db->hasColumn('projects',$column)) continue;
            try {
                $this->db->query('ALTER TABLE projects ADD COLUMN '.$column.' INTEGER');
            } catch (\PDOException $e) {
                if (!$this->db->hasColumn('projects',$column)) throw $e;   // a parallel request may have added it
            }
        }
        return $this->ready=$has();
    }

    private function need(): void
    {
        Fault::check($this->ready(),'schema_outdated',409);
    }

    /** SQL fragment keeping trashed rows out of listings (empty while the columns do not exist). */
    public function live(string $alias=''): string
    {
        return $this->ready() ? ($alias!=='' ? $alias.'.' : '').'trashed_at IS NULL' : '1=1';
    }

    private static function confirm(array $in,string $expected): void
    {
        Fault::check(is_string($in['confirm'] ?? null) && hash_equals($expected,$in['confirm']),'wrong_confirmation');
    }

    // ----- trash --------------------------------------------------------------------------------------------------

    /** @return array{trashed:list<string>,purge_after:int} */
    public function trash(array $in): array
    {
        $this->need();
        $project=Fault::slug($in['project'] ?? '');
        $env=isset($in['env']) ? Fault::slug($in['env']) : null;
        self::confirm($in,$env===null ? $project : $project.'/'.$env);
        return $this->db->atomic(function () use ($project,$env,$in) {
            $rows=$env===null ? $this->db->rows('SELECT id,env,version,trashed_at FROM projects WHERE project=? ORDER BY env',[$project])
                : array_filter([$this->db->one('SELECT id,env,version,trashed_at FROM projects WHERE project=? AND env=?',[$project,$env])]);
            Fault::check($rows,'unknown_project',404);
            if ($env!==null) {
                Fault::check(!$rows[0]['trashed_at'],'already_trashed',409);
                Fault::check($rows[0]['version']===($in['version'] ?? null),'stale',409);
            } else {
                $rows=array_values(array_filter($rows,fn($r)=>!$r['trashed_at']));
                Fault::check($rows,'already_trashed',409);
            }
            $now=time();
            $after=$now+self::RETENTION;
            $done=[];
            foreach ($rows as $row) {
                $this->db->query('UPDATE projects SET trashed_at=?,purge_after=?,purge_started=NULL,version=version+1 WHERE id=?',[$now,$after,$row['id']]);
                $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$row['id'],'trash',$now]);
                $done[]=$project.'/'.$row['env'];
            }
            return ['trashed'=>$done,'purge_after'=>$after];
        });
    }

    public function items(): array
    {
        if (!$this->ready()) return ['items'=>[],'schema_outdated'=>true,'retention_days'=>(int)(self::RETENTION/86400)];
        $now=time();
        $items=[];
        foreach ($this->db->rows('SELECT id,project,env,name,enabled,trashed_at,purge_after,purge_started,version FROM projects WHERE trashed_at IS NOT NULL ORDER BY trashed_at DESC,project,env') as $r) {
            $bytes=0;
            foreach ($this->files($r['id']) as $file) $bytes+=(int)@filesize($file);
            $remote=$this->db->has('table','remote_files') ? (int)$this->db->one('SELECT count(*) n FROM remote_files WHERE pid=?',[$r['id']])['n'] : 0;
            $items[]=['project'=>$r['project'],'env'=>$r['env'],'name'=>$r['name'],'trashed_at'=>(int)$r['trashed_at'],'purge_after'=>(int)$r['purge_after'],
                'days_left'=>max(0,(int)ceil(((int)$r['purge_after']-$now)/86400)),'purging'=>$r['purge_started']!==null,
                'erasable_at'=>(int)$r['trashed_at']+self::MIN_AGE,'bytes'=>$bytes,'remote_files'=>$remote];
        }
        return ['items'=>$items,'schema_outdated'=>false,'retention_days'=>(int)(self::RETENTION/86400)];
    }

    public function restore(array $in): array
    {
        $this->need();
        $project=Fault::slug($in['project'] ?? '');
        $env=Fault::slug($in['env'] ?? '');
        return $this->db->atomic(function () use ($project,$env) {
            $row=$this->db->one('SELECT id,trashed_at,purge_started FROM projects WHERE project=? AND env=?',[$project,$env]);
            Fault::check($row,'unknown_project',404);
            Fault::check($row['trashed_at']!==null,'not_trashed',409);
            Fault::check($row['purge_started']===null,'purging',409);
            $this->db->query('UPDATE projects SET trashed_at=NULL,purge_after=NULL,version=version+1 WHERE id=?',[$row['id']]);
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$row['id'],'trash-restore',time()]);
            return ['restored'=>$project.'/'.$env];
        });
    }

    // ----- purge --------------------------------------------------------------------------------------------------

    /** Owner-requested permanent delete. Repeating it is harmless: an item that is gone answers `already`. */
    public function purge(array $in): array
    {
        $this->need();
        $project=Fault::slug($in['project'] ?? '');
        $env=Fault::slug($in['env'] ?? '');
        self::confirm($in,$project.'/'.$env);
        $abandon=($in['abandon_remote'] ?? false)===true;
        $row=$this->db->one('SELECT id,project,env,trashed_at FROM projects WHERE project=? AND env=?',[$project,$env]);
        if (!$row) return ['purged'=>true,'already'=>true,'remote_remaining'=>0];
        Fault::check($row['trashed_at']!==null,'not_trashed',409);
        Fault::check((int)$row['trashed_at']<=time()-self::MIN_AGE,'too_soon',409);
        return $this->erase($row,$abandon,'trash-purge');
    }

    /** Items past their deadline, at most $max per call. Never raises: an item that cannot finish now is retried on a later request. */
    public function due(): int
    {
        if (!$this->ready()) return 0;
        return (int)$this->db->one('SELECT count(*) n FROM projects WHERE trashed_at IS NOT NULL AND purge_after<=?',[time()])['n'];
    }

    public function auto(int $max=2): int
    {
        if (!$this->ready()) return 0;
        $n=0;
        $start=microtime(true);
        foreach ($this->db->rows('SELECT id,project,env FROM projects WHERE trashed_at IS NOT NULL AND purge_after<=? ORDER BY purge_after LIMIT '.(int)$max,[time()]) as $row) {
            try {
                $budget=self::AUTO_BUDGET-(microtime(true)-$start);
                if ($budget<=0) break;
                if ($this->erase($row,false,'trash-auto-purge',$budget)['purged']) $n++;
            } catch (\Throwable) {
                // Retried on the next owner request.
            }
        }
        return $n;
    }

    /** @return array{purged:bool,remote_remaining:int} */
    private function erase(array $row,bool $abandon,string $audit,float $budget=self::BUDGET): array
    {
        $id=$row['id'];
        $this->db->query('UPDATE projects SET purge_started=? WHERE id=? AND purge_started IS NULL',[time(),$id]);
        $left=$this->drainRemote($id,$abandon,$budget);
        if ($left>0) return ['purged'=>false,'remote_remaining'=>$left];
        // Files first: if the console transaction below fails, repeating the purge finishes it. Nothing refers to the files any more.
        foreach ($this->files($id) as $file) {
            if (is_file($file) && !@unlink($file) && is_file($file)) throw new Fault('purge_failed',503);
        }
        $this->db->atomic(function () use ($id,$row,$audit,$abandon) {
            $this->wipe($id,$row['project'],$row['env']);
            $label=$audit.($abandon?'-abandoned':'').':'.$row['project'].'/'.$row['env'];
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(NULL,?,?)',[substr($label,0,64),time()]);
        });
        return ['purged'=>true,'remote_remaining'=>0];
    }

    /** Deletes every R2 object of the environment through the retry queue. Returns how many are still there. */
    private function drainRemote(string $pid,bool $abandon,float $budget): int
    {
        if (!$this->db->has('table','remote_files')) return 0;
        $count=fn()=>(int)$this->db->one('SELECT count(*) n FROM remote_files WHERE pid=?',[$pid])['n'];
        if ($count()===0) return 0;
        if ($abandon) {
            // Explicit owner choice: the objects stay in the bucket, outside any console record.
            return 0;
        }
        Fault::check($this->secret!=='','disabled',403);
        $objects=new Objects($this->db,new Connectors($this->db,$this->secret),$this->http ?? new ProviderHttp());
        $objects->enqueueAll($pid);
        $start=microtime(true);
        for ($round=0;$round<40 && microtime(true)-$start<$budget;$round++) {
            $before=$count();
            if ($before===0) break;
            $objects->sweep($pid,5);
            if ($count()>=$before) break;   // no progress: R2 refused, or the credentials are gone
        }
        return $count();
    }

    /** All files that belong to one environment: id.sqlite, its backups, and the files of apps with their own stores (id_<app>.*). */
    private function files(string $id): array
    {
        $out=[];
        $dir=@opendir($this->root);
        if (!$dir) return [];
        while (($name=readdir($dir))!==false) {
            if (str_starts_with($name,$id.'.') || str_starts_with($name,$id.'_')) $out[]=$this->root.$name;
        }
        closedir($dir);
        return $out;
    }

    private function wipe(string $pid,string $project,string $env): void
    {
        $by=[
            ['installations','license IN (SELECT id FROM licenses WHERE pid=?)'],['license_events','license IN (SELECT id FROM licenses WHERE pid=?)'],
            ['licenses','pid=?'],['trial_claims','pid=?'],['trials','pid=?'],['trial_settings','pid=?'],
            ['feedback_files','pid=?'],['feedback_replies','pid=?'],['feedback_tickets','pid=?'],['app_backups','pid=?'],['app_backup_settings','pid=?'],
            ['push_devices','pid=?'],['push_topics','pid=?'],['push_messages','pid=?'],['push_tokens_cache','pid=?'],
            ['crashes','pid=?'],['crash_days','pid=?'],
            ['ev_props','pid=?'],['ev_versions','pid=?'],['ev_installs','pid=?'],['ev_active','pid=?'],['ev_uniques','pid=?'],['ev_firsts','pid=?'],
            ['key_meta','kid IN (SELECT id FROM keys WHERE pid=?)'],
            ['email_log','pid=?'],['email_suppression','pid=?'],['email_events','pid=?'],['email_settings','pid=?'],
            ['usage_daily','pid=?'],['notices','pid=?'],['ai_routes','pid=?'],['app_storage','pid=?'],['app_local_limit','pid=?'],
            ['remote_cleanup','id IN (SELECT id FROM remote_files WHERE pid=?)'],['remote_files','pid=?'],['connectors','pid=?'],
            ['app_lifecycle','pid=?'],['app_keys','pid=?'],['keys','pid=?'],['apps','pid=?'],['releases','pid=?'],['audit','pid=?'],
        ];
        foreach ($by as [$table,$where]) {
            if ($this->db->has('table',$table)) $this->db->query('DELETE FROM '.$table.' WHERE '.$where,[$pid]);
        }
        if ($this->db->has('table','idempotency')) {
            $this->db->query('DELETE FROM idempotency WHERE scope LIKE ?',[$pid.'/%']);
            $this->db->query('DELETE FROM idempotency WHERE scope LIKE ?',['owner/'.hash('sha256',json_encode([$project,$env])).'/%']);
        }
        $this->db->query('DELETE FROM projects WHERE id=?',[$pid]);
    }
}
