# Import customer prices in Magento Admin

Open **Catalog > Customer Price Imports**. The permission to manage customer-specific prices controls access. Admin and CLI imports appear in the same history.

1. Prepare a UTF-8 CSV using the [file contract](import.md#file-contract) and [example](example.csv). Use the IDs, SKUs and currencies from the target Magento installation.
2. Choose the CSV and select **Preview CSV**. The preview validates all rows in a transaction that rolls back. If validation fails, correct the first reported row and preview again.
3. Review the validated count, the first five data rows and the full original file. Select the same file under **Validated CSV**, check the confirmation and select **Apply CSV import** within 15 minutes. Changing the bytes requires a fresh preview. An invalid or overlapping row during application rolls back the full import. A successful import records the Admin actor ID and opens the new batch in history.

Batch history can be filtered by website or exact batch ID. The website filter finds batches that still contain agreements on that website. Counts and undo eligibility refer to the entire batch, including agreements on other websites. History includes CLI imports and displays incomplete batches while at least one original agreement remains in the database.

To revoke an unchanged batch, choose **Preview undo**. Verify the batch ID and number of agreements, then check the confirmation and select **Confirm batch undo** within 15 minutes. Magento locks and checks all members again before revoking them. If an agreement was removed, individually revoked or replaced, undo fails. All successful revocations are applied together, record the Admin actor and preserve the original agreements and batch metadata for audit.
