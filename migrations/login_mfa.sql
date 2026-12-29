-- Login authenticator (TOTP, Google Authenticator) — one row per user who has
-- scanned the QR. Deleting a user's row = "reset authenticator": they scan a
-- new QR at their next login. The on/off switch is settings key login_mfa_enforced.
CREATE TABLE IF NOT EXISTS `user_mfa` (
  `user_id`         INT NOT NULL,
  `secret`          VARCHAR(64) NOT NULL,
  `enabled_at`      DATETIME NOT NULL,
  `last_used_step`  BIGINT NOT NULL DEFAULT 0,
  `fail_count`      INT NOT NULL DEFAULT 0,
  `locked_until`    DATETIME NULL DEFAULT NULL,
  `updated_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
