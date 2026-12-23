<?php
declare(strict_types=1);
// Interop test only: owner and clock actions on the throwaway tree made by setup.php, called by the Dart driver between steps.
// Prints one JSON line. Never deployed.
//
//   php test/interop/ctl.php <dir> <command> [args...]
//
//   switches <sync 0|1> <relay 0|1> [<app> <sync 0|1>]   publish the switches; optional per-app rule for sync_enabled
//   archive <app> | restore <app>                         app lifecycle (archived apps lose their keys until restored)
//   trial <app> expire|renew                              moves every trial of the app into the past or 7 days ahead
//   age-stamps                                            licence confirmations of every device become 25 hours old
//   age <days>                                            every entry and kept snapshot becomes <days> older; then purge
//   retention <app> <days>                                owner setting of the app (its space)
//   snapshot                                              {parts, bytes, cursor, device} of the kept snapshots
//   entries                                               {entries, positions} of every group (duplicates would differ)
//   unlink <app> <revoke 0|1>                             owner removes the sync link of <app>
use App\Cloud\{Control,Projects,SyncDb,SyncRelay};
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/../../api.almhdy24.com/vendor/autoload.php';
[$_, $dir, $cmd]=$argv+[null,'',''];
$cfg=json_decode((string)file_get_contents($dir.'/config.json'),true);
$root=$cfg['root'];
$control=Control::open($root);
$sign=(require $root.'owner.php')['sign'];
$projects=new Projects($control,$root,$sign);
$base=fn()=>['project'=>'waraqatak','env'=>'prod','version'=>$projects->find('waraqatak','prod')['version']];
$sync=SyncDb::open($root);
$now=(int)floor(microtime(true)*1000);
$a=array_slice($argv,3);
$out=match ($cmd) {
    'switches'=>(function () use ($projects,$base,$a) {
        $rules=isset($a[2]) ? [['app'=>$a[2],'value'=>$a[3]==='1']] : [];
        $projects->handle('draft',$base()+['draft'=>[
            ['key'=>'sync_enabled','type'=>'boolean','default'=>$a[0]==='1','rules'=>$rules],
            ['key'=>'sync_relay_enabled','type'=>'boolean','default'=>$a[1]==='1','rules'=>[]],
            ['key'=>'sync_min_protocol','type'=>'number','default'=>1,'rules'=>[]],
        ]]);
        $projects->handle('publish',$base()+['reason'=>'interop']);
        return ['published'=>true];
    })(),
    'archive','restore'=>$projects->handle('app-'.$cmd,$base()+['app'=>$a[0]]),
    'trial'=>['changed'=>$control->query('UPDATE trials SET expires=? WHERE app=?',[$a[1]==='expire' ? time()-60 : time()+7*86400,$a[0]])->rowCount()],
    'age-stamps'=>['changed'=>$sync->query('UPDATE sync_devices SET licence_ms=?',[$now-25*3600000])->rowCount()],
    'age'=>(function () use ($sync,$a,$now) {
        $ms=(int)$a[0]*86400000;
        $sync->query('UPDATE sync_entries SET at=at-?',[$ms]);
        $sync->query('UPDATE sync_uploads SET done_ms=done_ms-?,started=started-?',[$ms,$ms]);
        return SyncRelay::purge($sync,$now,fn()=>true);
    })(),
    'retention'=>$projects->handle('sync-settings',$base()+['app'=>$a[0],'retention_days'=>(int)$a[1],'group_quota_mb'=>256,'app_quota_mb'=>512]),
    'snapshot'=>$sync->rows('SELECT u.parts,u.size bytes,u.cursor,u.device FROM sync_snapshots s JOIN sync_uploads u ON u.id=s.upload'),
    'entries'=>$sync->rows('SELECT g.gid,count(*) entries,count(DISTINCT e.replica||":"||e.seq) positions FROM sync_entries e JOIN sync_groups g ON g.id=e.grp GROUP BY g.gid'),
    'unlink'=>$projects->handle('sync-link',$base()+['app'=>$a[0],'host'=>null,'revoke_devices'=>($a[1] ?? '0')==='1']),
    default=>throw new InvalidArgumentException('unknown command'),
};
echo json_encode($out ?? ['ok'=>true],JSON_UNESCAPED_SLASHES),"\n";
