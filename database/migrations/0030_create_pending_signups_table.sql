-- Signups now stage here until the email OTP is verified — no row in
-- `users` is created until then, so an unverified email truly has no
-- account at all (not just an unusable one).
CREATE TABLE IF NOT EXISTS pending_signups (
  email VARCHAR(190) NOT NULL PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(10) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  otp VARCHAR(6) NOT NULL,
  otp_expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
