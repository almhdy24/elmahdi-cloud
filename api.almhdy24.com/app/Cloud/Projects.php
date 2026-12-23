<?php

declare(strict_types=1);
namespace App\Cloud;

final class Projects
{
    public const SCOPES = ['config.read','auth.start','documents.read','documents.write','files.read','files.write','licenses.use','licenses.manage'];

    public function __construct(public Db $db, public string $root,private string $secret = '',private ?ProviderHttp $http = null) {}

    private ?Trash $trash=null;

    public function trash(): Trash
    {
        return $this->trash ??= new Trash($this->db,$this->root,$this->secret,$this->http);
    }

    public function platform(): Platform
    {
        return new Platform($this->db,$this->secret);
    }

    // Authentication may be shared while documents remain private.
    public function location(array $p,?array $app,string $area): string
    {
        $shared=$area==='auth' ? 'share_auth' : 'share_data';
        return $this->root.$p['id'].($app && !$app[$shared]?'_'.$app['slug']:'');
    }

    public function storeFor(array $p,?array $app,string $area): Store
    {
        return new Store($this->location($p,$app,$area).'.sqlite');
    }

    /**
     * Account deletion across apps. Apps with `share_auth` share one account store, so removing the account in one of them
     * must also remove that person's documents and files held by the sibling apps (the calling app's own data is removed by
     * Identity::delete). `$remote` is called once per affected app to purge its R2 objects.
     */
    public function purgeAccount(array $p,array $app,string $subject,callable $remote): void
    {
        $apps=$app['share_auth'] ? $this->db->rows('SELECT slug FROM apps WHERE pid=? AND share_auth=1 ORDER BY slug',[$p['id']]) : [['slug'=>$app['slug']]];
        $done=[$this->location($p,$app,'data')=>true];
        // Backups (blobs and entries) of the account in every affected app; feedback tickets stay but lose the link to the account.
        $slugs=array_column($apps,'slug');
        foreach ($slugs as $slug) {
            $other=$this->platform()->app($p['id'],$slug,false);
            $path=$this->location($p,$other,'data').'.sqlite';
            AppBackup::forget($this->db,is_file($path) ? new Store($path) : null,$p['id'],[$slug],$subject);
        }
        Feedback::unlink($this->db,$p['id'],$subject);
        foreach ($apps as $row) {
            $other=$this->platform()->app($p['id'],$row['slug'],false);
            $path=$this->location($p,$other,'data');
            if (!isset($done[$path]) && is_file($path.'.sqlite')) {
                $done[$path]=true;
                $store=new Store($path.'.sqlite');
                $store->atomic(function () use ($store,$subject) {
                    $store->query('DELETE FROM documents WHERE subject=?',[$subject]);
                    $store->query('DELETE FROM files WHERE subject=?',[$subject]);
                });
            }
            $remote($other);
        }
    }

    /** After a restore, attachments and app backups in the restored store must match what the console lists (a deleted backup never comes back). */
    private function reconcile(array $p,?array $target,string $path): void
    {
        $slugs=[];
        foreach ($this->db->rows('SELECT slug FROM apps WHERE pid=? ORDER BY slug',[$p['id']]) as $row) {
            $app=$this->platform()->app($p['id'],$row['slug'],false);
            if ($this->location($p,$app,'data')===$path) $slugs[]=$row['slug'];
        }
        $store=new Store($path.'.sqlite');
        Feedback::reconcile($this->db,$store,$p['id'],$slugs);
        AppBackup::reconcile($this->db,$store,$p['id'],$slugs);
    }

    public function database(Store $store,?string $subject): DatabaseAdapter
    {
        return new SqliteDatabase($store,$subject);
    }

    /** A trashed environment is invisible to apps and to every owner action except the Trash ones (410 `project_trashed`). */
    public function find(string $project, string $env): array
    {
        $row = $this->db->one('SELECT * FROM projects WHERE project=? AND env=?', [Fault::slug($project), Fault::slug($env)]);
        Fault::check($row, 'unknown_project',404);
        Fault::check(empty($row['trashed_at']), 'project_trashed',410);
        $row['services'] = json_decode($row['services'],true);
        return $row;
    }

    public function open(array $p): Store
    {
        return new Store($this->root.$p['id'].'.sqlite');
    }

    public function authorize(array $p, string $key, string $service, string $scope, array $app): string
    {
        $extra=in_array($service,['events','notices','ai','mail','crash','push','feedback','backup','sync'],true);
        $parent=match($service){'objects'=>'storage','flags'=>'config',default=>$service};
        Fault::check($p['enabled'] && ($extra || in_array($parent,$p['services'],true)),'disabled',403);
        Fault::check(in_array($scope,$app['scopes'],true),'denied',403);
        $row = $this->db->one('SELECT id,kind,scopes FROM keys WHERE pid=? AND digest=? AND revoked IS NULL',[$p['id'],self::digest($app['slug'],$key)]);
        Fault::check($row && in_array($scope,json_decode($row['scopes'],true),true),'denied',403);
        KeyMeta::touch($this->db,$row['id']);
        return $row['kind'];
    }

    /** Identifier of the key (never the key itself), for audit labels. Call after authorize(). */
    public function keyId(array $p,string $slug,string $key): string
    {
        return $this->db->one('SELECT id FROM keys WHERE pid=? AND digest=? AND revoked IS NULL',[$p['id'],self::digest($slug,$key)])['id'] ?? '';
    }

    private static function digest(string $app,string $key): string
    {
        return hash('sha256',"app/".$app."\0".$key);
    }

    private function target(array $p,array $in): ?array
    {
        return empty($in['target']) ? null : $this->platform()->app($p['id'],Fault::slug($in['target']),false);
    }

    public function published(array $p): string
    {
        return $this->db->one('SELECT body FROM releases WHERE pid=? AND revision=?',[$p['id'],$p['revision']])['body'] ?? '[]';
    }

    private function view(array $p, array $in): array
    {
        $id = $p['id'];
        $target=$this->target($p,$in);
        $authPath=$this->location($p,$target,'auth');
        $dataPath=$this->location($p,$target,'data');
        unset($p['id'],$p['type'],$p['client'],$p['origin']);
        $p['registration']=!in_array('closed_registration',$p['services'],true);
        $out = ['projects'=>$this->db->rows('SELECT project,env,name FROM projects WHERE '.$this->trash()->live().' ORDER BY project,env'),'selected'=>$p];
        $section = $in['section'] ?? 'config';
        Fault::check(is_string($section));
        $report=$section==='analytics' && isset($in['report']);
        $out+=$this->platform()->view($id,$report?'analytics-report':$section);
        if ($section==='settings') $out['alerts']=['email'=>(new OwnerAlerts($this->db,$this->secret))->email()];
        if (in_array($section,['apps','settings','storage','overview'],true)) $out['storage_budget']=(new StorageBudget($this->db,$this->root))->summary($id);
        if ($report) {
            Fault::check(is_array($in['report']));
            $out['report']=Analytics::report($this->db,$p+['id'=>$id],$in['report']);
        }
        if ($section==='overview') {
            $out['operations']=Operations::report($this->root);
            $store=new Store($dataPath.'.sqlite');
            $out['used']=$store->one('SELECT coalesce(sum(bytes),0) n FROM files')['n'];
            $out['collection_count']=$store->one('SELECT count(*) n FROM collections')['n'];
            $out['published']=$this->published($p+['id'=>$id]);
            $path=$dataPath.'.backup';
            $out['backup']=is_file($path)?['created'=>filemtime($path),'bytes'=>filesize($path)]:null;
            // Every store, so the console can warn about any app whose data has no recent backup.
            $out['backup_stores']=array_map(function (array $s) {
                $live=self::counts($s['path'].'.sqlite');
                $file=$s['path'].'.backup';
                return ['app'=>$s['app'],'name'=>$s['name'],'has_data'=>$live['users']+$live['documents']+$live['files']>0,
                    'backup'=>is_file($file)?['created'=>filemtime($file),'bytes'=>filesize($file)]:null];
            },$this->dataStores($p+['id'=>$id]));
        } elseif ($section==='licenses' && in_array('licenses',$p['services'],true)) {
            $out+=(new Licensing($this->db,$p+['id'=>$id],$this->secret))->view(new Store($authPath.'.sqlite'),$in);
        } elseif ($section === 'config') {
            $out['published'] = $this->published($p+['id'=>$id]);
            $out['history'] = $this->db->rows('SELECT revision,reason,created FROM releases WHERE pid=? ORDER BY revision DESC LIMIT 40',[$id]);
        } elseif ($section === 'keys') {
            $out['keys'] = $this->db->rows('SELECT k.id,k.kind,k.scopes,k.created,k.revoked,a.app FROM keys k JOIN app_keys a ON a.kid=k.id WHERE k.pid=? ORDER BY k.revoked IS NULL DESC,k.created DESC LIMIT 100',[$id]);
            // Label and last use (D10); empty and null until set or used.
            $meta=KeyMeta::all($this->db,$id);
            foreach ($out['keys'] as &$key) $key+=$meta[$key['id']] ?? ['label'=>'','last_used'=>null];
            unset($key);
            $out['key_labels']=KeyMeta::ready($this->db);
        } elseif ($section === 'recovery') {
            $out['keys_active']=$this->db->one('SELECT count(*) n FROM keys k JOIN app_keys a ON k.id=a.kid WHERE k.pid=? AND revoked IS NULL',[$id])['n'];
            // Filter (text in the action or item) and paging by id, newest first.
            $q=is_string($in['audit_q'] ?? null) ? trim(mb_substr($in['audit_q'],0,40)) : '';
            $before=filter_var($in['audit_before'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]) ?: 0;
            $sql='SELECT id,action,created FROM audit WHERE (pid=? OR pid IS NULL)';
            $args=[$id];
            // '!' as the escape character: a backslash is itself an escape inside MySQL string literals (the console database).
            if ($q!=='') { $sql.=" AND action LIKE ? ESCAPE '!'"; $args[]='%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%'; }
            if ($before>0) { $sql.=' AND id<?'; $args[]=$before; }
            $rows=$this->db->rows($sql.' ORDER BY id DESC LIMIT 41',$args);
            $out['logs']=array_slice($rows,0,40);
            $out['logs_more']=count($rows)>40;
            $out['backups'] = array_map(static fn($file)=>['created'=>filemtime($file),'bytes'=>filesize($file),'digest'=>hash_file('sha256',$file)],
                $this->backups($dataPath));
            $out['backup'] = $out['backups'][0] ?? null;
            // Backups of every store with their row counts, so an empty backup or an app without one is obvious.
            $out['backup_sets']=array_map(fn(array $s)=>['app'=>$s['app'],'name'=>$s['name'],'live'=>self::counts($s['path'].'.sqlite'),
                'backups'=>array_map(static fn($file)=>['created'=>filemtime($file),'digest'=>hash_file('sha256',$file)]+self::counts($file),$this->backups($s['path']))],
                $this->dataStores($p+['id'=>$id]));
        } elseif (in_array($section,['database','auth','storage'],true)) {
            if ($target===null) {
                // B2: at shared scope, name the apps whose own store holds this kind of data, so an empty page is not mistaken
                // for missing data. Accounts of an app that shares them live in the shared store and are not listed.
                $out['private_stores']=[];
                foreach (array_slice($this->dataStores($p+['id'=>$id]),1) as $s) {
                    if ($section==='auth' && $s['share_auth']) continue;
                    $c=self::counts($s['path'].'.sqlite');
                    if ($c[$section==='auth'?'users':($section==='database'?'documents':'files')]>0) $out['private_stores'][]=['app'=>$s['app'],'name'=>$s['name'],'users'=>$c['users'],'documents'=>$c['documents'],'files'=>$c['files']];
                }
            }
            $store = new Store(($section==='auth'?$authPath:$dataPath).'.sqlite');
            $out['bytes'] = filesize($store->path);
            if ($section==='database') {
                $database=$this->database($store,null);
                $out['collections']=$database->collections();
                if (!empty($in['collection'])) $out += $database->documents($in['collection'],['op'=>'list','after'=>$in['after'] ?? '']);
            } elseif ($section==='auth') {
                // Search runs over every account; without one the newest 100 are listed.
                $term=is_string($in['search'] ?? null) ? trim(mb_substr($in['search'],0,80)) : '';
                $like='%'.addcslashes($term,'%_\\').'%';
                $out['users'] = $term==='' ? $store->rows('SELECT id,email,name,active,verified,created FROM users ORDER BY created DESC LIMIT 100')
                    : $store->rows("SELECT id,email,name,active,verified,created FROM users WHERE email LIKE ? ESCAPE '\\' OR name LIKE ? ESCAPE '\\' OR id=? ORDER BY created DESC LIMIT 100",[$like,$like,$term]);
                $out['searched']=$term;
            } else {
                $out += Data::files($store,'server',['op'=>'list','after'=>$in['after']??'']);
                $out['local_usage']=StoragePolicy::localUsage($store,$target);
                $out['used'] = $store->one('SELECT coalesce(sum(bytes),0) n FROM files')['n'];
            }
        }
        return $out;
    }

    /**
     * Every data store of the environment: the shared one first, then each app that keeps its data private (share_data off
     * implies its accounts are either shared or in the same private file, so these files hold all users, documents and files).
     */
    private function dataStores(array $p): array
    {
        $out=[['app'=>null,'name'=>'Shared','path'=>$this->root.$p['id']]];
        if (!$this->platform()->installed()) return $out;
        foreach ($this->db->rows('SELECT slug,name,share_auth FROM apps WHERE pid=? AND share_data=0 ORDER BY slug',[$p['id']]) as $app) {
            $path=$this->root.$p['id'].'_'.$app['slug'];
            if (is_file($path.'.sqlite')) $out[]=['app'=>$app['slug'],'name'=>$app['name'],'path'=>$path,'share_auth'=>(bool)$app['share_auth']];
        }
        return $out;
    }

    /** Row counts of a store or backup file, opened read-only so a kept backup (and its digest) is never modified. */
    private static function counts(string $file): array
    {
        $out=['users'=>0,'documents'=>0,'files'=>0,'bytes'=>is_file($file) ? (int)filesize($file) : 0];
        try {
            // PHP 8.4 added Pdo\Sqlite and 8.5 deprecates the old PDO::SQLITE_* names; both carry the same values.
            $sqlite=class_exists(\Pdo\Sqlite::class);
            $flags=$sqlite ? \Pdo\Sqlite::ATTR_OPEN_FLAGS : \PDO::SQLITE_ATTR_OPEN_FLAGS;
            $db=new \PDO('sqlite:'.$file,null,null,[$flags=>$sqlite ? \Pdo\Sqlite::OPEN_READONLY : \PDO::SQLITE_OPEN_READONLY,\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
            foreach (['users','documents','files'] as $table) $out[$table]=(int)$db->query('SELECT count(*) FROM '.$table)->fetchColumn();
        } catch (\PDOException) {
            // An unreadable file reports zero rows; integrity is checked when the backup is made and again on restore.
        }
        return $out;
    }

    /** Prepare complete SQLite files before taking the console lock. Only publish a current version. */
    private function snapshots(string $action,array $p,array $in): array
    {
        Fault::check($p['version']===($in['version'] ?? null),'stale',409);
        $target=$this->target($p,$in);
        $path=$this->location($p,$target,'data');
        $temps=[];
        $publish=function (callable $install) use ($action,$p,$in) {
            return $this->db->atomic(function () use ($action,$p,$in,$install) {
                $current=$this->find($p['project'],$p['env']);
                Fault::check($current['id']===$p['id'] && $current['version']===$p['version'],'stale',409);
                $result=$install();
                $this->db->query('UPDATE projects SET version=version+1 WHERE id=?',[$p['id']]);
                $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$p['id'],self::auditLabel($action,$in),time()]);
                return $result;
            });
        };
        try {
            if ($action==='backup') {
                $stores=$target ? [['app'=>$target['slug'],'name'=>$target['name'],'path'=>$path]] : $this->dataStores($p);
                $staged=[];
                foreach ($stores as $store) {
                    $temps[]=$temp=$store['path'].'.'.bin2hex(random_bytes(6)).'.tmp';
                    (new Store($store['path'].'.sqlite'))->snapshot($temp);
                    $staged[]=[$store['path'],$temp,['app'=>$store['app'],'name'=>$store['name'],
                        'digest'=>hash_file('sha256',$temp)]+self::counts($temp)];
                }
                return $publish(function () use ($staged) {
                    $made=[];
                    clearstatcache();
                    foreach ($staged as [$path,$temp,$info]) {
                        $dropped=is_file($path.'.3.backup');
                        foreach ([['.2.backup','.3.backup'],['.backup','.2.backup']] as [$from,$to]) {
                            if (is_file($path.$from)) Fault::check(rename($path.$from,$path.$to),'backup_failed',503);
                        }
                        Fault::check(rename($temp,$path.'.backup'),'backup_failed',503);
                        $made[]=$info+['kept'=>count($this->backups($path)),'dropped'=>$dropped];
                    }
                    return ['digest'=>$made[0]['digest'],'kept'=>$made[0]['kept'],'dropped'=>$made[0]['dropped'],'stores'=>$made];
                });
            }
            // Gateway holds the exclusive restore gate through publication.
            $temps[]=$temp=$path.'.'.bin2hex(random_bytes(6)).'.tmp';
            $safe=null;
            Fault::check(!$p['enabled'],'pause_first',409);
            $source = null;
            foreach ($this->backups($path) as $file) {
                if (hash_equals(hash_file('sha256',$file),(string)($in['digest'] ?? ''))) {$source=$file;break;}
            }
            Fault::check($source!==null,'wrong_digest');
            (new Store($source))->snapshot($temp);
            $restored = new Store($temp);
            Fault::check($restored->one('SELECT sum(bytes) n FROM files')['n'] <= $p['quota']*1048576,'below_usage');
            // Restoring application data must not reset passwords or lift suspensions.
            if (is_file($path.'.sqlite')) {
                $restored->query('ATTACH DATABASE ? AS live',[$path.'.sqlite']);
                $restored->query('UPDATE main.users SET
                    active=COALESCE((SELECT active FROM live.users u WHERE u.id=main.users.id),0),
                    password=COALESCE((SELECT password FROM live.users u WHERE u.id=main.users.id),password),
                    verified=COALESCE((SELECT verified FROM live.users u WHERE u.id=main.users.id),0)');
                // A client holding a pre-restore revision must reload before editing.
                $restored->query('UPDATE main.documents SET revision=max(revision,coalesce(
                    (SELECT revision FROM live.documents d WHERE d.id=main.documents.id),0))+1');
                // The change feed must keep moving forward for clients that synced before the restore: sequence numbers
                // continue above the live ones, every restored document is announced again and every document that
                // only existed live is announced as deleted. Without this a client never sees the rollback and new
                // changes could reuse sequence numbers it has already passed.
                $restored->query('CREATE TABLE IF NOT EXISTS main.changes(seq INTEGER PRIMARY KEY AUTOINCREMENT,collection TEXT NOT NULL,id TEXT NOT NULL,subject TEXT NOT NULL,created INTEGER NOT NULL)');
                $restored->query('CREATE INDEX IF NOT EXISTS main.change_feed ON changes(collection,subject,seq)');
                $liveFeed=$restored->one("SELECT 1 FROM live.sqlite_master WHERE type='table' AND name='changes'")
                    ? (int)$restored->one('SELECT coalesce(max(seq),0) n FROM live.changes')['n'] : 0;
                $base=max($liveFeed,(int)$restored->one('SELECT coalesce(max(seq),0) n FROM main.changes')['n']);
                $restored->query("DELETE FROM main.sqlite_sequence WHERE name='changes'");
                $restored->query("INSERT INTO main.sqlite_sequence(name,seq) VALUES('changes',?)",[$base]);
                $restored->query('INSERT INTO main.changes(collection,id,subject,created) SELECT collection,id,subject,? FROM main.documents ORDER BY id',[time()]);
                $restored->query('INSERT INTO main.changes(collection,id,subject,created) SELECT d.collection,d.id,d.subject,? FROM live.documents d
                    WHERE NOT EXISTS (SELECT 1 FROM main.documents m WHERE m.id=d.id) ORDER BY d.id',[time()]);
                $restored->query('DETACH DATABASE live');
            } else {
                $restored->query('UPDATE users SET active=0,verified=0');
            }
            $restored->query('DELETE FROM tokens');
            $restored->query('DELETE FROM challenges');
            unset($restored);
            // Keep the data being replaced so a wrong restore can be undone by hand. One slot, newest wins.
            if (is_file($path.'.sqlite')) {
                $temps[]=$safe = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
                (new Store($path.'.sqlite'))->snapshot($safe);
            }
            return $publish(function () use ($safe,$temp,$path,$p,$target) {
                if ($safe!==null) Fault::check(rename($safe,$path.'.prerestore.backup'),'restore_failed',503);
                Fault::check(rename($temp,$path.'.sqlite'),'restore_failed',503);
                $this->reconcile($p,$target,$path);
                return [];
            });
        } finally {
            foreach ($temps as $file) if (is_file($file)) unlink($file);
        }
    }

    /** Kept backups, newest first. Names: id.backup, id.2.backup, id.3.backup. */
    private function backups(string $path): array
    {
        return array_values(array_filter([$path.'.backup',$path.'.2.backup',$path.'.3.backup'],'is_file'));
    }

    /** Opens one kept backup for download (owner password already checked) and writes the audit row before any byte is sent. */
    public function backupDownload(array $in): array
    {
        $p=$this->find(Fault::slug($in['project'] ?? ''),Fault::slug($in['env'] ?? ''));
        // The target names the app whose private store holds the backup; without it the shared store is searched (as before).
        $target=$this->target($p,$in);
        $opened=BackupDownload::open($this->backups($this->location($p,$target,'data')),is_string($in['digest'] ?? null) ? $in['digest'] : '');
        $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$p['id'],'backup-download'.($target && !$target['share_data'] ? ':'.$target['slug'] : ''),time()]);
        $scope=$target && !$target['share_data'] ? '-'.$target['slug'] : '';
        return $opened+['name'=>$p['project'].'-'.$p['env'].$scope.'-backup-'.gmdate('Ymd-His',$opened['created']).'.sqlite'];
    }

    /** The audit row names its item where the action alone does not ("revoke:<key id>", "collection:notes"); 64 characters at most. */
    private static function auditLabel(string $action,array $in): string
    {
        $field=match($action) {
            'issue','application'=>'app','rotate','revoke','key-label','key-delete'=>'key_id','collection'=>'name','document'=>'collection','user'=>'id',
            'backup','restore'=>'target',default=>null};
        $item=$field!==null ? ($in[$field] ?? '') : '';
        return substr(is_string($item) && preg_match('/^[A-Za-z0-9_.-]{1,40}$/D',$item) ? $action.':'.$item : $action,0,64);
    }

    private function details(array $in): array
    {
        return [Fault::text($in['name']??'',90),Fault::text($in['description']??'',512,true)];
    }

    public function handle(string $action,array $in): array
    {
        $this->platform()->install();
        if ($action==='health') return Health::check($this->db,$this->root);
        if (in_array($action,['trash','trash-list','trash-restore','trash-purge'],true)) {
            return match($action) {'trash'=>$this->trash()->trash($in),'trash-list'=>$this->trash()->items(),'trash-restore'=>$this->trash()->restore($in),default=>$this->trash()->purge($in)};
        }
        $this->trash()->ready();   // SQLite gains the Trash columns here; MySQL needs the ALTER in docs/DEPLOY-PLESK.md
        $first=isset($in['project'])?null:$this->db->one('SELECT project,env FROM projects WHERE '.$this->trash()->live().' ORDER BY rowid LIMIT 1');
        $project = Fault::slug($in['project'] ?? $first['project'] ?? '');
        $env = Fault::slug($in['env'] ?? $first['env'] ?? 'prod');
        if (in_array($action,['storage-budget','storage-budget-settings'],true)) {
            $p=$this->find($project,$env);
            $budget=new StorageBudget($this->db,$this->root);
            return $action==='storage-budget' ? $budget->summary($p['id']) : $budget->save($p['id'],$in);
        }
        if ($action==='provider-test') {
            Fault::check($this->secret!=='','disabled',403);
            return (new ProviderTest($this->db,new Connectors($this->db,$this->secret),$this->http ?? new ProviderHttp()))->run($this->find($project,$env),$in);
        }
        if ($action==='alert-settings') {
            $p=$this->find($project,$env);
            $saved=(new OwnerAlerts($this->db,$this->secret,$this->http))->save($in);
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$p['id'],'alert-settings',time()]);
            return $saved;
        }
        if (in_array($action,['disk','disk-settings'],true)) {
            $p=$this->find($project,$env);
            $logs=defined('WRITEPATH')?WRITEPATH.'logs':null;
            $disk=new DiskUsage($this->db,$this->root,$logs);
            return $action==='disk'?$disk->read($in):$disk->save($p['id'],$in);
        }
        if (in_array($action,FeedbackAdmin::ACTIONS,true)) {
            Fault::check($this->secret!=='','disabled',403);
            $vault=new Connectors($this->db,$this->secret);
            $mail=new TransactionalMail($this->db,$vault,$this->http ?? new ProviderHttp(),$this->secret);
            return (new FeedbackAdmin($this->db,$this->find($project,$env),$this->platform(),$this->secret,fn(array $app)=>$this->storeFor($this->find($project,$env),$app,'data'),$mail))->handle($action,$in);
        }
        if (in_array($action,AppLifecycle::ACTIONS,true)) {
            $p=$this->find($project,$env);
            return (new AppLifecycle($this->db,$this->root))->handle($action,$p,$in,$this->platform(),
                fn(array $app,string $area)=>$this->location($p,$app,$area),
                fn(array $app,array $project)=>$this->storeFor($project,$app,'data'));
        }
        if (in_array($action,SyncAdmin::ACTIONS,true)) {
            $p=$this->find($project,$env);
            return (new SyncAdmin($this->db,$p,$this->root,$this->platform()))->handle($action,$in,$this->published($p));
        }
        if (in_array($action,AppBackup::ACTIONS,true)) {
            $p=$this->find($project,$env);
            return (new AppBackup($this->db,$p,fn(array $app)=>$this->storeFor($p,$app,'data')))->admin($action,$in,$this->platform());
        }
        if ($action==='view') return $this->view($this->find($project,$env),$in);
        if (in_array($action,PushAdmin::ACTIONS,true)) {
            // Sending is slow outbound I/O, so it never runs inside the console write lock; PushAdmin takes its own short transactions.
            Fault::check($this->secret!=='','disabled',403);
            return (new PushAdmin($this->db,$this->find($project,$env),$this->platform(),new Connectors($this->db,$this->secret),$this->http ?? new ProviderHttp()))->handle($action,$in);
        }
        if (in_array($action,['backup','restore'],true)) {
            return $this->snapshots($action,$this->find($project,$env),$in);
        }
        return $this->db->atomic(function () use ($action,$in,$project,$env) {
            $result = [];
            if ($action==='create') {
                $existing=$this->db->one('SELECT * FROM projects WHERE project=? AND env=?',[$project,$env]);
                Fault::check(!$existing || empty($existing['trashed_at']),'trashed',409);   // a trashed id stays reserved until it is erased
                Fault::check(!$existing,'duplicate',409);
                Fault::check($this->db->one('SELECT count(*) n FROM projects')['n'] < 12,'project_limit');
                $id = bin2hex(random_bytes(16));
                $columns=$this->db->hasColumn('projects','type');
                $args=[$id,$project,$env,...$this->details($in)];
                if ($columns) $this->db->query("INSERT INTO projects(id,project,env,name,description,type) VALUES(?,?,?,?,?,'other')",$args);
                else $this->db->query('INSERT INTO projects(id,project,env,name,description) VALUES(?,?,?,?,?)',$args);
                Store::init($this->root.$id.'.sqlite','project');
            } else {
                $p = $this->find($project,$env);
                $id = $p['id'];
                Fault::check($p['version']===($in['version'] ?? null),'stale',409);
                $result = $this->apply($action,$p,$in);
                $this->db->query('UPDATE projects SET version=version+1 WHERE id=?',[$id]);
            }
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$id,self::auditLabel($action,$in),time()]);
            return $result;
        });
    }

    private function apply(string $a,array $p,array $in): array
    {
        $id = $p['id'];
        $target=$this->target($p,$in);
        switch ($a) {
            case 'application':
                $slug=Fault::slug($in['app']??'');
                AppLifecycle::requireLive($this->db,$id,$slug);
                $this->platform()->saveApp($id,$slug,$in);
                if (!empty($in['edit'])) return [];
                $app=$this->platform()->app($id,$slug,false);
                $scopes=array_values(array_diff($app['scopes'],['mail.send','licenses.manage']));
                $issued=$scopes ? $this->apply('issue',$p,['app'=>$slug,'kind'=>'public','scopes'=>$scopes]) : [];
                if (!$app['share_data']) Store::init($this->location($p,$app,'data').'.sqlite','project');
                return $issued;
            case 'email-settings':
            case 'ai-route':
            case 'connector':
            case 'notify':
            case 'withdraw':
                return $this->platform()->change($id,$a,$in);
            case 'trial-settings':
            case 'trial-reset':
                Fault::check(in_array('licenses',$p['services'],true) && $this->secret!=='','disabled',403);
                $trials=new Trials($this->db,$p,$this->secret);
                if ($a==='trial-reset') return $trials->reset($in);
                $trials->configure($this->platform()->app($id,Fault::slug($in['app'] ?? ''),false)['slug'],$in);
                break;
            case 'license':
            case 'license-policy':
                Fault::check(in_array('licenses',$p['services'],true) && $this->secret!=='','disabled',403);
                if ($a==='license') return (new Licensing($this->db,$p,$this->secret))->manage($in,$this->storeFor($p,$target,'auth'));
                $guards=$in['guards'] ?? null;
                Fault::check(is_array($guards) && array_is_list($guards) && !array_diff($guards,['database','storage']));
                $services=array_diff($p['services'],['require_database','require_storage']);
                foreach (array_unique($guards) as $guard) $services[]='require_'.$guard;
                $this->db->query('UPDATE projects SET services=? WHERE id=?',[json_encode(array_values($services)),$id]);
                break;
            case 'settings':
                $quota = filter_var($in['quota'] ?? '',FILTER_VALIDATE_INT);
                $services = $in['services'] ?? null;
                if (is_array($services)) {
                    foreach ($services as $name) Fault::check(is_string($name));
                }
                Fault::check(is_bool($in['enabled'] ?? null) && is_array($services) && array_is_list($services)
                    && !array_diff($services,['config','auth','database','storage','licenses']) && count($services)<=5 && $quota>=1 && ($quota<=(new StorageBudget($this->db,$this->root))->envQuotaMax() || $quota===(int)$p['quota']));
                $registration=$in['registration'] ?? !in_array('closed_registration',$p['services'],true);
                Fault::check(is_bool($registration));
                if (!$registration) $services[]='closed_registration';
                $guards=array_intersect($p['services'],['require_database','require_storage']);
                $licensed=in_array('licenses',$services,true);
                Fault::check(!$guards || $licensed,'remove_guards',409);
                if ($licensed && !in_array('licenses',$p['services'],true)) Licensing::install($this->db);
                $details=$this->details($in);
                Fault::check($this->open($p)->one('SELECT sum(bytes) n FROM files')['n'] <= $quota*1048576,'below_usage');
                if (in_array('auth',$p['services'],true) && !in_array('auth',$services,true)) {
                    $stores=[null,...$this->db->rows('SELECT slug,share_auth FROM apps WHERE pid=? AND share_auth=0',[$id])];
                    foreach ($stores as $app) {
                        $store=$this->storeFor($p,$app,'auth');
                        $store->atomic(function () use ($store) {
                            $store->query('DELETE FROM tokens');
                            $store->query('DELETE FROM challenges');
                        });
                    }
                }
                $services=array_values(array_unique(array_merge($services,$guards)));
                $this->db->query('UPDATE projects SET name=?, description=?, enabled=?, services=?, quota=? WHERE id=?',
                    [...$details,(int)$in['enabled'],json_encode($services),$quota,$id]);
                break;
            case 'issue':
            case 'rotate':
            case 'revoke':
                if ($a!=='issue') {
                    $old = $this->db->one('SELECT * FROM keys WHERE pid=? AND id=? AND revoked IS NULL',[$id,Fault::text($in['key_id'] ?? '',16)]);
                    Fault::check($old,'unknown_key',404);
                    $this->db->query('UPDATE keys SET revoked=? WHERE id=?',[time(),$old['id']]);
                    if ($a==='revoke') break;
                }
                $binding=isset($old)?($this->db->one('SELECT app FROM app_keys WHERE kid=?',[$old['id']])['app']??''):($in['app']??'');
                Fault::check(is_string($binding));
                $bound=$this->platform()->app($id,$binding,false);
                AppLifecycle::requireLive($this->db,$id,$binding);
                $kind = $old['kind'] ?? ($in['kind'] ?? '');
                $scopes = isset($old) ? json_decode($old['scopes'],true) : ($in['scopes'] ?? []);
                Fault::check(in_array($kind,['public','server'],true) && $scopes && is_array($scopes) && array_is_list($scopes)
                    && !array_diff($scopes,$bound['scopes'])
                    && !($kind==='public' && array_intersect(['mail.send','licenses.manage'],$scopes)) && !($kind==='server' && array_intersect(['auth.start','licenses.use','push.register','feedback.write','backup.use','sync.use'],$scopes)), 'invalid_scope');
                Fault::check($this->db->one('SELECT count(*) n FROM keys k JOIN app_keys a ON k.id=a.kid WHERE k.pid=? AND revoked IS NULL',[$id])['n'] < 64,'key_limit');
                $secret = ($kind==='public'?'ecp_':'ecs_').bin2hex(random_bytes(32));
                $kid=bin2hex(random_bytes(8));
                $this->db->query('INSERT INTO keys VALUES(?,?,?,?,?,?,NULL)',[$kid,$id,self::digest($binding,$secret),json_encode($scopes),$kind,time()]);
                $this->db->query('INSERT INTO app_keys VALUES(?,?,?)',[$kid,$id,$binding]);
                // A rotated key keeps its label; a new key takes the optional one given (D10).
                $label=isset($old) ? (KeyMeta::all($this->db,$id)[$old['id']]['label'] ?? '') : ($in['label'] ?? '');
                if ($label!=='' && KeyMeta::ready($this->db)) KeyMeta::label($this->db,$kid,$label);
                return ['secret'=>$secret];
            case 'key-delete':
                // Revoke is the archive step; only a revoked key can be deleted (rows and label go, the audit keeps a line).
                $key=$this->db->one('SELECT id,revoked FROM keys WHERE pid=? AND id=?',[$id,Fault::text($in['key_id'] ?? '',16)]);
                Fault::check((bool)$key,'unknown_key',404);
                Fault::check($key['revoked']!==null,'key_active',409);
                if ($this->db->has('table','key_meta')) $this->db->query('DELETE FROM key_meta WHERE kid=?',[$key['id']]);
                $this->db->query('DELETE FROM app_keys WHERE kid=?',[$key['id']]);
                $this->db->query('DELETE FROM keys WHERE pid=? AND id=?',[$id,$key['id']]);
                break;
            case 'key-label':
                $key=$this->db->one('SELECT id FROM keys WHERE pid=? AND id=?',[$id,Fault::text($in['key_id'] ?? '',16)]);
                Fault::check((bool)$key,'unknown_key',404);
                KeyMeta::label($this->db,$key['id'],$in['label'] ?? '');
                break;
            case 'draft':
                $this->db->query('UPDATE projects SET draft=? WHERE id=?',[Flags::compile($in['draft'] ?? null),$id]);
                break;
            case 'publish':
            case 'rollback':
                $wanted = filter_var($in['revision'] ?? 0,FILTER_VALIDATE_INT);   // a float beyond the integer range must not be cast
                Fault::check($wanted!==false,'unknown_revision');
                $body = $a==='publish' ? $p['draft'] : ($this->db->one('SELECT body FROM releases WHERE pid=? AND revision=?',[$id,$wanted])['body'] ?? null);
                Fault::check($body!==null,'unknown_revision');
                $this->db->query('INSERT INTO releases VALUES(?,?,?,?,?)',[$id,$p['revision']+1,$body,Fault::text($in['reason'] ?? '',180),time()]);
                $this->db->query('UPDATE projects SET revision=revision+1,draft=? WHERE id=?',[$body,$id]);
                break;
            case 'collection':
                return $this->database($this->storeFor($p,$target,'data'),null)->define($in);
            case 'document':
                return $this->database($this->storeFor($p,$target,'data'),null)->documents(Fault::slug($in['collection'] ?? ''),$in);
            case 'file':
                return Data::files($this->storeFor($p,$target,'data'),'server',$in,$p['quota']);
            case 'user':
                Identity::manage($this->storeFor($p,$target,'auth'),$in);
                break;
            default: throw new Fault('unknown_action',404);
        }
        return [];
    }
}
