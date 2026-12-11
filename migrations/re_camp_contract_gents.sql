-- Gents Camp labour contract (camp contract v2.2), columns only. 2026-12-11.
-- Printed on the contract only; none of these is used in any amount, invoice or posting.
-- Safe to run more than once. The template row is in live_hotfix/2026-12-11_gents_camp_contract_install.sql.

ALTER TABLE `re_contract_templates`
  ADD COLUMN IF NOT EXISTS `template_code` VARCHAR(50) DEFAULT NULL
    COMMENT 'Version code read by the PDF generator, e.g. tenancy_contract_gc_lab_v2. NULL = old template, rendered as before';

ALTER TABLE `re_leases`
  ADD COLUMN IF NOT EXISTS `persons_per_room` SMALLINT UNSIGNED DEFAULT NULL
    COMMENT 'Camp contract: max persons per room. NULL = contract will not print',
  ADD COLUMN IF NOT EXISTS `trade_licence_no` VARCHAR(100) DEFAULT NULL
    COMMENT 'Camp contract page 1',
  ADD COLUMN IF NOT EXISTS `guarantor_name` VARCHAR(200) DEFAULT NULL
    COMMENT 'Contract guarantor. Required for company tenants with annual rent over AED 100,000',
  ADD COLUMN IF NOT EXISTS `guarantor_eid` VARCHAR(50) DEFAULT NULL
    COMMENT 'Guarantor Emirates ID',
  ADD COLUMN IF NOT EXISTS `camp_charges` TEXT DEFAULT NULL
    COMMENT 'Camp contract Annex F amounts as JSON (only values that differ from the defaults). Printed only',
  ADD COLUMN IF NOT EXISTS `contract_rates_snapshot` LONGTEXT DEFAULT NULL
    COMMENT 'Annex D rates (JSON) saved when the contract was first generated',
  ADD COLUMN IF NOT EXISTS `contract_template_version` VARCHAR(50) DEFAULT NULL
    COMMENT 'Template code (or template_<id>) the last generated contract PDF was made from';
