INSERT INTO users (name, email, phone, password_hash, role)
SELECT name, email, NULL, password_hash, 'admin' FROM admins
ON DUPLICATE KEY UPDATE role = 'admin', password_hash = VALUES(password_hash);
