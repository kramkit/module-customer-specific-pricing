<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Console;

use KramKit\CustomerSpecificPricing\Console\Command\ExplainCommand;
use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;

final class ExplainCommandDiTest extends TestCase
{
    public function testSimulatorIsInjectedThroughItsProxyDuringCommandDiscovery(): void
    {
        $constructor = new ReflectionMethod(ExplainCommand::class, '__construct');
        $parameters = $constructor->getParameters();
        self::assertNotEmpty($parameters);
        self::assertSame('simulator', $parameters[0]->getName());
        $type = $parameters[0]->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertSame(Simulator::class, $type->getName());

        $config = simplexml_load_file(dirname(__DIR__, 3) . '/etc/di.xml');
        self::assertNotFalse($config);
        $config->registerXPathNamespace('xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $arguments = $config->xpath(
            '/config/type[@name="' . ExplainCommand::class . '"]/arguments/argument[@name="simulator"]'
        );
        self::assertIsArray($arguments);
        self::assertCount(1, $arguments);
        $attributes = $arguments[0]->attributes('http://www.w3.org/2001/XMLSchema-instance');
        self::assertSame('object', (string)$attributes['type']);
        // Magento generates the proxy as a subclass of the constructor's declared type.
        self::assertSame($type->getName() . '\\Proxy', trim((string)$arguments[0]));
    }
}
