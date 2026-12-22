<?php
declare(strict_types=1);
// Sync relay, contract v1.0.0-rc.1 section 8: conformance vectors (request_signing.json, relay_cases.json, crypto.json envelope),
// every route, negative cases (signature, replay, stale time, size, rate limit, kill switches, licence), cross-group and cross-app
// access (IDOR), pairing races with real concurrent processes, retention and floor, purge, migrations, owner actions and scopes.
// SQLite only, no network. Run: php test/sync-relay.php   (EC_ED25519=gmp|sodium forces a signature backend)
use App\Cloud\{Control,Ed25519,Fault,Owner,Passwords,Platform,Projects,SyncAdmin,SyncDb,SyncEnvelope,SyncRelay};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
require __DIR__.'/sync-support.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
if (getenv('EC_ED25519')) Ed25519::$force=getenv('EC_ED25519');
// Any warning or notice fails the run: an undefined variable must never make an assertion pass by accident.
set_error_handler(static function (int $n,string $m,string $f,int $l) { throw new ErrorException($m,0,$n,$f,$l); });
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function fails(callable $f,string $code,?int $status=null):bool {
    try { $f(); return false; } catch (Fault $e) {
        if ($e->getMessage()!==$code || ($status!==null && $e->getCode()!==$status)) fwrite(STDERR,'  got '.$e->getMessage().' '.$e->getCode()."\n");
        return $e->getMessage()===$code && ($status===null || $e->getCode()===$status);
    }
}
echo 'signature backend: ',Ed25519::backend(),"\n";

// ---- Ed25519 and envelopes against crypto.json ---------------------------------------------------------------------
$crypto=sync_vector('crypto.json');
$dev0=$crypto['devices'][0];
$alice=ed_key(hex2bin($dev0['sign_seed_hex']));
verify(bin2hex($alice['pub'])===$dev0['sign_public_hex'] && $alice['id']===$dev0['device_id'],'test key derivation matches the vectors');
$bobVec=ed_key(hex2bin($crypto['devices'][1]['sign_seed_hex']));
verify($bobVec['id']===$crypto['devices'][1]['device_id'],'second vector device');
$valid=$crypto['envelope']['canonical_utf8'];
$tampered=$crypto['envelope']['tampered_canonical_utf8'];
$env=SyncEnvelope::parseBytes($valid);
verify($env['hash']===$crypto['envelope']['hash'],'envelope hash');
verify(bin2hex(implode('',iterator_to_array(($env['message'])(),false)))===$crypto['envelope']['signed_bytes_hex'],'signed bytes');
verify(SyncEnvelope::verify($env,$alice['pub'])===true && SyncEnvelope::verify(SyncEnvelope::parseBytes($tampered),$alice['pub'])===false,'signature valid / tampered');
verify(SyncEnvelope::verify($env,$bobVec['pub'])===false,'a key that does not hash to the author id is refused');
// The test signer is deterministic Ed25519: it must reproduce the vector signature byte for byte.
$unsigned=substr($valid,0,strlen($valid)-101).'}';
verify(SyncEnvelope::b64u(ed_sign($alice,SyncEnvelope::LABEL.$unsigned))===json_decode($valid,true)['x']['$b'],'test signer reproduces the vector');
foreach ([1,5,64] as $n) verify(SyncEnvelope::parse(fn()=>str_split($valid,$n))['hash']===$env['hash'],'chunked parse '.$n);
foreach (['gmp','sodium'] as $backend) {
    if ($backend==='sodium' && !function_exists('sodium_crypto_sign_verify_detached')) { echo "  (sodium not loaded: its path runs in CI)\n"; continue; }
    $saved=Ed25519::$force; Ed25519::$force=$backend;
    verify(SyncEnvelope::verify($env,$alice['pub']) && !SyncEnvelope::verify(SyncEnvelope::parseBytes($tampered),$alice['pub']),'envelope on '.$backend);
    verify(Ed25519::verifyStream(SyncEnvelope::unb64u(json_decode($valid,true)['x']['$b']),($env['message'])(),$alice['pub']),'stream verify on '.$backend);
    Ed25519::$force=$saved;
}
// Non-canonical spellings are refused (contract 4.2): leading zero, padding, trailing bits, extra key, whitespace, wrong version.
$bad=[str_replace('"e":3','"e":03',$valid),$valid.' ',str_replace('"t":"b"','"t":"x"',$valid),str_replace('"v":1','"v":2',$valid),
    str_replace('{"c"','{"a":1,"c"',$valid),str_replace('"s":7','"s":0',$valid),str_replace('"s":7','"s":9007199254740992',$valid),
    preg_replace('/"x":\{"\$b":"([^"]*)A"/','"x":{"$b":"$1B"',$valid) ?? '',str_replace('"d":"6c30','"d":"6C30',$valid),
    preg_replace('/"c":\{"\$b":"([^"]+)"/','"c":{"$b":"$1="',$valid) ?? ''];
foreach ($bad as $i=>$b) verify(fails(fn()=>SyncEnvelope::parseBytes($b),'bad_envelope',422),'non-canonical envelope '.$i);
verify(SyncEnvelope::unb64u('AB')===null && SyncEnvelope::unb64u('AA')==="\0" && SyncEnvelope::unb64u('A')===null && SyncEnvelope::unb64u('AA==')===null,'strict base64url');
echo "ok envelopes and signatures\n";

// ---- environment ------------------------------------------------------------------------------------------------------
$secret=str_repeat('k',64);
$root=sys_get_temp_dir().'/syncrelay'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$schema=fn()=>hash('sha256',json_encode($control->rows("SELECT type,name,sql FROM sqlite_master ORDER BY type,name")));
$projects=new Projects($control,$root,$secret);
$projects->handle('create',['project'=>'shop','env'=>'prod','name'=>'Shop']);
$v=fn()=>$projects->find('shop','prod')['version'];
$base=fn()=>['project'=>'shop','env'=>'prod','version'=>$v()];
$projects->handle('settings',$base()+['name'=>'Shop','enabled'=>true,'quota'=>20,'services'=>['config','licenses']]);
$appIn=['edit'=>false,'platform'=>'windows','origin'=>'','enabled'=>true,'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>0,'share_auth'=>false,'share_data'=>false,'local_mb'=>0];
$bookKey=$projects->handle('application',$base()+$appIn+['app'=>'books','name'=>'Books','client'=>'books','scopes'=>['config.read','licenses.use','sync.use']])['secret'];
$projects->handle('application',$base()+$appIn+['app'=>'vectors','name'=>'Vectors','client'=>'vectors','scopes'=>['config.read','sync.use']]);
$plainKey=$projects->handle('application',$base()+$appIn+['app'=>'plain','name'=>'Plain','client'=>'plain','scopes'=>['config.read']])['secret'];
$p=$projects->find('shop','prod');
$pid=$p['id'];
$schemaBefore=$schema();

// ---- scope sync.use ---------------------------------------------------------------------------------------------------
verify(in_array('sync.use',Platform::EXTRA,true),'sync.use is in the catalogue');
$books=$projects->platform()->app($pid,'books');
verify($projects->authorize($p,$bookKey,'sync','sync.use',$books)==='public','a new public key of an app with the scope holds sync.use');
verify(fails(fn()=>$projects->handle('issue',$base()+['app'=>'books','kind'=>'server','scopes'=>['sync.use']]),'invalid_scope'),'server keys never hold sync.use');
verify(fails(fn()=>$projects->authorize($p,$plainKey,'sync','sync.use',$projects->platform()->app($pid,'plain')),'denied',403),'app without the scope');
verify(fails(fn()=>$projects->authorize($p,'','sync','sync.use',$books),'denied',403),'missing key');
// Turning the scope on for an existing app never changes the keys it already has.
$before=$control->rows("SELECT k.id,k.scopes FROM keys k JOIN app_keys a ON a.kid=k.id WHERE a.app='plain' ORDER BY k.id");
$projects->handle('application',['edit'=>true,'app'=>'plain','name'=>'Plain','client'=>'plain','scopes'=>['config.read','sync.use']]+$base()+$appIn);
verify($control->rows("SELECT k.id,k.scopes FROM keys k JOIN app_keys a ON a.kid=k.id WHERE a.app='plain' ORDER BY k.id")===$before,'existing keys unchanged');
verify(fails(fn()=>$projects->authorize($p,$plainKey,'sync','sync.use',$projects->platform()->app($pid,'plain')),'denied',403),'old key still without sync.use');
echo "ok scope\n";

// ---- relay harness ----------------------------------------------------------------------------------------------------
$db=SyncDb::open($root);
$S=new stdClass;
$S->now=1735000000000;
$S->flags=['sync_enabled'=>true,'relay_enabled'=>true,'min_protocol'=>1];
$S->licence=true;
$S->limits=[];
$S->onceCalls=0;
$relay=function (array $o=[]) use ($db,$pid,$root,$S): SyncRelay {
    return new SyncRelay($db,$pid,$o['app'] ?? 'books',['root'=>$root,'secret'=>'test-secret','flags'=>$o['flags'] ?? $S->flags,'licence'=>fn()=>$S->licence,
        'installation'=>$o['installation'] ?? str_repeat('a',64),'ip'=>'203.0.113.9','now'=>fn()=>$S->now,'limits'=>($o['limits'] ?? [])+$S->limits,
        'once'=>function (string $scope,array $in,callable $work) use ($S) { $S->onceCalls++; return $work(); }]);
};
$path=fn(string $part,string $app='books')=>'/api/v1/projects/shop/envs/prod/apps/'.$app.'/sync/'.str_replace('-','/',$part);
$call=function (?array $k,string $gid,string $part,array|string $body=[],array $o=[]) use ($relay,$path,$S): array {
    $raw=is_string($body) ? $body : ($body===[] ? '{}' : json_encode($body,JSON_UNESCAPED_SLASHES));
    $at=$o['path'] ?? $path($part,$o['app'] ?? 'books');
    $h=$o['headers'] ?? ($k ? sync_headers($k,$gid,$at,$raw,$o['ts'] ?? $S->now,$o['nonce'] ?? null) : []);
    return $relay($o)->handle($part,$at,$h,$raw);
};

// ---- request_signing.json -------------------------------------------------------------------------------------------
$rs=sync_vector('request_signing.json');
$vGroup=$rs['headers']['X-Sync-Group'];
$db->query('INSERT INTO sync_groups(pid,app,gid,created) VALUES(?,?,?,?)',[$pid,'vectors',$vGroup,$S->now]);
$vg=(int)$db->one('SELECT id FROM sync_groups WHERE app=?',['vectors'])['id'];
$db->query('INSERT INTO sync_devices(grp,device,sign_pub,platform,admin,created) VALUES(?,?,?,?,1,?)',[$vg,$rs['headers']['X-Sync-Device'],new \App\Cloud\SyncBlob(hex2bin($rs['sign_public_hex'])),'windows',$S->now]);
$vh=array_change_key_case($rs['headers'],CASE_LOWER);
$vcall=fn(array $h,string $body,int $now)=>(function () use ($S,$now,$call,$h,$body,$rs) { $S->now=$now; return $call(null,'','pull',$body,['app'=>'vectors','path'=>$rs['path'],'headers'=>$h]); })();
$ts=(int)$rs['headers']['X-Sync-Timestamp'];
verify("WQS1-REQ\n".$rs['method']."\n".$rs['path']."\n".$vGroup."\n".$rs['headers']['X-Sync-Device']."\n$ts\n".$rs['headers']['X-Sync-Nonce']."\n".hash('sha256',$rs['body_utf8'])===$rs['string_to_sign'],'string to sign');
verify(fails(fn()=>$vcall($vh,$rs['body_utf8'],$ts+300001),'clock_skew',401),'skew beyond 5 minutes (late)');
verify(fails(fn()=>$vcall($vh,$rs['body_utf8'],$ts-300001),'clock_skew',401),'skew beyond 5 minutes (early)');
verify(fails(fn()=>$vcall($vh,'{"cursor":1,"limit":100}',$ts),'bad_signature',401),'another body breaks the signature');
verify(fails(fn()=>$vcall(['x-sync-device'=>'6c30a80e831c0bee93c01aafdb273175']+$vh,$rs['body_utf8'],$ts),'unknown_device',403),'unknown device');
verify(fails(fn()=>$vcall(array_diff_key($vh,['x-sync-nonce'=>1]),$rs['body_utf8'],$ts),'bad_signature',401),'missing header');
$r=$vcall($vh,$rs['body_utf8'],$ts+300000);
verify($r['batches']===[] && $r['next_cursor']===0 && $r['more']===false,'vector request accepted at the edge of the window');
verify(fails(fn()=>$vcall($vh,$rs['body_utf8'],$ts),'replayed_request',401),'same (device, nonce) again');
echo "ok request_signing.json\n";

// ---- relay_cases.json ---------------------------------------------------------------------------------------------------
$cases=sync_vector('relay_cases.json')['cases'];
$S->now=1735000000000;
$S->limits=['max_devices'=>3,'per_platform'=>['windows'=>1,'android'=>2]];
$G=$crypto['group_key']['group'];
$bob=ed_key(str_repeat("\x31",32));
$carol=ed_key(str_repeat("\x32",32));
$dave=ed_key(str_repeat("\x33",32));
$other=sync_envelope($alice,$G,'969798999a9b9c9d9e9fa0a1a2a3a4a5',7);   // validly signed, same position, different bytes
$push=fn(string $e)=>$call($alice,$G,'push',['batches'=>[SyncEnvelope::b64u($e)]]);
$steps=[
    'create group (alice, windows)'=>fn()=>$call($alice,$G,'group-create',['group'=>$G,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($alice['pub'])]),
    'create same group again'=>fn()=>$call($alice,$G,'group-create',['group'=>$G,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($alice['pub'])]),
    'add bob android'=>fn()=>$call($alice,$G,'devices-add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($bob['pub'])]),
    'bob (member) adds carol'=>fn()=>$call($bob,$G,'devices-add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($carol['pub'])]),
    'add carol android'=>fn()=>$call($alice,$G,'devices-add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($carol['pub'])]),
    'add dave android over cap'=>fn()=>$call($alice,$G,'devices-add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($dave['pub'])]),
    'push valid envelope'=>fn()=>$push($valid),
    'push same envelope again'=>fn()=>$push($valid),
    'push tampered envelope'=>fn()=>$push($tampered),
    'push other envelope for the same position'=>fn()=>$push($other),
    'pull from cursor 0'=>fn()=>(function () use ($call,$carol,$G) { $r=$call($carol,$G,'pull',['cursor'=>0,'limit'=>100]); return ['count'=>count($r['batches'])]+$r; })(),
    'revoke bob'=>fn()=>$call($alice,$G,'devices-revoke',['device'=>$bob['id']]),
    'revoked bob pulls'=>fn()=>$call($bob,$G,'pull',['cursor'=>0,'limit'=>100]),
    'carol pulls from cursor 0 after retention'=>function () use ($call,$carol,$G,$S,$db) {
        $S->now+=31*86400000;
        SyncRelay::purge($db,$S->now);
        return $call($carol,$G,'pull',['cursor'=>0,'limit'=>100]);
    },
];
verify(count($steps)===count($cases),'one runner per case');
foreach ($cases as $case) {
    $run=$steps[$case['step']] ?? null;
    verify($run!==null,'runner for '.$case['step']);
    try {
        $out=$run();
        verify($case['ok']===true,$case['step'].' should fail');
        foreach ($case['result'] ?? [] as $k=>$want) verify(($out[$k] ?? null)===$want,$case['step'].' '.$k.' '.json_encode($out[$k] ?? null));
    } catch (Fault $e) {
        verify($case['ok']===false && $e->getCode()===$case['status'] && $e->getMessage()===$case['code'],$case['step'].' -> '.$e->getMessage().' '.$e->getCode());
    }
}
$pulled=$call($carol,$G,'pull',['have'=>(object)[],'limit'=>100]);
verify($pulled['batches']===[] && $pulled['next_cursor']===1 && $pulled['more']===false,'after retention a vector pull continues from the head');
$S->limits=[];
echo "ok relay_cases.json (",count($cases)," steps)\n";

// ---- every route ------------------------------------------------------------------------------------------------------
$S->now=1736000000000;
$A=sync_id();
$founder=ed_key(random_bytes(32));
$phone=ed_key(random_bytes(32));
verify(fails(fn()=>$call($founder,$A,'status'),'unknown_device',403),'status needs a registered device');
$created=$call($founder,$A,'group-create',['group'=>$A,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($founder['pub'])]);
verify($created===[],'group/create');
$st=$call($founder,$A,'status');
verify(is_int($st['server_time_ms']) && $st['flags']===['min_protocol'=>1,'relay_enabled'=>true,'sync_enabled'=>true] && $st['limits']['batches_per_push']===50
    && $st['limits']['envelope_bytes']===1048576 && $st['limits']['pull_limit']===200 && $st['limits']['retention_days']===30 && $st['limits']['pair_ttl_ms']===120000,'status');
verify($call($founder,$A,'devices-add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($phone['pub'])])===[],'devices/add');
verify($call($founder,$A,'devices-add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($phone['pub'])])===[],'adding an admitted device again is a no-op');
$list=$call($phone,$A,'devices-list')['devices'];
$byId=array_column($list,null,'id');
verify(count($list)===2 && $byId[$founder['id']]===['id'=>$founder['id'],'platform'=>'windows','admin'=>true,'revoked'=>false,'last_seen_ms'=>$S->now]
    && $byId[$phone['id']]['admin']===false && $byId[$phone['id']]['platform']==='android','devices/list '.json_encode($list));
$hello=['protocol'=>1,'min_protocol'=>1,'schema'=>1,'group'=>$A,'device'=>$phone['id'],'replica'=>sync_id(),'time_ms'=>$S->now];
$h=$call($phone,$A,'hello',$hello);
verify($h['server_time_ms']===$S->now && $h['hello']['protocol']===1 && $h['hello']['schema']===1 && $h['hello']['group']===$A && $h['hello']['peer_id']==='relay'
    && $h['hello']['vector']==(object)[] && json_encode($h['hello']['vector'])==='{}','hello on an empty mailbox (vector is a JSON object)');
$R1=sync_id(); $R2=sync_id();
$e1=sync_envelope($founder,$A,$R1,1); $e2=sync_envelope($founder,$A,$R1,2); $e3=sync_envelope($phone,$A,$R2,1);
$S->onceCalls=0;
$r=$call($founder,$A,'push',['batches'=>array_map([SyncEnvelope::class,'b64u'],[$e1,$e2,$e3])]);
verify($r===['accepted'=>3,'duplicates'=>0,'rejected'=>[]] && $S->onceCalls===1,'push (the PC forwards a phone batch too) '.json_encode($r));
verify(json_encode($call($phone,$A,'hello',$hello)['hello']['vector'])===json_encode((object)array_combine(...(strcmp($R1,$R2)<0?[[$R1,$R2],[2,1]]:[[$R2,$R1],[1,2]]))),'hello vector');
$r=$call($phone,$A,'pull',['cursor'=>0,'limit'=>2]);
verify($r['batches']===[SyncEnvelope::b64u($e1),SyncEnvelope::b64u($e2)] && $r['next_cursor']===2 && $r['more']===true,'pull page 1');
$r=$call($phone,$A,'pull',['cursor'=>2,'limit'=>2]);
verify($r['batches']===[SyncEnvelope::b64u($e3)] && $r['next_cursor']===3 && $r['more']===false,'pull page 2');
$r=$call($phone,$A,'pull',['cursor'=>3]);
verify($r['batches']===[] && $r['next_cursor']===3 && $r['more']===false,'pull at the head');
$r=$call($phone,$A,'pull',['have'=>[$R1=>1],'limit'=>200]);
verify(count($r['batches'])===2 && in_array(SyncEnvelope::b64u($e2),$r['batches'],true) && in_array(SyncEnvelope::b64u($e3),$r['batches'],true) && $r['next_cursor']===3,'pull by vector');
$r=$call($phone,$A,'pull',['have'=>[$R1=>2,$R2=>1]]);
verify($r['batches']===[] && $r['more']===false && $r['next_cursor']===3,'pull by a complete vector');
$r=$call($phone,$A,'pull',['cursor'=>0,'limit'=>100000]);
verify(count($r['batches'])===3,'limit is clamped, not refused');
verify(fails(fn()=>$call($phone,$A,'pull',['cursor'=>-1]),'invalid_cursor',422) && fails(fn()=>$call($phone,$A,'pull',['cursor'=>'1']),'invalid_cursor',422)
    && fails(fn()=>$call($phone,$A,'pull',['have'=>['nope'=>1]]),'invalid_cursor',422),'bad cursors');
$call($phone,$A,'ack',['cursor'=>2]);
$ackOf=fn(array $k)=>(int)$db->one('SELECT ack_cursor FROM sync_devices d JOIN sync_groups g ON g.id=d.grp WHERE g.gid=? AND d.device=?',[$A,$k['id']])['ack_cursor'];
verify($ackOf($phone)===2,'ack');
$call($phone,$A,'ack',['cursor'=>1]); $call($phone,$A,'ack',['cursor'=>99]);
verify($ackOf($phone)===2,'ack never goes back and never beyond the head');
verify(fails(fn()=>$call($phone,$A,'ack',['cursor'=>'x']),'invalid_cursor',422),'ack needs a number');
// snapshot: one part
$snap=sync_envelope($founder,$A,$R1,3,'s',random_bytes(3000));
verify($call($founder,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u($snap),'cursor'=>3])===['complete'=>true,'received'=>1],'snapshot/put');
$g=$call($phone,$A,'snapshot-get');
verify($g['snapshot']===SyncEnvelope::b64u($snap) && $g['cursor']===3 && $g['parts']===1 && $g['sha256']===hash('sha256',$snap),'snapshot/get');
$older=sync_envelope($founder,$A,$R1,3,'s');
$call($founder,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u($older),'cursor'=>2]);
verify($call($phone,$A,'snapshot-get')['snapshot']===SyncEnvelope::b64u($snap),'an older snapshot never replaces a newer one');
verify(fails(fn()=>$call($founder,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u(sync_envelope($founder,$A,$R1,3,'b')),'cursor'=>3]),'bad_envelope',422),'batch type refused as snapshot');
verify(fails(fn()=>$call($founder,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u(sync_envelope($phone,$A,$R2,3,'s')),'cursor'=>3]),'bad_envelope',422),'author must be the caller');
verify(fails(fn()=>$call($founder,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u(sync_envelope($founder,sync_id(),$R1,3,'s')),'cursor'=>3]),'bad_envelope',422),'snapshot of another group');
verify(fails(fn()=>$call($founder,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u(sync_envelope($founder,$A,$R1,3,'s')),'cursor'=>4]),'invalid_cursor',422),'cursor beyond the head');
verify((int)$db->one('SELECT count(*) n FROM sync_uploads WHERE done=0')['n']===0,'refused uploads leave nothing staged');
// snapshot: several parts (contract 8.5), with small parts so the test stays light
$S->limits=['snapshot_part_bytes'=>16384];
$big=sync_envelope($founder,$A,$R1,3,'s',random_bytes(48000));
$chunks=str_split($big,16384);
verify(count($chunks)===4,'four parts');
$putPart=fn(int $i,?string $sha=null)=>$call($founder,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u($chunks[$i]),'cursor'=>3,'part'=>$i,'parts'=>count($chunks),'sha256'=>$sha ?? hash('sha256',$big)]);
verify($putPart(2)===['complete'=>false,'received'=>1] && $putPart(0)===['complete'=>false,'received'=>2] && $putPart(0)['received']===2,'parts in any order, retries are idempotent');
verify($putPart(3)['complete']===false,'not complete yet');
verify($putPart(1)===['complete'=>true,'received'=>4],'last part completes and verifies');
verify(fails(fn()=>$call($phone,$A,'snapshot-get'),'too_large',413),'a multi-part snapshot is fetched by part');
$joined='';
for ($i=0;$i<count($chunks);$i++) { $got=$call($phone,$A,'snapshot-get',['part'=>$i]); verify($got['parts']===4 && $got['part']===$i && $got['cursor']===3,'part meta'); $joined.=SyncEnvelope::unb64u($got['snapshot']); }
verify($joined===$big,'parts reassemble to the snapshot');
verify(fails(fn()=>$call($phone,$A,'snapshot-get',['part'=>4]),'invalid_input',422),'part out of range');
$badSha=str_repeat('0',64);
for ($i=0;$i<3;$i++) $putPart($i,$badSha);
verify(fails(fn()=>$putPart(3,$badSha),'bad_envelope',422) && (int)$db->one('SELECT count(*) n FROM sync_uploads WHERE done=0')['n']===0,'wrong sha256 is refused and the staging dropped');
verify(fails(fn()=>$call($founder,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u(str_repeat('x',16385)),'cursor'=>3,'part'=>0,'parts'=>2,'sha256'=>$badSha]),'too_large',413),'part above the part size');
verify(fails(fn()=>$call($founder,$A,'snapshot-put',['snapshot'=>'AA','cursor'=>3,'part'=>0,'parts'=>17,'sha256'=>$badSha]),'invalid_input',422),'at most 16 parts');
$S->limits=[];
// revocation: self-unlink, the device is refused, its batches too, its snapshot is gone
$tablet=ed_key(random_bytes(32));
$call($founder,$A,'devices-add',['admin'=>true,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($tablet['pub'])]);
$tsnap=sync_envelope($tablet,$A,sync_id(),1,'s');
$call($tablet,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u($tsnap),'cursor'=>3]);
verify($call($phone,$A,'snapshot-get')['snapshot']===SyncEnvelope::b64u($tsnap),'snapshot by the tablet');
$late=sync_envelope($tablet,$A,sync_id(),1);
verify(fails(fn()=>$call($phone,$A,'devices-revoke',['device'=>$tablet['id']]),'not_admin',403),'a member cannot revoke another device');
verify($call($tablet,$A,'devices-revoke',['device'=>$tablet['id']])===[],'a device can unlink itself');
verify($call($phone,$A,'snapshot-get')===['snapshot'=>null,'cursor'=>null],'snapshot of a revoked author is not handed out');
verify(fails(fn()=>$call($tablet,$A,'hello',$hello),'device_revoked',403),'revoked device refused');
verify($call($founder,$A,'push',['batches'=>[SyncEnvelope::b64u($late)]])['rejected']===['device_revoked'],'batches of a revoked author are refused');
verify(fails(fn()=>$call($founder,$A,'devices-add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($tablet['pub'])]),'device_revoked',409),'a revoked device cannot be re-added');
verify(fails(fn()=>$call($founder,$A,'devices-revoke',['device'=>sync_id()]),'unknown_device',404),'revoke of an unknown device');
verify($call($founder,$A,'devices-revoke',['device'=>$tablet['id']])===[],'revoke is idempotent');
verify(fails(fn()=>$call($founder,$A,'devices-add',['admin'=>false,'platform'=>'linux2','sign_pub'=>SyncEnvelope::b64u(ed_key(random_bytes(32))['pub'])]),'invalid_input',422),'unknown platform');
echo "ok every route\n";

// ---- push rules -------------------------------------------------------------------------------------------------------
$r=$call($founder,$A,'push',['batches'=>['not base64!','AAAA',SyncEnvelope::b64u(sync_envelope($founder,sync_id(),$R1,9)),SyncEnvelope::b64u(sync_envelope($founder,$A,$R1,9,'s')),
    SyncEnvelope::b64u(sync_envelope(ed_key(random_bytes(32)),$A,sync_id(),1))]]);
verify($r===['accepted'=>0,'duplicates'=>0,'rejected'=>['bad_envelope','bad_envelope','group_mismatch','group_mismatch','unknown_device']],'push rejections '.json_encode($r));
$S->limits=['envelope_bytes'=>200];
verify($call($founder,$A,'push',['batches'=>[SyncEnvelope::b64u(sync_envelope($founder,$A,$R1,9))]])['rejected']===['too_large'],'envelope above the size limit');
$S->limits=['push_bytes'=>300];
verify(fails(fn()=>$call($founder,$A,'push',['batches'=>[SyncEnvelope::b64u(sync_envelope($founder,$A,$R1,9)),SyncEnvelope::b64u(sync_envelope($founder,$A,$R1,10))]]),'too_large',413),'push bytes above 6 MiB');
$S->limits=[];
verify(fails(fn()=>$call($founder,$A,'push',['batches'=>array_fill(0,51,'AAAA')]),'too_large',413),'more than 50 envelopes');
verify(fails(fn()=>$call($founder,$A,'push',str_repeat(' ',SyncRelay::BODY_LARGE+1)),'too_large',413),'body above the sync limit');
verify(fails(fn()=>$call($founder,$A,'hello',str_repeat(' ',SyncRelay::BODY_SMALL+1)),'too_large',413),'small routes keep a small limit');
verify(fails(fn()=>$call($founder,$A,'push','[1]'),'invalid_json',400) && fails(fn()=>$call($founder,$A,'push',['batches'=>'x']),'invalid_input',422),'push body shape');
// group quota: per group, then per app
$db->query('INSERT INTO sync_settings(pid,app,retention_days,group_quota_mb,app_quota_mb,updated) VALUES(?,?,30,16,16,0)',[$pid,'books']);
$db->query("UPDATE sync_groups SET used_bytes=16*1048576-10 WHERE gid=?",[$A]);
verify($call($founder,$A,'push',['batches'=>[SyncEnvelope::b64u(sync_envelope($founder,$A,$R1,9))]])['rejected']===['group_quota'],'group quota');
$db->query("UPDATE sync_groups SET used_bytes=0 WHERE gid=?",[$A]);
$db->query("UPDATE sync_groups SET used_bytes=16*1048576 WHERE gid=?",[$G]);
verify($call($founder,$A,'push',['batches'=>[SyncEnvelope::b64u(sync_envelope($founder,$A,$R1,9))]])['rejected']===['group_quota'],'app quota counts every group of the app');
verify(fails(fn()=>$call($founder,$A,'snapshot-put',['snapshot'=>SyncEnvelope::b64u(sync_envelope($founder,$A,$R1,3,'s')),'cursor'=>3]),'group_quota',409),'snapshots count toward the app quota');
$db->query("UPDATE sync_groups SET used_bytes=(SELECT coalesce(sum(size),0) FROM sync_entries e WHERE e.grp=sync_groups.id)");
$db->query('DELETE FROM sync_settings');
echo "ok push rules and quotas\n";

// ---- signature, replay, time, rate limits ---------------------------------------------------------------------------
$body='{}';
$hh=sync_headers($phone,$A,$path('devices-list'),$body,$S->now);
verify(count($call(null,'','devices-list',$body,['headers'=>$hh])['devices'])===3,'signed list');
verify(fails(fn()=>$call(null,'','devices-list',$body,['headers'=>$hh]),'replayed_request',401),'replayed nonce');
verify(fails(fn()=>$call(null,'','devices-list',$body,['headers'=>['x-sync-signature'=>SyncEnvelope::b64u(str_repeat("\1",64))]+sync_headers($phone,$A,$path('devices-list'),$body,$S->now)]),'bad_signature',401),'bad signature');
verify(fails(fn()=>$call(null,'','devices-list',$body,['headers'=>sync_headers($phone,$A,$path('devices-list','other'),$body,$S->now)]),'bad_signature',401),'path is signed');
verify(fails(fn()=>$call($phone,$A,'devices-list',[],['ts'=>$S->now-300001]),'clock_skew',401),'stale timestamp');
verify(fails(fn()=>$call($phone,$A,'devices-list',[],['nonce'=>SyncEnvelope::b64u(random_bytes(15))]),'bad_signature',401),'nonce must be 16 bytes');
verify(fails(fn()=>$call(ed_key(random_bytes(32)),$A,'group-create',['group'=>$A,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($founder['pub'])]),'bad_signature',401),'group/create must be signed by the key in the body');
verify(fails(fn()=>$call($founder,$A,'group-create',['group'=>sync_id(),'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($founder['pub'])]),'group_mismatch',422),'group/create header and body agree');
$rl=ed_key(random_bytes(32));
$call($founder,$A,'devices-add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($rl['pub'])]);
$S->limits=['device_per_minute'=>2];
$call($rl,$A,'devices-list'); $call($rl,$A,'devices-list');
try { $call($rl,$A,'devices-list'); verify(false,'rate limit'); } catch (Fault $e) { verify($e->getMessage()==='rate_limited' && $e->getCode()===429 && ($e->details['retry_after'] ?? 0)>0,'429 rate_limited with Retry-After'); }
$S->limits=['group_per_minute'=>1];
$B0=sync_id(); $f0=ed_key(random_bytes(32));
$call($f0,$B0,'group-create',['group'=>$B0,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($f0['pub'])]);
$call($f0,$B0,'devices-list');
verify(fails(fn()=>$call($f0,$B0,'devices-list'),'rate_limited',429),'per-group limit');
$S->limits=['creates_per_day'=>1];
$inst=['installation'=>str_repeat('c',64)];
$call($f1=ed_key(random_bytes(32)),$g1=sync_id(),'group-create',['group'=>$g1,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($f1['pub'])],$inst);
verify(fails(fn()=>$call($f2=ed_key(random_bytes(32)),$g2=sync_id(),'group-create',['group'=>$g2,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($f2['pub'])],$inst),'rate_limited',429),'group creations per installation and day');
$S->limits=[];
echo "ok signature, replay, time, rate limits\n";

// ---- kill switches and licence --------------------------------------------------------------------------------------
foreach ([[['sync_enabled'=>false,'relay_enabled'=>true,'min_protocol'=>1],'sync_disabled',503],[['sync_enabled'=>true,'relay_enabled'=>false,'min_protocol'=>1],'relay_disabled',503],
    [['sync_enabled'=>true,'relay_enabled'=>true,'min_protocol'=>2],'protocol_mismatch',422],[['sync_enabled'=>true,'relay_enabled'=>true,'min_protocol'=>null],'protocol_mismatch',422]] as [$flags,$code,$status]) {
    foreach (['push'=>['batches'=>[]],'pull'=>['cursor'=>0],'hello'=>$hello,'devices-list'=>[],'snapshot-get'=>[],'ack'=>['cursor'=>0],'devices-revoke'=>['device'=>$phone['id']]] as $part=>$b) {
        verify(fails(fn()=>$call($phone,$A,$part,$b,['flags'=>$flags]),$code,$status),$code.' on '.$part);
    }
    verify(fails(fn()=>$call(null,'','pair-post',['rendezvous'=>sync_id(),'slot'=>'req','box'=>'AAAA'],['flags'=>$flags]),$code,$status),$code.' on pairing');
    verify(fails(fn()=>$call(null,'','pair-get',['rendezvous'=>sync_id(),'slot'=>'req'],['flags'=>$flags]),$code,$status),$code.' on pairing read');
    verify(fails(fn()=>$call($f3=ed_key(random_bytes(32)),$g3=sync_id(),'group-create',['group'=>$g3,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($f3['pub'])],['flags'=>$flags]),$code,$status),$code.' on group/create');
    $s=$call($phone,$A,'status',[],['flags'=>$flags]);
    verify($s['flags']['sync_enabled']===$flags['sync_enabled'],'status still reports the switches');
}
try { $call($phone,$A,'push',['batches'=>[]],['flags'=>['sync_enabled'=>false,'relay_enabled'=>true,'min_protocol'=>1]]); } catch (Fault $e) { verify(($e->details['retry_after'] ?? 0)===3600,'a switched-off relay asks clients to come back later'); }
verify(fails(fn()=>$call($phone,$A,'hello',['min_protocol'=>2]+$hello),'protocol_mismatch',422),'client too new');
verify(fails(fn()=>$call($phone,$A,'hello',['protocol'=>0]+$hello),'protocol_mismatch',422),'client too old');
verify(fails(fn()=>$call($phone,$A,'hello',['schema'=>2]+$hello),'schema_mismatch',422),'schema mismatch');
verify(fails(fn()=>$call($phone,$A,'hello',['group'=>sync_id()]+$hello),'group_mismatch',422),'hello for another group');
$S->licence=false;
verify(fails(fn()=>$call($phone,$A,'hello',$hello),'licence_required',402),'licence checked on hello');
verify(fails(fn()=>$call($founder,$A,'devices-add',['admin'=>false,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u(ed_key(random_bytes(32))['pub'])]),'licence_required',402),'licence checked on devices/add');
$f4=ed_key(random_bytes(32)); $g4=sync_id();
verify(fails(fn()=>$call($f4,$g4,'group-create',['group'=>$g4,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($f4['pub'])]),'licence_required',402),'licence checked on group/create');
verify(!$db->one('SELECT 1 FROM sync_groups WHERE gid=?',[$g4]),'no group without a licence');
verify(is_array($call($phone,$A,'pull',['cursor'=>0])),'pull is not licence-gated (contract 11: create, add, hello)');
$S->licence=true;
echo "ok kill switches and licence\n";

// ---- IDOR: devices of one group never reach another; apps are separate --------------------------------------------------
$B=sync_id(); $other1=ed_key(random_bytes(32));
$call($other1,$B,'group-create',['group'=>$B,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($other1['pub'])]);
$eB=sync_envelope($other1,$B,sync_id(),1);
$call($other1,$B,'push',['batches'=>[SyncEnvelope::b64u($eB)]]);
$call($other1,$B,'snapshot-put',['snapshot'=>SyncEnvelope::b64u(sync_envelope($other1,$B,sync_id(),1,'s')),'cursor'=>1]);
foreach (['pull'=>['cursor'=>0],'push'=>['batches'=>[]],'devices-list'=>[],'snapshot-get'=>[],'hello'=>['group'=>$B]+$hello,'ack'=>['cursor'=>1],'devices-add'=>['admin'=>true,'platform'=>'android','sign_pub'=>SyncEnvelope::b64u($phone['pub'])],'devices-revoke'=>['device'=>$other1['id']],'status'=>[]] as $part=>$b) {
    verify(fails(fn()=>$call($founder,$B,$part,$b),'unknown_device',403),'group A device with group B header: '.$part);
}
verify($call($founder,$A,'push',['batches'=>[SyncEnvelope::b64u($eB)]])['rejected']===['group_mismatch'],'group B envelope pushed into group A');
verify($call($founder,$A,'push',['batches'=>[SyncEnvelope::b64u(sync_envelope($other1,$A,sync_id(),1))]])['rejected']===['unknown_device'],'group B author in group A');
verify(!in_array(SyncEnvelope::b64u($eB),$call($founder,$A,'pull',['cursor'=>0])['batches'],true),'group A never pulls group B entries');
verify(fails(fn()=>$call($founder,$A,'devices-revoke',['device'=>$other1['id']]),'unknown_device',404),'group A admin cannot revoke a device of group B');
verify(count($call($other1,$B,'devices-list')['devices'])===1 && $call($other1,$B,'pull',['cursor'=>0])['batches']===[SyncEnvelope::b64u($eB)],'group B untouched');
verify($call($founder,$A,'snapshot-get')['snapshot']!==$call($other1,$B,'snapshot-get')['snapshot'],'snapshots stay in their group');
verify(fails(fn()=>$call($founder,$A,'devices-list',[],['app'=>'vectors']),'unknown_device',403),'same device, other app: unknown');
$call($founder,$A,'group-create',['group'=>$A,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($founder['pub'])],['app'=>'vectors']);
verify(count($call($founder,$A,'devices-list',[],['app'=>'vectors'])['devices'])===1 && count($call($founder,$A,'devices-list')['devices'])===4,'the same group id in two apps is two separate groups');
echo "ok cross-group and cross-app access\n";

// ---- pairing ------------------------------------------------------------------------------------------------------------
$rv=sync_id();
$box=random_bytes(300);
verify($call(null,'','pair-post',['rendezvous'=>$rv,'slot'=>'req','box'=>SyncEnvelope::b64u($box)])===[],'pair/post req');
verify(fails(fn()=>$call(null,'','pair-post',['rendezvous'=>$rv,'slot'=>'req','box'=>'AAAA']),'pairing_slot_used',409),'slot is write-once');
verify($call(null,'','pair-get',['rendezvous'=>$rv,'slot'=>'req'])['box']===SyncEnvelope::b64u($box) && $call(null,'','pair-get',['rendezvous'=>$rv,'slot'=>'req'])['box']!==null,'req can be read while it lives');
verify($call(null,'','pair-get',['rendezvous'=>$rv,'slot'=>'acc'])===['box'=>null],'no answer yet');
$call(null,'','pair-post',['rendezvous'=>$rv,'slot'=>'acc','box'=>SyncEnvelope::b64u('answer')]);
verify($call(null,'','pair-get',['rendezvous'=>$rv,'slot'=>'acc'])['box']===SyncEnvelope::b64u('answer') && $call(null,'','pair-get',['rendezvous'=>$rv,'slot'=>'acc'])['box']===null,'the answer is read once');
verify($call(null,'','pair-get',['rendezvous'=>$rv,'slot'=>'req'],['app'=>'vectors'])['box']===null,'slots are per app');
$S->now+=120001;
verify($call(null,'','pair-get',['rendezvous'=>$rv,'slot'=>'req'])['box']===null,'slots expire after 2 minutes');
verify($call(null,'','pair-post',['rendezvous'=>$rv,'slot'=>'req','box'=>'AAAA'])===[],'an expired slot can be used again');
verify(fails(fn()=>$call(null,'','pair-post',['rendezvous'=>'xyz','slot'=>'req','box'=>'AAAA']),'invalid_pairing',422)
    && fails(fn()=>$call(null,'','pair-post',['rendezvous'=>sync_id(),'slot'=>'other','box'=>'AAAA']),'invalid_pairing',422)
    && fails(fn()=>$call(null,'','pair-post',['rendezvous'=>sync_id(),'slot'=>'req','box'=>SyncEnvelope::b64u(random_bytes(8193))]),'invalid_pairing',422)
    && fails(fn()=>$call(null,'','pair-get',['rendezvous'=>sync_id()]),'invalid_pairing',422),'invalid pairing input');
$S->limits=['pair_slots'=>2];
$db->query('DELETE FROM sync_pairs');
$call(null,'','pair-post',['rendezvous'=>sync_id(),'slot'=>'req','box'=>'AAAA']);
$call(null,'','pair-post',['rendezvous'=>sync_id(),'slot'=>'req','box'=>'AAAA']);
verify(fails(fn()=>$call(null,'','pair-post',['rendezvous'=>sync_id(),'slot'=>'req','box'=>'AAAA']),'rate_limited',429),'slot flooding is capped per app');
$S->limits=['pair_per_minute'=>1];
$flood=sync_id();
$call(null,'','pair-post',['rendezvous'=>$flood,'slot'=>'req','box'=>'AAAA']);
verify(fails(fn()=>$call(null,'','pair-post',['rendezvous'=>$flood,'slot'=>'acc','box'=>'AAAA']),'rate_limited',429),'per rendezvous limit');
$S->limits=['pair_client_per_minute'=>1];
$call(null,'','pair-post',['rendezvous'=>sync_id(),'slot'=>'req','box'=>'AAAA'],['installation'=>str_repeat('d',64)]);
verify(fails(fn()=>$call(null,'','pair-post',['rendezvous'=>sync_id(),'slot'=>'req','box'=>'AAAA'],['installation'=>str_repeat('d',64)]),'rate_limited',429),'per installation key limit');
$S->limits=[];
$db->query('DELETE FROM sync_pairs');
// Real races: several processes claim the same slot, and several read the same answer, at the same moment.
$worker=$root.'race-worker.php';
file_put_contents($worker,'<?php
require '.var_export(__DIR__.'/../api.almhdy24.com/vendor/autoload.php',true).';
[$_,$root,$pid,$op,$rv,$go]=$argv;
$db=App\Cloud\SyncDb::open($root);
$r=new App\Cloud\SyncRelay($db,$pid,"books",["root"=>$root,"secret"=>"s","flags"=>["sync_enabled"=>true,"relay_enabled"=>true,"min_protocol"=>1],"licence"=>fn()=>true,"installation"=>bin2hex(random_bytes(32)),"ip"=>"x","now"=>fn()=>(int)floor(microtime(true)*1000)]);
while (!is_file($go)) usleep(500);
try {
    $out=$op==="post" ? $r->handle("pair-post","/x",[],json_encode(["rendezvous"=>$rv,"slot"=>"acc","box"=>App\Cloud\SyncEnvelope::b64u(random_bytes(40))])) : $r->handle("pair-get","/x",[],json_encode(["rendezvous"=>$rv,"slot"=>"acc"]));
    echo $op==="post" ? "won" : ($out["box"]===null ? "empty" : "got");
} catch (App\Cloud\Fault $e) { echo $e->getMessage(); }
');
$race=function (string $op,string $rv,int $n) use ($worker,$root,$pid): array {
    $go=$root.'go-'.bin2hex(random_bytes(4));
    $procs=[];
    for ($i=0;$i<$n;$i++) $procs[]=proc_open([PHP_BINARY,$worker,$root,$pid,$op,$rv,$go],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i]);
    usleep(300000);
    touch($go);
    $out=[];
    foreach ($procs as $i=>$proc) { $out[]=trim(stream_get_contents($pipes[$i][1])).trim(stream_get_contents($pipes[$i][2])); proc_close($proc); }
    sort($out);
    return array_count_values($out);
};
$rvRace=sync_id();
$res=$race('post',$rvRace,6);
verify(($res['won'] ?? 0)===1 && ($res['pairing_slot_used'] ?? 0)===5,'six concurrent writers: exactly one wins '.json_encode($res));
$res=$race('get',$rvRace,6);
verify(($res['got'] ?? 0)===1 && ($res['empty'] ?? 0)===5,'six concurrent readers of the answer: exactly one gets it '.json_encode($res));
echo "ok pairing (write-once, read-once, expiry, flooding, races)\n";

// ---- retention, floor and purge ---------------------------------------------------------------------------------------
$C=sync_id(); $fc=ed_key(random_bytes(32)); $rc=sync_id();
$S->now=1737000000000;
$call($fc,$C,'group-create',['group'=>$C,'platform'=>'windows','sign_pub'=>SyncEnvelope::b64u($fc['pub'])]);
$old=[sync_envelope($fc,$C,$rc,1),sync_envelope($fc,$C,$rc,2)];
$call($fc,$C,'push',['batches'=>array_map([SyncEnvelope::class,'b64u'],$old)]);
$S->now+=20*86400000;
$new=sync_envelope($fc,$C,$rc,3);
$call($fc,$C,'push',['batches'=>[SyncEnvelope::b64u($new)]]);
$S->now+=11*86400000;   // the first two are 31 days old, the third 11 days
$purged=SyncRelay::purge($db,$S->now,fn()=>true);
$gc=$db->one('SELECT floor,used_bytes,next_cursor FROM sync_groups WHERE gid=? AND app=?',[$C,'books']);
verify($gc['floor']===2 && $gc['used_bytes']===strlen($new) && $gc['next_cursor']===4,'floor rises to the newest dropped cursor '.json_encode($gc));
verify(fails(fn()=>$call($fc,$C,'pull',['cursor'=>0]),'cursor_expired',410) && fails(fn()=>$call($fc,$C,'pull',['cursor'=>1]),'cursor_expired',410),'below the floor: 410');
verify($call($fc,$C,'pull',['cursor'=>2])['batches']===[SyncEnvelope::b64u($new)],'at the floor: continues');
$r=$call($fc,$C,'pull',['have'=>(object)[]]);
verify($r['batches']===[SyncEnvelope::b64u($new)] && $r['next_cursor']===3,'by vector after a retention miss');
verify($call($fc,$C,'push',['batches'=>[SyncEnvelope::b64u($old[0])]])===['accepted'=>1,'duplicates'=>0,'rejected'=>[]],'a dropped position can be pushed again (it is gone from the relay)');
$db->query('INSERT INTO sync_settings(pid,app,retention_days,group_quota_mb,app_quota_mb,updated) VALUES(?,?,1,256,512,0)',[$pid,'books']);
$S->now+=2*86400000;
SyncRelay::purge($db,$S->now,fn()=>true);
verify((int)$db->one('SELECT count(*) n FROM sync_entries e JOIN sync_groups g ON g.id=e.grp WHERE g.gid=? AND g.app=?',[$C,'books'])['n']===0,'the owner retention setting applies');
$db->query('DELETE FROM sync_settings');
$again=SyncRelay::purge($db,$S->now,fn()=>true);
verify($again['entries']===0 && $again['groups']===0,'purge is idempotent');
// abandoned uploads, expired slots and nonces, orphan groups
$db->query('INSERT INTO sync_uploads(grp,device,sha256,cursor,parts,size,started) VALUES(1,?,?,0,2,10,?)',[$fc['id'],str_repeat('0',64),$S->now-3600001]);
$db->query("INSERT INTO sync_parts(upload,idx,body) VALUES(last_insert_rowid(),0,'x')");
$db->query('INSERT INTO sync_pairs(pid,app,rendezvous,slot,box,at) VALUES(?,?,?,?,?,?)',[$pid,'books',sync_id(),'req','x',$S->now-120001]);
$db->query('INSERT INTO sync_nonces(scope,device,nonce,at) VALUES(?,?,?,?)',['s','d','n',$S->now-600001]);
$db->query('INSERT INTO sync_nonces(scope,device,nonce,at) VALUES(?,?,?,?)',['s','d','fresh',$S->now-1000]);
$r=SyncRelay::purge($db,$S->now,fn()=>true);
verify($r['uploads']===1 && $r['pairs']===1 && $r['nonces']>=1 && $db->one("SELECT 1 FROM sync_nonces WHERE nonce='fresh'") && !$db->one("SELECT 1 FROM sync_nonces WHERE nonce='n'"),'expired uploads, slots and nonces');
verify((int)$db->one('SELECT count(*) n FROM sync_parts')['n']===(int)$db->one('SELECT count(*) n FROM sync_parts p JOIN sync_uploads u ON u.id=p.upload')['n'],'no orphan parts');
try { SyncRelay::purge($db,$S->now,function () { throw new RuntimeException('console down'); }); verify(false); } catch (RuntimeException) {}
verify((int)$db->one("SELECT count(*) n FROM sync_groups WHERE app='vectors'")['n']===2,'no group is deleted when the console cannot answer');
$r=SyncRelay::purge($db,$S->now,fn(string $p,string $a)=>$a!=='vectors');
verify($r['groups']===2 && !$db->one("SELECT 1 FROM sync_groups WHERE app='vectors'") && $db->one("SELECT 1 FROM sync_groups WHERE app='books'"),'groups of a removed app are deleted, others kept');
verify((int)$db->one('SELECT count(*) n FROM sync_devices WHERE grp NOT IN (SELECT id FROM sync_groups)')['n']===0
    && (int)$db->one('SELECT count(*) n FROM sync_entries WHERE grp NOT IN (SELECT id FROM sync_groups)')['n']===0,'nothing left behind');
echo "ok retention, floor and purge\n";

// ---- owner actions ----------------------------------------------------------------------------------------------------
$stats=$projects->handle('sync-stats',['project'=>'shop','env'=>'prod','app'=>'books']);
$json=json_encode($stats);
verify($stats['totals']['groups']>=4 && $stats['scope']['app']===true && $stats['scope']['keys']===1 && $stats['crypto']===Ed25519::backend(),'sync-stats totals and scope');
foreach ($db->rows("SELECT gid FROM sync_groups") as $g) verify(!str_contains($json,$g['gid']),'only truncated group ids are shown');
foreach ($db->rows("SELECT device FROM sync_devices") as $d) verify(!str_contains($json,$d['device']),'no device ids are shown');
verify(strlen($stats['groups'][0]['id'])===8 && is_int($stats['groups'][0]['ref']),'group rows: truncated id and a reference');
verify($stats['switches']['effective']===['sync_enabled'=>false,'relay_enabled'=>false,'min_protocol'=>1],'switches off by default (missing = off)');
verify(fails(fn()=>$projects->handle('sync-settings',$base()+['app'=>'books','retention_days'=>0,'group_quota_mb'=>256,'app_quota_mb'=>512]),'invalid_limit'),'retention range');
verify(fails(fn()=>$projects->handle('sync-settings',$base()+['app'=>'books','retention_days'=>30,'group_quota_mb'=>512,'app_quota_mb'=>256]),'invalid_sync_settings'),'app quota at least the group quota');
verify(fails(fn()=>$projects->handle('sync-settings',['project'=>'shop','env'=>'prod','version'=>0,'app'=>'books','retention_days'=>7,'group_quota_mb'=>64,'app_quota_mb'=>128]),'stale',409),'stale version');
$audits=fn()=>array_column($control->rows("SELECT action FROM audit WHERE pid=? AND action LIKE 'sync-%' ORDER BY id",[$pid]),'action');
$out=$projects->handle('sync-settings',$base()+['app'=>'books','retention_days'=>7,'group_quota_mb'=>64,'app_quota_mb'=>128]);
verify($out['settings']===['retention_days'=>7,'group_quota_mb'=>64,'app_quota_mb'=>128] && $audits()===['sync-settings'],'sync-settings saved and audited');
// switches: a draft edit that is not published must stay unpublished
$projects->handle('draft',$base()+['draft'=>[['key'=>'banner','type'=>'boolean','default'=>true,'rules'=>[]]]]);
$rev=$projects->find('shop','prod')['revision'];
$out=$projects->handle('sync-switches',$base()+['app'=>'books','sync_enabled'=>true,'sync_relay_enabled'=>true,'sync_min_protocol'=>1]);
$pp=$projects->find('shop','prod');
$live=json_decode($projects->published($pp),true);
$keys=array_column($live,'default','key');
verify($out['effective']===['sync_enabled'=>true,'relay_enabled'=>true,'min_protocol'=>1] && $pp['revision']===$rev+1,'switches published in one step');
verify($keys===['sync_enabled'=>true,'sync_relay_enabled'=>true,'sync_min_protocol'=>1],'only the three switches were published '.json_encode($keys));
verify(array_column(json_decode($pp['draft'],true),'default','key')===['banner'=>true,'sync_enabled'=>true,'sync_relay_enabled'=>true,'sync_min_protocol'=>1],'draft keeps its edit and gets the switches');
verify(SyncAdmin::effective($pid,$projects->published($pp),$books)===['sync_enabled'=>true,'relay_enabled'=>true,'min_protocol'=>1],'the relay reads what was published');
$projects->handle('sync-switches',$base()+['app'=>'books','sync_enabled'=>false,'sync_relay_enabled'=>true,'sync_min_protocol'=>1]);
verify(SyncAdmin::effective($pid,$projects->published($projects->find('shop','prod')),$books)['sync_enabled']===false,'switching off takes effect at once');
verify($audits()===['sync-settings','sync-switches','sync-switches'],'switches audited');
verify(fails(fn()=>$projects->handle('sync-switches',$base()+['app'=>'books','sync_enabled'=>'yes','sync_relay_enabled'=>true,'sync_min_protocol'=>1]),'invalid_input'),'switch types');
$projects->handle('draft',$base()+['draft'=>[['key'=>'sync_enabled','type'=>'string','default'=>'on','rules'=>[]]]]);
verify(fails(fn()=>$projects->handle('sync-switches',$base()+['app'=>'books','sync_enabled'=>true,'sync_relay_enabled'=>true,'sync_min_protocol'=>1]),'flag_type_conflict',409),'a key with another type is not overwritten');
verify(SyncAdmin::effective($pid,'[{"key":"sync_enabled","type":"string","default":"true","rules":[]},{"key":"sync_relay_enabled","type":"boolean","default":true,"rules":[]}]',$books)['sync_enabled']===false,'only a real true turns sync on');
verify(SyncAdmin::effective($pid,'[{"key":"sync_min_protocol","type":"number","default":1.5,"rules":[]}]',$books)['min_protocol']===null,'a fractional minimum protocol is invalid (fail closed)');
// group delete: password at the owner gate, then scoped to the app
$ref=(int)$db->one('SELECT id FROM sync_groups WHERE gid=? AND app=?',[$A,'books'])['id'];
$auth=['hash'=>Passwords::hash('owner-password-1'),'secret'=>'JBSWY3DPEHPK3PXP','sign'=>$secret];
$token='t'.bin2hex(random_bytes(8)); $_COOKIE['ec_preview']=$token;
$control->query('INSERT INTO sessions VALUES(?,?,?,?,?)',[hash('sha256',$token),time(),time(),time()+3600,3600]);
$owner=new Owner($control,$auth,true);
verify(fails(fn()=>$owner->handle('sync-group-delete',['app'=>'books','ref'=>$ref]),'credentials',403),'group delete asks for the owner password');
verify($owner->handle('sync-group-delete',['app'=>'books','ref'=>$ref,'password'=>'owner-password-1'])===null,'right password passes the owner gate');
verify($owner->handle('sync-switches',[])===null && $owner->handle('sync-stats',[])===null,'switches and stats need only the session');
verify(fails(fn()=>$projects->handle('sync-group-delete',$base()+['app'=>'vectors','ref'=>$ref]),'not_found',404),'a group of another app cannot be deleted through this app');
verify(fails(fn()=>$projects->handle('sync-group-delete',$base()+['app'=>'books','ref'=>'1']),'invalid_input'),'ref must be a number');
$projects->handle('sync-group-delete',$base()+['app'=>'books','ref'=>$ref]);
verify(!$db->one('SELECT 1 FROM sync_groups WHERE id=?',[$ref]) && !$db->one('SELECT 1 FROM sync_devices WHERE grp=?',[$ref]) && !$db->one('SELECT 1 FROM sync_entries WHERE grp=?',[$ref])
    && !$db->one('SELECT 1 FROM sync_snapshots WHERE grp=?',[$ref]) && !$db->one('SELECT 1 FROM sync_uploads WHERE grp=?',[$ref]),'group deleted with everything in it');
verify(fails(fn()=>$call($founder,$A,'devices-list'),'unknown_device',403),'devices of a deleted group are unknown');
verify(array_slice($audits(),-1)===['sync-group-delete'],'delete audited');
echo "ok owner actions\n";

// ---- migrations -------------------------------------------------------------------------------------------------------
verify($db->version()===SyncDb::latest() && SyncDb::latest()===1,'schema version');
$tables=array_column($db->rows("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name"),'name');
verify(!array_filter($tables,fn($t)=>!str_starts_with($t,'sync_')),'every table is prefixed sync_ '.json_encode($tables));
$count=fn(SyncDb $d)=>(int)$d->one('SELECT count(*) n FROM sync_groups')['n'];
$n=$count($db);
$again=SyncDb::open($root);
verify($again->version()===1 && $count($again)===$n,'opening again changes nothing');
$fresh=sys_get_temp_dir().'/syncfresh'.bin2hex(random_bytes(4)).'/';mkdir($fresh,0700);
$f=SyncDb::open($fresh);
verify($f->version()===1 && $f->one('PRAGMA auto_vacuum')['auto_vacuum']===2 && (fileperms($fresh.'sync.sqlite')&0777)===0600,'fresh database: schema, incremental vacuum, mode 0600');
// An interrupted older file (tables half made, version 0) is completed, and its rows kept.
$half=sys_get_temp_dir().'/synchalf'.bin2hex(random_bytes(4)).'/';mkdir($half,0700);
$pdo=new PDO('sqlite:'.$half.'sync.sqlite');
$pdo->exec('CREATE TABLE sync_meta(key TEXT PRIMARY KEY,value TEXT NOT NULL)');
$pdo->exec("INSERT INTO sync_meta VALUES('keep','me')");
unset($pdo);
$h2=SyncDb::open($half);
verify($h2->version()===1 && $h2->meta('keep')==='me' && $h2->has('table','sync_entries'),'partial file completed without losing rows');
// A copy of the current database (this run's data) migrates and still serves the relay.
copy($root.'sync.sqlite',$fresh.'copy.sqlite');
$copy=new SyncDb($fresh.'copy.sqlite');
verify($copy->version()===1 && $count($copy)===$n,'copy of the current schema');
verify($schema()===$schemaBefore,'the console database schema is never changed by sync');
verify($db->check()==='ok','integrity');
echo "ok migrations\n";
echo "ALL SYNC RELAY TESTS PASSED\n";
