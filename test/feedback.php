<?php
declare(strict_types=1);
// Feedback inbox: app side (limits at the exact boundary, unicode, hostile input, attachments, duplicates, ownership), owner side
// (list filters, get with signed links, update, reply with optional mail, delete, export), cleanup (account deletion, restore).
// Runs on SQLite, or on MariaDB when database.default.* is set. No network.
use App\Cloud\{Control,Fault,Projects,Feedback,FeedbackAdmin,Identity,Store,StoragePolicy,TransactionalMail,Connectors,ProviderHttp,EmailAdapter,Idempotency};
require __DIR__.'/../api.almhdy24.com/vendor/autoload.php';
if (PHP_SAPI!=='cli') exit;
umask(0077);
function verify(bool $v,string $m=''):void { if (!$v) throw new RuntimeException('assertion failed '.$m); }
function refused(callable $f,string $code,?int $status=null):bool {
    try { $f(); return false; } catch (Fault $e) { return $e->getMessage()===$code && ($status===null || $e->getCode()===$status); }
}
function key64(int $i): string { return hash('sha256','installation'.$i); }

$secret=str_repeat('k',64);
$root=sys_get_temp_dir().'/feedback'.bin2hex(random_bytes(4)).'/';mkdir($root,0700);
$control=Control::init($root.'control');
$sent=[];
$smtp=new class($sent) implements EmailAdapter {
    public function __construct(public array &$sent) {}
    public function deliver(string $from,string $to,string $subject,string $text,string $request): string { $this->sent[]=compact('from','to','subject','text','request'); return 'm'.count($this->sent); }
};
$projects=new Projects($control,$root,$secret,new ProviderHttp());
$projects->handle('create',['project'=>'my-app','env'=>'prod','name'=>'My App']);
$projects->handle('create',['project'=>'my-app','env'=>'dev','name'=>'My App Dev']);
function v(Projects $projects,string $env='prod'): int { return $projects->find('my-app',$env)['version']; }
function base(Projects $projects,string $env='prod'): array { return ['project'=>'my-app','env'=>$env,'version'=>v($projects,$env)]; }
$projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>true,'quota'=>5,'services'=>['config','auth','database','storage']]);
$scopes=['config.read','auth.start','files.read','files.write','feedback.write','mail.send'];
$app=['edit'=>false,'name'=>'Demo','platform'=>'android','client'=>'com.example.my.app','origin'=>'','enabled'=>true,'scopes'=>$scopes,
    'daily'=>100000,'storage_mb'=>0,'ai_daily'=>0,'ai_budget'=>0,'mail_daily'=>50,'share_auth'=>false,'share_data'=>false];
$publicKey=$projects->handle('application',base($projects)+['app'=>'demo']+$app)['secret'];
$projects->handle('application',base($projects)+['app'=>'plain']+['name'=>'Plain','client'=>'com.example.plain','scopes'=>['config.read']]+$app);
$p=$projects->find('my-app','prod');
$pid=$p['id'];
$demo=$projects->platform()->app($pid,'demo');
$otherKey=$projects->handle('application',base($projects)+['app'=>'other']+['name'=>'Other','client'=>'com.example.other','scopes'=>['feedback.write','config.read']]+$app)['secret'];

// ---- scopes and keys ---------------------------------------------------------------------------------------------
verify($projects->authorize($p,$publicKey,'feedback','feedback.write',$demo)==='public','public key holds feedback.write');
verify(refused(fn()=>$projects->authorize($p,$publicKey,'feedback','feedback.write',$projects->platform()->app($pid,'plain')),'denied',403),'app without the scope');
verify(refused(fn()=>$projects->handle('issue',base($projects)+['app'=>'demo','kind'=>'server','scopes'=>['feedback.write']]),'invalid_scope'),'server keys never hold feedback.write');
verify(refused(fn()=>$projects->handle('application',base($projects)+['app'=>'bad']+['name'=>'Bad','client'=>'com.example.bad','scopes'=>['feedback.read']]+$app),'invalid_scope'),'unknown scope');
$cfgKey=$projects->handle('issue',base($projects)+['app'=>'demo','kind'=>'public','scopes'=>['config.read']])['secret'];
verify(refused(fn()=>$projects->authorize($p,$cfgKey,'feedback','feedback.write',$demo),'denied',403),'a key without the scope');
echo "ok scopes\n";

$data=fn()=>$projects->storeFor($projects->find('my-app','prod'),$projects->platform()->app($pid,'demo'),'data');
$fb=fn(string $slug='demo')=>new Feedback($control,$projects->find('my-app','prod'),$projects->platform()->app($pid,$slug),$secret,fn()=>$projects->storeFor($projects->find('my-app','prod'),$projects->platform()->app($pid,$slug),'data'));
function send(callable $fb,int $i,array $in,array $files=[],?string $subject=null): array {
    return $fb()->handle('send',$in+['kind'=>'bug'],key64($i),$subject,$files);
}
$tmp=[];
function upload(string $name,string $bytes): array {
    global $tmp;
    $path=tempnam(sys_get_temp_dir(),'fbu');
    file_put_contents($path,$bytes);
    $tmp[]=$path;
    return ['name'=>$name,'tmp_name'=>$path,'size'=>strlen($bytes)];
}
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$jpeg="\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
$pdf="%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
$webp="RIFF\x1a\x00\x00\x00WEBPVP8 \x0e\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";

// ---- send: validation, exact limits ------------------------------------------------------------------------------
$r=send($fb,1,['message'=>"  Crash on start\n\tstack: a<b  "]);
verify(preg_match('/^[a-f0-9]{32}$/D',$r['id']) && $r['status']==='new' && $r['duplicate']===false,'first send');
verify($control->one('SELECT message FROM feedback_tickets WHERE id=?',[$r['id']])['message']==="  Crash on start\n\tstack: a<b  ",'nothing is trimmed or stripped; tab and newline allowed');
$row=$control->one('SELECT * FROM feedback_tickets WHERE id=?',[$r['id']]);
verify($row['installation']!==key64(1) && strlen($row['installation'])===64 && !str_contains(json_encode($control->rows('SELECT * FROM feedback_tickets')),key64(1)),'raw installation key not stored');
$m4000=str_repeat('a',4000);
verify(send($fb,2,['message'=>$m4000])['status']==='new','message of exactly 4000 bytes');
verify(refused(fn()=>send($fb,3,['message'=>$m4000.'a']),'message_too_long'),'4001 bytes refused');
verify(send($fb,4,['message'=>str_repeat("\u{0639}",2000)])['status']==='new','2000 Arabic letters = 4000 bytes accepted');
verify(refused(fn()=>send($fb,5,['message'=>str_repeat("\u{0639}",2001)]),'message_too_long'),'2001 Arabic letters = 4002 bytes refused');
verify(send($fb,6,['message'=>"emoji \u{1F600} and \u{202E} mark"])['status']==='new','emoji and a bidi mark are text, not control characters');
foreach ([[''],['   '],["\xC3\x28"],["bad\x07bell"],["nul\x00byte"],["esc\x1b[0m"],["del\x7f"],["c1\u{0085}next"],[123],[null],[['a']]] as [$bad]) {
    verify(refused(fn()=>send($fb,7,['message'=>$bad]),'invalid_feedback'),'hostile message '.json_encode($bad));
}
verify(refused(fn()=>$fb()->handle('send',['kind'=>'bug'],key64(7),null),'invalid_feedback'),'missing message');
verify(refused(fn()=>send($fb,7,['message'=>'x','kind'=>'rant']),'invalid_feedback'),'kind');
verify(refused(fn()=>send($fb,7,['message'=>'x','admin'=>true]),'invalid_input'),'unknown field');
foreach (['bug','idea','question','other'] as $i=>$k) verify(send($fb,10+$i,['message'=>'k '.$k,'kind'=>$k])['kind']===$k,'kind '.$k);
verify(refused(fn()=>send($fb,7,['message'=>'x','contact'=>'not an email']),'invalid_contact'),'contact');
verify(refused(fn()=>send($fb,7,['message'=>'x','contact'=>str_repeat('a',250).'@b.co']),'invalid_contact'),'contact over 254');
verify(refused(fn()=>send($fb,7,['message'=>'x','contact'=>"a@b.co\r\nBcc: x@y.z"]),'invalid_contact'),'header injection in contact');
verify(send($fb,14,['message'=>'with contact','contact'=>'me@example.com'])['status']==='new','valid contact');
verify(refused(fn()=>send($fb,7,['message'=>'x','app_version'=>'1.0 <b>']),'invalid_version'),'version');
verify(refused(fn()=>send($fb,7,['message'=>'x','platform'=>'amiga']),'invalid_platform'),'platform');
verify(refused(fn()=>send($fb,7,['message'=>'x','locale'=>'<x>']),'invalid_locale'),'locale');
// extra: 10 keys, 500 bytes in total
$extra=[];
for ($i=0;$i<10;$i++) $extra['k'.$i]=str_repeat('v',48);   // 10 * (2 + 48) = 500
verify(send($fb,20,['message'=>'extra 500','extra'=>$extra])['status']==='new','10 keys and exactly 500 bytes');
$extra['k9'].='v';
verify(refused(fn()=>send($fb,21,['message'=>'extra 501','extra'=>$extra]),'invalid_extra'),'501 bytes');
$extra=array_fill_keys(array_map(fn($i)=>'k'.$i,range(0,10)),'v');
verify(refused(fn()=>send($fb,22,['message'=>'extra 11','extra'=>$extra]),'invalid_extra'),'11 keys');
foreach ([['bad key'=>'v'],['k'=>5],['k'=>"a\x00"],['k'=>['x']],['0k'=>'v']] as $bad) verify(refused(fn()=>send($fb,23,['message'=>'x','extra'=>$bad]),'invalid_extra'),'extra '.json_encode($bad));
verify(refused(fn()=>send($fb,23,['message'=>'x','extra'=>['a','b']]),'invalid_extra'),'extra list');
verify(send($fb,24,['message'=>'extra json text','extra'=>'{"screen":"home"}'])['status']==='new','extra as JSON text (multipart form)');
verify(json_decode($control->one('SELECT extra FROM feedback_tickets WHERE message=?',['extra json text'])['extra'],true)==['screen'=>'home'],'extra stored');
verify(refused(fn()=>$fb()->handle('send',['message'=>'x'],'nothex',null),'installation_required'),'installation key');
verify(refused(fn()=>$fb()->handle('bogus',[],key64(1),null),'unknown_action',404),'unknown part');
echo "ok validation\n";

// ---- duplicates --------------------------------------------------------------------------------------------------
$a=send($fb,30,['message'=>'same words']);
$b=send($fb,30,['message'=>'same words','kind'=>'idea']);
verify($b['id']===$a['id'] && $b['duplicate']===true,'same installation and message returns the same ticket');
verify(send($fb,31,['message'=>'same words'])['id']!==$a['id'],'another installation gets its own ticket');
verify(send($fb,30,['message'=>'same words '])['id']!==$a['id'],'not the same message');
$control->query('UPDATE feedback_tickets SET created=? WHERE id=?',[time()-601,$a['id']]);
verify(send($fb,30,['message'=>'same words'])['id']!==$a['id'],'after 10 minutes the same text is a new ticket');
$control->query('UPDATE feedback_tickets SET created=? WHERE message=? AND installation=?',[time()-599,'same words',$control->one('SELECT installation FROM feedback_tickets WHERE id=?',[$a['id']])['installation']]);
echo "ok duplicates\n";

// ---- attachments -------------------------------------------------------------------------------------------------
$before=$data()->one('SELECT count(*) n FROM files')['n'];
$t3=send($fb,40,['message'=>'with files'],[upload('shot.png',$png),upload('log.txt',"line1\nسطر\n"),upload('doc.pdf',$pdf)]);
verify($t3['attachments']===3,'three attachments');
verify(refused(fn()=>send($fb,41,['message'=>'four'],[upload('a.png',$png),upload('b.png',$png),upload('c.png',$png),upload('d.png',$png)]),'attachment_limit',409),'four files');
verify($data()->one('SELECT count(*) n FROM files')['n']===$before+3,'a refused call stores nothing');
$f=$data()->rows("SELECT subject,folder,public,mime FROM files WHERE subject=?",['fb:'.$t3['id']]);
verify(count($f)===3 && $f[0]['public']===0 && $f[0]['folder']==='_feedback','files are private blobs under fb:<ticket>');
verify(StoragePolicy::localUsage($data(),$projects->platform()->app($pid,'demo'))['bytes']>=strlen($png)+strlen($pdf),'disk usage includes attachments');
verify(send($fb,42,['message'=>'jpeg and webp'],[upload('a.jpg',$jpeg),upload('b.webp',$webp)])['attachments']===2,'jpeg and webp accepted');
$txt=str_repeat('a',1048576);
verify(send($fb,43,['message'=>'1 MiB'],[upload('big.txt',$txt)])['attachments']===1,'file of exactly 1 MiB');
verify(refused(fn()=>send($fb,44,['message'=>'over'],[upload('big.txt',$txt.'a')]),'too_large',413),'1 MiB + 1 byte');
verify(refused(fn()=>send($fb,44,['message'=>'svg'],[upload('x.svg','<svg xmlns="http://www.w3.org/2000/svg"/>')]),'unsupported_type',415),'svg refused');
verify(refused(fn()=>send($fb,44,['message'=>'html'],[upload('x.png','<html><script>alert(1)</script></html>')]),'unsupported_type',415),'html named .png refused');
verify(refused(fn()=>send($fb,44,['message'=>'elf'],[upload('x.txt',"\x7fELF\x02\x01\x01\x00".str_repeat("\x00",64))]),'unsupported_type',415),'binary named .txt refused');
verify(refused(fn()=>send($fb,44,['message'=>'gif'],[upload('x.gif',"GIF89a\x01\x00\x01\x00\x00\x00\x00;")]),'unsupported_type',415),'gif refused');
verify(refused(fn()=>send($fb,44,['message'=>'empty'],[upload('e.txt','')]),'invalid_attachment'),'empty file');
foreach (['../x.png','a/b.png','a\\b.png',"n\x00.png",''] as $n) verify(refused(fn()=>send($fb,44,['message'=>'name'],[upload($n,$png)]),'invalid_attachment'),'file name '.json_encode($n));
verify(send($fb,45,['message'=>'unicode name'],[upload("\u{0635}\u{0648}\u{0631}\u{0629}.png",$png)])['attachments']===1,'Arabic file name');
// attach in a second call
$t=send($fb,46,['message'=>'attach later']);
verify($fb()->handle('attach',['ticket'=>$t['id']],key64(46),null,[upload('late.png',$png)])['attachments']===1,'attach');
verify($fb()->handle('attach',['ticket'=>$t['id']],key64(46),null,[upload('l2.png',$png),upload('l3.png',$png)])['attachments']===3,'attach up to 3 in total');
verify(refused(fn()=>$fb()->handle('attach',['ticket'=>$t['id']],key64(46),null,[upload('l4.png',$png)]),'attachment_limit',409),'a fourth file');
verify(refused(fn()=>$fb()->handle('attach',['ticket'=>$t['id']],key64(47),null,[upload('x.png',$png)]),'feedback_not_found',404),'another installation cannot attach');
verify(refused(fn()=>$fb()->handle('attach',['ticket'=>str_repeat('0',32)],key64(46),null,[upload('x.png',$png)]),'feedback_not_found',404),'unknown ticket');
verify(refused(fn()=>$fb()->handle('attach',['ticket'=>'../etc'],key64(46),null,[upload('x.png',$png)]),'feedback_not_found',404),'hostile ticket id');
verify(refused(fn()=>$fb()->handle('attach',['ticket'=>$t['id']],key64(46),null,[]),'invalid_attachment'),'no file');
verify($control->one('SELECT files n FROM feedback_tickets WHERE id=?',[$t['id']])['n']===3,'file counter');
echo "ok attachments\n";

// quota: a 1 MB local pool refuses a second megabyte and leaves no ticket or blob behind
$projects->handle('application',base($projects)+['app'=>'demo','edit'=>true,'local_mb'=>1]+$app);
$tickets=$control->one('SELECT count(*) n FROM feedback_tickets')['n'];
$used=$data()->one('SELECT count(*) n FROM files')['n'];
verify(refused(fn()=>send($fb,48,['message'=>'quota'],[upload('big.txt',$txt)]),'quota',409),'local pool full');
verify($control->one('SELECT count(*) n FROM feedback_tickets')['n']===$tickets && $data()->one('SELECT count(*) n FROM files')['n']===$used,'quota refusal leaves nothing behind');
$projects->handle('application',base($projects)+['app'=>'demo','edit'=>true,'local_mb'=>20]+$app);

// ---- ownership, mine, limits -------------------------------------------------------------------------------------
$mine=$fb()->handle('mine',[],key64(1),null);
verify(count($mine['tickets'])===1 && $mine['tickets'][0]['message']==="  Crash on start\n\tstack: a<b  ",'an installation sees only its own tickets');
verify($fb()->handle('mine',['op'=>'list'],key64(99),null)['tickets']===[],'a stranger sees nothing');
$acct='a1b2c3';
$s1=send($fb,50,['message'=>'from phone'],[],$acct);
$s2=send($fb,51,['message'=>'from tablet'],[],$acct);
$ids=array_column($fb()->handle('mine',[],key64(52),$acct)['tickets'],'id');
verify(in_array($s1['id'],$ids,true) && in_array($s2['id'],$ids,true),'an account sees its tickets from every installation');
verify(!in_array($s1['id'],array_column($fb()->handle('mine',[],key64(52),null)['tickets'],'id'),true),'without the account token another installation does not');
verify($fb()->handle('attach',['ticket'=>$s1['id']],key64(52),$acct,[upload('y.png',$png)])['attachments']===1,'an account may attach from another installation');
verify(refused(fn()=>$fb()->handle('mine',['limit'=>0],key64(1),null),'invalid_limit'),'limit 0');
verify(refused(fn()=>$fb()->handle('mine',['limit'=>21],key64(1),null),'invalid_limit'),'limit 21');
verify(refused(fn()=>$fb()->handle('mine',['x'=>1],key64(1),null),'invalid_input'),'unknown query');
for ($i=0;$i<Feedback::PER_INSTALLATION_DAY;$i++) send($fb,60,['message'=>'many '.$i]);
verify(refused(fn()=>send($fb,60,['message'=>'one too many']),'feedback_limit',429),'11th ticket of one installation in a day');
verify(send($fb,61,['message'=>'other installation is fine'])['status']==='new','the limit is per installation');
$control->query('UPDATE feedback_tickets SET created=created-100000 WHERE installation IN (SELECT installation FROM (SELECT installation FROM feedback_tickets) t)');   // everything so far is older than a day
for ($i=0;$i<Feedback::PER_APP_DAY-1;$i++) {
    $control->query("INSERT INTO feedback_tickets(id,pid,app,created,updated,kind,status,message,contact,app_version,platform,locale,extra,installation,subject,digest,labels,note,unread,replies,files)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL,?,?,?,?,?,?)",[bin2hex(random_bytes(16)),$pid,'demo',time(),time(),'bug','new','filler','','','','','{}',hash('sha256','f'.$i),hash('sha256','filler'.$i),'[]','',0,0,0]);
}
verify(send($fb,70,['message'=>'the 200th'])['status']==='new','per-app day: 200th ticket accepted');
verify(refused(fn()=>send($fb,71,['message'=>'the 201st']),'feedback_limit',429),'per-app day: 201st refused');
$control->query("DELETE FROM feedback_tickets WHERE message='filler'");
$control->query('UPDATE feedback_tickets SET created=created+100000');
echo "ok limits\n";
echo "ok mine\n";

// ---- owner: list, filters, get, signed links ---------------------------------------------------------------------
$admin=function (?TransactionalMail $mail=null) use ($control,$projects,$secret,$pid) {
    return new FeedbackAdmin($control,$projects->find('my-app','prod'),$projects->platform(),$secret,fn(array $a)=>$projects->storeFor($projects->find('my-app','prod'),$a,'data'),$mail);
};
$vault=new Connectors($control,$secret);
$mailer=new TransactionalMail($control,$vault,new ProviderHttp(),$secret,$smtp);
$adm=fn(string $action,array $in=[],?TransactionalMail $m=null)=>$admin($m)->handle($action,$in+['project'=>'my-app','env'=>'prod']);
$all=$adm('feedback-list',['limit'=>10]);
verify($all['counts']['new']>10 && $all['counts']['unread']===$all['counts']['new'] && $all['counts']['spam']===0,'counts '.json_encode($all['counts']));
verify(count($all['tickets'])===10 && $all['more']===true,'page of 10');
verify($all['tickets'][0]['created']>=$all['tickets'][9]['created'],'newest first');
$page2=$adm('feedback-list',['limit'=>10,'offset'=>10]);
verify(!array_intersect(array_column($all['tickets'],'id'),array_column($page2['tickets'],'id')),'pages do not overlap');
foreach ([['limit'=>0],['limit'=>51],['offset'=>-1],['limit'=>'5']] as $bad) verify(refused(fn()=>$adm('feedback-list',$bad),'invalid_limit'),'bad page '.json_encode($bad));
verify(refused(fn()=>$adm('feedback-list',['status'=>'closed']),'invalid_input'),'bad status');
verify(refused(fn()=>$adm('feedback-list',['kind'=>'x']),'invalid_input'),'bad kind');
verify(refused(fn()=>$adm('feedback-list',['app'=>'Bad App']),'invalid_id'),'bad app');
$ideas=$adm('feedback-list',['kind'=>'idea','limit'=>50])['tickets'];
verify($ideas && !array_diff(array_column($ideas,'kind'),['idea']),'kind filter');
verify($adm('feedback-list',['app'=>'other'])['tickets']===[],'app filter');
$found=$adm('feedback-list',['search'=>'CRASH on'])['tickets'];
verify(count($found)===1 && $found[0]['preview']==="  Crash on start\n\tstack: a<b  ",'search is case insensitive');
verify(count($adm('feedback-list',['search'=>"\u{0639}"])['tickets'])>=1,'unicode search');
verify($adm('feedback-list',['search'=>'%'])['tickets']===[] && $adm('feedback-list',['search'=>'_'])['tickets']===[] && $adm('feedback-list',['search'=>"a'; DROP TABLE feedback_tickets;--"])['tickets']===[],'wildcards and quotes are literal');
verify(count($adm('feedback-list',['search'=>'me@example.com'])['tickets'])===1,'search by contact');
verify(count($adm('feedback-list',['search'=>$a['id']])['tickets'])===1,'search by id');
$tid=$found[0]['id'];
$d=$adm('feedback-get',['id'=>$tid])['ticket'];
verify($d['message']==="  Crash on start\n\tstack: a<b  " && $d['unread']===false,'get returns the full message');
verify($adm('feedback-list',['unread'=>true,'limit'=>50])['counts']['unread']===$all['counts']['unread']-1,'get marks the ticket as read');
verify($adm('feedback-list',['search'=>'CRASH on'])['tickets'][0]['unread']===false,'read flag');
$adm('feedback-update',['id'=>$tid,'unread'=>true]);
verify($adm('feedback-list',['search'=>'CRASH on'])['tickets'][0]['unread']===true,'mark unread');
$g=$adm('feedback-get',['id'=>$t3['id']])['ticket'];
verify(count($g['files'])===3 && count(array_filter($g['files'],fn($f)=>$f['image']))===1,'attachments listed, image flag');
$f0=$g['files'][0];
parse_str(substr($f0['query'],1),$q);
verify((int)$q['expires']>time()+290 && (int)$q['expires']<=time()+300 && hash_equals(FeedbackAdmin::sign($secret,$pid,'demo',$f0['id'],(int)$q['expires']),$q['sig']),'signed link: 5 minutes');
verify($f0['path']==='feedback-files/'.$f0['id'].'/demo','link path');
verify(FeedbackAdmin::sign($secret,$pid,'demo',$f0['id'],(int)$q['expires'])!==FeedbackAdmin::sign($secret,$pid,'demo',$f0['id'],(int)$q['expires']+1)
    && FeedbackAdmin::sign($secret,$pid,'demo',$f0['id'],(int)$q['expires'])!==FeedbackAdmin::sign($secret,$pid,'other',$f0['id'],(int)$q['expires'])
    && FeedbackAdmin::sign($secret,$pid,'demo',$f0['id'],(int)$q['expires'])!==FeedbackAdmin::sign('x'.$secret,$pid,'demo',$f0['id'],(int)$q['expires']),'signature binds expiry, app and secret');
verify(refused(fn()=>$adm('feedback-get',['id'=>'nope']),'feedback_not_found',404) && refused(fn()=>$adm('feedback-get',['id'=>str_repeat('a',32)]),'feedback_not_found',404),'unknown id');
echo "ok owner read\n";

// ---- owner: update -----------------------------------------------------------------------------------------------
$u=$adm('feedback-update',['id'=>$tid,'status'=>'open','labels'=>['crash','p1'],'note'=>'call back لاحقا'])['ticket'];
verify($u['status']==='open' && $u['labels']===['crash','p1'] && $u['note']==='call back لاحقا','update');
verify($adm('feedback-list',['status'=>'open'])['tickets'][0]['id']===$tid && $adm('feedback-list',['search'=>'p1'])['tickets'][0]['id']===$tid,'status filter and label search');
verify(refused(fn()=>$adm('feedback-update',['id'=>$tid]),'invalid_input'),'nothing to change');
verify(refused(fn()=>$adm('feedback-update',['id'=>$tid,'status'=>'done']),'invalid_input'),'bad status');
verify(refused(fn()=>$adm('feedback-update',['id'=>$tid,'owner'=>'x','status'=>'new']),'invalid_input'),'unknown field');
foreach ([['A'],['a b'],[str_repeat('a',25)],['x','x'],array_map(fn($i)=>'l'.$i,range(1,11)),'crash',['-a']] as $bad) verify(refused(fn()=>$adm('feedback-update',['id'=>$tid,'labels'=>$bad]),'invalid_labels'),'labels '.json_encode($bad));
verify($adm('feedback-update',['id'=>$tid,'labels'=>array_map(fn($i)=>'l'.$i,range(1,10))])['ticket']['labels']!==[],'10 labels');
verify($adm('feedback-update',['id'=>$tid,'labels'=>[str_repeat('a',24)]])['ticket']['labels']===[str_repeat('a',24)],'24 character label');
verify($adm('feedback-update',['id'=>$tid,'note'=>str_repeat('n',2000)])['ticket']['note']===str_repeat('n',2000),'note of exactly 2000 bytes');
verify(refused(fn()=>$adm('feedback-update',['id'=>$tid,'note'=>str_repeat('n',2001)]),'invalid_note'),'note 2001');
verify(refused(fn()=>$adm('feedback-update',['id'=>$tid,'note'=>"bad\x07"]),'invalid_note'),'note control char');
$adm('feedback-update',['id'=>$tid,'note'=>'','labels'=>[]]);
$adm('feedback-update',['id'=>$a['id'],'status'=>'spam']);
verify($adm('feedback-list',['limit'=>50])['counts']['spam']===1 && !in_array($a['id'],array_column($adm('feedback-list',['limit'=>50])['tickets'],'id'),true),'spam is hidden from the default list');
verify($adm('feedback-list',['status'=>'spam'])['tickets'][0]['id']===$a['id'],'spam filter');
verify($fb()->handle('mine',[],key64(30),null)['tickets'][0]['status']==='new','the sender is not told about spam');
echo "ok owner update\n";

// ---- owner: reply and mail ---------------------------------------------------------------------------------------
$noContact=$adm('feedback-list',['search'=>'with files'])['tickets'][0]['id'];
$r=$adm('feedback-reply',['id'=>$noContact,'body'=>'Thanks, fixed in 1.2'],$mailer);
verify($r['mail']==='skipped' && $r['ticket']['status']==='open' && count($r['ticket']['reply_list'])===1 && $sent===[],'no contact: no mail, status new -> open');
verify($fb()->handle('mine',[],key64(40),null)['tickets'][0]['replies'][0]['body']==='Thanks, fixed in 1.2','the sender sees the public reply');
verify(!str_contains(json_encode($fb()->handle('mine',[],key64(40),null)),'note'),'internal note never reaches the sender');
$withContact=$adm('feedback-list',['search'=>'with contact'])['tickets'][0]['id'];
$mailSettings=['app'=>'demo','provider'=>'smtp','sender'=>'noreply@example.com','per_minute'=>10,'retries'=>0,'templates'=>array_map(fn($t)=>$t,array_map(fn($t)=>['subject'=>$t['subject'],'text'=>$t['text']],TransactionalMail::TEMPLATES))];
TransactionalMail::save($control,$pid,'demo',$mailSettings);
$r=$adm('feedback-reply',['id'=>$withContact,'body'=>'We will look.'],$mailer);
verify($r['mail']==='sent' && count($sent)===1 && $sent[0]['to']==='me@example.com' && str_contains($sent[0]['text'],'We will look.') && $r['ticket']['reply_list'][0]['mailed']===true,'contact + mail on: one mail');
$r=$adm('feedback-reply',['id'=>$withContact,'body'=>'No mail please','notify'=>false],$mailer);
verify($r['mail']==='skipped' && count($sent)===1 && $r['ticket']['replies']===2,'notify:false sends nothing');
TransactionalMail::save($control,$pid,'demo',['provider'=>'off']+$mailSettings);
$r=$adm('feedback-reply',['id'=>$withContact,'body'=>'Provider off'],$mailer);
verify($r['mail']==='skipped' && count($sent)===1,'provider off: no mail');
TransactionalMail::save($control,$pid,'demo',$mailSettings);
$projects->handle('application',base($projects)+['app'=>'demo','edit'=>true]+['scopes'=>['config.read','auth.start','files.read','files.write','feedback.write']]+$app);
$r=$adm('feedback-reply',['id'=>$withContact,'body'=>'No mail scope'],$mailer);
verify($r['mail']==='skipped' && count($sent)===1,'app without mail.send: no mail');
$projects->handle('application',base($projects)+['app'=>'demo','edit'=>true]+$app);
$r=$adm('feedback-reply',['id'=>$withContact,'body'=>'No mailer object']);
verify($r['mail']==='skipped' && count($sent)===1,'no mail adapter: no mail');
verify(refused(fn()=>$adm('feedback-reply',['id'=>$withContact,'body'=>str_repeat('r',2001)]),'invalid_reply'),'reply 2001 bytes');
verify($adm('feedback-reply',['id'=>$withContact,'body'=>str_repeat('r',2000),'notify'=>false])['ticket']['replies']===6,'reply of exactly 2000 bytes');
foreach (['',"  ","bad\x07",5,null,"\xC3\x28"] as $bad) verify(refused(fn()=>$adm('feedback-reply',['id'=>$withContact,'body'=>$bad]),'invalid_reply'),'reply '.json_encode($bad));
verify(refused(fn()=>$adm('feedback-reply',['id'=>$withContact,'body'=>'x','notify'=>'yes']),'invalid_input'),'notify type');
verify(refused(fn()=>$adm('feedback-reply',['id'=>str_repeat('b',32),'body'=>'x']),'feedback_not_found',404),'reply to unknown');
echo "ok owner reply\n";

// ---- owner: export, delete, audit --------------------------------------------------------------------------------
$e=$adm('feedback-export',['limit'=>5,'status'=>'open'])['export'];
verify($e['format']==='elmahdi-feedback' && $e['version']===1 && count($e['tickets'])>=2 && isset($e['tickets'][0]['replies'],$e['tickets'][0]['files']),'export shape');
$del=$adm('feedback-list',['search'=>'with files'])['tickets'][0]['id'];
$blobs=$data()->one('SELECT count(*) n FROM files WHERE subject=?',['fb:'.$del])['n'];
verify($blobs===3,'blobs before delete');
verify($adm('feedback-delete',['id'=>$del])===['deleted'=>true,'files'=>3],'delete');
verify($data()->one('SELECT count(*) n FROM files WHERE subject=?',['fb:'.$del])['n']===0 && $control->one('SELECT count(*) n FROM feedback_files WHERE ticket=?',[$del])['n']===0
    && $control->one('SELECT count(*) n FROM feedback_replies WHERE ticket=?',[$del])['n']===0,'delete removes the files, replies and rows');
verify($adm('feedback-delete',['id'=>$del])===['deleted'=>false],'delete is repeatable');
$audit=json_encode($control->rows('SELECT action FROM audit WHERE pid=?',[$pid]));
verify(str_contains($audit,'feedback-update') && str_contains($audit,'feedback-reply') && str_contains($audit,'feedback-delete'),'actions are audited');
foreach (['Crash on start','Thanks, fixed','with contact','me@example.com','call back'] as $needle) verify(!str_contains($audit,$needle),'audit carries no message text: '.$needle);
echo "ok owner delete\n";

// ---- paused and trashed environments -----------------------------------------------------------------------------
$pausedOk=refused(function () use ($projects,$publicKey,$pid) {
    $projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>false,'quota'=>5,'services'=>['config','auth','database','storage']]);
    $p=$projects->find('my-app','prod');
    $projects->authorize($p,$publicKey,'feedback','feedback.write',$projects->platform()->app($pid,'demo'));
},'disabled',403);
verify($pausedOk,'paused environment: feedback is disabled');
$projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>true,'quota'=>5,'services'=>['config','auth','database','storage']]);
$projects->handle('trash',['project'=>'my-app','env'=>'dev','confirm'=>'my-app/dev','version'=>v($projects,'dev')]);
verify(refused(fn()=>$projects->find('my-app','dev'),'project_trashed',410),'trashed environment answers 410');
verify(refused(fn()=>$projects->handle('feedback-list',['project'=>'my-app','env'=>'dev']),'project_trashed',410),'owner feedback action on a trashed environment');
echo "ok paused and trashed\n";

// ---- account deletion and restore --------------------------------------------------------------------------------
$auth=$projects->storeFor($projects->find('my-app','prod'),$projects->platform()->app($pid,'demo'),'auth');
$me=Identity::handle($auth,'register',['email'=>'gone@example.com','password'=>'a-long-enough-pass'],'');
$mine=$fb()->handle('send',['message'=>'from a real account','kind'=>'idea'],key64(80),$me['id'],[]);
verify($control->one('SELECT subject FROM feedback_tickets WHERE id=?',[$mine['id']])['subject']===$me['id'],'ticket linked to the account');
Identity::delete($auth,$data(),$me['access'],['password'=>'a-long-enough-pass'],fn($id)=>$projects->purgeAccount($projects->find('my-app','prod'),$projects->platform()->app($pid,'demo'),$id,fn($x)=>null));
verify($control->one('SELECT subject FROM feedback_tickets WHERE id=?',[$mine['id']])['subject']===null,'account deleted: the ticket stays but loses the link');
verify($fb()->handle('mine',[],key64(80),$me['id'])['tickets'][0]['id']===$mine['id'],'still readable from its installation');

// restore: an attachment deleted after the snapshot must not come back, one added after it is dropped from the list
$keep=send($fb,81,['message'=>'snapshot keeps this'],[upload('keep.png',$png)]);
$gone=send($fb,82,['message'=>'deleted later'],[upload('gone.png',$png)]);
$bk=$projects->handle('backup',base($projects)+['target'=>'demo']);
$adm('feedback-delete',['id'=>$gone['id']]);
$late=send($fb,83,['message'=>'added after the snapshot'],[upload('late.png',$png)]);
$projects->handle('settings',base($projects)+['name'=>'My App','enabled'=>false,'quota'=>5,'services'=>['config','auth','database','storage']]);
$projects->handle('restore',base($projects)+['digest'=>$bk['digest'],'target'=>'demo']);
verify($data()->one("SELECT count(*) n FROM files WHERE subject=?",['fb:'.$gone['id']])['n']===0,'a deleted attachment does not come back with the snapshot');
verify($data()->one("SELECT count(*) n FROM files WHERE subject=?",['fb:'.$keep['id']])['n']===1,'a kept attachment stays');
verify($control->one('SELECT count(*) n FROM feedback_files WHERE ticket=?',[$late['id']])['n']===0 && $control->one('SELECT files n FROM feedback_tickets WHERE id=?',[$late['id']])['n']===0,'an entry without bytes is dropped');
verify($adm('feedback-get',['id'=>$keep['id']])['ticket']['files'][0]['name']==='keep.png','kept ticket still shows its file');
echo "ok cleanup\n";

foreach ($tmp as $f) @unlink($f);
echo "feedback: all checks passed\n";
