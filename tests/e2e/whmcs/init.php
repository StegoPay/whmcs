<?php
// Stand-in for WHMCS's init.php: its database (SQLite through Laravel, as WHMCS's Capsule is) and a few classes.
define('WHMCS', true);
require getenv('E2E_AUTOLOAD');
use Illuminate\Database\Capsule\Manager;
if (!class_exists('WHMCS\Database\Capsule')) {
    class_alias(Manager::class, 'WHMCS\Database\Capsule');
}
$db = new Manager();
$db->addConnection(['driver' => 'sqlite', 'database' => getenv('E2E_DB')]);
$db->setAsGlobal();
if (!class_exists('WHMCS\Config\Setting')) {
    eval('namespace WHMCS\Config; class Setting { public static function getValue($k) { return $k === "SystemURL" ? getenv("E2E_SYSTEMURL") : null; } }');
}
