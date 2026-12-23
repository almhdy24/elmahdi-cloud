<?php

$routes->setAutoRoute(false);
$routes->get('/', 'Gateway::health');
$routes->get('api/v1/health', 'Gateway::health');
$routes->get('api/v1/health/ready', 'Gateway::ready');
$routes->set404Override('App\Controllers\Gateway::missing');
$routes->match(['post', 'options'], 'api/v1/owner/(:segment)', 'Gateway::owner/$1');
$base = 'api/v1/projects/(:segment)/envs/(:segment)';
$appBase = $base.'/apps/(:segment)';
foreach (['config','flags','notices'] as $service) {
    $routes->match(['get','options'],$appBase.'/'.$service,'Gateway::appClient/$1/$2/$3/'.$service);
}
foreach (['database','auth','licenses','push','feedback','backup'] as $service) {
    $methods=in_array($service,['database','feedback','backup'],true)?['get','post','options']:['post','options'];
    $routes->match($methods,$appBase.'/'.$service.'/(:segment)','Gateway::appClient/$1/$2/$3/'.$service.'/$4');
}
// Two-segment license routes: licenses/trial/{start,status} and licenses/admin/{op}. The controller sees `trial-start`, `admin-list`, ...
foreach (['trial','admin'] as $group) {
    $routes->match(['post','options'],$appBase.'/licenses/'.$group.'/(:segment)','Gateway::appClient/$1/$2/$3/licenses/'.$group.'-$4');
}
foreach (['app-storage','storage','objects','ai','events','mail','crash'] as $service) {
    $routes->match(['post','options'],$appBase.'/'.$service,'Gateway::appClient/$1/$2/$3/'.$service);
}
// Sync relay (docs/SYNC_RELAY.md): sync/status, sync/hello, ... and two-segment routes sync/group/create, sync/devices/add, ...
// The controller sees `group-create`, `devices-add`, ... and refuses any path that is not the canonical one.
$routes->match(['post','options'],$appBase.'/sync/(:segment)','Gateway::appClient/$1/$2/$3/sync/$4');
$routes->match(['post','options'],$appBase.'/sync/(:segment)/(:segment)','Gateway::appClient/$1/$2/$3/sync/$4-$5');
$routes->get($appBase.'/files/(:segment)','Gateway::download/$1/$2/$4/$3');
$routes->get($base.'/feedback-files/(:segment)/(:segment)','Gateway::feedbackFile/$1/$2/$3/$4');

$routes->post($base.'/webhooks/resend','Gateway::webhook/$1/$2');
