<?php

declare(strict_types=1);
namespace App\Cloud;

/** Private R2 storage. Metadata and quotas are outside restorable app snapshots. */
final class Objects
{
    public function __construct(private Db $db, private Connectors $vault, private ProviderHttp $http) {}

    private function transfer(array $config,array $app,string $method,string $id,string $body=''): string
    {
        $url='https://'.$config['account'].'.r2.cloudflarestorage.com/'.$config['bucket'].'/ec/'.
            $app['pid'].'/'.$app['slug'].'/'.$id;
        return $this->http->send($url,$method,$body,[
            'x-amz-content-sha256: '.hash('sha256',$body),'Content-Type: application/octet-stream',
        ],$config['secret']);
    }

    public function put(array $app,string $subject,string $name,string $body): array
    {
        $name=Fault::text($name,140);
        $bytes=strlen($body);
        Fault::check($bytes>0 && $bytes<=1048576,'too_large',413);
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
        Fault::check(in_array($mime,['image/jpeg','image/png','image/webp','application/pdf','text/plain'],true),'unsupported_type',415);
        $config=$this->vault->read($app['pid'],'r2');
        $id=bin2hex(random_bytes(16));
        $this->db->atomic(function () use ($app,$subject,$id,$bytes,$mime,$name,$body) {
            $used=$this->db->one('SELECT coalesce(sum(bytes),0) n,count(*) c FROM remote_files WHERE pid=? AND app=?',[$app['pid'],$app['slug']]);
            Fault::check($used['n']+$bytes<=$app['storage_mb']*1048576 && $used['c']<5000,'quota',409);
            $this->db->query('INSERT INTO remote_files VALUES(?,?,?,?,?,?,?,?,?,?)',
                [$id,$app['pid'],$app['slug'],$subject,$name,$mime,$bytes,hash('sha256',$body),'pending',time()]);
        });
        // A timeout can mean the object exists. Keep the reservation until cleanup.
        $this->transfer($config,$app,'PUT',$id,$body);
        $this->db->query("UPDATE remote_files SET state='ready' WHERE id=?",[$id]);
        return ['id'=>$id,'bytes'=>$bytes];
    }

    private function queue(): void
    {
        // Forward-only and idempotent: older databases gain the table on first use.
        $this->db->query('CREATE TABLE IF NOT EXISTS remote_cleanup(id TEXT PRIMARY KEY,tries INTEGER NOT NULL DEFAULT 0,next_at INTEGER NOT NULL DEFAULT 0)');
    }

    /** Removes the objects of one deleted person. A failed R2 call leaves the key queued for retry, never dropped. */
    public function purgeSubject(array $app,string $subject): void
    {
        Fault::check($subject!=='' && $subject!=='server','invalid_subject');
        $this->queue();
        $this->db->atomic(function () use ($app,$subject) {
            $this->db->query("INSERT OR IGNORE INTO remote_cleanup(id) SELECT id FROM remote_files WHERE pid=? AND app=? AND subject=?",[$app['pid'],$app['slug'],$subject]);
            $this->db->query("UPDATE remote_files SET state='deleting',subject='' WHERE pid=? AND app=? AND subject=?",[$app['pid'],$app['slug'],$subject]);
        });
        $this->sweep($app['pid'],20);
    }

    /** Queues every object of one environment for deletion and makes them due now (permanent delete of a trashed environment). */
    public function enqueueAll(string $pid): void
    {
        $this->queue();
        $this->db->atomic(function () use ($pid) {
            $this->db->query("INSERT OR IGNORE INTO remote_cleanup(id) SELECT id FROM remote_files WHERE pid=?",[$pid]);
            $this->db->query("UPDATE remote_files SET state='deleting' WHERE pid=?",[$pid]);
            $this->db->query("UPDATE remote_cleanup SET next_at=0 WHERE id IN (SELECT id FROM remote_files WHERE pid=?)",[$pid]);
        });
    }

    /** Lazy retry of queued deletions with exponential backoff, capped at one day. */
    public function sweep(string $pid,int $limit=3): void
    {
        $this->queue();
        $rows=$this->db->rows('SELECT c.id,c.tries,f.app FROM remote_cleanup c JOIN remote_files f ON f.id=c.id WHERE f.pid=? AND c.next_at<=? ORDER BY c.next_at LIMIT ?',[$pid,time(),$limit]);
        if (!$rows) return;
        try { $config=$this->vault->read($pid,'r2'); } catch (Fault) { return; }
        foreach ($rows as $row) {
            try {
                $this->transfer($config,['pid'=>$pid,'slug'=>$row['app']],'DELETE',$row['id']);
                $this->db->atomic(function () use ($row) {
                    $this->db->query('DELETE FROM remote_files WHERE id=?',[$row['id']]);
                    $this->db->query('DELETE FROM remote_cleanup WHERE id=?',[$row['id']]);
                });
            } catch (Fault) {
                $this->db->query('UPDATE remote_cleanup SET tries=tries+1,next_at=? WHERE id=?',[time()+min(86400,60*(2**min(10,$row['tries']))),$row['id']]);
            }
        }
    }

    public function handle(array $app,string $subject,array $in): array
    {
        $op=$in['op']??'';
        $this->sweep($app['pid']);
        if ($op==='upload') {
            $f=$_FILES['file']??null;
            Fault::check($f && $f['error']===UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']),'upload_failed');
            Fault::check(filesize($f['tmp_name'])<=1048576,'too_large',413);
            return $this->put($app,$subject,$f['name'],file_get_contents($f['tmp_name']));
        }
        $where='pid=? AND app=?';
        $args=[$app['pid'],$app['slug']];
        if ($subject!=='server') { $where.=' AND subject=?'; $args[]=$subject; }
        if ($op==='list') {
            $args[]=Fault::text($in['after']??'',32,true);
            $rows=$this->db->rows("SELECT id,name,mime,bytes,state,created FROM remote_files WHERE $where AND id>? ORDER BY id LIMIT 51",$args);
            return ['files'=>array_slice($rows,0,50),'next'=>count($rows)>50?$rows[49]['id']:null];
        }
        $id=Fault::text($in['id']??'',32);
        $row=$this->db->one("SELECT * FROM remote_files WHERE $where AND id=?",[...$args,$id]);
        Fault::check($row,'not_found',404);
        $config=$this->vault->read($app['pid'],'r2');
        if ($op==='delete') {
            Fault::check($row['state']==='ready' || $row['created']<time()-60,'busy',409);
            $this->transfer($config,$app,'DELETE',$id);
            $this->db->query('DELETE FROM remote_files WHERE id=?',[$id]);
            return ['id'=>$id];
        }
        Fault::check($op==='download' && $row['state']==='ready','not_found',404);
        $body=$this->transfer($config,$app,'GET',$id);
        Fault::check(hash_equals($row['checksum'],hash('sha256',$body)),'checksum_mismatch',502);
        return ['mime'=>$row['mime'],'name'=>$row['name'],'body'=>$body];
    }
}
