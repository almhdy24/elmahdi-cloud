<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Archive, restore and erase an app (docs/AUDIT/APP_LIFECYCLE.md).
 *
 *   active --app-archive--> archived --app-delete--> pending_delete --app-purge (after the retention)--> gone
 *      ^                        |                          |
 *      +------- app-restore ----+--------------------------+
 *
 * Archiving switches the app off and revokes its keys (remembering which, so a restore brings back exactly those).
 * Every call needs the owner password (Owner::dispatch) and the project version. Erasing needs the App ID typed again.
 */
final class AppLifecycle
{
    public const ACTIONS = ['app-archive','app-restore','app-delete','app-purge'];
    /** Seconds an app waits in pending_delete before it can be erased. */
    public const RETENTION = 604800;

    /** Tables holding rows of one app, as [table, app column]. Children first. */
    private const APP_TABLES = [
        ['ai_routes','app'],['usage_daily','app'],['notices','app'],['app_storage','app'],['app_local_limit','app'],['email_settings','app'],['email_log','app'],
        ['crash_days','app'],['crashes','app'],['trial_claims','app'],['trials','app'],['trial_settings','app'],
        ['push_topics','app'],['push_devices','app'],['push_messages','app'],['app_backup_settings','app'],
        ['ev_props','app'],['ev_versions','app'],['ev_installs','app'],['ev_active','app'],['ev_uniques','app'],['ev_firsts','app'],
    ];

    public function __construct(private Db $db, private string $root) {}

    public static function install(Db $db): void
    {
        if ($db->has('table','app_lifecycle')) return;
        $db->query('CREATE TABLE IF NOT EXISTS app_lifecycle(pid TEXT NOT NULL,slug TEXT NOT NULL,state TEXT NOT NULL,changed INTEGER NOT NULL,purge_after INTEGER,revoked_keys TEXT NOT NULL,was_enabled INTEGER NOT NULL,PRIMARY KEY(pid,slug))');
        $created=$db->has('table','app_lifecycle');
        Fault::check($created,'schema_outdated',409);   // MySQL: import control-mysql.sql again
    }

    /** `archived`, `pending_delete`, or null. Safe on a database that has never had an archived app. */
    public static function state(Db $db,string $pid,string $slug): ?string
    {
        if (!$db->has('table','app_lifecycle')) return null;
        return $db->one('SELECT state FROM app_lifecycle WHERE pid=? AND slug=?',[$pid,$slug])['state'] ?? null;
    }

    /** Refuses a change to an app that is archived or waiting to be erased. */
    public static function requireLive(Db $db,string $pid,string $slug): void
    {
        Fault::check(self::state($db,$pid,$slug)===null,'app_archived',409);
    }

    /**
     * @param callable(array,string):string $locate  Projects::location bound to the project: (app, 'auth'|'data') => path without extension
     * @param callable(array,array):?Store $storeOf  (app, project) => the app's data store, or null
     * @return array<string,mixed>
     */
    public function handle(string $action,array $p,array $in,Platform $platform,callable $locate,callable $storeOf): array
    {
        self::install($this->db);
        Fault::check($p['version']===($in['version'] ?? null),'stale',409);
        $slug=Fault::slug($in['app'] ?? '');
        $app=$platform->app($p['id'],$slug,false);
        $state=self::state($this->db,$p['id'],$slug);
        $now=time();
        $result=[];
        $afterCommit=null;
        $this->db->atomic(function () use ($action,$p,$in,$platform,$locate,$storeOf,$slug,$app,$state,$now,&$result,&$afterCommit) {
            switch ($action) {
                case 'app-archive':
                    Fault::check($state===null,'app_archived',409);
                    $keys=array_column($this->db->rows('SELECT k.id FROM keys k JOIN app_keys a ON a.kid=k.id WHERE k.pid=? AND a.app=? AND k.revoked IS NULL ORDER BY k.id',[$p['id'],$slug]),'id');
                    foreach ($keys as $id) $this->db->query('UPDATE keys SET revoked=? WHERE id=? AND revoked IS NULL',[$now,$id]);
                    $this->db->query('UPDATE apps SET enabled=0 WHERE pid=? AND slug=?',[$p['id'],$slug]);
                    $this->db->query('INSERT INTO app_lifecycle(pid,slug,state,changed,purge_after,revoked_keys,was_enabled) VALUES(?,?,?,?,NULL,?,?)',
                        [$p['id'],$slug,'archived',$now,json_encode($keys),(int)$app['enabled']]);
                    $result=['state'=>'archived','revoked'=>count($keys)];
                    break;
                case 'app-restore':
                    Fault::check($state!==null,'not_archived',409);
                    $row=$this->db->one('SELECT changed,revoked_keys,was_enabled FROM app_lifecycle WHERE pid=? AND slug=?',[$p['id'],$slug]);
                    $keys=json_decode((string)$row['revoked_keys'],true);
                    // Only keys revoked by the archive itself come back; a key the owner revoked earlier stays revoked.
                    if (is_array($keys)) foreach ($keys as $id) {
                        if (is_string($id)) $this->db->query('UPDATE keys SET revoked=NULL WHERE pid=? AND id=? AND revoked=?',[$p['id'],$id,$row['changed']]);
                    }
                    $this->db->query('UPDATE apps SET enabled=? WHERE pid=? AND slug=?',[(int)$row['was_enabled'],$p['id'],$slug]);
                    $this->db->query('DELETE FROM app_lifecycle WHERE pid=? AND slug=?',[$p['id'],$slug]);
                    $result=['state'=>'active','restored_keys'=>is_array($keys)?count($keys):0];
                    break;
                case 'app-delete':
                    Fault::check($state==='archived','archive_first',409);
                    Fault::check(($in['confirm'] ?? null)===$slug,'confirmation_mismatch',422);
                    $after=$now+self::RETENTION;
                    $this->db->query('UPDATE app_lifecycle SET state=?,purge_after=? WHERE pid=? AND slug=?',['pending_delete',$after,$p['id'],$slug]);
                    $result=['state'=>'pending_delete','purge_after'=>$after];
                    break;
                case 'app-purge':
                    Fault::check($state==='pending_delete','delete_first',409);
                    Fault::check(($in['confirm'] ?? null)===$slug,'confirmation_mismatch',422);
                    $row=$this->db->one('SELECT purge_after FROM app_lifecycle WHERE pid=? AND slug=?',[$p['id'],$slug]);
                    if ($now<(int)$row['purge_after']) throw new Fault('retention_not_over',409,['purge_after'=>(int)$row['purge_after']]);
                    // Objects held by a provider (R2) are not removed here. Delete them in Objects first.
                    $remote=$this->db->has('table','remote_files') ? $this->db->one('SELECT count(*) n FROM remote_files WHERE pid=? AND app=?',[$p['id'],$slug])['n'] : 0;
                    Fault::check((int)$remote===0,'remote_files_remain',409);
                    $result=$this->erase($p,$app,$slug,$locate,$storeOf,$now,$afterCommit);
                    break;
                default:
                    throw new Fault('unknown_action',404);
            }
            if ($action!=='app-purge') $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$p['id'],$action.':'.$slug,$now]);
            $this->db->query('UPDATE projects SET version=version+1 WHERE id=?',[$p['id']]);
        });
        if ($afterCommit) $afterCommit();
        return $result;
    }

    /** Deletes every row of the app. Files are removed only after the database commit, so a failure never leaves rows without files. */
    private function erase(array $p,array $app,string $slug,callable $locate,callable $storeOf,int $now,?callable &$afterCommit): array
    {
        $pid=$p['id'];
        // The audit row is written first and inside the same transaction: no erase without a record.
        $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)',[$pid,'app-purge:'.$slug,$now]);
        $store=$storeOf($app,$p);
        // Attachments and app backups live as blobs in the data store; they are removed only from the app's own store,
        // or, for a shared store, by id (the other apps' rows are untouched).
        $blobs=[];
        if ($this->db->has('table','feedback_files')) {
            foreach ($this->db->rows('SELECT id FROM feedback_files WHERE pid=? AND app=?',[$pid,$slug]) as $r) $blobs[]=$r['id'];
        }
        if ($this->db->has('table','app_backups')) {
            foreach ($this->db->rows('SELECT id FROM app_backups WHERE pid=? AND app=?',[$pid,$slug]) as $r) $blobs[]=$r['id'];
        }
        // A private store is moved whole below (its copy keeps these blobs). Only a shared store is cleaned by id.
        if ($store && $app['share_data']) {
            foreach ($blobs as $id) $store->query('DELETE FROM files WHERE id=?',[$id]);
            // Local files this app uploaded into the shared store are attributed to it (file_sources); other apps' files stay.
            if ($store->one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='file_sources'")) {
                $store->query('DELETE FROM files WHERE id IN (SELECT file FROM file_sources WHERE app=?)',[$slug]);
            }
        }
        $counts=[];
        if ($this->db->has('table','feedback_tickets')) {
            if ($this->db->has('table','feedback_replies')) {
                $this->db->query('DELETE FROM feedback_replies WHERE ticket IN (SELECT id FROM feedback_tickets WHERE pid=? AND app=?)',[$pid,$slug]);
            }
            if ($this->db->has('table','feedback_files')) $this->db->query('DELETE FROM feedback_files WHERE pid=? AND app=?',[$pid,$slug]);
            $counts['feedback_tickets']=$this->db->query('DELETE FROM feedback_tickets WHERE pid=? AND app=?',[$pid,$slug])->rowCount();
        }
        if ($this->db->has('table','app_backups')) $counts['app_backups']=$this->db->query('DELETE FROM app_backups WHERE pid=? AND app=?',[$pid,$slug])->rowCount();
        foreach (self::APP_TABLES as [$table,$column]) {
            if ($this->db->has('table',$table)) $counts[$table]=$this->db->query("DELETE FROM $table WHERE pid=? AND $column=?",[$pid,$slug])->rowCount();
        }
        $kids=array_column($this->db->rows('SELECT kid FROM app_keys WHERE pid=? AND app=?',[$pid,$slug]),'kid');
        $this->db->query('DELETE FROM app_keys WHERE pid=? AND app=?',[$pid,$slug]);
        foreach ($kids as $kid) $this->db->query('DELETE FROM keys WHERE pid=? AND id=?',[$pid,$kid]);
        $counts['keys']=count($kids);
        $this->db->query('DELETE FROM app_lifecycle WHERE pid=? AND slug=?',[$pid,$slug]);
        $this->db->query('DELETE FROM apps WHERE pid=? AND slug=?',[$pid,$slug]);
        // Private stores of this app only (a shared store belongs to the project and is never touched).
        $paths=[];
        foreach (['auth','data'] as $area) {
            $base=$locate($app,$area);
            if (str_ends_with($base,'_'.$slug)) $paths[$base]=true;
        }
        $afterCommit=function () use ($paths,$now,$slug) {
            $keep=$this->root.'deleted-apps/';
            if ($paths && !is_dir($keep)) mkdir($keep,0700,true);
            foreach (array_keys($paths) as $base) {
                // The last copy is kept for the owner. Delete the folder by hand once it is no longer needed.
                if (is_file($base.'.sqlite')) rename($base.'.sqlite',$keep.basename($base).'-'.$now.'.sqlite');
                foreach (['.backup','.2.backup','.3.backup','.prerestore.backup'] as $ext) {
                    if (is_file($base.$ext)) rename($base.$ext,$keep.basename($base).'-'.$now.$ext);
                }
            }
        };
        return ['state'=>'erased','removed'=>$counts,'kept_copy'=>$paths ? 'deleted-apps/' : null];
    }
}
