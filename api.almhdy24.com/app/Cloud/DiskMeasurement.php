<?php

declare(strict_types=1);
namespace App\Cloud;

/** Each file contributes exactly once. BLOB and registry allocations split, never add to, file sizes. */
final class DiskMeasurement
{
    private const EMPTY=['database'=>0,'files'=>0,'mail'=>0,'analytics'=>0,'backups'=>0,'logs'=>0,'system'=>0];
    private array $totals=self::EMPTY, $projects=[], $errors=[], $estimated=[], $paths=[], $remote=[];
    private float $start;
    private bool $expired=false;

    public function __construct(private Db $db,private string $root,private ?string $logs=null,
        private ?\Closure $clock=null) {}

    private function now(): float {return $this->clock?($this->clock)():hrtime(true)/1e9;}

    private function available(string $category): bool
    {
        if (!$this->expired && $this->now()-$this->start<5) return true;
        $this->expired=true;
        $this->errors[$category]=true;
        return false;
    }

    private function charge(string $category,int $bytes,?string $pid=null,?string $slug=null,bool $estimate=false): void
    {
        if ($bytes<=0) return;
        $this->totals[$category]+=$bytes;
        if ($estimate) $this->estimated[$category]=true;
        if ($pid===null || !isset($this->projects[$pid])) return;
        $project=&$this->projects[$pid];
        $project['bytes']+=$bytes;
        $project['by_category'][$category]+=$bytes;
        if ($slug===null || !isset($project['apps'][$slug])) {
            $project['unattributed_bytes']+=$bytes;
            return;
        }
        $app=&$project['apps'][$slug];
        $app['bytes']+=$bytes;
        $app['by_category'][$category]+=$bytes;
        if ($estimate) $app['estimate'][$category]=true;
    }

    private function registryMap(): void
    {
        foreach ($this->db->rows('SELECT id,project,env FROM projects') as $row) {
            $id=$row['id'];
            $this->projects[$id]=['project'=>$row['project'],'env'=>$row['env'],'bytes'=>0,
                'by_category'=>self::EMPTY,'apps'=>[],'unattributed_bytes'=>0];
            $this->paths[$id]=[$id,null];
        }
        [$lm,$lj]=StorageBudget::limitSql($this->db);
        foreach ($this->db->rows("SELECT a.pid,a.slug,a.share_data,a.storage_mb,$lm FROM apps a
            LEFT JOIN app_storage s ON a.pid=s.pid AND a.slug=s.app$lj") as $a) {
            $id=$a['pid'];
            $slug=$a['slug'];
            $this->projects[$id]['apps'][$slug]=['slug'=>$slug,'local_mb'=>$a['local_mb']??20,'storage_mb'=>$a['storage_mb'],
                'bytes'=>0,'by_category'=>self::EMPTY,'estimate'=>[]];
            if (!$a['share_data']) $this->paths[$id.'_'.$slug]=[$id,$slug];
        }
        foreach ($this->db->rows('SELECT p.project,p.env,r.app,sum(r.bytes) bytes,count(*) files
            FROM remote_files r JOIN projects p ON p.id=r.pid GROUP BY r.pid,r.app') as $r) $this->remote[]=$r;
    }

    private function dataFile(string $path,int $bytes,string $pid,?string $slug): void
    {
        $remaining=$bytes;
        try {
            if (!$this->available('files')) return;
            $store=new Store($path);
            if ($slug===null && $store->one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='file_sources'")) {
                $groups=$store->rows('SELECT s.app,sum(f.bytes) bytes FROM files f
                    LEFT JOIN file_sources s ON s.file=f.id GROUP BY s.app');
            } else {
                $groups=[['app'=>$slug,'bytes'=>$store->one('SELECT sum(bytes) n FROM files')['n']]];
            }
            foreach ($groups as $g) {
                $n=min($remaining,max(0,(int)$g['bytes']));
                $this->charge('files',$n,$pid,$g['app']);
                $remaining-=$n;
            }
        } catch (\Throwable) {
            $this->errors['files']=$this->errors['database']=true;
        } finally {
            $this->charge('database',$remaining,$pid,$slug);
        }
    }

    private function control(int $bytes): void
    {
        // dbstat is optional. Per-app splits use relative payload lengths even when page sizes are known.
        $tables=[
            'usage_daily'=>['analytics','pid,app','day,metric,count,units_in,units_out,cost,failures'],
            'email_settings'=>['mail','pid,app','provider,sender,per_minute,retries,templates'],
            'email_log'=>['mail','pid,app','request,recipient,purpose,provider,message,status,attempts,created,updated'],
            'email_suppression'=>['mail','pid','recipient,reason,created'],
            'email_events'=>['mail','pid','event,created'],
            'audit'=>['logs','pid','action,created']
        ];
        $remaining=$bytes;
        $pages=null;
        try {
            if ($this->available('database')) {
                $pages=array_column($this->db->rows('SELECT name,sum(pgsize) n FROM dbstat GROUP BY name'),'n','name');
            }
        } catch (\PDOException) {
            // This SQLite build may not expose dbstat.
        }
        foreach ($tables as $table=>[$category,$keys,$fields]) {
            if (!$this->available($category)) continue;
            try {
                $length=implode('+',array_map(static fn($field)=>"coalesce(length(CAST($field AS BLOB)),0)",
                    explode(',',$keys.','.$fields)));
                $rows=$this->db->rows("SELECT $keys,sum($length) n FROM $table GROUP BY $keys");
                $payload=array_sum(array_column($rows,'n'));
                $space=min($remaining,(int)($pages[$table]??$payload));
                $remaining-=$space;
                $weight=$payload;
                foreach ($rows as $row) {
                    $part=$weight>0?(int)floor($space*$row['n']/$weight):0;
                    $this->charge($category,$part,$row['pid'],$row['app']??null,true);
                    $space-=$part;
                    $weight-=$row['n'];
                }
                $this->charge($category,$space);
            } catch (\Throwable) {
                $this->errors[$category]=true;
            }
        }
        $this->charge('system',$remaining);
    }

    private function walk(string $dir,string $category,bool $top=false): void
    {
        if (!$this->available($category)) return;
        try {
            if (is_link($dir) || !is_readable($dir)) {
                $this->errors[$category]=true;
                return;
            }
            foreach (new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry) {
                if (!$this->available($category)) break;
                if ($entry->isLink()) continue;
                $name=$entry->getFilename();
                if ($entry->isDir()) {
                    if (!$top || in_array($name,['backups','logs','uploads'],true)) {
                        $this->walk($entry->getPathname(),$top?match($name){
                            'backups'=>'backups','logs'=>'logs','uploads'=>'files'}:$category);
                    }
                    continue;
                }
                if (!$entry->isFile()) continue;
                $bytes=$entry->getSize();
                if (!$top) {
                    $this->charge($category,$bytes);
                    continue;
                }
                $stem=pathinfo($name,PATHINFO_FILENAME);
                if (str_ends_with($name,'.backup')) $stem=preg_replace('/\.(?:[23]|prerestore)$/D','',$stem);
                [$pid,$slug]=$this->paths[$stem]??[null,null];
                if ($name==='control.sqlite') $this->control($bytes);
                elseif (str_ends_with($name,'.backup')) $this->charge('backups',$bytes,$pid,$slug);
                elseif ($pid && str_ends_with($name,'.sqlite')) $this->dataFile($entry->getPathname(),$bytes,$pid,$slug);
                else $this->charge(str_ends_with($name,'.log')?'logs':'system',$bytes);
            }
        } catch (\Throwable) {
            $this->errors[$category]=true;
        }
    }

    public function measure(): array
    {
        $this->start=$this->now();
        try {
            if ($this->available('database')) $this->registryMap();
        } catch (\Throwable) {
            $this->errors['database']=true;
        }
        $this->walk($this->root,'database',true);
        if ($this->logs!==null) $this->walk($this->logs,'logs');
        $free=$total=null;
        if ($this->available('system')) {
            try {
                $free=@disk_free_space($this->root);
                $total=@disk_total_space($this->root);
            } catch (\Throwable) {}
        }
        $categories=[];
        foreach ($this->totals as $key=>$bytes) $categories[]=['key'=>$key,'bytes'=>$bytes,'estimate'=>isset($this->estimated[$key])];
        foreach ($this->projects as &$project) {
            foreach ($project['apps'] as &$app) $app['estimate']=array_keys($app['estimate']);
            unset($app);
            $project['apps']=array_values($project['apps']);
        }
        unset($project);
        return ['measured_at'=>time(),'duration_ms'=>(int)(($this->now()-$this->start)*1000),
            'partial'=>(bool)$this->errors,'timeout'=>$this->expired,'errors'=>array_keys($this->errors),
            'local_bytes'=>array_sum($this->totals),'categories'=>$categories,
            'partition'=>['free_bytes'=>is_float($free)?(int)$free:null,'total_bytes'=>is_float($total)?(int)$total:null],
            'projects'=>array_values($this->projects),'remote'=>$this->remote];
    }
}
