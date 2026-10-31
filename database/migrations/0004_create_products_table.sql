CREATE TABLE IF NOT EXISTS products (
  id INT AUTO_INCREMENT PRIMARY KEY,
  category_id INT NULL,
  name VARCHAR(150) NOT NULL,
  description TEXT,
  color VARCHAR(40),
  color_label VARCHAR(60),
  size VARCHAR(60),
  price DECIMAL(10,2) NOT NULL,
  bulk_price DECIMAL(10,2) NULL,
  unit VARCHAR(20) NOT NULL DEFAULT 'pc',
  image_url VARCHAR(255),
  badge_tag ENUM('New','Bestseller','None') NOT NULL DEFAULT 'None',
  rating DECIMAL(2,1) NOT NULL DEFAULT 4.8,
  is_hidden TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
