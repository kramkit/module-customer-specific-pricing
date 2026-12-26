# Mass renewal

In the Customer-Specific Pricing workbench, use an expiry filter to find agreements. Select eligible rows on the current page and choose **Renew selected** to fill a fresh draft with their IDs. For agreements across multiple pages, go to **Catalog → Bulk Price Renewals** and paste their IDs into the form.

1. Enter 1 to 100 distinct agreement IDs separated by commas, spaces or new lines.
2. Choose a common end in UTC using `YYYY-MM-DD HH:MM:SS`. This end must be later than every selected agreement’s end. Each successor starts at its predecessor’s exclusive end.
3. Leave the adjustment blank to carry forward the existing terms, or enter the percentage change in unit price. For example, `+5` turns a fixed price of 20.0000 into 21.0000. For an agreement that gives 20% off the regular price, `+5` changes the discount to 16%. The payable share of the regular price goes from 80% to 84%. Negative values reduce the payable amount. The renewal retains the same price type and stores the adjusted value to four decimal places.
4. Choose **Review Renewals** and check every customer, SKU, website, minimum quantity and price. A marked increase compares the individual agreement terms. The final storefront price still depends on Magento’s regular price, eligible discounts and other pricing rules.
5. Select the confirmation and choose **Schedule Renewals** within 15 minutes. A review with potential price increases also needs the separate increase acknowledgement and the **Approve Higher Prices on Bulk Renewal** permission. An Admin role must have both **Create, Replace and Revoke Customer Prices** and **Schedule Multiple Agreement Renewals** to use the page.

Mass renewal is available for unrevoked, non-ERP individual agreements with future end dates and no current successor. Customer, website, exact SKU, currency, minimum quantity and reference carry forward. Price list entries stay outside this workflow. A changed agreement, a newly scheduled successor or an overlapping agreement can invalidate the review. The system creates and links every successor in one transaction. If a write attempt fails, review the latest terms before scheduling again.
