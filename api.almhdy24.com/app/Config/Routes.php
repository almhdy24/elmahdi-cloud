<?php

$routes->setAutoRoute(false);
$routes->get('/', 'Gateway::health');
$routes->get('api/v1/health', 'Gateway::health');
$routes->set404Override('App\Controllers\Gateway::missing');
$routes->match(['post', 'options'], 'api/v1/owner/(:segment)', 'Gateway::owner/$1');
$base = 'api/v1/projects/(:segment)/envs/(:segment)';
$appBase = $base.'/apps/(:segment)';
foreach (['config','flags','notices'] as $service) {
    $routes->match(['get','options'],$appBase.'/'.$service,'Gateway::appClient/$1/$2/$3/'.$service);
}
foreach (['database','auth','licenses'] as $service) {
    $methods=$service==='database'?['get','post','options']:['post','options'];
    $routes->match($methods,$appBase.'/'.$service.'/(:segment)','Gateway::appClient/$1/$2/$3/'.$service.'/$4');
}
foreach (['app-storage','storage','objects','ai','events','mail','crash'] as $service) {
    $routes->match(['post','options'],$appBase.'/'.$service,'Gateway::appClient/$1/$2/$3/'.$service);
}
$routes->get($appBase.'/files/(:segment)','Gateway::download/$1/$2/$4/$3');

$routes->post($base.'/webhooks/resend','Gateway::webhook/$1/$2');
