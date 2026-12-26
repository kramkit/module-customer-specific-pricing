# My Prices in the customer account

Set **Enable My Prices** to **Yes** for the store view under **Stores → Configuration → Catalog → Customer-Specific Pricing → Price Agreements**. The page also requires **Apply Customer Prices**. For several items at once, enable [quick order](quick-order.md) in the same section. Buyers sign in to see **My Prices** in their account navigation. The page is private and uses the current store view.

Enter an exact, case-sensitive SKU or leave the SKU blank to see all eligible items. Quantity defaults to one and accepts positive amounts below 100,000,000 with up to four decimal places. Select **Apply filters** to recalculate the offers. **Next page** and **Start over** retain both filters.

Each item shows the current winning customer unit price, the end of that price when applicable, and any lower winning customer prices at higher quantities. Select a quantity break to check the offer for that SKU and quantity. Select the item name to open its product page. The page lists visible, saleable simple and virtual items that support customer pricing. The prices follow the current store view's display currency and tax settings.

**Add to Cart** submits the displayed quantity through Magento. It is available when a customer price wins at the current quantity. Magento checks quantity and purchase eligibility and recalculates pricing using the resulting cart. Cart discounts and tax can affect the payable amount.

**Download CSV** exports the current filtered page of up to 20 items with any displayed quantity breaks. When results span multiple pages, select **Include all matching items** before downloading to export matching prices at the current quantity across pages, up to 1,000 products and 10,000 CSV records. The CSV uses the website's base currency and the catalog input tax basis shown near the button.

Prices are evaluated again for each request. An export reflects the terms available during generation. A later catalog change or a newly published revision can change the cart amount. A CSV file contains private business information. Store it securely and share it only with authorized colleagues.

A page checks up to 500 candidate products before returning control. Large catalogs can have many excluded products, such as items with better public prices. If you cannot reach a price by paging, enter the exact SKU. A complete export checks up to 2,000 candidates and fails cleanly if the scan or output limit is reached. Use individual page downloads for larger books.

## Find negotiated variants

With quick order enabled, select **Find variants by parent SKU**. Enter an exact configurable parent SKU and a quantity for comparing unit prices. You can also specify an exact child SKU. Keep case and spaces intact. A child must belong to that parent. Both products must be available in the store and the buyer must be allowed to see the price and purchase them. A restricted or unrelated parent produces the same empty result as a parent with no eligible prices.

The finder shows up to 20 negotiated selections per page, including offers that start at a higher quantity. The display includes the option names and values available in the current store. A page scans up to 500 candidates. Use the exact child filter to locate a particular variant when a large catalog has many excluded rows.

Enter the quantities to add and select **Review selected variants**. A matching selection already in the cart contributes its current parent-line quantity. Other sizes and colors keep their own quantities and tiers. If one child is already in the cart as a standalone product, under another parent, or split across lines, resolve that conflict in the cart before reviewing again.

The main price book CSV export covers standalone offers. For mixed orders use the [variant sheet example](quick-order-variants.csv). Headless clients can load [negotiated variants with GraphQL](graphql.md#negotiated-variants-in-the-price-book).
