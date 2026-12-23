<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Safe retries for mutations. The same key and payload returns the stored result, the same key with another payload
 * is refused. Keys expire after 24 hours and are pruned on use. Results live in the control database, outside any
 * restorable app snapshot, so a restore never replays an old answer.
 */
final class Idempotency
{
    public const TTL=86400;
    private const MAX_RESPONSE=65536;

    private static function canonical(mixed $v): mixed
    {
        if (!is_array($v)) return $v;
        ksort($v);
        return array_map([self::class,'canonical'],$v);
    }

    /** @return array{0:array,1:bool} the result and whether it was replayed */
    public static function run(Db $db,string $scope,string $key,string $route,array $in,callable $work): array
    {
        Fault::check(preg_match('/^[A-Za-z0-9_-]{8,64}$/D',$key)===1,'invalid_idempotency_key');
        // Forward-only and idempotent: older databases gain the table on first use.
        $db->query('CREATE TABLE IF NOT EXISTS idempotency(scope TEXT NOT NULL,key TEXT NOT NULL,hash TEXT NOT NULL,state TEXT NOT NULL,response TEXT,created INTEGER NOT NULL,PRIMARY KEY(scope,key))');
        $hash=hash('sha256',$route."\0".json_encode(self::canonical($in),JSON_THROW_ON_ERROR|JSON_PARTIAL_OUTPUT_ON_ERROR));
        $now=time();
        $replay=$db->atomic(function () use ($db,$scope,$key,$hash,$now) {
            $db->query('DELETE FROM idempotency WHERE created<?',[$now-self::TTL]);
            $row=$db->one('SELECT hash,state,response,created FROM idempotency WHERE scope=? AND key=?',[$scope,$key]);
            if ($row) {
                if (!hash_equals($row['hash'],$hash)) throw new Fault('idempotency_mismatch',409);
                if ($row['state']==='done') return json_decode($row['response'],true);
                // Another request with this key is still running. Give it time before taking over.
                if ($row['created']>$now-30) throw new Fault('in_progress',409);
            }
            $db->query("INSERT OR REPLACE INTO idempotency VALUES(?,?,?,'pending',NULL,?)",[$scope,$key,$hash,$now]);
            return null;
        });
        if (is_array($replay)) return [$replay,true];
        try {
            $result=$work();
        } catch (\Throwable $e) {
            // A failed attempt stores nothing, so the retry runs again.
            $db->query('DELETE FROM idempotency WHERE scope=? AND key=?',[$scope,$key]);
            throw $e;
        }
        $json=is_array($result)?json_encode($result,JSON_PARTIAL_OUTPUT_ON_ERROR):false;
        if ($json!==false && strlen($json)<=self::MAX_RESPONSE) {
            $db->query("UPDATE idempotency SET state='done',response=? WHERE scope=? AND key=?",[$json,$scope,$key]);
        } else {
            $db->query('DELETE FROM idempotency WHERE scope=? AND key=?',[$scope,$key]);
        }
        return [$result,false];
    }

    /**
     * Before audit finding F-15 was fixed, the stored hash of an owner request that carried the owner password (push-purge, now also push-send) was
     * sha256 of the body including that password. Deleting every owner-scope record removes them; the only effect is that a retry of an owner
     * action from the last 24 hours is no longer recognised as a replay. App-side records (scope starting with a project id) are left alone.
     * @return int rows removed
     */
    public static function purgeOwner(Db $db): int
    {
        if (!$db->has('table','idempotency')) return 0;
        return $db->query("DELETE FROM idempotency WHERE scope LIKE 'owner/%'")->rowCount();
    }
}
