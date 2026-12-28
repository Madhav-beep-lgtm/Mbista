-- A voucher line remembers the unit it was typed in, and stock cost keeps its
-- decimals.
--
-- voucher_entries.quantity stays in the item's own unit. unit_name / unit_qty
-- record what the person typed (8 KG of an item counted in grams).
--
-- inventory_transactions.rate held two decimals, so goods at 2.67035 a gram
-- were valued at 2.67 and stock drifted from the books. Widening it changes no
-- stored figure.
--
-- Deployments apply this through accounting_module_repair_database(); this
-- file is for fresh installs and migrate.php.

ALTER TABLE `voucher_entries`
    ADD COLUMN IF NOT EXISTS `unit_name` VARCHAR(40) DEFAULT NULL AFTER `quantity`,
    ADD COLUMN IF NOT EXISTS `unit_qty` DECIMAL(14,3) DEFAULT NULL AFTER `unit_name`;

ALTER TABLE `inventory_transactions`
    MODIFY COLUMN `rate` DECIMAL(18,6) NOT NULL DEFAULT 0.000000;
