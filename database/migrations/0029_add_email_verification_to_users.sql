ALTER TABLE users
  ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN email_otp VARCHAR(6) NULL,
  ADD COLUMN email_otp_expires_at DATETIME NULL;

-- Existing accounts predate this feature — treat them as already verified
-- so nobody who could already log in gets locked out by this change.
UPDATE users SET email_verified = 1;
