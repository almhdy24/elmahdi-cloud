<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
$root=dirname(__DIR__);
$guide=file_get_contents($root.'/AGENTS.md');
$api=file_get_contents($root.'/docs/API.md');
$pages=array_map(fn($file)=>basename($file,'.vue'),glob($root.'/panel.almhdy24.com/src/pages/*.vue'));
function documented(string $text,string $fact): void {
    if (!str_contains($text,$fact)) throw new RuntimeException('Missing documentation for '.$fact);
}
documented($guide,'`sdk/dart/`');
documented($guide,'error code to English text');
documented($guide,count($pages).' page components');
foreach ($pages as $page) documented($guide,"`$page.vue`");
foreach (['operations.counters','console_failures','lock_waits','lock_timeouts','sqlite_busy','operations.jobs.sync_purge',
    'operations.jobs.offsite_backup','last_success','last_run','failed','stale','result','svc.<service>','status.<class>'] as $field) {
    documented($api,$field);
}
echo "PASS repository layout, ".count($pages)." pages and operations documentation\n";
