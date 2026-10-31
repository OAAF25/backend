CREATE TABLE IF NOT EXISTS orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_code VARCHAR(20) NOT NULL UNIQUE,
  user_id INT NOT NULL,
  total_amount DECIMAL(10,2) NOT NULL,
  payment_method VARCHAR(30) NOT NULL DEFAULT 'Razorpay',
  razorpay_payment_id VARCHAR(100) NULL,
  status ENUM('Placed','Confirmed','Shipped','Out for Delivery','Delivered','Cancelled') NOT NULL DEFAULT 'Placed',
  delivery_otp VARCHAR(4) NULL,
  address_name VARCHAR(120),
  address_phone VARCHAR(20),
  address_line VARCHAR(255),
  address_city VARCHAR(100),
  address_pin VARCHAR(10),
  delhivery_awb VARCHAR(50) NULL,
  placed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
