-- Finance > Supplier Groups: the payable account (group) each supplier sits under,
-- e.g. Madar 2210001 Building Materials Suppliers ... 2210005 Subcontractors.
-- A voucher line takes it as its ledger account when the supplier is picked.
-- The pages also create this table on first use. Safe to re-run.
CREATE TABLE IF NOT EXISTS `fin_partner_accounts` (
  `company_id` int(11) NOT NULL,
  `partner_type` varchar(20) NOT NULL,
  `partner_id` int(11) NOT NULL,
  `account_id` int(11) NOT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`company_id`,`partner_type`,`partner_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
