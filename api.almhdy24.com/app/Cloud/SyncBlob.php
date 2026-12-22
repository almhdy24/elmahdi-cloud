<?php

declare(strict_types=1);
namespace App\Cloud;

/** A value bound as a BLOB in SyncDb (envelope and snapshot bytes are binary and must never be stored as text). */
final class SyncBlob
{
    public function __construct(public readonly string $bytes) {}
}
