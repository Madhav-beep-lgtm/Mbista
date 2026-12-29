-- Salary changes with a start date. previous_basic marks a change that PAY
-- follows; older revisions keep it NULL and only feed the tax estimate.
-- payroll_salary_arrears remembers which months an arrears run paid for.
--
-- Deployments apply this through accounting_module_repair_database(); this
-- file is for fresh installs.

ALTER TABLE `payroll_salary_revisions`
    ADD COLUMN IF NOT EXISTS `previous_basic` DECIMAL(14,2) DEFAULT NULL AFTER `basic_salary`;

CREATE TABLE IF NOT EXISTS `payroll_salary_arrears` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `company_id` INT UNSIGNED NOT NULL,
    `payroll_employee_id` INT UNSIGNED NOT NULL,
    `run_id` INT UNSIGNED NOT NULL,
    `fiscal_year_id` INT UNSIGNED NOT NULL,
    `period_no` TINYINT UNSIGNED NOT NULL,
    `paid_basic` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    PRIMARY KEY (`id`),
    KEY `idx_salary_arrears_month` (`payroll_employee_id`, `fiscal_year_id`, `period_no`),
    CONSTRAINT `fk_salary_arrears_employee` FOREIGN KEY (`payroll_employee_id`) REFERENCES `payroll_employees` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_salary_arrears_run` FOREIGN KEY (`run_id`) REFERENCES `payroll_runs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
