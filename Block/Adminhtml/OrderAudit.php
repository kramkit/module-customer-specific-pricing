<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Adminhtml;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use Magento\Framework\App\ResourceConnection;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;

class OrderAudit extends Template
{
    public function __construct(
        Context $context,
        private readonly Registry $registry,
        private readonly ResourceConnection $resources,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getAuditRows(): array
    {
        if (!$this->_authorization->isAllowed('KramKit_CustomerSpecificPricing::view')) {
            return [];
        }
        $order = $this->registry->registry('current_order');
        if (!$order) {
            return [];
        }
        $rows = [];
        foreach ($order->getAllItems() as $item) {
            $id = (int) $item->getData('kramkit_price_id');
            if ($id > 0) {
                $rows[] = ['sku' => (string) $item->getSku(), 'agreement_id' => $id];
            }
        }
        return $rows;
    }

    /** Resolve historical revisions in one read. Never link a list row to the individual editor. */
    public function getSources(array $rows): array
    {
        if (!$rows || !$this->_authorization->isAllowed('KramKit_CustomerSpecificPricing::view')) {
            return [];
        }
        $canViewLists = $this->_authorization->isAllowed('KramKit_CustomerSpecificPricing::lists');
        $db = $this->resources->getConnection();
        $query = $db->select()->from(
            ['a' => $this->resources->getTableName(AgreementManager::TABLE_NAME)],
            ['agreement_id', 'price_list_id']
        )->joinLeft(
            ['h' => $this->resources->getTableName(Manager::HEADER)],
            'h.list_id = a.price_list_id',
            $canViewLists ? ['code', 'revision'] : []
        )->where('a.agreement_id IN (?)', array_unique(array_column($rows, 'agreement_id')));
        $sources = [];
        foreach ($db->fetchAll($query) as $row) {
            $id = (int)$row['agreement_id'];
            if ($row['price_list_id'] === null) {
                $sources[$id] = ['url' => $this->getUrl('customerpricing/agreement/index', ['agreement_id' => $id])];
            } elseif ($canViewLists && isset($row['revision'])) {
                $sources[$id] = [
                    'url' => $this->getUrl('customerpricing/pricelist/index', ['list_id' => $row['price_list_id']]),
                    'label' => __('%1, revision %2', $row['code'], $row['revision']),
                ];
            }
        }
        return $sources;
    }
}
