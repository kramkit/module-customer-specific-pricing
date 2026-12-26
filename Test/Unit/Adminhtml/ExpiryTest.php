<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\Expiry;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Expiry\Index;
use KramKit\CustomerSpecificPricing\Model\Agreement\ExpirationQueue;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ExpiryTest extends TestCase
{
    public function testControllerAndCatalogMenuRequireViewPermission(): void
    {
        $menu = simplexml_load_file(dirname(__DIR__, 3) . '/etc/adminhtml/menu.xml');
        $entries = $menu->xpath('/config/menu/add[@id="' . Index::MENU_ID . '"]');
        self::assertCount(1, $entries);
        self::assertSame('Magento_Catalog::catalog', (string) $entries[0]['parent']);
        self::assertSame(Index::ROUTE, (string) $entries[0]['action']);
        self::assertSame(Index::ADMIN_RESOURCE, (string) $entries[0]['resource']);
        self::assertSame('KramKit_CustomerSpecificPricing::view', Index::ADMIN_RESOURCE);

        $title = $this->createMock(Title::class);
        $title->expects(self::once())->method('prepend')->with(self::callback(
            static fn ($value): bool => (string) $value === 'Price Expirations'
        ))->willReturnSelf();
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($title);
        $page = $this->createMock(Page::class);
        $page->expects(self::once())->method('setActiveMenu')->with(Index::MENU_ID)->willReturnSelf();
        $page->method('getConfig')->willReturn($config);
        $factory = $this->createStub(PageFactory::class);
        $factory->method('create')->willReturn($page);
        $controller = new Index($this->createStub(Context::class), $factory);
        self::assertInstanceOf(HttpGetActionInterface::class, $controller);
        self::assertSame($page, $controller->execute());
    }

    public function testDefaultWebsiteIsAnActualStorefrontWebsiteAndSharedIsExcludedForViewOnlyRole(): void
    {
        $report = ['page' => 1, 'pages' => 1, 'rows' => []];
        $queue = $this->createMock(ExpirationQueue::class);
        $queue->expects(self::once())->method('page')->with(4, 30, 'all', 1, false)->willReturn($report);
        $block = $this->block($queue);

        self::assertSame(['website_id' => 4, 'days' => 30, 'type' => 'all'], $block->getViewData()['filters']);
        self::assertSame($report, $block->getViewData()['report']);
        self::assertArrayNotHasKey(0, $block->getWebsiteOptions());
        self::assertArrayNotHasKey('shared', $block->getTypeOptions());
        self::assertFalse($block->canManage());
        self::assertFalse($block->canManageBulk());
    }

    public function testPaginationAndWorkbenchLinksRetainTheirSupportedFilters(): void
    {
        $parameters = ['website_id' => '9', 'days' => '7', 'type' => 'shared', 'page' => '2'];
        $queue = $this->createMock(ExpirationQueue::class);
        $queue->expects(self::once())->method('page')->with(9, 7, 'shared', 2, true)->willReturn([]);
        $urls = $this->createMock(UrlInterface::class);
        $urls->expects(self::exactly(2))->method('getUrl')->willReturnCallback(static function ($route, $params): string {
            if ($route === Index::ROUTE) {
                self::assertSame(['_query' => ['website_id' => 9, 'days' => 7, 'type' => 'shared', 'page' => 3]], $params);
                return '/next';
            }
            self::assertSame('customerpricing/agreement/index', $route);
            self::assertSame(['_query' => ['website_id' => 9, 'expires_within' => 7]], $params);
            return '/workbench';
        });
        $block = $this->block($queue, $parameters, ['lists', 'manage', 'bulk'], urls: $urls);

        self::assertArrayHasKey('shared', $block->getTypeOptions());
        self::assertTrue($block->canManageBulk());
        self::assertSame('/next', $block->getPageUrl(3));
        self::assertSame('/workbench', $block->getWorkbenchUrl());
    }

    #[DataProvider('invalidParameters')]
    public function testInvalidFiltersDoNotFetchRows(array $parameters): void
    {
        $queue = $this->createMock(ExpirationQueue::class);
        $queue->expects(self::never())->method('page');
        $block = $this->block($queue, $parameters);

        self::assertNull($block->getViewData()['report']);
        self::assertSame('Select an available website, expiry window and price type, then apply the filters again.', (string) $block->getViewData()['error']);
    }

    public static function invalidParameters(): iterable
    {
        yield 'missing website' => [['website_id' => '100']];
        yield 'non-scalar website' => [['website_id' => ['4']]];
        yield 'unsupported window' => [['days' => '45']];
        yield 'shared without permission' => [['type' => 'shared']];
        yield 'malformed type' => [['type' => ['manual']]];
        yield 'malformed page' => [['page' => '1.5']];
    }

    public function testLoadFailureUsesTranslatedMessageAndLogsInternalErrorOnce(): void
    {
        $failure = new \RuntimeException('internal query details');
        $queue = $this->createMock(ExpirationQueue::class);
        $queue->expects(self::once())->method('page')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical')->with($failure);
        $block = $this->block($queue, logger: $logger);

        self::assertNull($block->getViewData()['report']);
        self::assertSame('Price expirations could not be loaded. Refresh the page or check the application logs.', (string) $block->getViewData()['error']);
    }

    private function block(
        ExpirationQueue $queue,
        array $parameters = [],
        array $permissions = [],
        ?LoggerInterface $logger = null,
        ?UrlInterface $urls = null
    ): Expiry {
        $block = (new \ReflectionClass(Expiry::class))->newInstanceWithoutConstructor();
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnCallback(static fn ($key, $default = null) => $parameters[$key] ?? $default);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $allowed = array_map(static fn (string $permission): string => 'KramKit_CustomerSpecificPricing::' . $permission, $permissions);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => in_array($resource, $allowed, true)
        );
        $websites = [];
        foreach ([0, 4, 9] as $id) {
            $website = $this->createStub(Website::class);
            $website->method('getId')->willReturn($id);
            $website->method('getName')->willReturn('Website ' . $id);
            $websites[] = $website;
        }
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn($websites);
        foreach ([
            '_request' => $request, '_authorization' => $authorization, '_storeManager' => $stores,
            '_urlBuilder' => $urls ?? $this->createStub(UrlInterface::class),
            'queue' => $queue, 'logger' => $logger ?? $this->createStub(LoggerInterface::class)
        ] as $property => $value) {
            (new \ReflectionProperty(Expiry::class, $property))->setValue($block, $value);
        }
        return $block;
    }
}
