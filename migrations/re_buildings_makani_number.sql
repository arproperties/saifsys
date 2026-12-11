-- Makani number + sub-land number on buildings (Real Estate -> Buildings -> Edit). 2026-12-11.
-- Safe to run more than once.
ALTER TABLE `re_buildings`
  ADD COLUMN IF NOT EXISTS `makani_number` VARCHAR(50) DEFAULT NULL
    COMMENT 'Makani number (Dubai Municipality), printed on camp contracts',
  ADD COLUMN IF NOT EXISTS `subland_number` VARCHAR(100) DEFAULT NULL
    COMMENT 'DLD sub-land number, only when the plot is divided (optional)';
