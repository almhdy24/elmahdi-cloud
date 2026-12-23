<?php
declare(strict_types=1);
use App\Cloud\{Fault,Licensing,Meter,Trials};
require __DIR__.'/licensing-fixture.php';
$f=fixture();
$projects=$f['projects'];$control=$f['control'];$users=$f['users'];$p=$f['p'];$secret=str_repeat('k',64);
$lic=new Licensing($control,$p,$secret);
$trials=$lic->trials();
$key1=hex();$key2=hex();$key3=hex();$fp1=hex();$fp2=hex();

// Default is off: nothing can start, and the state says so.
verify($lic->trialStatus('web',null,$key1,'')['state']==='disabled','off by default');
verify(refused(fn()=>$lic->trialStart('web',null,$key1,''),'trial_disabled',403),'start refused while disabled');
verify(refused(fn()=>$lic->trialStart('web',null,'','' ),'installation_required'),'installation key is required');

// Owner settings are validated.
foreach ([['enabled'=>true,'days'=>0,'features'=>['pro']],['enabled'=>true,'days'=>91,'features'=>['pro']],['enabled'=>true,'days'=>'7','features'=>['pro']],
    ['enabled'=>true,'days'=>7,'features'=>[]],['enabled'=>true,'days'=>7,'features'=>['Pro']],['enabled'=>true,'days'=>7,'features'=>'pro'],['enabled'=>1,'days'=>7,'features'=>['pro']]] as $bad) {
    verify(refused(fn()=>$trials->configure('web',$bad),$bad['features']===[]?'invalid_features':(is_array($bad['features']) && $bad['features'][0]==='Pro'?'invalid_features':($bad['features']==='pro'?'invalid_features':'invalid_trial'))),'bad settings '.json_encode($bad));
}
// Through the owner action: needs the app, is versioned and audited.
$version=fn()=>$projects->find('shop','prod')['version'];
verify(refused(fn()=>$projects->handle('trial-settings',['project'=>'shop','env'=>'prod','version'=>$version(),'app'=>'nope','enabled'=>true,'days'=>7,'features'=>['pro']]),'unknown_app',404),'unknown app');
verify(refused(fn()=>$projects->handle('trial-settings',['project'=>'shop','env'=>'prod','version'=>$version()+5,'app'=>'web','enabled'=>true,'days'=>7,'features'=>['pro']]),'stale',409),'stale version');
$projects->handle('trial-settings',['project'=>'shop','env'=>'prod','version'=>$version(),'app'=>'web','enabled'=>true,'days'=>7,'features'=>['pro','export']]);
verify($trials->settings('web')===['enabled'=>true,'days'=>7,'features'=>['pro','export']],'settings stored');
verify($trials->settings('pro')['enabled']===false,'other app stays off');
verify($control->one("SELECT count(*) n FROM audit WHERE action='trial-settings'")['n']===1,'audited');

// Eligible, then start. Starting again with the same key returns the same trial.
$s=$lic->trialStatus('web',null,$key1,'');
verify($s['state']==='eligible' && $s['features']===['pro','export'] && $s['started']===null && $s['remaining_seconds']===0 && $s['days']===7,'eligible '.json_encode($s));
$reserved=0;
$a=$lic->trialStart('web',null,$key1,$fp1,function () use (&$reserved) { $reserved++; });
verify($a['state']==='active' && $a['created']===true && $reserved===1 && $a['features']===['pro','export'],'started');
verify($a['expires']-$a['started']===7*86400 && abs($a['remaining_seconds']-7*86400)<=2 && abs($a['server_time']-time())<=2,'server time only');
$b=$lic->trialStart('web',null,$key1,$fp1,function () use (&$reserved) { $reserved++; });
verify($b['created']===false && $b['started']===$a['started'] && $b['expires']===$a['expires'] && $reserved===1,'idempotent, no second reserve');
verify($control->one('SELECT count(*) n FROM trials')['n']===1,'one row');
verify($lic->trialStatus('web',null,$key1,'')['state']==='active','status by installation alone');

// Reinstall: a new installation key with the same hardware finds the same trial, and links the new key.
$c=$lic->trialStart('web',null,$key2,$fp1);
verify($c['created']===false && $c['expires']===$a['expires'],'same hardware, new install key');
verify($lic->trialStatus('web',null,$key2,'')['state']==='active','the new key is now linked');
// Same installation key without a fingerprint, and with a different one, still the same trial.
verify($lic->trialStart('web',null,$key1,$fp2)['expires']===$a['expires'],'same install key, other hardware');
verify($lic->trialStatus('web',null,$key3,$fp2)['state']==='active','the second fingerprint was linked too');
verify($control->one('SELECT count(*) n FROM trials')['n']===1,'still one trial');
// A brand new identity gets its own.
$d=$lic->trialStart('web',null,hex(),hex());
verify($d['created']===true && $d['started']>=$a['started'],'new identity, new trial');
verify($control->one('SELECT count(*) n FROM trials')['n']===2);

// Account: a person who started on one device cannot restart on another.
$e=$lic->trialStart('web','u1',hex(),hex());
verify($e['created']===true,'u1 first trial');
$e2=$lic->trialStart('web','u1',hex(),hex());
verify($e2['created']===false && $e2['expires']===$e['expires'],'same account, new device and hardware');
verify($lic->trialStatus('web','u1','','')['state']==='active','status by account alone');
verify($lic->trialStatus('web','u2',hex(),'')['state']==='eligible','another account is eligible');
verify($lic->trialStatus('pro',null,$key1,$fp1)['state']==='disabled','trials are per app');
$projects->handle('trial-settings',['project'=>'shop','env'=>'prod','version'=>$version(),'app'=>'pro','enabled'=>true,'days'=>3,'features'=>['basic']]);
$other=$lic->trialStart('pro',null,$key1,$fp1);
verify($other['created']===true && $other['expires']-$other['started']===3*86400 && $other['features']===['basic'],'same device, other app, own settings');

// Access check: an active trial grants its features only when the app is named.
$acc=$lic->access(null,$key1,'',  'web');
verify($acc['active'] && $acc['features']===['pro','export'] && $acc['grants'][0]['mode']==='trial','access includes the trial');
verify(!$lic->access(null,$key1,'')['active'],'license-only access ignores trials');
verify(!$lic->access(null,hex(),'','web')['active'],'unknown key has nothing');

// Clock edges, computed from the server clock: still active a second before, expired at the second.
$id=$control->one('SELECT id FROM trials WHERE app=\'web\' AND installation=?',[hash_hmac('sha256','trial/v1/installation/'.$p['id'].'/'.$key1,$secret)])['id'];
$control->query('UPDATE trials SET expires=? WHERE id=?',[time()+10,$id]);
$st=$lic->trialStatus('web',null,$key1,'');
verify($st['state']==='active' && $st['remaining_seconds']>=1 && $st['remaining_seconds']<=10,'one second before '.json_encode($st));
$control->query('UPDATE trials SET expires=? WHERE id=?',[time(),$id]);
$st=$lic->trialStatus('web',null,$key1,'');
verify($st['state']==='expired' && $st['remaining_seconds']===0 && $st['features']===[],'at the expiry second');
verify(!$lic->access(null,$key1,'','web')['active'],'expired trial grants nothing');
$count=$control->one('SELECT count(*) n FROM trials')['n'];
$again=$lic->trialStart('web',null,$key1,$fp1,function () use (&$reserved) { $reserved++; });
verify($again['state']==='expired' && $again['created']===false && $control->one('SELECT count(*) n FROM trials')['n']===$count,'expired trial does not restart');

// A license converts the trial. Issue a device license, redeem it from the trial installation.
$issued=$control->atomic(fn()=>$lic->manage(['op'=>'issue','mode'=>'device','label'=>'Paid','features'=>['pro','sync'],'seats'=>1,'days'=>30],$users));
$lic->redeem(['code'=>$issued['secret']],null,$key1,'');
$st=$lic->trialStatus('web',null,$key1,'');
verify($st['state']==='converted' && $st['features']===['pro','sync'],'converted '.json_encode($st));
$count=$control->one('SELECT count(*) n FROM trials')['n'];
$conv=$lic->trialStart('web',null,$key1,'');
verify($conv['state']==='converted' && $conv['created']===false && $control->one('SELECT count(*) n FROM trials')['n']===$count,'start on a licensed device creates nothing');
$licensedNew=$lic->trialStart('web',null,$key1,$fp2);
verify($licensedNew['state']==='converted','still converted with other hardware header only if the license allows it');
// A fresh key that is licensed does not burn a trial either (admin-issued account license).
$acct=$control->atomic(fn()=>$lic->manage(['op'=>'issue','mode'=>'account','label'=>'Alice','subject'=>'u2','features'=>['pro'],'seats'=>0,'days'=>0],$users));
verify($lic->trialStart('web','u2',hex(),'')['state']==='converted','admin-issued account license converts');
verify($control->one('SELECT count(*) n FROM trials')['n']===$count,'no row for u2');
// Revoking the license gives the trial state back (here: expired).
$control->atomic(fn()=>$lic->manage(['op'=>'revoke','id'=>$issued['id']],$users));
verify($lic->trialStatus('web',null,$key1,'')['state']==='expired','revoked license: back to the trial state');

// Reset by trial id frees the identity; unknown or double target is refused.
verify(refused(fn()=>$control->atomic(fn()=>$trials->reset(['trial'=>'0123'])),'unknown_trial',404));
verify(refused(fn()=>$trials->reset([]),'invalid_input'));
verify(refused(fn()=>$trials->reset(['trial'=>$id,'subject'=>'u1']),'invalid_input'),'only one target');
$projects->handle('trial-reset',['project'=>'shop','env'=>'prod','version'=>$version(),'trial'=>$id]);
verify($control->one('SELECT count(*) n FROM trial_claims WHERE trial=?',[$id])['n']===0,'claims removed');
verify($control->one('SELECT cleared FROM trials WHERE id=?',[$id])['cleared']!==null,'row kept as history');
$fresh=$lic->trialStart('web',null,$key2,$fp1);
verify($fresh['created']===true && $fresh['state']==='active','a reset identity gets a new trial');
// Reset by account.
$r=$control->atomic(fn()=>$trials->reset(['subject'=>'u1']));
verify($r['reset']===1 && $lic->trialStatus('web','u1','','')['state']==='eligible','reset by account');
verify(refused(fn()=>$control->atomic(fn()=>$trials->reset(['subject'=>'u1'])),'unknown_trial',404),'nothing left to reset');

// Disabling stops new trials but lets running ones finish.
$projects->handle('trial-settings',['project'=>'shop','env'=>'prod','version'=>$version(),'app'=>'web','enabled'=>false,'days'=>7,'features'=>['pro','export']]);
verify($lic->trialStatus('web',null,$key2,'')['state']==='active','running trial continues');
verify(refused(fn()=>$lic->trialStart('web',null,hex(),hex()),'trial_disabled',403),'no new trial');

// Daily meter per app.
$app=$f['apps']['web'];$meter=new Meter($control,$app);
$meter->reserve('trial_start',2);$meter->reserve('trial_start',2);
verify(refused(fn()=>$meter->reserve('trial_start',2),'daily_limit',429),'daily cap');

// Lists: status chips and page boundaries.
$total=$control->one('SELECT count(*) n FROM trials WHERE app=?',['web'])['n'];
for ($i=0;$i<4;$i++) { $control->query("INSERT INTO trials VALUES(?,?,?,?,NULL,NULL,'[\"pro\"]',?,?,NULL)",[bin2hex(random_bytes(16)),$p['id'],'web',hex(),time()-100-$i,time()+1000]); }
$all=$total+4;
$page=$trials->page('web','',0,$all);
verify(count($page['trials'])===$all && $page['more']===false,'exact page boundary has no more');
$page=$trials->page('web','',0,$all-1);
verify(count($page['trials'])===$all-1 && $page['more']===true,'one short has more');
$tail=$trials->page('web','',$all-1,$all-1);
verify(count($tail['trials'])===1 && $tail['more']===false,'last page');
verify(count($trials->page('web','reset',0,50)['trials'])===2 && count($trials->page('web','active',0,50)['trials'])>=4 && !array_filter($trials->page('web','active',0,50)['trials'],fn($t)=>$t['status']!=='active'),'status filters');
verify(refused(fn()=>$trials->page('web','weird',0,5),'invalid_input'));
$row=$trials->page('web','',0,1)['trials'][0];
verify(!array_key_exists('installation',$row) && strlen($row['device'])===8,'no full digest in lists');

// Console view carries the settings and list.
$view=$projects->handle('view',['project'=>'shop','env'=>'prod','section'=>'licenses']);
verify(count($view['trial_settings'])===2 && isset($view['trials'][0]['status']),'console view');
cleanup($f);
echo "PASS trials: off by default, settings, idempotent start, installation/hardware/account claims, per-app, expiry edge, conversion, reset, meter, lists\n";
