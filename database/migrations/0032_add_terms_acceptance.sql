-- Records a real compliance timestamp of when the user accepted the
-- Terms & Conditions / Privacy Policy, not just a client-side checkbox —
-- staged on pending_signups and copied onto users when the account is
-- actually created at email verification.
ALTER TABLE pending_signups ADD COLUMN terms_accepted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER otp_expires_at;
ALTER TABLE users ADD COLUMN terms_accepted_at DATETIME NULL AFTER email_verified;
