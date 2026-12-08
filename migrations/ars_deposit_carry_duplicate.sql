-- ARS security deposit on a stay split over back-to-back bookings
-- (modules/ars/includes/ars_deposit.php)
--
-- The same guest staying on in the same unit under a new booking:
--   deposit_carried_from_booking_id   this booking's deposit was carried over from that booking
--   deposit_carried_to_booking_id     this booking's deposit was carried over to that booking
--   deposit_duplicate_of_booking_id   this booking's deposit was marked as a duplicate of the
--                                     deposit on that booking (removed, or cancelled by a reversal)
--   deposit_duplicate_note            what was removed: amount, state, date, journals, reason
--
-- The booking page also adds these columns on first use; running this file first is the same.
-- Safe to run more than once.

ALTER TABLE ars_bookings
    ADD COLUMN IF NOT EXISTS deposit_carried_from_booking_id INT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS deposit_carried_to_booking_id INT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS deposit_duplicate_of_booking_id INT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS deposit_duplicate_note VARCHAR(500) NULL DEFAULT NULL;
