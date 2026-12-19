<?php

declare(strict_types=1);
namespace App\Cloud;

final class ResendWebhook
{
    public function __construct(private Store $db,private Connectors $vault) {}

    public function receive(string $pid,string $body,string $event,string $timestamp,string $signatures): array
    {
        Fault::check(strlen($body)<=65536 && strlen($signatures)<=2048 && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$event)
            && ctype_digit($timestamp) && abs(time()-(int)$timestamp)<=300,'invalid_webhook',401);
        $secret=$this->vault->read($pid,'resend-webhook')['secret'];
        $key=base64_decode(substr($secret,6),true);
        Fault::check(str_starts_with($secret,'whsec_') && $key!==false && strlen($key)>=16,'invalid_webhook',401);
        $expected='v1,'.base64_encode(hash_hmac('sha256',$event.'.'.$timestamp.'.'.$body,$key,true));
        $valid=false;
        foreach (explode(' ',$signatures) as $signature) $valid=hash_equals($expected,$signature)||$valid;
        Fault::check($valid,'invalid_webhook',401);
        $payload=json_decode($body,true,24);
        $type=$payload['type']??null;
        Fault::check(is_string($type),'invalid_webhook');
        $status=match ($type) {
            'email.delivered'=>'delivered','email.bounced'=>'bounced','email.complained'=>'complained',
            'email.suppressed'=>'suppressed','email.failed'=>'failed','email.delivery_delayed'=>'delayed',default=>null
        };
        if (!$status) return [];
        $id=Fault::text($payload['data']['email_id']??'',120);
        return $this->db->atomic(function () use ($pid,$event,$id,$status,$payload) {
            $now=time();
            $row=$this->db->one("SELECT recipient,status FROM email_log WHERE pid=? AND provider='resend' AND message=?",[$pid,$id]);
            if (!$row) {
                // A provider account can be shared. Retry only during an in-flight dispatch.
                Fault::check(!$this->db->one("SELECT 1 FROM email_log WHERE pid=? AND status='pending' AND created>?",[$pid,$now-30]),'busy',503);
                return [];
            }
            $this->db->query('DELETE FROM email_events WHERE rowid IN (SELECT rowid FROM email_events WHERE created<? LIMIT 50)',[$now-86400]);
            if (!$this->db->query('INSERT OR IGNORE INTO email_events VALUES(?,?,?)',[$pid,$event,$now])->rowCount()) return [];
            $rank=['accepted'=>0,'delayed'=>1,'failed'=>2,'delivered'=>3,'bounced'=>4,'suppressed'=>5,'complained'=>6];
            if ($rank[$status]>($rank[$row['status']]??0)) {
                $this->db->query("UPDATE email_log SET status=?,updated=? WHERE pid=? AND provider='resend' AND message=?",[$status,$now,$pid,$id]);
            }
            if (in_array($status,['complained','suppressed'],true) || ($status==='bounced' &&
                strtolower((string)($payload['data']['bounce']['type']??''))==='permanent')) {
                $this->db->query('INSERT OR IGNORE INTO email_suppression VALUES(?,?,?,?)',[$pid,$row['recipient'],$status,$now]);
            }
            return [];
        });
    }
}
