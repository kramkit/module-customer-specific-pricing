<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 4 || !getenv('PRICING_TEST_DB') || !ctype_digit($argv[2])
    || (int)$argv[2] <= 0 || !in_array($argv[3], ['on', 'off'], true)
) {
    throw new RuntimeException('Supply a disposable root, store ID and expected on/off state. Set PRICING_TEST_DB.');
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
if ($om->get(ResourceConnection::class)->getConnection()->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB')) {
    throw new RuntimeException('The disposable database name must match.');
}
$storeId = (int)$argv[2];
$om->get(StoreManagerInterface::class)->setCurrentStore($storeId);
$enabled = $argv[3] === 'on';
if ($enabled !== $om->get(Config::class)->isCatalogPricesEnabled($storeId)) {
    throw new RuntimeException('Check the effective store configuration.');
}
foreach ([
    'catalog_product_view' => 'unit-price.phtml',
    'catalog_category_view' => 'listing.phtml',
    'catalogsearch_result_index' => 'listing.phtml',
    'cms_index_index' => null,
] as $action => $template) {
    $layout = $om->create(LayoutInterface::class);
    $update = $layout->getUpdate();
    $update->addHandle(['default', $action]);
    $om->get(ManagerInterface::class)->dispatch('layout_load_before', ['full_action_name' => $action, 'layout' => $layout]);
    $update->load();
    $xml = $update->asSimplexml()->asXML();
    foreach (['js/unit-price.js', 'css/unit-price.css', 'unit-price.phtml', 'listing.phtml'] as $asset) {
        $expected = $enabled && $template && ($asset === $template || !str_ends_with($asset, '.phtml'));
        if (substr_count($xml, 'KramKit_CustomerSpecificPricing::' . $asset) !== (int)$expected) {
            throw new RuntimeException("Unexpected $asset count for $action.");
        }
    }
    echo "PASS  $action includes exactly the expected price assets and marker templates.\n";
}
