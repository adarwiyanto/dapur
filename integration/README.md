# Dapur - HOPe integration (review/staging)

Do not deploy either repository independently without the coordinated migration.
The files under `integration/hope/` are the companion HOPe repo files, not Dapur routes.

1. Back up both databases and test against copies. Apply Dapur
   `updates/20261218_hope_engine.sql` and HOPe `db/updates_dapur_receipts.sql`.
   Alternatively, after deploying the migration hotfix, log in as Owner on each
   application. Open Penerimaan Dapur Adena in HOPe and Produksi HOPE in Dapur,
   confirm the database backup and use the activation button. It creates only
   missing integration tables; partial migrations can be retried.
2. Configure the shared token on both servers using the environment or private
   config.php as described in `docs/hope-dapur-integration.md`. Never commit it.
   Deploy `core/hope_dapur_connection.php` with the HOPe companion files.
   Use Periksa koneksi in both applications to verify readiness.
3. Deploy the companion HOPe files at their relative paths. Grant inventory approval
   only to authorized receivers. Use HOPe's Penerimaan Dapur Adena page.
4. Schedule `php tools/hope_sync.php` every five minutes on the Dapur server.
   Manual synchronization works from the HOPE product and shipment menus.
5. Verify IDs, base units, branches and legacy mappings before creating production.
   Existing legacy products/stock/history are **not converted or transferred**.
   Any opening balance conversion needs an explicit, audited reconciliation.
6. Review dashboard, stock, sales list, and financial summary against known data.
   HOPe revenue is recognized by each actual receipt date, at snapshotted transfer price,
   not dispatch date or kitchen HPP. Adena's existing recognition stays unchanged.

## Staging acceptance checks

- Import raw_material only; repeated sync keeps quantity, BOM, price and local method.
- Simultaneous Adena and HOPe BOM consumption of the same raw material: one succeeds
  if only enough stock for one; failed transaction rolls back entirely.
- BOM, manual materials and ready-made receipt produce distinct costed outputs.
- HOPe shipment draft does not debit inventory; confirmed dispatch debits only once.
- Network outage retains a retryable shipment; repeated posting returns same receipt set.
- Partial and full confirmed receipts credit HOPe once and add only accepted quantities
  to the correct Dapur reporting month, including across month boundaries.
- Existing Adena purchase, BOM, production, sales, POS and stock opname regression tests.
- Validate all roles, menu links, viewport widths, and inspect actual output visually.

## Review limitations

This patch deliberately opens as a draft. HOPe shipment creation currently supports
one product per document. Draft cancellation and production reversal are available;
post-dispatch cancellation, shortage resolution and received-stock/omset reversal
require a coordinated bilateral reconciliation workflow before production release.
Legacy stock conversion and live database testing must not be automated blindly.
