<?php

declare(strict_types=1);
namespace App\Cloud;

final class StoragePolicy
{
    // Apps registered before storage policies retain the backends their scopes permitted.
    private static function fromScopes(array $scopes): array
    {
        $allowed=[];
        if (array_intersect($scopes,['files.read','files.write'])) $allowed[]='local';
        if (array_intersect($scopes,['objects.read','objects.write'])) $allowed[]='r2';
        return $allowed;
    }

    public static function decode(array $row): array
    {
        $row['scopes']=json_decode($row['scopes'],true);
        if (!isset($row['allowed_backends'])) {
            $row['allowed_backends']=self::fromScopes($row['scopes']);
            $row['default_storage']=$row['allowed_backends'][0]??null;
            $row['local_mb']=20;
        } else {
            $row['allowed_backends']=json_decode($row['allowed_backends'],true);
        }
        return $row;
    }

    public static function save(Db $db,string $pid,string $slug,array $in): void
    {
        $old=$db->one('SELECT * FROM app_storage WHERE pid=? AND app=?',[$pid,$slug]);
        if ($old && !array_key_exists('allowed_backends',$in) && !array_key_exists('default_storage',$in) && !array_key_exists('local_mb',$in)) return;
        $allowed=$in['allowed_backends']??($old?json_decode($old['allowed_backends'],true):self::fromScopes($in['scopes']));
        Fault::check(is_array($allowed) && array_is_list($allowed) && count($allowed)<=2,'invalid_backends');
        foreach ($allowed as $backend) Fault::check(in_array($backend,['local','r2'],true),'invalid_backends');
        Fault::check(count(array_unique($allowed))===count($allowed),'invalid_backends');
        $default=array_key_exists('default_storage',$in)?$in['default_storage']:($old['default_storage']??$allowed[0]??null);
        Fault::check($allowed?in_array($default,$allowed,true):$default===null,'invalid_storage_default');
        $budget=new StorageBudget($db);
        $current=$budget->currentLimit($pid,$slug);
        $max=$budget->appMax($pid,$slug);
        if ($max===StorageBudget::LEGACY_MAX && !$budget->settings()['enabled']) {
            // Budget off: exactly the old rule (0 to 20 MiB, answer invalid_limit outside it).
            $quota=Platform::number($in+['local_mb'=>$current??20],'local_mb',0,StorageBudget::LEGACY_MAX);
        } else {
            // Budget on: never above the computed maximum, but the value an app already has can always be kept or lowered.
            $quota=$in['local_mb'] ?? $current ?? min(20,$max);
            Fault::check(is_int($quota) && $quota>=0,'invalid_limit');
            Fault::check($quota<=$max || ($current!==null && $quota<=$current),'budget_max',409);
        }
        $stored=StorageBudget::storeLimit($db,$pid,$slug,$quota);
        $db->query('INSERT INTO app_storage VALUES(?,?,?,?,?) ON CONFLICT(pid,app) DO UPDATE SET
            allowed_backends=excluded.allowed_backends,default_storage=excluded.default_storage,local_mb=excluded.local_mb',
            [$pid,$slug,json_encode($allowed),$default,$stored]);
    }

    public static function resolve(array $app,array $input): string
    {
        $backend=array_key_exists('backend',$input)?$input['backend']:$app['default_storage'];
        Fault::check($backend!==null,'storage_disabled',403);
        Fault::check(in_array($backend,['local','r2'],true),'invalid_backend');
        Fault::check(in_array($backend,$app['allowed_backends'],true),'backend_denied',403);
        return $backend;
    }

    // Attribution is separate from ownership. Existing shared files only count against the pool.
    public static function localUsage(Store $store,?array $app): array
    {
        if (!$app || !$app['share_data']) {
            return $store->one('SELECT coalesce(sum(bytes),0) bytes,count(*) files FROM files');
        }
        if (!$store->one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='file_sources'")) {
            return ['bytes'=>0,'files'=>0];
        }
        return $store->one('SELECT coalesce(sum(bytes),0) bytes,count(*) files FROM file_sources s
            JOIN files f ON f.id=s.file WHERE s.app=?',[$app['slug']]);
    }

    public static function attribute(Store $store,string $id,string $app): void
    {
        $store->query('CREATE TABLE IF NOT EXISTS file_sources(file TEXT PRIMARY KEY REFERENCES files(id) ON DELETE CASCADE,app TEXT NOT NULL)');
        $store->query('CREATE INDEX IF NOT EXISTS file_sources_app ON file_sources(app,file)');
        $store->query('INSERT INTO file_sources VALUES(?,?)',[$id,$app]);
    }
}
