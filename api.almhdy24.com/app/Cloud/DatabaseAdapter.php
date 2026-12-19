<?php

declare(strict_types=1);
namespace App\Cloud;

interface DatabaseAdapter
{
    public function collections(): array;
    public function define(array $in): array;
    public function documents(string $collection,array $in): array;
}
