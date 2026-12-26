-- Work portal clients connect to accounting by code.
--
-- Accounting and the work portal are separate products sharing one database.
-- A company's owner generates a one-time connection code in accounting and
-- hands it to the firm; entering it on a work client links that client to the
-- company's books (client_profiles.linked_books_company_id), so the firm's
-- billing posts into them. Only the code's SHA-256 is stored.
--
-- Deployments apply this through accounting_module_repair_database(); this
-- file is for fresh installs and migrate.php.

ALTER TABLE `companies`
    ADD COLUMN IF NOT EXISTS `work_connect_code_hash` CHAR(64) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `work_connect_code_created_at` DATETIME DEFAULT NULL,
    ADD UNIQUE KEY IF NOT EXISTS `uniq_work_connect_code` (`work_connect_code_hash`);

ALTER TABLE `client_profiles`
    ADD COLUMN IF NOT EXISTS `linked_books_company_id` INT UNSIGNED DEFAULT NULL AFTER `books_company_id`,
    ADD COLUMN IF NOT EXISTS `linked_books_at` DATETIME DEFAULT NULL AFTER `linked_books_company_id`,
    ADD COLUMN IF NOT EXISTS `linked_books_by` INT UNSIGNED DEFAULT NULL AFTER `linked_books_at`,
    ADD UNIQUE KEY IF NOT EXISTS `uniq_linked_books_company` (`linked_books_company_id`);

ALTER TABLE `client_profiles`
    ADD CONSTRAINT `fk_client_profiles_linked_books`
    FOREIGN KEY IF NOT EXISTS (`linked_books_company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL;
