<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Server-to-server license administration for the owner's own back office. Every operation reuses Licensing (same
 * validation, same limits as the console) and every mutation is audited with the calling key as the actor. Mutations
 * need an Idempotency-Key; a retry with the same key and body returns the stored answer.
 * Secrets are never returned: the only exception is the one-time invitation code from issue and invite.
 */
final class LicenseAdmin
{
    public const READS=['list','get','events','users-search','trials'];
    public const WRITES=['issue','invite','extend','revoke','release','cancel','trial-reset'];
    /** Operations answered with 201. */
    public const CREATED=['issue'];

    public function __construct(private Db $db,private array $project,private string $secret,private string $app,private Store $users) {}

    public static function known(string $op): bool
    {
        return in_array($op,[...self::READS,...self::WRITES],true);
    }

    public static function mutation(string $op): bool
    {
        return in_array($op,self::WRITES,true);
    }

    /** @return array{0:array,1:bool} result and whether it was an idempotent replay */
    public function handle(string $op,array $in,string $actor,string $idempotencyKey): array
    {
        Fault::check(self::known($op),'unknown_action',404);
        if (!self::mutation($op)) return [$this->read($op,$in),false];
        Fault::check($idempotencyKey!=='','idempotency_required',400);
        $scope=$this->project['id'].'/'.$this->app.'/admin:'.$actor;
        return Idempotency::run($this->db,$scope,$idempotencyKey,'licenses/admin/'.$op,$in,fn()=>$this->write($op,$in,$actor));
    }

    private function licensing(): Licensing
    {
        return new Licensing($this->db,$this->project,$this->secret);
    }

    private function limit(array $in,int $max,int $default): int
    {
        $n=$in['limit'] ?? $default;
        Fault::check(is_int($n) && $n>=1 && $n<=$max,'invalid_limit');
        return $n;
    }

    private function offset(array $in): int
    {
        $n=$in['offset'] ?? 0;
        Fault::check(is_int($n) && $n>=0 && $n<=100000,'invalid_limit');
        return $n;
    }

    private function find(array $in): array
    {
        $id=Fault::text($in['id'] ?? '',32);
        $found=$this->licensing()->page([],1,$id)['licenses'][0] ?? null;
        Fault::check($found,'unknown_license',404);
        return $found;
    }

    private function read(string $op,array $in): array
    {
        $licensing=$this->licensing();
        switch ($op) {
            case 'list':
                $limit=$this->limit($in,100,25);
                $offset=$this->offset($in);
                $page=$licensing->page($in,$limit);
                return ['licenses'=>$page['licenses'],'more'=>$page['more'],'limit'=>$limit,'offset'=>$offset,
                    'next_offset'=>$page['more']?$offset+$limit:null];
            case 'get':
                $license=$this->find($in);
                return ['license'=>$license,'events'=>$licensing->timeline($license['id'],0,25)['events']];
            case 'events':
                $license=$this->find($in);
                $before=$in['before'] ?? 0;
                Fault::check(is_int($before) && $before>=0,'invalid_limit');
                $page=$licensing->timeline($license['id'],$before,$this->limit($in,100,50));
                return $page+['next_before'=>$page['more'] ? end($page['events'])['id'] : null];
            case 'users-search':
                Fault::check(in_array('auth',$this->project['services'],true),'auth_required',403);
                $term=Fault::text($in['search'] ?? '',80);
                Fault::check(mb_strlen($term)>=2);
                $like='%'.addcslashes($term,'%_\\').'%';
                $rows=$this->users->rows("SELECT id,email,name,active,verified,created FROM users WHERE email LIKE ? ESCAPE '\\' OR name LIKE ? ESCAPE '\\' OR id=?
                    ORDER BY created DESC,id LIMIT ".$this->limit($in,25,10),[$like,$like,$term]);
                return ['users'=>$rows];
            default:   // trials
                $limit=$this->limit($in,100,25);
                $offset=$this->offset($in);
                $page=$licensing->trials()->page($this->app,(string)($in['status'] ?? ''),$offset,$limit);
                return $page+['limit'=>$limit,'offset'=>$offset,'next_offset'=>$page['more']?$offset+$limit:null];
        }
    }

    private function write(string $op,array $in,string $actor): array
    {
        $licensing=$this->licensing();
        $result=$this->db->atomic(function () use ($op,$in,$actor,$licensing) {
            if ($op==='trial-reset') $result=$licensing->trials()->reset($in);
            else {
                if ($op!=='issue') $this->find($in);
                $result=$licensing->manage(['op'=>$op]+$in,$this->users);
            }
            // The actor is the key id, never the key. Kept short for the audit column.
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$this->project['id'],'license-api:'.$op.':'.$actor,time()]);
            return $result;
        });
        if ($op==='trial-reset') return $result;
        $license=$this->find(['id'=>$result['id']]);
        return ['license'=>$license]+(isset($result['secret']) ? ['code'=>$result['secret'],'code_until'=>$result['until']] : []);
    }
}
