<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Feedback and bug reports, app side. A ticket belongs to one installation (an HMAC of the installation key, never the raw key)
 * and, when the sender was signed in, to one account. The sender can read only its own tickets and the owner's public replies.
 * Attachments are private blobs in the app's data store (`files` table, subject `fb:<ticket>`), so disk usage and quotas include them.
 *
 * Tables live in the control database. SQLite creates them on first use; MySQL gets them from control-mysql.sql (same column order).
 * See docs/FEEDBACK.md.
 */
final class Feedback
{
    public const KINDS=['bug','idea','question','other'];
    public const STATUSES=['new','open','resolved','spam'];
    public const MESSAGE=4000;            // UTF-8 bytes
    public const CONTACT=254;
    public const EXTRA_KEYS=10;
    public const EXTRA_BYTES=500;         // keys and values together
    public const FILES=3;                 // per ticket
    public const FILE_BYTES=1048576;
    public const MIMES=['image/png','image/jpeg','image/webp','text/plain','application/pdf'];
    public const PER_INSTALLATION_DAY=10; // tickets per installation per 24 hours
    public const PER_APP_DAY=200;         // tickets per app per 24 hours
    public const DUPLICATE_WINDOW=600;    // seconds
    public const MINE=20;
    private const CONTROL='/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /** @param \Closure():Store $data the app's data store (opened only when a file is touched) */
    public function __construct(private Db $db,private array $project,private array $app,private string $secret,private \Closure $data) {}

    public static function install(Db $db): void
    {
        $have=static fn()=>$db->has('table','feedback_tickets') && $db->has('table','feedback_replies') && $db->has('table','feedback_files');
        if ($have()) return;
        $db->query('CREATE TABLE IF NOT EXISTS feedback_tickets(id TEXT PRIMARY KEY,pid TEXT NOT NULL,app TEXT NOT NULL,created INTEGER NOT NULL,updated INTEGER NOT NULL,kind TEXT NOT NULL,status TEXT NOT NULL,
            message TEXT NOT NULL,contact TEXT NOT NULL,app_version TEXT NOT NULL,platform TEXT NOT NULL,locale TEXT NOT NULL,extra TEXT NOT NULL,installation TEXT NOT NULL,subject TEXT,digest TEXT NOT NULL,
            labels TEXT NOT NULL,note TEXT NOT NULL,unread INTEGER NOT NULL,replies INTEGER NOT NULL,files INTEGER NOT NULL)');
        $db->query('CREATE INDEX IF NOT EXISTS feedback_list ON feedback_tickets(pid,created)');
        $db->query('CREATE INDEX IF NOT EXISTS feedback_by_installation ON feedback_tickets(pid,app,installation)');
        $db->query('CREATE INDEX IF NOT EXISTS feedback_by_account ON feedback_tickets(pid,app,subject)');
        $db->query('CREATE TABLE IF NOT EXISTS feedback_replies(ticket TEXT NOT NULL,n INTEGER NOT NULL,pid TEXT NOT NULL,created INTEGER NOT NULL,body TEXT NOT NULL,mailed INTEGER NOT NULL,PRIMARY KEY(ticket,n))');
        $db->query('CREATE TABLE IF NOT EXISTS feedback_files(id TEXT PRIMARY KEY,ticket TEXT NOT NULL,pid TEXT NOT NULL,app TEXT NOT NULL,name TEXT NOT NULL,mime TEXT NOT NULL,bytes INTEGER NOT NULL,created INTEGER NOT NULL)');
        $db->query('CREATE INDEX IF NOT EXISTS feedback_files_by_ticket ON feedback_files(ticket)');
        Fault::check($have(),'schema_outdated',409);   // MySQL: import control-mysql.sql again
    }

    public static function limits(): array
    {
        return ['message_bytes'=>self::MESSAGE,'contact_chars'=>self::CONTACT,'extra_keys'=>self::EXTRA_KEYS,'extra_bytes'=>self::EXTRA_BYTES,'files'=>self::FILES,
            'file_bytes'=>self::FILE_BYTES,'mimes'=>self::MIMES,'per_installation_day'=>self::PER_INSTALLATION_DAY,'per_app_day'=>self::PER_APP_DAY,'duplicate_seconds'=>self::DUPLICATE_WINDOW];
    }

    private function installation(string $key): string
    {
        return hash_hmac('sha256','feedback/v1/'.$this->project['id'].'/'.$key,$this->secret);
    }

    /** @param list<array{name:string,tmp_name:string,size:int}> $uploads */
    public function handle(string $part,array $in,string $installationKey,?string $subject,array $uploads=[]): array
    {
        Fault::check(preg_match('/^[a-f0-9]{64}$/D',$installationKey)===1,'installation_required');
        self::install($this->db);
        $installation=$this->installation($installationKey);
        return match($part) {
            'send'=>$this->send($in,$installation,$subject,$uploads),
            'attach'=>$this->attach($in,$installation,$subject,$uploads),
            'mine'=>$this->mine($in,$installation,$subject),
            default=>throw new Fault('unknown_action',404),
        };
    }

    // ----- validation ---------------------------------------------------------------------------------------------

    /** Text kept exactly as sent (nothing is trimmed or stripped): it is refused instead. */
    public static function text(mixed $v,int $bytes,bool $multiline,bool $optional=false,string $code='invalid_feedback'): string
    {
        Fault::check(is_string($v) && mb_check_encoding($v,'UTF-8'),$code);
        Fault::check($optional || trim($v)!=='',$code);
        Fault::check(strlen($v)<=$bytes,$code==='invalid_feedback' ? 'message_too_long' : $code);
        Fault::check(!preg_match($multiline ? self::CONTROL : '/[\x00-\x1F\x7F]/',$v) && !preg_match('/[\x{80}-\x{9F}]/u',$v),$code);
        return $v;
    }

    /** @return array{kind:string,message:string,contact:string,app_version:string,platform:string,locale:string,extra:array<string,string>} */
    public static function clean(array $in): array
    {
        Fault::check(!array_diff(array_keys($in),['kind','message','contact','app_version','platform','locale','extra']),'invalid_input');
        $kind=$in['kind'] ?? 'other';
        Fault::check(is_string($kind) && in_array($kind,self::KINDS,true),'invalid_feedback');
        $message=self::text($in['message'] ?? null,self::MESSAGE,true);
        $contact=$in['contact'] ?? '';
        Fault::check(is_string($contact) && strlen($contact)<=self::CONTACT && ($contact==='' || (filter_var($contact,FILTER_VALIDATE_EMAIL)!==false && mb_check_encoding($contact,'UTF-8') && !preg_match('/[\x00-\x20\x7F]/',$contact))),'invalid_contact');
        $version=$in['app_version'] ?? '';
        Fault::check(is_string($version) && ($version==='' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,31}$/D',$version)===1),'invalid_version');
        $platform=$in['platform'] ?? '';
        Fault::check(is_string($platform) && ($platform==='' || in_array($platform,Platform::PLATFORMS,true)),'invalid_platform');
        $locale=$in['locale'] ?? '';
        Fault::check(is_string($locale) && ($locale==='' || preg_match('/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8}){0,2}$/D',$locale)===1) && strlen($locale)<=16,'invalid_locale');
        $extra=$in['extra'] ?? [];
        if (is_string($extra) && $extra!=='') {   // multipart form: a JSON text
            $extra=json_decode($extra,true,4);
            Fault::check(is_array($extra),'invalid_extra');
        }
        if ($extra==='' || $extra===null) $extra=[];
        if ($extra instanceof \stdClass) $extra=(array)$extra;
        Fault::check(is_array($extra) && ($extra===[] || !array_is_list($extra)) && count($extra)<=self::EXTRA_KEYS,'invalid_extra');
        $size=0;
        foreach ($extra as $k=>$value) {
            Fault::check(is_string($k) && preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,39}$/D',$k)===1 && is_string($value) && mb_check_encoding($value,'UTF-8')
                && !preg_match('/[\x00-\x1F\x7F]/',$value),'invalid_extra');
            $size+=strlen($k)+strlen($value);
        }
        Fault::check($size<=self::EXTRA_BYTES,'invalid_extra');
        return compact('kind','message','contact')+['app_version'=>$version,'platform'=>$platform,'locale'=>$locale,'extra'=>$extra];
    }

    /**
     * Checks the files of one request before anything is stored.
     * @param list<array{name:string,tmp_name:string,size:int}> $uploads
     * @return list<array{name:string,mime:string,body:string}>
     */
    public static function files(array $uploads,int $already=0): array
    {
        Fault::check(count($uploads)+$already<=self::FILES,'attachment_limit',409);
        $out=[];
        foreach ($uploads as $file) {
            Fault::check(is_file($file['tmp_name']),'upload_failed');
            $size=filesize($file['tmp_name']);
            Fault::check($size>0,'invalid_attachment');
            Fault::check($size<=self::FILE_BYTES,'too_large',413);
            $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            Fault::check(is_string($mime) && in_array($mime,self::MIMES,true),'unsupported_type',415);
            $name=$file['name'];
            Fault::check(is_string($name) && mb_check_encoding($name,'UTF-8') && trim($name)!=='' && mb_strlen($name)<=140 && !preg_match('/[\x00-\x1F\x7F\/\\\\]/',$name),'invalid_attachment');
            $body=file_get_contents($file['tmp_name']);
            Fault::check($body!==false && strlen($body)===$size,'upload_failed');
            if ($mime==='text/plain') Fault::check(mb_check_encoding($body,'UTF-8') && !str_contains($body,"\0"),'invalid_attachment');
            $out[]=['name'=>$name,'mime'=>$mime,'body'=>$body];
        }
        return $out;
    }

    // ----- send ---------------------------------------------------------------------------------------------------

    private function send(array $in,string $installation,?string $subject,array $uploads): array
    {
        $t=self::clean($in);
        $files=self::files($uploads);
        $pid=$this->project['id'];
        $slug=$this->app['slug'];
        $digest=hash('sha256',$t['message']);
        $find=fn()=>$this->db->one('SELECT id,status FROM feedback_tickets WHERE pid=? AND app=? AND installation=? AND digest=? AND created>=? ORDER BY created DESC',
            [$pid,$slug,$installation,$digest,time()-self::DUPLICATE_WINDOW]);
        if ($dup=$find()) return $this->receipt($dup['id'],true);
        $id=bin2hex(random_bytes(16));
        $stored=[];
        try {
            $store=$files ? ($this->data)() : null;
            foreach ($files as $f) {
                $stored[]=['id'=>Data::put($store,'fb:'.$id,$f['name'],'_feedback',$f['mime'],$f['body'],$this->project['quota'],$this->app)]+$f;
            }
            $dup=$this->db->atomic(function () use ($find,$id,$t,$installation,$subject,$digest,$pid,$slug,$stored) {
                if ($again=$find()) return $again;
                $now=time();
                Fault::check($this->db->one('SELECT count(*) n FROM feedback_tickets WHERE pid=? AND app=? AND installation=? AND created>?',[$pid,$slug,$installation,$now-86400])['n']<self::PER_INSTALLATION_DAY,
                    'feedback_limit',429);
                Fault::check($this->db->one('SELECT count(*) n FROM feedback_tickets WHERE pid=? AND app=? AND created>?',[$pid,$slug,$now-86400])['n']<self::PER_APP_DAY,'feedback_limit',429);
                $this->db->query('INSERT INTO feedback_tickets(id,pid,app,created,updated,kind,status,message,contact,app_version,platform,locale,extra,installation,subject,digest,labels,note,unread,replies,files)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$id,$pid,$slug,$now,$now,$t['kind'],'new',$t['message'],$t['contact'],$t['app_version'],$t['platform'],$t['locale'],json_encode((object)$t['extra'],JSON_UNESCAPED_UNICODE),
                     $installation,$subject,$digest,'[]','',1,0,count($stored)]);
                foreach ($stored as $f) {
                    $this->db->query('INSERT INTO feedback_files(id,ticket,pid,app,name,mime,bytes,created) VALUES(?,?,?,?,?,?,?,?)',[$f['id'],$id,$pid,$slug,$f['name'],$f['mime'],strlen($f['body']),$now]);
                }
                return null;
            });
            if ($dup) {
                $this->forget($stored);   // another request stored the same message first: this one's files are not kept
                return $this->receipt($dup['id'],true);
            }
        } catch (\Throwable $e) {
            $this->forget($stored);
            throw $e;
        }
        return $this->receipt($id,false);
    }

    private function forget(array $stored): void
    {
        if (!$stored) return;
        try {
            $store=($this->data)();
            foreach ($stored as $f) $store->query('DELETE FROM files WHERE id=?',[$f['id']]);
        } catch (\Throwable) {
            // an orphan blob is removed by reconcile()
        }
    }

    private function receipt(string $id,bool $duplicate): array
    {
        $t=$this->db->one('SELECT id,kind,status,created,files FROM feedback_tickets WHERE id=?',[$id]);
        return ['id'=>$t['id'],'kind'=>$t['kind'],'status'=>self::visible($t['status']),'created'=>(int)$t['created'],'attachments'=>(int)$t['files'],'duplicate'=>$duplicate];
    }

    /** The sender never learns that a ticket was marked as spam. */
    public static function visible(string $status): string
    {
        return $status==='spam' ? 'new' : $status;
    }

    private function owned(string $id,string $installation,?string $subject): array
    {
        Fault::check(preg_match('/^[a-f0-9]{32}$/D',$id)===1,'feedback_not_found',404);
        $row=$this->db->one('SELECT id,installation,subject,files FROM feedback_tickets WHERE id=? AND pid=? AND app=?',[$id,$this->project['id'],$this->app['slug']]);
        Fault::check($row && (hash_equals($row['installation'],$installation) || ($subject!==null && $row['subject']!==null && hash_equals($row['subject'],$subject))),'feedback_not_found',404);
        return $row;
    }

    private function attach(array $in,string $installation,?string $subject,array $uploads): array
    {
        Fault::check(!array_diff(array_keys($in),['ticket']) && is_string($in['ticket'] ?? null),'invalid_input');
        Fault::check(count($uploads)>=1,'invalid_attachment');
        $row=$this->owned($in['ticket'],$installation,$subject);
        $files=self::files($uploads,(int)$row['files']);
        $stored=[];
        try {
            $store=($this->data)();
            foreach ($files as $f) $stored[]=['id'=>Data::put($store,'fb:'.$row['id'],$f['name'],'_feedback',$f['mime'],$f['body'],$this->project['quota'],$this->app)]+$f;
            $this->db->atomic(function () use ($row,$stored) {
                $now=time();
                $n=(int)$this->db->one('SELECT count(*) n FROM feedback_files WHERE ticket=?',[$row['id']])['n'];
                Fault::check($n+count($stored)<=self::FILES,'attachment_limit',409);
                foreach ($stored as $f) {
                    $this->db->query('INSERT INTO feedback_files(id,ticket,pid,app,name,mime,bytes,created) VALUES(?,?,?,?,?,?,?,?)',[$f['id'],$row['id'],$this->project['id'],$this->app['slug'],$f['name'],$f['mime'],strlen($f['body']),$now]);
                }
                $this->db->query('UPDATE feedback_tickets SET files=?,updated=?,unread=1 WHERE id=?',[$n+count($stored),$now,$row['id']]);
            });
        } catch (\Throwable $e) {
            $this->forget($stored);
            throw $e;
        }
        return ['id'=>$row['id'],'attachments'=>(int)$row['files']+count($stored)];
    }

    // ----- mine ---------------------------------------------------------------------------------------------------

    private function mine(array $in,string $installation,?string $subject): array
    {
        $in=array_diff_key($in,['op'=>1]);
        Fault::check(!array_diff(array_keys($in),['limit','before']),'invalid_input');
        $limit=isset($in['limit']) ? filter_var($in['limit'],FILTER_VALIDATE_INT) : self::MINE;
        Fault::check(is_int($limit) && $limit>=1 && $limit<=self::MINE,'invalid_limit');
        $before=isset($in['before']) ? filter_var($in['before'],FILTER_VALIDATE_INT) : PHP_INT_MAX;
        Fault::check(is_int($before) && $before>0,'invalid_limit');
        $w='pid=? AND app=? AND created<? AND (installation=?'.($subject!==null ? ' OR subject=?' : '').')';
        $v=[$this->project['id'],$this->app['slug'],min($before,PHP_INT_MAX),$installation];
        if ($subject!==null) $v[]=$subject;
        $rows=$this->db->rows("SELECT id,kind,status,created,updated,message FROM feedback_tickets WHERE $w ORDER BY created DESC,id DESC LIMIT ".($limit+1),$v);
        $more=count($rows)>$limit;
        $rows=array_slice($rows,0,$limit);
        $out=[];
        foreach ($rows as $t) {
            $out[]=['id'=>$t['id'],'kind'=>$t['kind'],'status'=>self::visible($t['status']),'created'=>(int)$t['created'],'updated'=>(int)$t['updated'],'message'=>$t['message'],
                'replies'=>array_map(static fn($r)=>['n'=>(int)$r['n'],'created'=>(int)$r['created'],'body'=>$r['body']],
                    $this->db->rows('SELECT n,created,body FROM feedback_replies WHERE ticket=? ORDER BY n',[$t['id']])),
                'attachments'=>array_map(static fn($f)=>['id'=>$f['id'],'name'=>$f['name'],'mime'=>$f['mime'],'bytes'=>(int)$f['bytes']],
                    $this->db->rows('SELECT id,name,mime,bytes FROM feedback_files WHERE ticket=? ORDER BY created,id',[$t['id']]))];
        }
        return ['tickets'=>$out,'next'=>$more && $out ? (int)end($out)['created'] : null];
    }

    // ----- cleanup ------------------------------------------------------------------------------------------------

    /**
     * After an environment restore the data store may hold attachments the console no longer knows about and may miss
     * attachments it still lists. Makes both sides agree again (blobs without a row are erased, rows without a blob are dropped).
     * @param list<string> $apps slugs whose data lives in $store
     */
    public static function reconcile(Db $db,Store $store,string $pid,array $apps): void
    {
        if (!$apps || !$db->has('table','feedback_files')) return;
        $marks=implode(',',array_fill(0,count($apps),'?'));
        $known=array_column($db->rows("SELECT id FROM feedback_files WHERE pid=? AND app IN ($marks)",[$pid,...$apps]),'id');
        $present=array_column($store->rows("SELECT id FROM files WHERE subject LIKE 'fb:%'"),'id');
        foreach (array_diff($present,$known) as $id) $store->query('DELETE FROM files WHERE id=?',[$id]);
        foreach (array_diff($known,$present) as $id) {
            $ticket=$db->one('SELECT ticket FROM feedback_files WHERE id=?',[$id])['ticket'];
            $db->query('DELETE FROM feedback_files WHERE id=?',[$id]);
            $db->query('UPDATE feedback_tickets SET files=(SELECT count(*) FROM feedback_files WHERE ticket=?) WHERE id=?',[$ticket,$ticket]);
        }
    }

    /** Account deletion: the ticket stays for the owner but no longer points at the deleted account. */
    public static function unlink(Db $db,string $pid,string $subject): void
    {
        if ($db->has('table','feedback_tickets')) $db->query('UPDATE feedback_tickets SET subject=NULL WHERE pid=? AND subject=?',[$pid,$subject]);
    }
}
