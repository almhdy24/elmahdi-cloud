<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Owner side of the feedback inbox (console session). No action here writes message text to the audit log: audit rows carry only the action name.
 * `feedback-get` marks a ticket as read. Attachment links are signed for 5 minutes and point at the `feedback-files` route.
 */
final class FeedbackAdmin
{
    public const ACTIONS=['feedback-list','feedback-get','feedback-update','feedback-reply','feedback-delete','feedback-export'];
    public const REPLY=2000;          // UTF-8 bytes
    public const NOTE=2000;
    public const LABELS=10;
    public const PAGE=50;
    public const LINK_SECONDS=300;

    /** @param \Closure(array):Store $data opens the data store of an app */
    public function __construct(private Db $db,private array $project,private Platform $platform,private string $secret,private \Closure $data,
        private ?TransactionalMail $mail=null) {}

    public static function sign(string $secret,string $pid,string $slug,string $file,int $expires): string
    {
        return hash_hmac('sha256','feedback-file/'.$pid.'/'.$slug.'/'.$file.'/'.$expires,$secret);
    }

    public function handle(string $action,array $in): array
    {
        Feedback::install($this->db);
        return match($action) {
            'feedback-list'=>$this->listing($in),
            'feedback-get'=>$this->get($in),
            'feedback-update'=>$this->update($in),
            'feedback-reply'=>$this->reply($in),
            'feedback-delete'=>$this->delete($in),
            'feedback-export'=>$this->export($in),
        };
    }

    private function audit(string $action): void
    {
        $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$this->project['id'],$action,time()]);
    }

    private function id(array $in): string
    {
        Fault::check(is_string($in['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D',$in['id'])===1,'feedback_not_found',404);
        return $in['id'];
    }

    private function ticket(string $id): array
    {
        $t=$this->db->one('SELECT * FROM feedback_tickets WHERE id=? AND pid=?',[$id,$this->project['id']]);
        Fault::check($t,'feedback_not_found',404);
        return $t;
    }

    // ----- list ---------------------------------------------------------------------------------------------------

    /** @return array{0:string,1:array} */
    private function filter(array $in): array
    {
        $w='pid=?';
        $v=[$this->project['id']];
        if (isset($in['app']) && $in['app']!=='') {
            $w.=' AND app=?';
            $v[]=Fault::slug($in['app']);
        }
        if (isset($in['status']) && $in['status']!=='') {
            Fault::check(is_string($in['status']) && in_array($in['status'],Feedback::STATUSES,true),'invalid_input');
            $w.=' AND status=?';
            $v[]=$in['status'];
        } else {
            $w.=" AND status<>'spam'";
        }
        if (isset($in['kind']) && $in['kind']!=='') {
            Fault::check(is_string($in['kind']) && in_array($in['kind'],Feedback::KINDS,true),'invalid_input');
            $w.=' AND kind=?';
            $v[]=$in['kind'];
        }
        if (isset($in['unread']) && $in['unread']!==false) {
            Fault::check($in['unread']===true,'invalid_input');
            $w.=' AND unread=1';
        }
        if (isset($in['search']) && $in['search']!=='') {
            Fault::check(is_string($in['search']) && mb_check_encoding($in['search'],'UTF-8'),'invalid_input');
            $term=mb_strtolower(trim(mb_substr($in['search'],0,80)));
            if ($term!=='') {
                $like='%'.str_replace(['|','%','_'],['||','|%','|_'],$term).'%';
                $w.=" AND (LOWER(message) LIKE ? ESCAPE '|' OR LOWER(contact) LIKE ? ESCAPE '|' OR LOWER(labels) LIKE ? ESCAPE '|' OR LOWER(note) LIKE ? ESCAPE '|' OR id=?)";
                array_push($v,$like,$like,$like,$like,$term);
            }
        }
        return [$w,$v];
    }

    private function page(array $in): array
    {
        $limit=$in['limit'] ?? 25;
        $offset=$in['offset'] ?? 0;
        Fault::check(is_int($limit) && $limit>=1 && $limit<=self::PAGE && is_int($offset) && $offset>=0 && $offset<=100000,'invalid_limit');
        return [$limit,$offset];
    }

    private function row(array $t,bool $full): array
    {
        $out=['id'=>$t['id'],'app'=>$t['app'],'kind'=>$t['kind'],'status'=>$t['status'],'created'=>(int)$t['created'],'updated'=>(int)$t['updated'],
            'preview'=>mb_substr($t['message'],0,160),'contact'=>$t['contact'],'app_version'=>$t['app_version'],'platform'=>$t['platform'],
            'unread'=>(bool)$t['unread'],'replies'=>(int)$t['replies'],'attachments'=>(int)$t['files'],'labels'=>json_decode($t['labels'],true) ?: [],'account'=>$t['subject']!==null];
        if ($full) {
            $out+=['message'=>$t['message'],'locale'=>$t['locale'],'extra'=>(object)(json_decode($t['extra'],true) ?: []),'note'=>$t['note'],'installation'=>substr($t['installation'],0,12)];
            unset($out['preview']);
        }
        return $out;
    }

    private function listing(array $in): array
    {
        [$limit,$offset]=$this->page($in);
        [$w,$v]=$this->filter($in);
        $rows=$this->db->rows("SELECT * FROM feedback_tickets WHERE $w ORDER BY created DESC,id DESC LIMIT ".($limit+1)." OFFSET $offset",$v);
        return ['tickets'=>array_map(fn($t)=>$this->row($t,false),array_slice($rows,0,$limit)),'more'=>count($rows)>$limit,'counts'=>$this->counts($in['app'] ?? ''),
            'limits'=>Feedback::limits()+['reply_bytes'=>self::REPLY,'note_bytes'=>self::NOTE,'labels'=>self::LABELS]];
    }

    private function counts(mixed $app): array
    {
        $w='pid=?';
        $v=[$this->project['id']];
        if (is_string($app) && $app!=='') {
            $w.=' AND app=?';
            $v[]=Fault::slug($app);
        }
        $out=['new'=>0,'open'=>0,'resolved'=>0,'spam'=>0,'unread'=>0];
        foreach ($this->db->rows("SELECT status,count(*) n,sum(unread) u FROM feedback_tickets WHERE $w GROUP BY status",$v) as $r) {
            $out[$r['status']]=(int)$r['n'];
            if ($r['status']!=='spam') $out['unread']+=(int)$r['u'];
        }
        return $out;
    }

    // ----- get ----------------------------------------------------------------------------------------------------

    private function detail(array $t): array
    {
        $now=time();
        $files=[];
        foreach ($this->db->rows('SELECT id,name,mime,bytes,created FROM feedback_files WHERE ticket=? ORDER BY created,id',[$t['id']]) as $f) {
            $expires=$now+self::LINK_SECONDS;
            $files[]=['id'=>$f['id'],'name'=>$f['name'],'mime'=>$f['mime'],'bytes'=>(int)$f['bytes'],'image'=>str_starts_with($f['mime'],'image/'),
                'path'=>'feedback-files/'.$f['id'].'/'.$t['app'],'query'=>'?expires='.$expires.'&sig='.self::sign($this->secret,$this->project['id'],$t['app'],$f['id'],$expires),'expires'=>$expires];
        }
        return $this->row($t,true)+['reply_list'=>array_map(static fn($r)=>['n'=>(int)$r['n'],'created'=>(int)$r['created'],'body'=>$r['body'],'mailed'=>(bool)$r['mailed']],
            $this->db->rows('SELECT n,created,body,mailed FROM feedback_replies WHERE ticket=? ORDER BY n',[$t['id']])),'files'=>$files];
    }

    private function get(array $in): array
    {
        $t=$this->ticket($this->id($in));
        if ($t['unread']) {
            $this->db->query('UPDATE feedback_tickets SET unread=0 WHERE id=?',[$t['id']]);
            $t['unread']=0;
        }
        return ['ticket'=>$this->detail($t)];
    }

    // ----- update, reply, delete ----------------------------------------------------------------------------------

    private function update(array $in): array
    {
        Fault::check(!array_diff(array_keys($in),['project','env','id','status','labels','note','unread','version']),'invalid_input');
        $t=$this->ticket($this->id($in));
        $set=[];
        $v=[];
        if (array_key_exists('status',$in)) {
            Fault::check(is_string($in['status']) && in_array($in['status'],Feedback::STATUSES,true),'invalid_input');
            $set[]='status=?';
            $v[]=$in['status'];
        }
        if (array_key_exists('labels',$in)) {
            $labels=$in['labels'];
            Fault::check(is_array($labels) && array_is_list($labels) && count($labels)<=self::LABELS,'invalid_labels');
            foreach ($labels as $l) Fault::check(is_string($l) && preg_match('/^[a-z0-9][a-z0-9_-]{0,23}$/D',$l)===1,'invalid_labels');
            Fault::check(count(array_unique($labels))===count($labels),'invalid_labels');
            $set[]='labels=?';
            $v[]=json_encode(array_values($labels));
        }
        if (array_key_exists('note',$in)) {
            $set[]='note=?';
            $v[]=Feedback::text($in['note'],self::NOTE,true,true,'invalid_note');
        }
        if (array_key_exists('unread',$in)) {
            Fault::check(is_bool($in['unread']),'invalid_input');
            $set[]='unread=?';
            $v[]=(int)$in['unread'];
        }
        Fault::check($set,'invalid_input');
        $this->db->atomic(function () use ($set,$v,$t) {
            $this->db->query('UPDATE feedback_tickets SET '.implode(',',$set).',updated=? WHERE id=?',[...$v,time(),$t['id']]);
            $this->audit('feedback-update');
        });
        return ['ticket'=>$this->detail($this->ticket($t['id']))];
    }

    private function reply(array $in): array
    {
        Fault::check(!array_diff(array_keys($in),['project','env','id','body','notify','version']),'invalid_input');
        $t=$this->ticket($this->id($in));
        $body=Feedback::text($in['body'] ?? null,self::REPLY,true,false,'invalid_reply');
        $notify=$in['notify'] ?? true;
        Fault::check(is_bool($notify),'invalid_input');
        $n=0;
        $this->db->atomic(function () use ($t,$body,&$n) {
            $row=$this->db->one('SELECT replies,status FROM feedback_tickets WHERE id=?',[$t['id']]);
            $n=(int)$row['replies']+1;
            $now=time();
            $this->db->query('INSERT INTO feedback_replies(ticket,n,pid,created,body,mailed) VALUES(?,?,?,?,?,0)',[$t['id'],$n,$this->project['id'],$now,$body]);
            $this->db->query('UPDATE feedback_tickets SET replies=?,updated=?,status=? WHERE id=?',[$n,$now,$row['status']==='new' ? 'open' : $row['status'],$t['id']]);
            $this->audit('feedback-reply');
        });
        // Mail goes out only when the sender left an address and this app has mail on. A failure never undoes the reply.
        $mail='skipped';
        if ($notify && $t['contact']!=='') {
            try {
                $app=$this->platform->app($this->project['id'],$t['app'],false);
                $settings=$this->db->one('SELECT provider FROM email_settings WHERE pid=? AND app=?',[$this->project['id'],$t['app']]);
                if ($this->mail && $app['enabled'] && in_array('mail.send',$app['scopes'],true) && (!$settings || $settings['provider']!=='off')) {
                    $this->mail->send($app,['to'=>$t['contact'],'request_id'=>'fb-'.$t['id'].'-'.$n,'subject'=>'Reply to your feedback','text'=>$body]);
                    $this->db->query('UPDATE feedback_replies SET mailed=1 WHERE ticket=? AND n=?',[$t['id'],$n]);
                    $mail='sent';
                }
            } catch (Fault $e) {
                $mail=$e->getMessage();
            } catch (\Throwable) {
                $mail='mail_failed';
            }
        }
        return ['ticket'=>$this->detail($this->ticket($t['id'])),'mail'=>$mail];
    }

    private function delete(array $in): array
    {
        $id=$this->id($in);
        $t=$this->db->one('SELECT id,app FROM feedback_tickets WHERE id=? AND pid=?',[$id,$this->project['id']]);
        if (!$t) return ['deleted'=>false];
        $ids=array_column($this->db->rows('SELECT id FROM feedback_files WHERE ticket=?',[$id]),'id');
        if ($ids) {
            // Files first: if the console rows fail afterwards, repeating the delete finishes the job.
            $store=($this->data)($this->platform->app($this->project['id'],$t['app'],false));
            $store->atomic(function () use ($store,$id) {
                $store->query('DELETE FROM files WHERE subject=?',['fb:'.$id]);
            });
        }
        $this->db->atomic(function () use ($id) {
            $this->db->query('DELETE FROM feedback_files WHERE ticket=?',[$id]);
            $this->db->query('DELETE FROM feedback_replies WHERE ticket=?',[$id]);
            $this->db->query('DELETE FROM feedback_tickets WHERE id=?',[$id]);
            $this->audit('feedback-delete');
        });
        return ['deleted'=>true,'files'=>count($ids)];
    }

    private function export(array $in): array
    {
        [$limit,$offset]=$this->page($in);
        [$w,$v]=$this->filter($in);
        $rows=$this->db->rows("SELECT * FROM feedback_tickets WHERE $w ORDER BY created ASC,id ASC LIMIT ".($limit+1)." OFFSET $offset",$v);
        $out=[];
        foreach (array_slice($rows,0,$limit) as $t) {
            $row=$this->row($t,true);
            $row['replies']=array_map(static fn($r)=>['n'=>(int)$r['n'],'created'=>(int)$r['created'],'body'=>$r['body']],$this->db->rows('SELECT n,created,body FROM feedback_replies WHERE ticket=? ORDER BY n',[$t['id']]));
            $row['files']=array_map(static fn($f)=>['id'=>$f['id'],'name'=>$f['name'],'mime'=>$f['mime'],'bytes'=>(int)$f['bytes']],$this->db->rows('SELECT id,name,mime,bytes FROM feedback_files WHERE ticket=?',[$t['id']]));
            unset($row['attachments']);
            $out[]=$row;
        }
        return ['export'=>['format'=>'elmahdi-feedback','version'=>1,'exported'=>time(),'tickets'=>$out],'more'=>count($rows)>$limit];
    }
}
