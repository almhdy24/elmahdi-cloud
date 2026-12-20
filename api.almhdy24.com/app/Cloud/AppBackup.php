<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Per-user cloud backup of an app's own data (settings, progress, a sync snapshot). The server stores opaque blobs: it never opens,
 * parses or decrypts them, and clients are expected to encrypt before upload (docs/APP-BACKUP.md).
 *
 * Metadata lives in the control database (so an environment restore cannot bring a deleted backup back); the bytes live in the
 * app's private data store (`files` table, subject `bk:<account>`, folder `_backups`), so quotas and disk usage count them.
 * A put stores the blob first, then commits the metadata and drops older versions; a failure at any step leaves the previous
 * version untouched. A blob without metadata is an orphan and is removed by reconcile().
 */
final class AppBackup
{
    public const ACTIONS=['backup-settings','backup-stats','backup-purge-user'];
    public const HARD_CAP=5*1048576;
    public const DEFAULT_MAX=1048576;
    public const DEFAULT_VERSIONS=3;
    public const MAX_VERSIONS=10;
    public const DEFAULT_USER_QUOTA=5*1048576;
    public const DEFAULT_APP_QUOTA=20*1048576;
    public const MAX_QUOTA=1073741824;
    public const MAX_NAMES=20;
    public const TOP=10;

    /** @param \Closure(array):Store $data opens the data store of an app */
    public function __construct(private Db $db,private array $project,private \Closure $data) {}

    public static function install(Db $db): void
    {
        $have=static fn()=>$db->has('table','app_backups') && $db->has('table','app_backup_settings');
        if ($have()) return;
        $db->query('CREATE TABLE IF NOT EXISTS app_backup_settings(pid TEXT NOT NULL,app TEXT NOT NULL,enabled INTEGER NOT NULL,max_bytes INTEGER NOT NULL,versions INTEGER NOT NULL,
            user_quota INTEGER NOT NULL,app_quota INTEGER NOT NULL,updated INTEGER NOT NULL,PRIMARY KEY(pid,app))');
        $db->query('CREATE TABLE IF NOT EXISTS app_backups(id TEXT PRIMARY KEY,pid TEXT NOT NULL,app TEXT NOT NULL,subject TEXT NOT NULL,name TEXT NOT NULL,version INTEGER NOT NULL,
            label TEXT NOT NULL,checksum TEXT NOT NULL,bytes INTEGER NOT NULL,created INTEGER NOT NULL,UNIQUE(pid,app,subject,name,version))');
        $db->query('CREATE INDEX IF NOT EXISTS app_backups_by_user ON app_backups(pid,app,subject)');
        Fault::check($have(),'schema_outdated',409);
    }

    public static function defaults(): array
    {
        return ['enabled'=>true,'max_bytes'=>self::DEFAULT_MAX,'versions'=>self::DEFAULT_VERSIONS,'user_quota'=>self::DEFAULT_USER_QUOTA,'app_quota'=>self::DEFAULT_APP_QUOTA];
    }

    public function settings(string $slug): array
    {
        $r=$this->db->one('SELECT enabled,max_bytes,versions,user_quota,app_quota FROM app_backup_settings WHERE pid=? AND app=?',[$this->project['id'],$slug]);
        return $r ? ['enabled'=>(bool)$r['enabled'],'max_bytes'=>(int)$r['max_bytes'],'versions'=>(int)$r['versions'],'user_quota'=>(int)$r['user_quota'],'app_quota'=>(int)$r['app_quota']] : self::defaults();
    }

    public static function name(mixed $v): string
    {
        Fault::check(is_string($v) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D',$v)===1,'invalid_backup');
        return $v;
    }

    private static function version(mixed $v,bool $zero=false): int
    {
        if (is_string($v) && preg_match('/^\d{1,12}$/D',$v)) $v=(int)$v;
        Fault::check(is_int($v) && $v>=($zero ? 0 : 1) && $v<=999999999999,'invalid_backup');
        return $v;
    }

    // ----- app side -----------------------------------------------------------------------------------------------

    /** @param ?array{name:string,tmp_name:string,size:int} $upload */
    public function handle(string $part,array $app,string $subject,array $in,?array $upload=null): array
    {
        self::install($this->db);
        $in=array_diff_key($in,['op'=>1]);
        return match($part) {
            'put'=>$this->put($app,$subject,$in,$upload),
            'list'=>$this->list($app,$subject,$in),
            'get'=>$this->get($app,$subject,$in),
            'delete'=>$this->remove($app,$subject,$in),
            default=>throw new Fault('unknown_action',404),
        };
    }

    private function meta(array $r): array
    {
        return ['name'=>$r['name'],'version'=>(int)$r['version'],'label'=>$r['label'],'bytes'=>(int)$r['bytes'],'checksum'=>$r['checksum'],'created'=>(int)$r['created']];
    }

    private function put(array $app,string $subject,array $in,?array $upload): array
    {
        Fault::check(!array_diff(array_keys($in),['name','label','checksum','payload','expected_version']),'invalid_input');
        $cfg=$this->settings($app['slug']);
        Fault::check($cfg['enabled'],'backup_disabled',403);
        $name=self::name($in['name'] ?? 'default');
        $label=$in['label'] ?? '';
        Fault::check(is_string($label) && mb_check_encoding($label,'UTF-8') && mb_strlen($label)<=64 && !preg_match('/[\x00-\x1F\x7F]/',$label),'invalid_backup');
        $checksum=$in['checksum'] ?? null;
        Fault::check(is_string($checksum) && preg_match('/^[a-f0-9]{64}$/D',$checksum)===1,'invalid_backup');
        $expected=array_key_exists('expected_version',$in) && $in['expected_version']!==null && $in['expected_version']!=='' ? self::version($in['expected_version'],true) : null;
        $max=min($cfg['max_bytes'],self::HARD_CAP);
        if ($upload!==null) {
            Fault::check(!isset($in['payload']) && is_file($upload['tmp_name']),'invalid_backup');
            $size=filesize($upload['tmp_name']);
            Fault::check($size!==false && $size>0,'invalid_backup');
            Fault::check($size<=$max,'backup_too_large',413);
            $blob=file_get_contents($upload['tmp_name']);
            Fault::check($blob!==false && strlen($blob)===$size,'upload_failed');
        } else {
            $payload=$in['payload'] ?? null;
            Fault::check(is_string($payload) && $payload!=='','invalid_backup');
            Fault::check(strlen($payload)<=(int)(ceil($max/3)*4),'backup_too_large',413);   // before decoding anything
            $blob=base64_decode($payload,true);
            Fault::check($blob!==false && $blob!=='' && base64_encode($blob)===$payload,'invalid_backup');   // canonical standard base64 only
            Fault::check(strlen($blob)<=$max,'backup_too_large',413);
        }
        Fault::check(hash_equals($checksum,hash('sha256',$blob)),'backup_checksum');
        $pid=$this->project['id'];
        $slug=$app['slug'];
        $size=strlen($blob);
        // Cheap refusals first, before any bytes are written.
        $this->plan($pid,$slug,$subject,$name,$cfg,$size,$expected);
        $store=($this->data)($app);
        $blobId=Data::put($store,'bk:'.$subject,$name,'_backups',self::MIME,$blob,$this->project['quota'],$app);
        unset($blob);
        try {
            [$row,$dropped]=$this->db->atomic(function () use ($pid,$slug,$subject,$name,$label,$checksum,$size,$blobId,$cfg,$expected) {
                $plan=$this->plan($pid,$slug,$subject,$name,$cfg,$size,$expected);
                $now=time();
                $version=$plan['current']+1;
                $this->db->query('INSERT INTO app_backups(id,pid,app,subject,name,version,label,checksum,bytes,created) VALUES(?,?,?,?,?,?,?,?,?,?)',
                    [$blobId,$pid,$slug,$subject,$name,$version,$label,$checksum,$size,$now]);
                foreach ($plan['drop'] as $id) $this->db->query('DELETE FROM app_backups WHERE id=?',[$id]);
                return [['name'=>$name,'version'=>$version,'label'=>$label,'bytes'=>$size,'checksum'=>$checksum,'created'=>$now],$plan['drop']];
            });
        } catch (\Throwable $e) {
            $this->erase($store,[$blobId]);   // the previous versions were never touched
            throw $e;
        }
        $this->erase($store,$dropped);
        return ['backup'=>$row,'kept'=>count($this->db->rows('SELECT 1 x FROM app_backups WHERE pid=? AND app=? AND subject=? AND name=?',[$pid,$slug,$subject,$name]))];
    }

    private const MIME='application/octet-stream';

    /**
     * Conflict, name and quota checks for one put. `drop` lists the versions that rotate out when it succeeds.
     * Quotas are exact: a backup that makes the total equal to the limit is accepted, one byte more is not.
     * @return array{current:int,drop:list<string>}
     */
    private function plan(string $pid,string $slug,string $subject,string $name,array $cfg,int $size,?int $expected): array
    {
        $rows=$this->db->rows('SELECT id,version,bytes FROM app_backups WHERE pid=? AND app=? AND subject=? AND name=? ORDER BY version DESC',[$pid,$slug,$subject,$name]);
        $current=$rows ? (int)$rows[0]['version'] : 0;
        if ($expected!==null && $expected!==$current) throw new Fault('version_conflict',409,['current_version'=>$current]);
        if (!$rows) {
            Fault::check($this->db->one('SELECT count(DISTINCT name) n FROM app_backups WHERE pid=? AND app=? AND subject=?',[$pid,$slug,$subject])['n']<self::MAX_NAMES,'backup_names',409);
        }
        $drop=array_slice($rows,max(0,$cfg['versions']-1));
        $freed=array_sum(array_map(static fn($r)=>(int)$r['bytes'],$drop));
        $user=(int)$this->db->one('SELECT coalesce(sum(bytes),0) n FROM app_backups WHERE pid=? AND app=? AND subject=?',[$pid,$slug,$subject])['n'];
        Fault::check($user-$freed+$size<=$cfg['user_quota'],'backup_user_quota',409);
        $total=(int)$this->db->one('SELECT coalesce(sum(bytes),0) n FROM app_backups WHERE pid=? AND app=?',[$pid,$slug])['n'];
        Fault::check($total-$freed+$size<=$cfg['app_quota'],'backup_app_quota',409);
        return ['current'=>$current,'drop'=>array_map(static fn($r)=>$r['id'],$drop)];
    }

    private function erase(Store $store,array $ids): void
    {
        try {
            foreach ($ids as $id) $store->query('DELETE FROM files WHERE id=?',[$id]);
        } catch (\Throwable) {
            // an orphan blob is erased by reconcile() later; it is never listed
        }
    }

    private function list(array $app,string $subject,array $in): array
    {
        Fault::check(!array_diff(array_keys($in),['name']),'invalid_input');
        $w='pid=? AND app=? AND subject=?';
        $v=[$this->project['id'],$app['slug'],$subject];
        if (isset($in['name'])) {
            $w.=' AND name=?';
            $v[]=self::name($in['name']);
        }
        $rows=$this->db->rows("SELECT name,version,label,bytes,checksum,created FROM app_backups WHERE $w ORDER BY name,version DESC",$v);
        $cfg=$this->settings($app['slug']);
        $used=(int)$this->db->one('SELECT coalesce(sum(bytes),0) n FROM app_backups WHERE pid=? AND app=? AND subject=?',[$this->project['id'],$app['slug'],$subject])['n'];
        return ['backups'=>array_map([$this,'meta'],$rows),'limits'=>['enabled'=>$cfg['enabled'],'max_bytes'=>$cfg['max_bytes'],'versions'=>$cfg['versions'],'user_quota'=>$cfg['user_quota'],'used'=>$used]];
    }

    private function find(array $app,string $subject,array $in): array
    {
        $name=self::name($in['name'] ?? 'default');
        $w='pid=? AND app=? AND subject=? AND name=?';
        $v=[$this->project['id'],$app['slug'],$subject,$name];
        if (isset($in['version']) && $in['version']!=='') {
            $w.=' AND version=?';
            $v[]=self::version($in['version']);
        }
        $row=$this->db->one("SELECT id,name,version,label,bytes,checksum,created FROM app_backups WHERE $w ORDER BY version DESC LIMIT 1",$v);
        Fault::check($row,'backup_not_found',404);
        return $row;
    }

    private function get(array $app,string $subject,array $in): array
    {
        Fault::check(!array_diff(array_keys($in),['name','version']),'invalid_input');
        $row=$this->find($app,$subject,$in);
        $body=($this->data)($app)->one('SELECT body FROM files WHERE id=? AND subject=?',[$row['id'],'bk:'.$subject]);
        Fault::check($body,'backup_not_found',404);   // the bytes are gone (erased by the owner); the entry is cleaned by reconcile()
        Fault::check(hash_equals($row['checksum'],hash('sha256',(string)$body['body'])),'backup_corrupt',500);
        return ['backup'=>$this->meta($row)+['payload'=>base64_encode((string)$body['body'])]];
    }

    private function remove(array $app,string $subject,array $in): array
    {
        Fault::check(!array_diff(array_keys($in),['name','version']),'invalid_input');
        $name=self::name($in['name'] ?? 'default');
        $w='pid=? AND app=? AND subject=? AND name=?';
        $v=[$this->project['id'],$app['slug'],$subject,$name];
        if (isset($in['version']) && $in['version']!=='') {
            $w.=' AND version=?';
            $v[]=self::version($in['version']);
        }
        $ids=array_column($this->db->rows("SELECT id FROM app_backups WHERE $w",$v),'id');
        Fault::check($ids,'backup_not_found',404);
        // The blobs go first; if the metadata delete then fails, a retry finds entries without bytes and removes them.
        $this->erase(($this->data)($app),$ids);
        $this->db->query("DELETE FROM app_backups WHERE $w",$v);
        return ['removed'=>count($ids)];
    }

    // ----- owner side ---------------------------------------------------------------------------------------------

    public function admin(string $action,array $in,Platform $platform): array
    {
        self::install($this->db);
        $app=$platform->app($this->project['id'],Fault::slug($in['app'] ?? ''),false);
        return match($action) {
            'backup-settings'=>$this->configure($app,$in),
            'backup-stats'=>$this->stats($app),
            'backup-purge-user'=>$this->purgeUser($app,$in),
        };
    }

    private function configure(array $app,array $in): array
    {
        Fault::check(!array_diff(array_keys($in),['project','env','app','version','enabled','max_bytes','versions','user_quota','app_quota']),'invalid_input');
        Fault::check(is_bool($in['enabled'] ?? null),'invalid_input');
        $max=Platform::number($in,'max_bytes',1024,self::HARD_CAP);
        $versions=Platform::number($in,'versions',1,self::MAX_VERSIONS);
        $user=Platform::number($in,'user_quota',1024,self::MAX_QUOTA);
        $total=Platform::number($in,'app_quota',1024,self::MAX_QUOTA);
        Fault::check($user>=$max && $total>=$user,'invalid_backup_settings');
        $this->db->atomic(function () use ($app,$in,$max,$versions,$user,$total) {
            $row=$this->db->one('SELECT version FROM projects WHERE id=?',[$this->project['id']]);
            Fault::check($row && $row['version']===($in['version'] ?? null),'stale',409);
            $this->db->query('INSERT INTO app_backup_settings(pid,app,enabled,max_bytes,versions,user_quota,app_quota,updated) VALUES(?,?,?,?,?,?,?,?)
                ON CONFLICT(pid,app) DO UPDATE SET enabled=excluded.enabled,max_bytes=excluded.max_bytes,versions=excluded.versions,user_quota=excluded.user_quota,app_quota=excluded.app_quota,updated=excluded.updated',
                [$this->project['id'],$app['slug'],(int)$in['enabled'],$max,$versions,$user,$total,time()]);
            $this->db->query('UPDATE projects SET version=version+1 WHERE id=?',[$this->project['id']]);
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$this->project['id'],'backup-settings',time()]);
        });
        return ['settings'=>$this->settings($app['slug'])];
    }

    /** Counts and sizes only: no names of users, no content. Users are shown by account id. */
    private function stats(array $app): array
    {
        $pid=$this->project['id'];
        $slug=$app['slug'];
        $t=$this->db->one('SELECT count(*) n,count(DISTINCT subject) u,coalesce(sum(bytes),0) b,coalesce(max(created),0) newest FROM app_backups WHERE pid=? AND app=?',[$pid,$slug]);
        $top=$this->db->rows('SELECT subject,count(*) n,count(DISTINCT name) names,sum(bytes) b,max(created) newest FROM app_backups WHERE pid=? AND app=? GROUP BY subject ORDER BY b DESC,subject LIMIT '.self::TOP,[$pid,$slug]);
        return ['settings'=>$this->settings($slug),'defaults'=>self::defaults(),'stats'=>['backups'=>(int)$t['n'],'users'=>(int)$t['u'],'bytes'=>(int)$t['b'],'newest'=>$t['newest'] ? (int)$t['newest'] : null],
            'top'=>array_map(static fn($r)=>['user'=>$r['subject'],'backups'=>(int)$r['n'],'names'=>(int)$r['names'],'bytes'=>(int)$r['b'],'newest'=>(int)$r['newest']],$top),
            'limits'=>['hard_cap'=>self::HARD_CAP,'max_versions'=>self::MAX_VERSIONS,'max_names'=>self::MAX_NAMES,'max_quota'=>self::MAX_QUOTA]];
    }

    private function purgeUser(array $app,array $in): array
    {
        $user=$in['user'] ?? null;
        Fault::check(is_string($user) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$user)===1,'invalid_input');
        $removed=self::forget($this->db,($this->data)($app),$this->project['id'],[$app['slug']],$user);
        $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$this->project['id'],'backup-purge-user',time()]);
        return ['removed'=>$removed];
    }

    // ----- cleanup ------------------------------------------------------------------------------------------------

    /**
     * Removes every backup of one account from the given apps: blobs from $store, entries from the console.
     * @param list<string> $apps
     */
    public static function forget(Db $db,?Store $store,string $pid,array $apps,string $subject): int
    {
        if (!$apps || !$db->has('table','app_backups')) return 0;
        $marks=implode(',',array_fill(0,count($apps),'?'));
        $ids=array_column($db->rows("SELECT id FROM app_backups WHERE pid=? AND subject=? AND app IN ($marks)",[$pid,$subject,...$apps]),'id');
        if ($store) foreach ($ids as $id) $store->query('DELETE FROM files WHERE id=?',[$id]);
        $db->query("DELETE FROM app_backups WHERE pid=? AND subject=? AND app IN ($marks)",[$pid,$subject,...$apps]);
        return count($ids);
    }

    /**
     * After an environment restore: erases blobs the console no longer lists (a deleted backup in an older snapshot must not come back)
     * and drops entries whose bytes the snapshot does not have.
     * @param list<string> $apps slugs whose data lives in $store
     */
    public static function reconcile(Db $db,Store $store,string $pid,array $apps): void
    {
        if (!$apps || !$db->has('table','app_backups')) return;
        $marks=implode(',',array_fill(0,count($apps),'?'));
        $known=array_column($db->rows("SELECT id FROM app_backups WHERE pid=? AND app IN ($marks)",[$pid,...$apps]),'id');
        $present=array_column($store->rows("SELECT id FROM files WHERE subject LIKE 'bk:%'"),'id');
        foreach (array_diff($present,$known) as $id) $store->query('DELETE FROM files WHERE id=?',[$id]);
        foreach (array_diff($known,$present) as $id) $db->query('DELETE FROM app_backups WHERE id=?',[$id]);
    }
}
