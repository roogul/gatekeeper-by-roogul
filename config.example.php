<?php
/**
 * Gatekeeper by ROOGUL — copy to config/gatekeeper-by-roogul.php to override
 * settings per environment. Anything set here wins over the CP settings.
 */

use craft\helpers\App;

return [
    // Force maintenance on/off for every site, ignoring the CP switch.
    // Unset env var = use the CP switch.
    // 'forceMaintenance' => App::env('GATEKEEPER_MAINTENANCE'),

    // 'allowedIps' => ['203.0.113.10', '10.0.0.0/8'],
    // 'allowMcp' => true,
    // 'maintenancePath' => 'maintenance',
    // 'maintenanceStatusCode' => 200, // or 503 for search engines
    // 'retryAfter' => 1800,
    // 'maintenanceTemplate' => '_maintenance',
    // 'logIpAddresses' => false,
];
