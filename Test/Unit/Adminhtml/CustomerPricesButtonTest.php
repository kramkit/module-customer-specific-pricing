<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\Button\CustomerPrices;
use Magento\Backend\Model\UrlInterface;
use Magento\Customer\Controller\RegistryConstants;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Registry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class CustomerPricesButtonTest extends TestCase
{
    #[DataProvider('hidden')]
    public function testHiddenWithoutPermissionOrExistingCustomer(bool $allowed, ?int $id): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects(self::once())->method('isAllowed')
            ->with('KramKit_CustomerSpecificPricing::view')->willReturn($allowed);
        $registry = $this->createMock(Registry::class);
        $registry->expects($allowed ? self::once() : self::never())->method('registry')
            ->with(RegistryConstants::CURRENT_CUSTOMER_ID)->willReturn($id);
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::never())->method('getUrl');
        self::assertSame([], (new CustomerPrices($registry, $authorization, $url))->getButtonData());
    }

    public static function hidden(): array
    {
        return [[false, 7], [true, null], [true, 0], [true, -1]];
    }

    public function testLinksToCustomerFilter(): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $registry = $this->createMock(Registry::class);
        $registry->method('registry')->with(RegistryConstants::CURRENT_CUSTOMER_ID)->willReturn(7);
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::once())->method('getUrl')
            ->with('customerpricing/agreement/index', ['_query' => ['customer_id' => 7]])
            ->willReturn('https://example.test/admin/?customer_id=7');
        $button = (new CustomerPrices($registry, $authorization, $url))->getButtonData();
        self::assertSame('Customer Prices', (string)$button['label']);
        self::assertSame('https://example.test/admin/?customer_id=7', json_decode(
            substr($button['on_click'], strlen('location.href = '), -1), true, 512, JSON_THROW_ON_ERROR
        ));
    }
}
