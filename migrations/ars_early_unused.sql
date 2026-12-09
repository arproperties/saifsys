-- ARS early check-out: the office's decision on the unpaid bill for nights after the guest left
-- (cancelled with a credit note, or kept as a charge). The page adds these itself on first use;
-- this file is for running by hand. Safe to run again.
ALTER TABLE ars_bookings ADD COLUMN IF NOT EXISTS early_unused_decision VARCHAR(20) NULL DEFAULT NULL;
ALTER TABLE ars_bookings ADD COLUMN IF NOT EXISTS early_unused_amount DECIMAL(12,2) NULL DEFAULT NULL;
ALTER TABLE ars_bookings ADD COLUMN IF NOT EXISTS early_unused_decided_by INT NULL DEFAULT NULL;
ALTER TABLE ars_bookings ADD COLUMN IF NOT EXISTS early_unused_decided_at DATETIME NULL DEFAULT NULL;
