<?php

declare(strict_types=1);
namespace App\Cloud;

interface EmailAdapter
{
    public function deliver(string $from,string $to,string $subject,string $text,string $request): string;
}
