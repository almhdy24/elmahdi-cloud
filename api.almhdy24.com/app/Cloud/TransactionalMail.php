<?php

declare(strict_types=1);
namespace App\Cloud;

/** Single entry point for auth challenges and server-initiated messages. */
final class TransactionalMail
{
    public const TEMPLATES=[
        'reset'=>['subject'=>'{{project}} · Password reset','text'=>"Your password reset code expires in 15 minutes.\n{{code}}"],
        'verify'=>['subject'=>'{{project}} · Verify email','text'=>"Your verification code expires in 15 minutes.\n{{code}}"],
        'message'=>['subject'=>'{{subject}}','text'=>'{{text}}']
    ];

    public function __construct(private Db $db,private Connectors $vault,private ProviderHttp $http,
        private string $root,private ?EmailAdapter $smtp=null) {}

    public static function save(Db $db,string $pid,string $app,array $in): void
    {
        $provider=$in['provider']??'';
        Fault::check(in_array($provider,['smtp','resend','off'],true),'invalid_provider');
        $sender=Fault::text($in['sender']??'',254,true);
        Fault::check($sender==='' || filter_var($sender,FILTER_VALIDATE_EMAIL),'invalid_email');
        $templates=$in['templates']??null;
        $clean=[];
        foreach (self::TEMPLATES as $key=>$_) {
            $subject=Fault::text($templates[$key]['subject']??'',180);
            $text=Fault::text($templates[$key]['text']??'',4000);
            $allowed=$key==='message'?['project','app','subject','text']:['project','app','code'];
            preg_match_all('/\{\{(.*?)\}\}/',$subject.$text,$vars);
            Fault::check(!array_diff($vars[1],$allowed) && !preg_match('/[\r\n]|\{\{(code|text)\}\}/',$subject)
                && str_contains($text,$key==='message'?'{{text}}':'{{code}}'),'invalid_template');
            $clean[$key]=compact('subject','text');
        }
        $db->query('INSERT INTO email_settings VALUES(?,?,?,?,?,?,?) ON CONFLICT(pid,app) DO UPDATE SET
            provider=excluded.provider,sender=excluded.sender,per_minute=excluded.per_minute,
            retries=excluded.retries,templates=excluded.templates',
            [$pid,$app,$provider,$sender,Platform::number($in,'per_minute',1,30),
             Platform::number($in,'retries',0,$provider==='resend'?1:0),json_encode($clean)]);
    }

    public static function view(Db $db,string $pid): array
    {
        $rows=$db->rows('SELECT app,provider,sender,per_minute,retries,templates FROM email_settings WHERE pid=?',[$pid]);
        foreach ($rows as &$r) $r['templates']=json_decode($r['templates'],true);
        return ['email_settings'=>$rows,'templates'=>self::TEMPLATES,
            'deliveries'=>$db->rows('SELECT app,purpose,provider,status,attempts,created,updated FROM email_log WHERE pid=? ORDER BY created DESC,rowid DESC LIMIT 100',[$pid]),
            'mail_usage'=>$db->rows('SELECT app,status,count(*) total FROM email_log WHERE pid=? AND created>=? GROUP BY app,status',[$pid,strtotime('today UTC')]),
            'suppressed'=>$db->one('SELECT count(*) n FROM email_suppression WHERE pid=?',[$pid])['n']];
    }

    public function send(array $app,array $in,string $purpose='message'): array
    {
        $pid=$app['pid'];
        $slug=$app['slug'];
        $to=Fault::text($in['to']??'',254);
        $request=Fault::text($in['request_id']??'',96);
        Fault::check(filter_var($to,FILTER_VALIDATE_EMAIL) && preg_match('/^[a-zA-Z0-9_-]{12,96}$/D',$request),'invalid_mail');
        $settings=$this->db->one('SELECT * FROM email_settings WHERE pid=? AND app=?',[$pid,$slug]);
        $provider=$settings['provider']??'resend';
        Fault::check($provider!=='off','mail_disabled',403);
        $sender=$settings['sender']??'';
        if ($provider==='resend') {
            $params=$this->vault->read($pid,'resend');
            $adapter=new ResendAdapter($this->http,$params['secret']);
            $sender=$sender?:$params['from'];
        } else {
            $adapter=$this->smtp??new SmtpAdapter(config('Email'));
            $sender=$sender?:config('Email')->fromEmail;
        }
        Fault::check(filter_var($sender,FILTER_VALIDATE_EMAIL),'mail_not_configured',503);
        $project=$this->db->one('SELECT name FROM projects WHERE id=?',[$pid]);
        $template=($settings?json_decode($settings['templates'],true):self::TEMPLATES)[$purpose];
        $vars=['{{project}}'=>$project['name'],'{{app}}'=>$slug];
        if ($purpose==='message') {
            $vars['{{subject}}']=Fault::text($in['subject']??'',180);
            $vars['{{text}}']=Fault::text($in['text']??'',8000);
        } else {
            $vars['{{code}}']=$in['code'];
        }
        $subject=Fault::text(strtr($template['subject'],$vars),180);
        $text=Fault::text(strtr($template['text'],$vars),12000);
        Fault::check(!preg_match('/[\r\n]/',$subject),'invalid_mail');
        $recipient=hash_hmac('sha256',$pid.'/email/'.strtolower($to),$this->root);
        $key=hash_hmac('sha256',$pid.'/'.$slug.'/'.$request,$this->root);
        $ids=[$pid,$slug,$key];
        $now=time();
        $existing=$this->db->atomic(function () use ($pid,$slug,$ids,$recipient,$purpose,$provider,$settings,$now) {
            $old=$this->db->one('SELECT recipient,message,status,provider FROM email_log WHERE pid=? AND app=? AND request=?',$ids);
            // Nothing left the server when the daily cap refused it, and Resend deduplicates by request id, so those two may be retried
            // under the same request id. Any other unfinished attempt could have been delivered: it stays a conflict.
            if ($old && !$old['message'] && hash_equals($old['recipient'],$recipient)
                && ($old['status']==='limited' || ($old['status']==='failed' && $old['provider']==='resend'))) {
                $this->db->query('DELETE FROM email_log WHERE pid=? AND app=? AND request=?',$ids);
                $old=null;
            }
            if ($old) {
                Fault::check($old['message'] && hash_equals($old['recipient'],$recipient),'request_conflict',409);
                return $old['message'];
            }
            Fault::check(!$this->db->one('SELECT 1 FROM email_suppression WHERE pid=? AND recipient=?',[$pid,$recipient]),'recipient_suppressed',409);
            Fault::check($this->db->one('SELECT count(*) n FROM email_log WHERE pid=? AND app=? AND created>?',[$pid,$slug,$now-60])['n']<($settings['per_minute']??6),'too_many',429);
            $this->db->query('DELETE FROM email_log WHERE rowid IN (SELECT rowid FROM email_log WHERE created<? LIMIT 50)',[$now-30*86400]);
            $this->db->query("INSERT INTO email_log VALUES(?,?,?,?,?,?,NULL,'pending',0,?,?)",[...$ids,$recipient,$purpose,$provider,$now,$now]);
            return null;
        });
        if ($existing) return ['id'=>$existing];
        $meter=new Meter($this->db,$app);
        $reserved=false;
        $attempts=0;
        try {
            $meter->reserve('mail',$app['mail_daily']);
            $reserved=true;
            do {
                ++$attempts;
                try {
                    $id=$adapter->deliver($sender,$to,$subject,$text,$pid.'/'.$slug.'/'.$request);
                    break;
                } catch (Fault $fault) {
                    if ($provider!=='resend' || $attempts>($settings['retries']??0) || $fault->getMessage()!=='provider_transient') throw $fault;
                    usleep(250000);
                }
            } while (true);
            $this->db->query("UPDATE email_log SET status='accepted',message=?,attempts=?,updated=? WHERE pid=? AND app=? AND request=?",[$id,$attempts,time(),...$ids]);
            return ['id'=>$id];
        } catch (\Throwable $e) {
            $this->db->query('UPDATE email_log SET status=?,attempts=?,updated=? WHERE pid=? AND app=? AND request=?',[$reserved?'failed':'limited',$attempts,time(),...$ids]);
            if ($reserved) $meter->finish('mail',true);
            if ($e instanceof Fault) throw $e;
            throw new Fault('mail_failed',502);
        }
    }
}
