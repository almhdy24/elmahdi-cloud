<?php
declare(strict_types=1);
use App\Cloud\{Fault,LicenseAdmin,Licensing,Projects};
require __DIR__.'/licensing-fixture.php';
$f=fixture();
$projects=$f['projects'];$control=$f['control'];$users=$f['users'];$p=$f['p'];$secret=str_repeat('k',64);
$web=$f['apps']['web'];$keys=$f['keys'];
$lic=new Licensing($control,$p,$secret);
$admin=new LicenseAdmin($control,$p,$secret,'web',$users);
$actor=$projects->keyId($p,'web',$keys['web']['server']);
$n=0;
$write=function (string $op,array $in,?string $key=null) use ($admin,$actor,&$n) {
    return $admin->handle($op,$in,$actor,$key ?? 'idem-'.(++$n).'-'.bin2hex(random_bytes(4)));
};
$read=fn(string $op,array $in=[])=>$admin->handle($op,$in,$actor,'')[0];
$device=['mode'=>'device','label'=>'Device','features'=>['pro'],'seats'=>2,'days'=>30];
function noSecrets(mixed $v,string $path=''): void {
    if (!is_array($v)) return;
    foreach ($v as $k=>$x) {
        verify(!in_array($k,['code_hash','pin','credential','fingerprint','password','digest','secret'],true),'secret field '.$path.'/'.$k);
        noSecrets($x,$path.'/'.$k);
    }
}

// Keys: only a server key can hold licenses.manage; the public key from `application` never has it.
verify(!str_contains(json_encode($control->one('SELECT scopes FROM keys WHERE id=(SELECT kid FROM app_keys WHERE app=? LIMIT 1) AND kind=?',['web','public'])??[]),'licenses.manage'),'public key lacks manage');
verify(refused(fn()=>$projects->handle('issue',['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version'],'app'=>'web','kind'=>'public','scopes'=>['licenses.manage']]),'invalid_scope'),'public key cannot get manage');
verify(refused(fn()=>$projects->handle('issue',['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version'],'app'=>'web','kind'=>'server','scopes'=>['licenses.use']]),'invalid_scope'),'server key cannot redeem');
verify($projects->authorize($p,$keys['web']['server'],'licenses','licenses.manage',$web)==='server','server key may manage');
verify(refused(fn()=>$projects->authorize($p,$keys['web']['public'],'licenses','licenses.manage',$web),'denied',403),'public key refused on the admin scope');
verify(refused(fn()=>$projects->authorize($p,$keys['web']['server'],'licenses','licenses.use',$web),'denied',403),'server key refused on redeem');
verify(refused(fn()=>$projects->authorize($p,$keys['pro']['server'],'licenses','licenses.manage',$web),'denied',403),'another app\'s key is refused');
verify($actor!=='' && $actor!==$keys['web']['server'],'actor is a key id');

// Mutations need an Idempotency-Key; reads do not.
verify(refused(fn()=>$admin->handle('issue',$device,$actor,''),'idempotency_required',400),'key required');
verify(refused(fn()=>$admin->handle('issue',$device,$actor,'short'),'invalid_idempotency_key'),'bad key shape');
verify(refused(fn()=>$admin->handle('wipe',[],$actor,'idem-123456789'),'unknown_action',404),'unknown op');
verify($read('list')['licenses']===[],'empty list');

// Issue, replay, mismatched replay.
[$one,$replay]=$write('issue',$device,'idem-issue-0001');
verify(!$replay && $one['license']['status']==='pending' && str_starts_with($one['code'],'lic_') && $one['code_until']-time()>86390 && $one['code_until']-time()<=86400,'issued with a 24 hour code');
[$again,$replay]=$write('issue',$device,'idem-issue-0001');
verify($replay && $again===$one,'replay returns the stored answer');
verify($control->one('SELECT count(*) n FROM licenses')['n']===1,'replay created nothing');
verify(refused(fn()=>$write('issue',['label'=>'Other']+$device,'idem-issue-0001'),'idempotency_mismatch',409),'same key, other body');
verify(refused(fn()=>$write('invite',['id'=>$one['license']['id']],'idem-issue-0001'),'idempotency_mismatch',409),'same key, other route');
$id=$one['license']['id'];
noSecrets($one['license']);
verify(!isset($one['license']['code_hash']) && !isset($one['license']['pin']),'no hash or pin in the license');
verify($control->one('SELECT count(*) n FROM audit WHERE action=?',['license-api:issue:'.$actor])['n']===1,'audit with actor label');

// Validation matches the console path.
$bad=[['mode'=>'nope'],['seats'=>0],['seats'=>26],['days'=>3651],['days'=>-1],['features'=>[]],['features'=>['Bad Name']],['label'=>''],['label'=>str_repeat('x',81)],['hardware'=>'pinned','seats'=>2,'fingerprint'=>hex()],['hardware'=>'pinned'],['subject'=>'u1']];
foreach ($bad as $change) {
    $threw=false;
    try { $write('issue',$change+$device); } catch (Fault $e) { $threw=$e->getCode()===422; }
    verify($threw,'rejected '.json_encode($change));
}
verify($control->one('SELECT count(*) n FROM licenses')['n']===1,'nothing stored by bad requests');
// Unicode label at the limit, 4-byte characters, and search finds it.
$label=str_repeat('ترخيص🙂',10).'abcdefghijklmnopqrst';   // 80 characters, many bytes
verify(mb_strlen($label)===80);
$uni=$write('issue',['label'=>$label]+$device)[0]['license'];
verify($uni['label']===$label,'label round trips');
verify(count($read('list',['search'=>'ترخيص🙂'])['licenses'])===1,'unicode search');
verify($read('list',['search'=>'DEVICE'])['licenses'][0]['label']==='Device','case-insensitive ascii search');
verify($read('list',['search'=>$id])['licenses'][0]['id']===$id,'search by id');
verify(count($read('list',['search'=>'%'])['licenses'])===0,'percent is literal');

// Redeem, seats, release, re-redeem.
$k1=hex();$k2=hex();$k3=hex();
$lic->redeem(['code'=>$one['code'],'name'=>'k1'],null,$k1,'');
verify(refused(fn()=>$lic->redeem(['code'=>$one['code']],null,$k2,''),'invalid_invite',403),'the code is single use');
verify($read('get',['id'=>$id])['license']['status']==='active' && count($read('get',['id'=>$id])['license']['devices'])===1,'active with one device');
[$inv]=$write('invite',['id'=>$id]);
verify($inv['code']!==$one['code'] && $inv['license']['id']===$id,'invite issues a new code');
$lic->redeem(['code'=>$inv['code'],'name'=>'k2'],null,$k2,'');
verify(refused(fn()=>$write('invite',['id'=>$id]),'seat_limit',409),'seats full');
$seats=$read('get',['id'=>$id])['license']['devices'];
verify(count($seats)===2,'two seats used');
verify(refused(fn()=>$write('release',['id'=>$id,'seat'=>'nope']),'stale',409),'unknown seat');
$seatOf=fn(string $name)=>array_values(array_filter($read('get',['id'=>$id])['license']['devices'],fn($d)=>$d['name']===$name))[0]['id'];
$write('release',['id'=>$id,'seat'=>$seatOf('k1')]);
verify(!$lic->access(null,$k1,'')['active'] && $lic->access(null,$k2,'')['active'],'released seat loses access');
[$inv2]=$write('invite',['id'=>$id]);
$released=$k1;
$lic->redeem(['code'=>$inv2['code'],'name'=>'k1'],null,$released,'');
verify($lic->access(null,$released,'')['active'],'release then re-redeem on the same installation works');
// A newer invite invalidates the older code. Code expiry is 24 hours.
$write('release',['id'=>$id,'seat'=>$seatOf('k2')]);
[$old]=$write('invite',['id'=>$id]);
[$new]=$write('invite',['id'=>$id]);
verify(refused(fn()=>$lic->redeem(['code'=>$old['code']],null,$k3,''),'invalid_invite',403),'older code dies');
$control->query('UPDATE licenses SET code_until=? WHERE id=?',[time(),$id]);
verify(refused(fn()=>$lic->redeem(['code'=>$new['code']],null,$k3,''),'invalid_invite',403),'a code expires at its second');
$control->query('UPDATE licenses SET code_until=? WHERE id=?',[time()+1,$id]);
$lic->redeem(['code'=>$new['code'],'name'=>'k3'],null,$k3,'');
verify($lic->access(null,$k3,'')['active'],'a code one second from expiry still works');

// Cancel clears a pending code without touching seats.
$write('release',['id'=>$id,'seat'=>$seatOf('k1')]);
[$tmp]=$write('invite',['id'=>$id]);
$write('cancel',['id'=>$id]);
verify(refused(fn()=>$lic->redeem(['code'=>$tmp['code']],null,hex(),''),'invalid_invite',403),'cancelled code is dead');

// Extend: permanent is refused; expired restarts from now; active adds to the end; edge at the expiry second.
verify(refused(fn()=>$write('extend',['id'=>$id,'days'=>0]),'invalid_duration'),'zero days');
$perm=$write('issue',['label'=>'Forever','days'=>0]+$device)[0]['license'];
verify($perm['expires']===null && $perm['status']==='pending','permanent license');
verify(refused(fn()=>$write('extend',['id'=>$perm['id'],'days'=>5]),'permanent',409),'extend on permanent');
$before=$read('get',['id'=>$id])['license']['expires'];
$ext=$write('extend',['id'=>$id,'days'=>10])[0]['license'];
verify($ext['expires']===$before+10*86400,'active license is extended from its end');
$control->query('UPDATE licenses SET expires=? WHERE id=?',[time(),$id]);
verify($read('get',['id'=>$id])['license']['status']==='expired' && !$lic->access(null,$k3,'')['active'],'expired exactly at its expiry second');
verify(refused(fn()=>$write('invite',['id'=>$id]),'inactive_license',409),'invite on an expired license');
$ext=$write('extend',['id'=>$id,'days'=>2])[0]['license'];
verify($ext['expires']-time()>=2*86400-2 && $ext['expires']-time()<=2*86400+2 && $lic->access(null,$k3,'')['active'],'expired license restarts from now and works again');
$control->query('UPDATE licenses SET expires=? WHERE id=?',[time()+1,$id]);
verify($lic->access(null,$k3,'')['active'] && $read('get',['id'=>$id])['license']['status']==='active','one second before expiry');

// Revoke is final; a second revoke, invite, extend are conflicts, not silent successes.
$write('revoke',['id'=>$id]);
verify($read('get',['id'=>$id])['license']['status']==='revoked' && !$lic->access(null,$k3,'')['active'] && !$lic->access(null,$released,'')['active'],'revoked loses access');
verify($read('get',['id'=>$id])['license']['devices']===[],'seats are freed');
foreach (['revoke','invite'] as $op) verify(refused(fn()=>$write($op,['id'=>$id]),'inactive_license',409),$op.' after revoke');
verify(refused(fn()=>$write('extend',['id'=>$id,'days'=>1]),'inactive_license',409),'extend after revoke');
foreach (['get','invite','extend','revoke','release','events'] as $op) {
    verify(refused(fn()=>$op==='get'||$op==='events' ? $read($op,['id'=>str_repeat('0',32)]) : $write($op,['id'=>str_repeat('0',32),'days'=>1,'seat'=>'x']),'unknown_license',404),$op.' of an unknown id is 404');
}
verify(refused(fn()=>$read('get',['id'=>str_repeat('a',33)]),'invalid_input'),'oversized id');
verify(refused(fn()=>$read('get',[]),'invalid_input'),'missing id');

// Pinned hardware.
$fp=hex();$fp2=hex();
$pin=$write('issue',['label'=>'Pinned','mode'=>'device','hardware'=>'pinned','fingerprint'=>$fp,'features'=>['pro'],'seats'=>1,'days'=>5])[0];
verify(refused(fn()=>$lic->redeem(['code'=>$pin['code']],null,hex(),$fp2),'hardware_mismatch',403),'pinned to another machine');
verify(refused(fn()=>$lic->redeem(['code'=>$pin['code']],null,hex(),''),'fingerprint_required'),'pinned needs a fingerprint');
$kp=hex();
$lic->redeem(['code'=>$pin['code']],null,$kp,$fp);
verify($lic->access(null,$kp,$fp)['active'] && !$lic->access(null,$kp,$fp2)['active'],'access follows the pin');
noSecrets($read('get',['id'=>$pin['license']['id']]));

// Account-bound licenses: unverified users are allowed (their identity is the owner's call), suspended and unknown are not.
$acct=$write('issue',['label'=>'Alice','mode'=>'account','subject'=>'u1','features'=>['pro'],'seats'=>0,'days'=>0])[0];
verify(!isset($acct['code']) && $acct['license']['status']==='active' && $acct['license']['subject']==='u1','account license for a user needs no code');
verify($lic->access('u1','','')['active'],'the account has access');
verify(refused(fn()=>$write('invite',['id'=>$acct['license']['id']]),'claimed',409),'bound account license has no invite');
$un=$write('issue',['label'=>'Bob','mode'=>'account','subject'=>'u2','features'=>['pro'],'seats'=>0,'days'=>0])[0];
verify($un['license']['status']==='active','unverified user accepted');
foreach (['u3','ghost'] as $bad) verify(refused(fn()=>$write('issue',['label'=>'X','mode'=>'account','subject'=>$bad,'features'=>['pro'],'seats'=>0,'days'=>0]),'invalid_user'),$bad.' refused');
verify(refused(fn()=>$write('issue',['label'=>'X','mode'=>'device','subject'=>'u1']+$device),'invalid_input'),'device licenses take no subject');
$open=$write('issue',['label'=>'Open','mode'=>'account','features'=>['pro'],'seats'=>0,'days'=>7])[0];
verify(str_starts_with($open['code'],'lic_'),'unclaimed account license returns a code');
verify(refused(fn()=>$lic->redeem(['code'=>$open['code']],null,hex(),''),'auth_required',401),'redeeming needs the account');
$lic->redeem(['code'=>$open['code']],'u1',hex(),'');
verify($read('get',['id'=>$open['license']['id']])['license']['subject']==='u1','first account to redeem owns it');
$comb=$write('issue',['label'=>'Combined','mode'=>'combined','subject'=>'u1','features'=>['pro'],'seats'=>1,'days'=>7])[0];
verify(refused(fn()=>$lic->redeem(['code'=>$comb['code']],'u2',hex(),''),'invalid_invite',403),'combined license is for its account only');
$kc=hex();$lic->redeem(['code'=>$comb['code']],'u1',$kc,'');
$has=fn(?string $who,string $key)=>in_array($comb['license']['id'],array_column($lic->access($who,$key,'')['grants'],'id'),true);
verify($has('u1',$kc) && !$has('u2',$kc) && !$has(null,$kc) && !$has('u1',hex()),'combined needs both the account and the installation');

// Pagination: filters and exact boundaries on the full set.
$total=$control->one('SELECT count(*) n FROM licenses')['n'];
$seen=[];$offset=0;
do {
    $page=$read('list',['limit'=>4,'offset'=>$offset]);
    verify(count($page['licenses'])<=4,'page size');
    foreach ($page['licenses'] as $row) { verify(!isset($seen[$row['id']]),'no duplicates across pages'); $seen[$row['id']]=true; }
    $offset=$page['next_offset'] ?? -1;
} while ($offset>=0);
verify(count($seen)===$total,'pages cover everything exactly once');
$exact=$read('list',['limit'=>$total]);
verify(count($exact['licenses'])===$total && $exact['more']===false && $exact['next_offset']===null,'a page that ends at the boundary has no more');
$short=$read('list',['limit'=>$total-1]);
verify($short['more']===true && $short['next_offset']===$total-1,'one short has more');
verify(count($read('list',['limit'=>5,'offset'=>$total])['licenses'])===0,'past the end is empty');
foreach ([['limit'=>0],['limit'=>101],['limit'=>'5'],['offset'=>-1],['offset'=>'1']] as $badPage) verify(refused(fn()=>$read('list',$badPage),'invalid_limit'),'bad paging '.json_encode($badPage));
foreach (['revoked','expired','pending','active'] as $status) {
    $rows=$read('list',['status'=>$status,'limit'=>100])['licenses'];
    verify(count(array_filter($rows,fn($r)=>$r['status']!==$status))===0,'status filter '.$status);
    verify(count($rows)===$control->one('SELECT count(*) n FROM licenses')['n']-count(array_filter($read('list',['limit'=>100])['licenses'],fn($r)=>$r['status']!==$status)),'filter counts '.$status);
}
verify(count($read('list',['status'=>'revoked'])['licenses'])===1 && count($read('list',['mode'=>'combined'])['licenses'])===1,'mode and status');
verify(refused(fn()=>$read('list',['status'=>'weird']),'invalid_input') && refused(fn()=>$read('list',['mode'=>'weird']),'invalid_input'),'bad filters');
noSecrets($read('list',['limit'=>100]));

// Events: newest first with a cursor.
$ev=$read('events',['id'=>$id,'limit'=>3]);
verify(count($ev['events'])===3 && $ev['more'] && $ev['next_before']===$ev['events'][2]['id'],'first events page '.json_encode($ev));
$rest=$read('events',['id'=>$id,'limit'=>100,'before'=>$ev['next_before']]);
verify($rest['more']===false && $rest['events'][0]['id']<$ev['next_before'],'cursor continues');
verify($read('events',['id'=>$id,'limit'=>100])['events'][0]['action']==='revoke','newest first');

// User search.
verify(refused(fn()=>$read('users-search',['search'=>'a']),'invalid_input'),'search needs two characters');
$found=$read('users-search',['search'=>'example.com'])['users'];
verify(count($found)===3 && !isset($found[0]['password']),'users found without passwords');
verify(count($read('users-search',['search'=>'Alice'])['users'])===1 && count($read('users-search',['search'=>'%%'])['users'])===0,'name search, wildcard is literal');
verify(count($read('users-search',['search'=>'example.com','limit'=>2])['users'])===2,'limit applies');

// Trials through the admin API.
$trials=$lic->trials();
$trials->configure('web',['enabled'=>true,'days'=>7,'features'=>['pro']]);
$lic->trialStart('web',null,hex(),hex());
$tl=$read('trials');
verify(count($tl['trials'])===1 && $tl['trials'][0]['status']==='active' && $read('trials',['status'=>'expired'])['trials']===[],'trials list');
verify(!isset($tl['trials'][0]['installation']),'no digest in the trial list');
verify(refused(fn()=>$read('trials',['status'=>'weird']),'invalid_input'),'bad trial filter');
$write('trial-reset',['trial'=>$tl['trials'][0]['id']]);
verify($read('trials',['status'=>'reset'])['trials'][0]['id']===$tl['trials'][0]['id'],'reset trial is listed as reset');
verify(refused(fn()=>$write('trial-reset',['subject'=>'u2']),'unknown_trial',404),'nothing to reset for an account');
verify($control->one('SELECT count(*) n FROM audit WHERE action=?',['license-api:trial-reset:'.$actor])['n']===1,'trial reset is audited');
// Another app's list is separate.
$proAdmin=new LicenseAdmin($control,$p,$secret,'pro',$users);
verify($proAdmin->handle('trials',[],$actor,'')[0]['trials']===[],'trials are per app');

// A failed mutation stores nothing, so a retry with the same key runs again.
$k='idem-retry-0001';
verify(refused(fn()=>$write('extend',['id'=>$perm['id'],'days'=>1],$k),'permanent',409));
verify(refused(fn()=>$write('extend',['id'=>$perm['id'],'days'=>1],$k),'permanent',409),'failure not cached');
// Server clock is the only clock: the admin API takes no time input and ignores a client "now".
$odd=$write('issue',['label'=>'Clock','now'=>5,'expires'=>5]+$device)[0]['license'];
verify($odd['expires']>time(),'client time fields are ignored');

// Environment states, checked where the gateway checks them.
$projects->handle('settings',['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version'],'name'=>'Shop','enabled'=>false,'quota'=>5,'services'=>['config','auth','licenses']]);
verify(refused(fn()=>$projects->authorize($projects->find('shop','prod'),$keys['web']['server'],'licenses','licenses.manage',$web),'disabled',403),'paused environment');
$projects->handle('settings',['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version'],'name'=>'Shop','enabled'=>true,'quota'=>5,'services'=>['config','auth']]);
verify(refused(fn()=>$projects->authorize($projects->find('shop','prod'),$keys['web']['server'],'licenses','licenses.manage',$web),'disabled',403),'licenses service off');
$projects->handle('settings',['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version'],'name'=>'Shop','enabled'=>true,'quota'=>5,'services'=>['config','auth','licenses']]);
verify($projects->authorize($projects->find('shop','prod'),$keys['web']['server'],'licenses','licenses.manage',$web)==='server','back on');
$p=$projects->find('shop','prod');
$projects->handle('application',['project'=>'shop','env'=>'prod','version'=>$p['version'],'app'=>'web','edit'=>true,'name'=>'Web','platform'=>'server','client'=>'web','origin'=>'','enabled'=>false,
    'scopes'=>['config.read','auth.start','licenses.use','licenses.manage'],'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>true,'share_data'=>true]);
verify(refused(fn()=>$projects->platform()->app($p['id'],'web'),'unknown_app',404),'suspended app');
$projects->handle('application',['project'=>'shop','env'=>'prod','version'=>$projects->find('shop','prod')['version'],'app'=>'web','edit'=>true,'name'=>'Web','platform'=>'server','client'=>'web','origin'=>'','enabled'=>true,
    'scopes'=>['config.read','auth.start','licenses.use'],'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>true,'share_data'=>true]);
$web=$projects->platform()->app($p['id'],'web');
verify(refused(fn()=>$projects->authorize($p,$keys['web']['server'],'licenses','licenses.manage',$web),'denied',403),'app scope removed');
cleanup($f);
echo "PASS license admin API: scopes, idempotency, validation, seats, release, codes, extend, revoke, pin, accounts, pagination, events, users, trials, environment states\n";
