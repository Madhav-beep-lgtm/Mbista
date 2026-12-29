-- More than one payroll run in a month: 'regular' salary (in lots), 'extra'
-- (bonus, arrears) and 'part' (a part of the salary paid early, as an advance).
--
-- Every existing run is a regular one. Deployments apply this through
-- accounting_module_repair_database(); this file is for fresh installs.

ALTER TABLE `payroll_runs`
    ADD COLUMN IF NOT EXISTS `run_kind` VARCHAR(10) NOT NULL DEFAULT 'regular' AFTER `period_no`;
