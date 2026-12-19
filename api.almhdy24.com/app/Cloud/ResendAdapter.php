<?php

declare(strict_types=1);
namespace App\Cloud;

final class ResendAdapter implements EmailAdapter
{
    public function __construct(private ProviderHttp $http,private string $secret) {}

    public function deliver(string $from,string $to,string $subject,string $text,string $request): string
    {
        $result=$this->http->json('https://api.resend.com/emails',$this->secret,
            ['from'=>$from,'to'=>[$to],'subject'=>$subject,'text'=>$text],['Idempotency-Key: '.$request]);
        $id=$result['id']??null;
        Fault::check(is_string($id) && preg_match('/^[a-zA-Z0-9_-]{1,120}$/D',$id),'provider_response',502);
        return $id;
    }
}
