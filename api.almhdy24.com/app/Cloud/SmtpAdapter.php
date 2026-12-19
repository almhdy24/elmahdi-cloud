<?php

declare(strict_types=1);
namespace App\Cloud;

use CodeIgniter\Email\Email;

/** Transport configuration is exclusively server-side, including the SMTP host. */
final class SmtpAdapter implements EmailAdapter
{
    public function __construct(private object $config) {}

    public function deliver(string $from,string $to,string $subject,string $text,string $request): string
    {
        $cfg=clone $this->config;
        Fault::check($cfg->protocol==='smtp' && $cfg->SMTPHost!=='' &&
            (($cfg->SMTPPort===465 && $cfg->SMTPCrypto==='ssl') || ($cfg->SMTPPort===587 && $cfg->SMTPCrypto==='tls')),
            'mail_not_configured',503);
        $cfg->SMTPTimeout=5;
        $cfg->SMTPKeepAlive=false;
        // CI's default failure path logs the SMTP debug transcript. Never retain it.
        $mail=new class($cfg) extends Email {
            protected function spoolEmail()
            {
                $this->unwrapSpecials();
                $method='sendWith'.ucfirst($this->getProtocol());
                return $this->{$method}();
            }
            protected function setErrorMessage($msg) {}
        };
        $mail->setMailType('text')->setFrom($from)->setTo($to)->setSubject($subject)->setMessage($text);
        Fault::check($mail->send(),'mail_failed',502);
        return bin2hex(random_bytes(16));
    }
}
