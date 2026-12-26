# Quick order in My Prices

Quick order lets signed-in buyers check several negotiated products together, compare the next quantity break and add the reviewed quantities to their Magento cart. The buyer still completes checkout in Magento.

## Enable it for one store view

Go to **Stores → Configuration → Catalog → Customer-Specific Pricing → Price Agreements**. Select the store view. Enable **Apply Customer Prices**, **Enable My Prices** and **Enable Quick Order in My Prices**. Save and refresh the configuration cache. Quick order is off by default, including on upgrades. Disabling just quick order leaves the other My Prices features available.

Use the [installation steps](../README.md#install-or-upgrade-in-a-disposable-store) when upgrading. Enable Magento Catalog Inventory, Magento Checkout and Magento Configurable Product. Verify stock rules, tax settings and any custom cart observers in a test store.

## Enter quantities

Open **My Account → My Prices**. Choose one way to enter an order.

- Enter the quantities to **add** next to the products on this page. Leave other fields blank. Review the selection before navigating to another page. A single page shows up to 20 products.
- Select **Find variants by parent SKU**. Search for the exact SKU of the configurable product. Optionally narrow the selection with the exact variant SKU. Enter the quantities to add for the variants you want and choose **Review selected variants**.
- Open **Quick order from a sheet**. Paste cells from a spreadsheet, or select a UTF-8 `.csv` or `.tsv` file. Choose **Review sheet**. A sheet can include products from different price book pages and can mix standalone products and variants.

The [standalone order sheet](quick-order.csv) uses an optional `sku,qty` header. Replace the example values with real SKUs and quantities.

```csv
sku,qty
EXAMPLE-A,9
"EXAMPLE-B, LARGE",3
```

The [mixed order sheet](quick-order-variants.csv) uses the required `sku,qty,parent_sku` header. Enter the exact child SKU in the first column and the exact configurable parent SKU in the third column. Include an empty third field for every standalone row.

```csv
sku,qty,parent_sku
EXAMPLE-A,9,
EXAMPLE-TEE-BLUE-M,2,EXAMPLE-TEE
EXAMPLE-TEE-RED-L,1,EXAMPLE-TEE
```

Use a comma or a tab consistently. In either header, the second column can be named `qty` or `quantity`. Match SKU case and spaces exactly. Double quotes inside a quoted field must be doubled. Keep each product on one physical line. Blank lines are skipped. Each SKU in the first column can appear only once, even when the same child belongs to multiple configurable products. Use positive quantities below 100,000,000 with a decimal point and up to four decimal places. Product quantity rules still apply.

The limit is 50 distinct SKUs and 32 KiB per sheet. Ensure the server accepts an upload of that size plus the form fields. The [price book download](my-prices.md) contains multiple tiers and additional columns. Copy the desired standalone SKUs and quantities into a new sheet and add parent SKUs to any variant rows.

## Read the estimate

The review shows each current cart quantity, the amount to add, the resulting quantity and its winning negotiated price. Variant rows also show the exact parent SKU and available option labels. Quantities for different variants of the same parent are evaluated separately. Eligible visible standalone simple and virtual products and eligible configurable variants can be ordered together. The variant must belong to the specified parent and have a winning agreement on its child SKU. Each option required to select the variant must be determined by the child SKU. If a native price wins, an item requires custom options or a quantity fails validation, correct or remove the affected row and review the list again. The module withholds confirmation for the entire sheet until all its rows qualify.

The total covers the resulting quantities of **reviewed lines only**, including units already in the cart. The estimate uses the website base currency and catalog input tax basis. It shows the original four-decimal unit price and rounds the unit to two decimals before multiplying and rounding the line amount. Final currency conversion, tax, shipping and cart discounts can change the amount due.

For example, nine units at €19 cost €171. Ten units at €15 cost €150. If the next negotiated threshold is available and reduces the line total, the review shows the €21 saving. Select **Review suggested quantities** to compare a new sheet containing those changes. Only the additional units needed to reach each threshold are requested. If six units are already in the cart, the suggested sheet adds four. A cheaper unit price alone never triggers a suggestion.

## Confirm or recover

Choose **Add all to cart** to submit the quantities in the current review. Each confirmation is bound to the buyer, session, store and cart. A processed review supersedes the previous one in that session. Confirm within 15 minutes. A successful submission opens the Magento cart. Review the final cart before checking out.

Another session can change the cart. A price can expire or an item can sell out. The module checks the current cart, offer, quantities and availability again during confirmation. If a valid confirmation fails, return to My Prices in the same store and session. The original SKUs, quantities and any parent SKUs are offered for editing once, for up to 15 minutes. Check them before reviewing again. An invalid, expired or already used token cannot recreate an order.

The module uses a single Magento database transaction for the reviewed cart changes and checks the resulting quantities and agreement IDs. The review reserves no stock. External effects of third-party observers, such as calls to inventory services, can fall outside the database transaction. Test these integrations separately.
