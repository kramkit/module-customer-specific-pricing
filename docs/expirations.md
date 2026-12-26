# Price Expirations

Open **Catalog → Price Expirations**, select a website and choose the next 7, 30 or 90 days. On the first visit, the page uses the first storefront website and a 30-day window. Filter by manual agreements, externally managed agreements or shared price list rows. Shared prices require **View Shared Price Lists** permission.

The UTC window starts when the page loads. The queue shows prices that have already started, have a future end in the window and have no current or scheduled linked renewal. It sorts by the soonest expiry and shows up to 25 rows per page. The counts cover the selected website and window across the price types you can view. A shared price list contributes one count for each expiring price row.

- Open an individual agreement by its ID. For a manual agreement, choose **Schedule renewal** to review and confirm successor terms if your role can manage customer prices. The successor starts at the original agreement’s exclusive end time.
- Use the displayed source name to identify who manages an externally managed agreement. Coordinate extensions through that source system.
- Open the shared price list code and revision to review its terms. Manage changes through the shared price list review and publication workflow. See [Shared Price Lists](price-lists.md).
- Choose **Select agreements for bulk renewal** to open the Customer-Specific Pricing workbench with the same website and expiry window. Select eligible agreements there and choose **Renew selected**. See [Mass renewal](mass-renewal.md).

## Daily email for the sales team

In **Stores → Configuration → Catalog → Customer-Specific Pricing → Price Expiration Digest**, select a website. Enter one team mailbox, choose a window of 7, 30 or 90 days and choose the delivery hour in UTC. Set **Enable Price Expiration Digest** to **Yes** and save. The default is off, with a 30-day window and 08:00 UTC delivery hour. Check website overrides before changing inherited values. A shared default recipient can receive separate emails for several websites.

This feature runs independently of storefront pricing. It uses the website’s active default store view, its General Contact sender identity and the standard Magento email transport. The email contains the website name, UTC dates, total count, counts by type and instructions for opening the Admin queue. It covers all three types regardless of the mailbox owner's Admin permissions. Choose a trusted internal address. It omits contract amounts, references, products, customer details and login links.

Run this read-only command after saving the settings. Substitute your website ID.

```sh
bin/magento kramkit:customer-pricing:reminder --website=1
```

The result includes the latest attempt if available. An enabled configuration also returns the window, counts and earliest ending time. The recipient is omitted. Invalid settings or an unknown website produce a nonzero exit code.

| Status | Meaning |
|---|---|
| `disabled` | The digest is off for this website. |
| `scheduled` | The delivery hour has not arrived today. |
| `mail_disabled` | The default store is missing or inactive, or Magento email is disabled. |
| `empty` | No qualifying prices need attention. |
| `due` | A run now would try to reserve delivery. The preview does not reserve or send anything. |
| `already_attempted` | The UTC day has a recorded attempt. Inspect `last_attempt.status`. |

Magento’s default cron group runs `kramkit_customer_pricing_expiration_digest` at 15 minutes past each hour. The first eligible check at or after the chosen hour reserves the delivery. A missed run can catch up later that UTC day. Empty or mail-disabled checks leave the day available. For a 23:00 UTC setting, the last scheduled check is 23:15 UTC.

Only the most recent attempt per website is stored in `kramkit_price_digest`. The row records the UTC day, start time, number of expiring rows and state. A `claimed` state indicates an in-progress or interrupted attempt. A `submitted` state means the email transport returned successfully. Verify inbox delivery with the mail provider. A `failed` state means the transport or message preparation raised an error. Check Magento cron, sender settings and transport logs. The module avoids same-day retries after an uncertain outcome, even if the recipient changes. Use the Admin queue for immediate follow-up. The next UTC day can reserve a fresh delivery.
