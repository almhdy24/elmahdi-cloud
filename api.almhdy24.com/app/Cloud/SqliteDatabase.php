<?php

declare(strict_types=1);
namespace App\Cloud;

/** Scope is established by the gateway. A null subject is reserved for owner operations. */
final class SqliteDatabase implements DatabaseAdapter
{
    public function __construct(private Store $db,private ?string $subject) {}

    private function versioned(): bool
    {
        return (bool)$this->db->one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='collection_versions'");
    }

    private function current(string $name): ?array
    {
        $row=$this->db->one('SELECT * FROM collections WHERE name=?',[$name]);
        if (!$row) return null;
        $v=$this->versioned()?$this->db->one('SELECT version,fields,uniques FROM collection_versions WHERE name=? ORDER BY version DESC LIMIT 1',[$name]):null;
        return $row+['version'=>$v['version']??1,'indexes'=>json_decode($v['fields']??'[]',true),'unique'=>json_decode($v['uniques']??'[]',true)];
    }

    public function collections(): array
    {
        Fault::check($this->subject===null,'denied',403);
        $rows=$this->versioned()?$this->db->rows('SELECT c.*,v.version,v.fields,v.uniques FROM collections c
            LEFT JOIN collection_versions v ON v.name=c.name AND v.version=(SELECT max(version) FROM collection_versions WHERE name=c.name) ORDER BY c.name')
            :$this->db->rows('SELECT * FROM collections ORDER BY name');
        return array_map(static fn($r)=>['name'=>$r['name'],'schema_json'=>$r['schema_json'],'version'=>$r['version']??1,
            'indexes'=>json_decode($r['fields']??'[]',true),'unique'=>json_decode($r['uniques']??'[]',true)],$rows);
    }

    private static function field(mixed $key): string
    {
        Fault::check(is_string($key) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,49}$/D',$key),'invalid_schema');
        return $key;
    }

    private static function expression(string $field): string
    {
        // SQLite expression indexes require an identical, literal JSON path.
        return "json_extract(data,'$.".self::field($field)."')";
    }

    private function write(callable $work): array
    {
        try { return $this->db->atomic($work); }
        catch (\PDOException $e) {
            if (str_contains($e->getMessage(),'UNIQUE constraint failed')) throw new Fault('duplicate',409);
            throw $e;
        }
    }

    public function define(array $in): array
    {
        Fault::check($this->subject===null,'denied',403);
        $name=Fault::slug($in['name']??'');
        $schema=$in['schema']??null;
        Fault::check(is_array($schema) && $schema && count($schema)<=32,'invalid_schema');
        foreach ($schema as $key=>$type) {
            self::field($key);
            Fault::check(in_array($type,['string','number','boolean','json'],true),'invalid_schema');
        }
        $indexes=$in['indexes']??[];
        $unique=$in['unique']??[];
        foreach ([$indexes,$unique] as $fields) {
            Fault::check(is_array($fields) && array_is_list($fields) && count($fields)<=4,'invalid_index');
            foreach ($fields as $key) Fault::check(isset($schema[self::field($key)]) && $schema[$key]!=='json','invalid_index');
        }
        $all=array_unique([...$indexes,...$unique]);
        Fault::check(count($all)<=4,'invalid_index');
        return $this->write(function () use ($in,$name,$schema,$indexes,$unique,$all) {
            $old=$this->current($name);
            Fault::check(!$old || isset($in['schema_version']),'duplicate',409);
            Fault::check(($in['schema_version']??0)===($old['version']??0),'stale',409);
            $version=($old['version']??0)+1;
            $this->db->query('CREATE TABLE IF NOT EXISTS collection_versions(name TEXT REFERENCES collections(name),
                version INTEGER,schema_json TEXT,fields TEXT,uniques TEXT,PRIMARY KEY(name,version))');
            if ($old) {
                if (json_decode($old['schema_json'],true)!=$schema) {
                    Fault::check(!$this->db->one('SELECT 1 FROM documents WHERE collection=? LIMIT 1',[$name]),'schema_in_use',409);
                }
                $this->db->query("INSERT OR IGNORE INTO collection_versions VALUES(?,1,?,'[]','[]')",[$name,$old['schema_json']]);
                foreach (array_unique([...$old['indexes'],...$old['unique']]) as $key) {
                    $this->db->query('DROP INDEX IF EXISTS doc_'.hash('sha256',$name.'/'.$key));
                }
                $this->db->query('UPDATE collections SET schema_json=? WHERE name=?',[json_encode($schema),$name]);
            } else {
                Fault::check($this->db->one('SELECT count(*) n FROM collections')['n']<100,'collection_limit');
                $this->db->query('INSERT INTO collections VALUES(?,?)',[$name,json_encode($schema)]);
            }
            foreach ($all as $field) {
                $isUnique=in_array($field,$unique,true);
                $index='doc_'.hash('sha256',$name.'/'.$field);
                $columns='subject,'.self::expression($field).($isUnique?'':',id');
                $this->db->query('CREATE '.($isUnique?'UNIQUE ':'')."INDEX $index ON documents($columns) WHERE collection='$name'");
            }
            $this->db->query('INSERT INTO collection_versions VALUES(?,?,?,?,?)',[$name,$version,json_encode($schema),json_encode($indexes),json_encode($unique)]);
            return ['schema_version'=>$version];
        });
    }

    private bool $feed=false;

    /** Forward-only and idempotent: older databases gain the change feed on first use. */
    private function ensureChanges(): void
    {
        if ($this->feed) return;
        $this->db->query('CREATE TABLE IF NOT EXISTS changes(seq INTEGER PRIMARY KEY AUTOINCREMENT,collection TEXT NOT NULL,id TEXT NOT NULL,subject TEXT NOT NULL,created INTEGER NOT NULL)');
        $this->db->query('CREATE INDEX IF NOT EXISTS change_feed ON changes(collection,subject,seq)');
        $this->db->query('CREATE INDEX IF NOT EXISTS change_doc ON changes(collection,id,seq)');
        if (!$this->db->has('table','change_meta')) {
            // Once per store (A4). The horizon is the highest sequence a client may have missed a deletion at: the old feed
            // pruned every row older than 30 days, so a cursor below its oldest surviving row (or, with no rows, below the last
            // sequence ever handed out) could have missed one. Then every live document without a row gets one, so a new or
            // reset client receives it.
            $this->db->query('CREATE TABLE change_meta(name TEXT PRIMARY KEY,value INTEGER NOT NULL)');
            $oldest=$this->db->one('SELECT min(seq) n FROM changes')['n'];
            $issued=$this->db->has('table','sqlite_sequence') ? (int)($this->db->one("SELECT seq FROM sqlite_sequence WHERE name='changes'")['seq'] ?? 0) : 0;
            $this->db->query("INSERT INTO change_meta VALUES('horizon',?)",[$oldest===null ? $issued : max(0,(int)$oldest-1)]);
            $this->db->query('INSERT INTO changes(collection,id,subject,created) SELECT d.collection,d.id,d.subject,? FROM documents d
                WHERE NOT EXISTS (SELECT 1 FROM changes c WHERE c.collection=d.collection AND c.id=d.id) ORDER BY d.collection,d.id',[time()]);
        }
        $this->feed=true;
    }

    private function horizon(): int
    {
        return (int)($this->db->one("SELECT value FROM change_meta WHERE name='horizon'")['value'] ?? 0);
    }

    private function record(string $collection,string $id,?string $subject): void
    {
        if ($subject===null) return;
        $this->db->query('INSERT INTO changes(collection,id,subject,created) VALUES(?,?,?,?)',[$collection,$id,$subject,time()]);
        // At most hourly, rows older than 30 days that are superseded by a newer row of the same document are dropped (A4).
        // The newest row of every document is kept, tombstones included (about 100 bytes each), so a client starting from 0
        // always receives every live document, and a returning client always learns about a deletion. Tombstones are not
        // pruned on purpose: a pruned tombstone needs a reset horizon, and any horizon above a live row would reset a new
        // client paging from 0 on its second page, again and again.
        $now=time();
        if ($now-(int)($this->db->one("SELECT value FROM change_meta WHERE name='pruned'")['value'] ?? 0)<3600) return;
        $this->db->query("INSERT INTO change_meta VALUES('pruned',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value",[$now]);
        $this->db->query('DELETE FROM changes WHERE created<? AND seq<(SELECT max(x.seq) FROM changes x WHERE x.collection=changes.collection AND x.id=changes.id)',[$now-30*86400]);
    }

    /** Offline sync: what changed after a sequence number, deletions as tombstones, one entry per document. */
    private function changes(string $name,array $in,mixed $version): array
    {
        $after=filter_var($in['after']??0,FILTER_VALIDATE_INT);
        $limit=filter_var($in['limit']??50,FILTER_VALIDATE_INT);
        Fault::check($after!==false && $after>=0 && $limit>=1 && $limit<=100,'invalid_limit');
        $scope=$this->subject!==null?' AND c.subject=?':'';
        $args=$this->subject!==null?[$name,$this->subject]:[$name];
        // Only stores migrated from the old feed (which pruned every row after 30 days) have a horizon; every row kept or
        // backfilled lies above it, so a client paging from 0 is never reset. Below it a deletion may have been missed.
        $reset=$after>0 && $after<$this->horizon();
        $rows=$this->db->rows("SELECT c.seq,c.id,d.revision,d.data FROM changes c LEFT JOIN documents d ON d.id=c.id AND d.collection=c.collection
            WHERE c.collection=?$scope AND c.seq>? AND c.seq=(SELECT max(seq) FROM changes x WHERE x.collection=c.collection AND x.id=c.id)
            ORDER BY c.seq LIMIT ".($limit+1),[...$args,$after]);
        $more=count($rows)>$limit;
        $rows=array_slice($rows,0,$limit);
        $out=[];
        foreach ($rows as $r) {
            $out[]=$r['revision']===null?['seq'=>$r['seq'],'id'=>$r['id'],'deleted'=>true]
                :['seq'=>$r['seq'],'id'=>$r['id'],'deleted'=>false,'revision'=>$r['revision'],'data'=>json_decode($r['data'])];
        }
        // Sequence numbers are per database, so a client keeps the last seq it saw. An empty page keeps its cursor.
        return ['changes'=>$out,'cursor'=>$out?end($out)['seq']:$after,'more'=>$more,'reset'=>(bool)$reset,'schema_version'=>$version];
    }

    public function documents(string $collection,array $in): array
    {
        $name=Fault::slug($collection);
        $op=$in['op']??'';
        Fault::check(in_array($op,['create','edit','delete','list','get','changes'],true),'invalid_operation');
        $read=in_array($op,['list','get','changes'],true);
        $work=function () use ($name,$in,$op,$read) {
            $row=$this->current($name);
            Fault::check($row,'unknown_collection',404);
            Fault::check(!isset($in['schema_version']) || (is_scalar($in['schema_version']) && (string)$in['schema_version']===(string)$row['version']),'stale',409);
            $schema=json_decode($row['schema_json'],true);
            $where="collection='$name'";
            $params=[];
            if ($this->subject!==null) {
                $where.=' AND subject=?';
                $params[]=$this->subject;
            }
            if (!in_array($op,['create','list','changes'],true)) {
                $id=Fault::text($in['id']??'',32);
                $where.=' AND id=?';
                $params[]=$id;
            }
            if ($op!=='list' && $op!=='get') $this->ensureChanges();
            if ($op==='changes') return $this->changes($name,$in,$row['version']);
            if ($read) {
                $limit=filter_var($in['limit']??20,FILTER_VALIDATE_INT);
                Fault::check($limit>=1 && $limit<=20,'invalid_limit');
                if (isset($in['field'])) {
                    $field=Fault::text($in['field'],50);
                    $value=$in['equals']??null;
                    Fault::check(isset($schema[$field]) && is_scalar($value),'invalid_filter');
                    $expression=self::expression($field);
                    switch ($schema[$field]) {
                        case 'string': Fault::check(is_string($value),'invalid_filter'); $rhs='?'; break;
                        case 'number': Fault::check(is_numeric($value) && is_finite((float)$value),'invalid_filter'); $rhs='CAST(? AS NUMERIC)'; break;
                        case 'boolean':
                            Fault::check(in_array($value,[true,false,1,0,'1','0'],true),'invalid_filter');
                            $value=(int)$value; $rhs='CAST(? AS INTEGER)'; break;
                        default: throw new Fault('invalid_filter',422);
                    }
                    $where.=" AND $expression=$rhs";
                    $params[]=$value;
                }
                $params[]=Fault::text($in['after']??'',32,true);
                $rows=$this->db->rows("SELECT * FROM documents WHERE $where AND id>? ORDER BY id LIMIT ".($limit+1),$params);
                if ($op==='get') Fault::check($rows,'not_found',404);
                $next=count($rows)>$limit?$rows[$limit-1]['id']:null;
                $rows=array_slice($rows,0,$limit);
                foreach ($rows as &$r) $r['data']=json_decode($r['data']);
                return ['documents'=>$rows,'next'=>$next,'schema_version'=>$row['version']];
            }
            if ($op!=='delete') {
                $data=$in['data']??null;
                Fault::check(is_object($data) && count((array)$data)===count($schema),'invalid_document');
                foreach ($schema as $k=>$type) {
                    $v=$data->$k??null;
                    Fault::check(match ($type) {
                        'number'=>is_int($v)||(is_float($v)&&is_finite($v)),'boolean'=>is_bool($v),
                        'string'=>is_string($v),'json'=>is_object($v)||is_array($v)
                    },'invalid_document');
                }
                $body=json_encode($data,JSON_UNESCAPED_UNICODE);
                Fault::check($body!==false,'invalid_document');
                Fault::check(strlen($body)<=12288,'too_large',413);
            }
            if ($op==='create') {
                $id=bin2hex(random_bytes(16));
                $this->db->query('INSERT INTO documents(id,collection,subject,data,updated) VALUES(?,?,?,?,?)',[$id,$name,$this->subject??'server',$body,time()]);
                $this->record($name,$id,$this->subject??'server');
                return ['id'=>$id,'revision'=>1,'schema_version'=>$row['version']];
            }
            $revision=filter_var($in['revision']??0,FILTER_VALIDATE_INT);
            Fault::check($revision>0,'stale',409);
            $owner=$this->db->one("SELECT subject FROM documents WHERE $where",$params)['subject'] ?? null;
            $sql=$op==='edit'?'UPDATE documents SET data=?,updated=?,revision=revision+1':'DELETE FROM documents';
            $args=$op==='edit'?[$body,time()]:[];
            if (!$this->db->query("$sql WHERE $where AND revision=?",[...$args,...$params,$revision])->rowCount()) {
                // Tell the client what is stored now so it can merge instead of guessing.
                $now=$this->db->one("SELECT revision,data FROM documents WHERE $where",$params);
                throw new Fault('stale',409,$now?['revision'=>$now['revision'],'current'=>json_decode($now['data'])]:[]);
            }
            $this->record($name,$id,$owner);
            return ['id'=>$id,'revision'=>$op==='edit'?$revision+1:null,'schema_version'=>$row['version']];
        };
        return $read?$work():$this->write($work);
    }
}
