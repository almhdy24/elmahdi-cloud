<?php
// Interop test only: `php -S` router. Forces the Ed25519 backend (EC_ED25519=sodium|gmp) and hands every request to the API's
// front controller of the throwaway tree (INTEROP_TREE). Never deployed.
$tree=getenv('INTEROP_TREE');
if (!is_string($tree) || !is_file($tree.'/public/index.php')) { http_response_code(500); exit; }
require $tree.'/vendor/autoload.php';
if (in_array(getenv('EC_ED25519'),['sodium','gmp'],true)) App\Cloud\Ed25519::$force=getenv('EC_ED25519');
chdir($tree.'/public');
$_SERVER['SCRIPT_FILENAME']=$tree.'/public/index.php';
$_SERVER['SCRIPT_NAME']='/index.php';
require $tree.'/public/index.php';
