<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Resolver;

use KramKit\CustomerSpecificPricing\Model\PriceBook\Book;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Variants;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;

class CustomerPriceBook implements ResolverInterface
{
    public function __construct(private readonly Book $book, private readonly Variants $variants)
    {
    }

    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ): array {
        if (!$context instanceof ContextInterface
            || (int)$context->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER
            || (int)$context->getUserId() < 1
        ) {
            throw new GraphQlAuthorizationException(__('Sign in as a customer to see your prices.'));
        }
        $quantity = $args['quantity'] ?? '1';
        $sku = $args['sku'] ?? '';
        $parent = $args['parent_sku'] ?? '';
        $after = $args['after'] ?? '0';
        $limit = $args['page_size'] ?? 20;
        if (!is_string($parent) || !is_string($quantity) || !is_string($sku) || (!is_string($after) && !is_int($after))
            || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', (string)$after) || (float)$after > 4294967295
            || !is_int($limit) || $limit < 1 || $limit > 20
        ) {
            throw new GraphQlInputException(__('Enter valid price book options.'));
        }
        try {
            $buyer = (int)$context->getUserId();
            $page = $parent === ''
                ? $this->book->page($buyer, $quantity, $sku, (int)$after, $limit)
                : $this->variants->page($buyer, $parent, $quantity, (int)$after, $sku, $limit);
        } catch (\Throwable) {
            throw new GraphQlInputException(__('Your prices are unavailable for these options.'));
        }
        $items = [];
        foreach ($page['items'] as $item) {
            $breaks = [];
            foreach ($item['breaks'] as $break) {
                $breaks[] = ['quantity' => $break['quantity'], 'unit_price' => $break['unit_price']];
            }
            $options = [];
            if ($parent !== '') {
                foreach ($item['variant_options'] ?? [] as $option) {
                    $options[] = ['label' => $option['label'], 'value' => $option['value']];
                }
            }
            $items[] = [
                'sku' => $item['sku'], 'name' => $item['name'], 'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'], 'breaks' => $breaks, 'ends_at' => $item['ends_at'],
                'variant_options' => $options,
            ];
        }
        return [
            'items' => $items, 'quantity' => $page['quantity'], 'currency' => $page['currency'],
            'includes_tax' => $page['includes_tax'],
            'next_after' => $page['next_after'] === null ? null : (string)$page['next_after'],
        ];
    }
}
