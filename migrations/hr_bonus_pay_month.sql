-- Month a profile bonus is paid in (HR > Employee > Bonus tab).
-- Payroll pays a bonus only in the run whose period ends in this month. First day
-- of the month; NULL on bonuses saved before this column keeps the old rule.
-- Safe to re-run.
ALTER TABLE `employee_bonuses`
  ADD COLUMN IF NOT EXISTS `pay_month` date DEFAULT NULL AFTER `bonus_date`;
