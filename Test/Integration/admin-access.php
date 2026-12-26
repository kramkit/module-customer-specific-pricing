<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist;
use Magento\Authorization\Model\Role;
use Magento\Authorization\Model\Rules;
use Magento\Framework\Acl\Builder;
use Magento\Framework\Acl\Data\CacheInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;

if (PHP_SAPI !== 'cli' || $argc !== 2 || !getenv('PRICING_TEST_DB')) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply the disposable Magento root.');
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$om->configure($om->get(ConfigLoaderInterface::class)->load('adminhtml'));
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use a disposable database with an independent connection.');
}

$prefix = 'KramKit_CustomerSpecificPricing::';
$profiles = [
    'Viewer' => ['view'],
    'Editor' => ['view', 'manage'],
    'Reviewer' => ['lists', 'lists_publish'],
    'Planner' => ['view', 'manage', 'bulk'],
];
$checks = [
    Agreement\Index::ADMIN_RESOURCE => 'view',
    Agreement\Create::ADMIN_RESOURCE => 'manage',
    Pricelist\Index::ADMIN_RESOURCE => 'lists',
    Pricelist\Decide::ADMIN_RESOURCE => 'lists_publish',
    $prefix . 'lists_edit' => 'lists_edit',
    $prefix . 'bulk' => 'bulk',
    $prefix . 'approve_increase' => 'approve_increase',
    $prefix . 'config' => 'config',
    $prefix . 'sync_write' => 'sync_write',
    $prefix . 'sync_revoke' => 'sync_revoke',
    $prefix . 'sync_status' => 'sync_status',
];
if (count($checks) !== 11 || Batch\Index::ADMIN_RESOURCE !== $prefix . 'manage'
    || Agreement\Revoke::ADMIN_RESOURCE !== $prefix . 'manage'
) {
    throw new RuntimeException('Check Admin resource separation.');
}

$roles = [];
$builder = $om->get(Builder::class);
$cache = $om->get(CacheInterface::class);
$db->beginTransaction();
try {
    // Use real role rules without assigning any role to a user.
    foreach ($profiles as $name => $grants) {
        $role = $om->create(Role::class);
        $role->setName('Pricing ' . $name . ' ' . bin2hex(random_bytes(6)))
            ->setPid(0)->setRoleType('G')->setUserType(2)->save();
        $roles[$name] = (int)$role->getId();
        $rules = $om->create(Rules::class);
        $rules->setRoleId($roles[$name])->setResources(
            array_map(static fn (string $key): string => $prefix . $key, $grants)
        )->saveRel();
    }
    $cache->clean();
    $acl = $builder->resetRuntimeAcl()->getAcl();
    foreach ($roles as $name => $id) {
        foreach ($checks as $key => $action) {
            if ($key !== $prefix . $action || !$acl->hasResource($key)
                || $acl->isAllowed((string)$id, $key) !== in_array($action, $profiles[$name], true)
            ) {
                throw new RuntimeException("Unexpected permission for $name and $action.");
            }
            echo "PASS  $name has the intended permission for $action.\n";
        }
    }
} finally {
    $db->rollBack();
    $builder->resetRuntimeAcl();
    $cache->clean();
}
foreach (['authorization_role', 'authorization_rule'] as $table) {
    if ($db->fetchOne($db->select()->from($resource->getTableName($table), 'role_id')
        ->where('role_id IN (?)', array_values($roles))->limit(1))) {
        throw new RuntimeException('Temporary role data was retained.');
    }
}
echo "PASS  Temporary roles and rules were rolled back.\n";
