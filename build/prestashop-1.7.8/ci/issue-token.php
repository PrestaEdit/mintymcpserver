<?php

declare(strict_types=1);

/**
 * CI only: prepares a test shop and prints an MCP access key of employee #1 with every right.
 * Run inside the shop: php /tmp/mmcp-ci/issue-token.php from the shop root (smoke.sh copies it there).
 */
define('_PS_ADMIN_DIR_', getcwd() . '/admin-dev');
require getcwd() . '/config/config.inc.php';
require getcwd() . '/modules/mintymcpserver/vendor/autoload.php';

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Service\TokenIssuer;

$all = array_map(static function ($capability) { return $capability->value; }, Capability::cases());
Configuration::updateValue(ModuleSettings::KEY_CAPABILITIES, json_encode($all));
Configuration::updateValue(ModuleSettings::KEY_COMPACT_TOOLS, 0);
Configuration::updateValue(ModuleSettings::KEY_RATE_LIMIT, 100000);
Configuration::updateValue('PS_ORDER_RETURN', 1);

$employee = new Employee(1);
$settings = new ModuleSettings();
$issuer = new TokenIssuer(new TokenRepository(Db::getInstance()), new AccessResolver($settings, new EmployeePermissionChecker()), $settings);
echo $issuer->issue($employee, (int) Configuration::get('PS_SHOP_DEFAULT'), 'ci', $all, 30, null)->plainSecret;
