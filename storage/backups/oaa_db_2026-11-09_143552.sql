-- MariaDB dump 10.19  Distrib 10.4.32-MariaDB, for Win64 (AMD64)
--
-- Host: 127.0.0.1    Database: oaa_db
-- ------------------------------------------------------
-- Server version	10.4.32-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `categories`
--

DROP TABLE IF EXISTS `categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `categories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `slug` varchar(60) NOT NULL,
  `title` varchar(100) NOT NULL,
  `subtitle` varchar(100) DEFAULT NULL,
  `image_url` varchar(255) DEFAULT NULL,
  `link` varchar(255) DEFAULT NULL,
  `priority` int(11) NOT NULL DEFAULT 1,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `categories`
--

LOCK TABLES `categories` WRITE;
/*!40000 ALTER TABLE `categories` DISABLE KEYS */;
INSERT INTO `categories` VALUES (21,'keychain','Keychain Pouches','From ₹15/pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM.jpeg','shop.html#keychain',1,1),(22,'leather','Leather Pouches','From ₹149/pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.30 PM.jpeg','shop.html#classic-collection',2,1),(23,'large','Large Pouches','From ₹249/pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM (1).jpeg','shop.html#storage-envelope',3,1),(24,'custom','Custom & Bulk','For gifting & business','/images/products/WhatsApp Image 2026-10-08 at 11.01.31 PM (1).jpeg','customize.html',4,1);
/*!40000 ALTER TABLE `categories` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `featured_products`
--

DROP TABLE IF EXISTS `featured_products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `featured_products` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `priority` int(11) NOT NULL DEFAULT 1,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_featured_product` (`product_id`),
  CONSTRAINT `fk_featured_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=34 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `featured_products`
--

LOCK TABLES `featured_products` WRITE;
/*!40000 ALTER TABLE `featured_products` DISABLE KEYS */;
INSERT INTO `featured_products` VALUES (30,48,1,1),(31,52,2,1),(32,50,3,1),(33,55,4,1);
/*!40000 ALTER TABLE `featured_products` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `gallery_items`
--

DROP TABLE IF EXISTS `gallery_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `gallery_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `image_url` varchar(255) NOT NULL,
  `title` varchar(120) NOT NULL,
  `subtitle` varchar(255) DEFAULT NULL,
  `priority` int(11) NOT NULL DEFAULT 1,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=26 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `gallery_items`
--

LOCK TABLES `gallery_items` WRITE;
/*!40000 ALTER TABLE `gallery_items` DISABLE KEYS */;
INSERT INTO `gallery_items` VALUES (21,'/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM.jpeg','Designed for Everyday Carry','Roomy enough for stationery, glasses or cables.',1,1),(22,'/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM (3).jpeg','Waterproof. Wipeable. Reliable.','Keeps your valuables protected, rain or shine.',2,1),(23,'/images/products/WhatsApp Image 2026-10-08 at 11.01.29 PM.jpeg','One Pouch, Endless Uses','Jewellery today, earbuds tomorrow, medicines on a trip.',3,1),(24,'/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM (2).jpeg','Slips Right Into Any Bag','Light enough to carry daily without adding bulk.',4,1),(25,'/images/products/WhatsApp Image 2026-10-08 at 11.01.31 PM.jpeg','Gift-Ready, Straight Out the Box','No extra wrapping needed — it already looks the part.',5,1);
/*!40000 ALTER TABLE `gallery_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `instagram_reels`
--

DROP TABLE IF EXISTS `instagram_reels`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `instagram_reels` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `reel_id` varchar(60) NOT NULL,
  `caption` varchar(255) DEFAULT NULL,
  `priority` int(11) NOT NULL DEFAULT 1,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `instagram_reels`
--

LOCK TABLES `instagram_reels` WRITE;
/*!40000 ALTER TABLE `instagram_reels` DISABLE KEYS */;
INSERT INTO `instagram_reels` VALUES (1,'Deg8RCxslwP','',1,1),(2,'DeRaNR3xMza','',2,1),(3,'DeMlMFABX4Q','',3,0),(4,'DeEs5Hvx4tn','',4,0),(5,'DeCD_A3hVgz','',5,0),(6,'DdtVCSBhIsG','',6,0);
/*!40000 ALTER TABLE `instagram_reels` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `migrations`
--

DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `migrations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `filename` varchar(255) NOT NULL,
  `applied_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `filename` (`filename`)
) ENGINE=InnoDB AUTO_INCREMENT=26 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `migrations`
--

LOCK TABLES `migrations` WRITE;
/*!40000 ALTER TABLE `migrations` DISABLE KEYS */;
INSERT INTO `migrations` VALUES (1,'0001_create_users_table.sql','2026-10-20 19:35:51'),(2,'0002_create_admins_table.sql','2026-10-20 19:35:51'),(3,'0003_create_categories_table.sql','2026-10-20 19:35:51'),(4,'0004_create_products_table.sql','2026-10-20 19:35:51'),(5,'0005_create_orders_table.sql','2026-10-20 19:35:51'),(6,'0006_create_order_items_table.sql','2026-10-20 19:35:51'),(7,'0007_create_order_status_history_table.sql','2026-10-20 19:35:52'),(8,'0008_create_reviews_table.sql','2026-10-20 19:35:52'),(9,'0009_create_testimonials_table.sql','2026-10-20 19:35:52'),(10,'0010_create_gallery_items_table.sql','2026-10-20 19:35:52'),(11,'0011_create_featured_products_table.sql','2026-10-20 19:35:52'),(12,'0012_add_product_catalog_fields.sql','2026-10-20 20:30:23'),(13,'0013_add_product_gallery.sql','2026-10-20 20:37:21'),(14,'0014_add_role_to_users.sql','2026-10-21 13:08:47'),(15,'0015_migrate_admins_into_users.sql','2026-10-21 13:08:47'),(16,'0016_drop_admins_table.sql','2026-10-21 13:08:47'),(17,'0017_create_instagram_reels_table.sql','2026-10-31 17:53:58'),(18,'0018_add_is_enabled_to_reviews.sql','2026-10-31 18:15:29'),(19,'0019_add_weight_to_products.sql','2026-11-08 10:30:33'),(20,'0020_add_delhivery_fields_to_orders.sql','2026-11-08 10:30:33'),(21,'0021_add_razorpay_order_id_to_orders.sql','2026-11-08 14:20:34'),(22,'0022_add_refund_fields_to_orders.sql','2026-11-08 15:35:07'),(23,'0023_add_refund_error_to_orders.sql','2026-11-08 15:43:56'),(24,'0024_create_rate_limits_table.sql','2026-11-09 18:51:15'),(25,'0025_create_security_events_table.sql','2026-11-09 19:05:00');
/*!40000 ALTER TABLE `migrations` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `order_items`
--

DROP TABLE IF EXISTS `order_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `order_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `product_id` int(11) DEFAULT NULL,
  `product_name` varchar(150) NOT NULL,
  `product_image` varchar(255) DEFAULT NULL,
  `qty` int(11) NOT NULL,
  `unit_price` decimal(10,2) NOT NULL,
  `line_total` decimal(10,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_items_order` (`order_id`),
  KEY `fk_items_product` (`product_id`),
  CONSTRAINT `fk_items_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `order_items`
--

LOCK TABLES `order_items` WRITE;
/*!40000 ALTER TABLE `order_items` DISABLE KEYS */;
INSERT INTO `order_items` VALUES (2,2,NULL,'Royal Charm Keychain Trio','/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM (1).jpeg',1,15.00,15.00),(4,4,NULL,'Royal Charm Keychain Trio','/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM (1).jpeg',1,1.00,1.00),(5,5,NULL,'Royal Charm Keychain Trio','/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM (1).jpeg',1,1.00,1.00);
/*!40000 ALTER TABLE `order_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `order_status_history`
--

DROP TABLE IF EXISTS `order_status_history`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `order_status_history` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `status` varchar(30) NOT NULL,
  `changed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_history_order` (`order_id`),
  CONSTRAINT `fk_history_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `order_status_history`
--

LOCK TABLES `order_status_history` WRITE;
/*!40000 ALTER TABLE `order_status_history` DISABLE KEYS */;
INSERT INTO `order_status_history` VALUES (3,2,'Placed','2026-11-08 15:04:46'),(5,2,'Cancelled','2026-11-08 15:39:57'),(6,2,'Placed','2026-11-08 15:47:46'),(7,2,'Cancelled','2026-11-08 15:48:03'),(8,2,'Placed','2026-11-08 15:57:15'),(9,2,'Cancelled','2026-11-08 15:57:20'),(10,2,'Placed','2026-11-08 15:57:34'),(11,2,'Cancelled','2026-11-08 15:57:44'),(12,2,'Placed','2026-11-08 16:00:52'),(15,2,'Cancelled','2026-11-08 16:01:39'),(16,2,'Cancelled','2026-11-08 16:01:41'),(17,2,'Cancelled','2026-11-08 16:01:43'),(18,2,'Placed','2026-11-08 16:01:54'),(19,2,'Cancelled','2026-11-08 16:02:03'),(20,2,'Cancelled','2026-11-08 16:02:06'),(21,4,'Placed','2026-11-08 16:22:03'),(22,4,'Confirmed','2026-11-08 16:24:08'),(23,4,'Shipped','2026-11-08 16:24:31'),(24,4,'Cancelled','2026-11-08 16:25:02'),(25,5,'Placed','2026-11-08 16:33:44'),(26,5,'Confirmed','2026-11-08 16:33:59');
/*!40000 ALTER TABLE `order_status_history` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `orders`
--

DROP TABLE IF EXISTS `orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_code` varchar(20) NOT NULL,
  `user_id` int(11) NOT NULL,
  `total_amount` decimal(10,2) NOT NULL,
  `payment_method` varchar(30) NOT NULL DEFAULT 'Razorpay',
  `razorpay_payment_id` varchar(100) DEFAULT NULL,
  `razorpay_order_id` varchar(100) DEFAULT NULL,
  `status` enum('Placed','Confirmed','Shipped','Out for Delivery','Delivered','Cancelled') NOT NULL DEFAULT 'Placed',
  `delivery_otp` varchar(4) DEFAULT NULL,
  `address_name` varchar(120) DEFAULT NULL,
  `address_phone` varchar(20) DEFAULT NULL,
  `address_line` varchar(255) DEFAULT NULL,
  `address_city` varchar(100) DEFAULT NULL,
  `address_pin` varchar(10) DEFAULT NULL,
  `delhivery_awb` varchar(50) DEFAULT NULL,
  `placed_at` datetime NOT NULL DEFAULT current_timestamp(),
  `delhivery_sale_order_id` varchar(80) DEFAULT NULL,
  `delhivery_status` varchar(150) DEFAULT NULL,
  `delhivery_synced_at` datetime DEFAULT NULL,
  `refund_id` varchar(100) DEFAULT NULL,
  `refund_status` varchar(20) DEFAULT NULL,
  `refund_error` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_code` (`order_code`),
  KEY `fk_orders_user` (`user_id`),
  CONSTRAINT `fk_orders_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `orders`
--

LOCK TABLES `orders` WRITE;
/*!40000 ALTER TABLE `orders` DISABLE KEYS */;
INSERT INTO `orders` VALUES (2,'OAA-04755B',4,15.00,'Razorpay','pay_TxdK1UoeUJGuBj','order_TxdIAIv8c8e6FO','Cancelled',NULL,'Sahin','9876543210','xyz','xyz','70987',NULL,'2026-11-08 15:04:46',NULL,NULL,NULL,NULL,'failed','Your account does not have enough balance to carry out the refund operation. You can add funds to your account from your Razorpay dashboard or capture new payments.'),(4,'OAA-FD860F',4,1.00,'Razorpay','pay_TxedjKAzB98B0c','order_TxeXdlfOWORLW8','Cancelled',NULL,'Harshi','xyz','xyz','xyz','12345',NULL,'2026-11-08 16:22:03',NULL,NULL,NULL,'rfnd_TxehN4r22ZIG9V','processed',NULL),(5,'OAA-A1E99F',4,1.00,'COD',NULL,NULL,'Confirmed',NULL,'Harshi','1234567890','ggagaagag','hshahhj','109189',NULL,'2026-11-08 16:33:44',NULL,NULL,NULL,NULL,NULL,NULL);
/*!40000 ALTER TABLE `orders` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `products`
--

DROP TABLE IF EXISTS `products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `products` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `category_id` int(11) DEFAULT NULL,
  `name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `color` varchar(40) DEFAULT NULL,
  `color_label` varchar(60) DEFAULT NULL,
  `color_hex` varchar(10) DEFAULT NULL,
  `size` varchar(60) DEFAULT NULL,
  `sizes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`sizes`)),
  `price` decimal(10,2) NOT NULL,
  `bulk_price` decimal(10,2) DEFAULT NULL,
  `unit` varchar(20) NOT NULL DEFAULT 'pc',
  `image_url` varchar(255) DEFAULT NULL,
  `gallery` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`gallery`)),
  `badge_tag` enum('New','Bestseller','None') NOT NULL DEFAULT 'None',
  `rating` decimal(2,1) NOT NULL DEFAULT 4.8,
  `reviews_count` int(11) NOT NULL DEFAULT 0,
  `is_hidden` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `weight_grams` int(11) NOT NULL DEFAULT 150,
  PRIMARY KEY (`id`),
  KEY `fk_products_category` (`category_id`),
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=60 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `products`
--

LOCK TABLES `products` WRITE;
/*!40000 ALTER TABLE `products` DISABLE KEYS */;
INSERT INTO `products` VALUES (48,21,'Royal Charm Keychain Trio','A trio of hand-finished silk brocade mini pouches on a sturdy keyring — perfect for coins, earrings or a tiny gift. Shown in Purple, Ocean Blue and Champagne Gold.','purple','Purple, Blue & Gold','#6A3FA0','6.5 x 6 cm','[\"6.5 x 6 cm\",\"9 x 7 cm\"]',15.00,12.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM (1).jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.27 PM (1).jpeg\",\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.27 PM.jpeg\"]','Bestseller',4.9,52,0,'2026-11-09 18:48:48',150),(49,21,'Floral Silk Keychain Set — 5 Shades','Jacquard floral pouches with a brass snap closure and keyring, available in Purple, Blue, Gold, Grey and Blush Pink. Mix and match for gifting.','pink','5 Colour Options','#D08A96','7.5 x 7 cm','[\"7.5 x 7 cm\",\"9 x 7 cm\"]',15.00,12.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM.jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.27 PM.jpeg\",\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.27 PM (1).jpeg\"]','None',4.8,41,0,'2026-11-09 18:48:48',150),(50,21,'Ocean Bloom Keychain Pouch','A compact 7.5cm floral-textured pouch in deep ocean blue — light enough for a keychain, roomy enough for your little essentials.','blue','Ocean Blue','#2F6E93','7.5 cm','[\"7.5 cm\",\"9 x 7 cm\"]',15.00,12.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM.jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.28 PM.jpeg\",\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.30 PM.jpeg\"]','New',4.7,24,0,'2026-11-09 18:48:48',150),(51,22,'Classic Leather Pouch Collection','Our signature scalloped-flap PU leather pouch, offered across four everyday shades. Soft structure, wipeable finish, snap closure.','navy','Navy, Grey, Pink & Mauve','#32465A','7 x 5.5 cm','[\"7 x 5.5 cm\",\"9 x 7 cm\"]',149.00,119.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.30 PM.jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.30 PM.jpeg\",\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.30 PM (1).jpeg\"]','None',4.8,33,0,'2026-11-09 18:48:48',150),(52,22,'Dusk Rose Leather Pouch','A refined envelope pouch in dusty mauve PU leather with a soft snap closure — ideal for rings, studs, cash or small tools.','mauve','Dusk Mauve','#A9707B','7 x 5.5 cm','[\"7 x 5.5 cm\",\"9 x 7 cm\"]',149.00,119.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.30 PM (1).jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.30 PM (1).jpeg\",\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.30 PM.jpeg\"]','New',4.9,29,0,'2026-11-09 18:48:48',150),(53,22,'Blossom & Champagne Duo','Our best-loved colourway — soft blush pink paired with shimmering champagne leather. Beautiful alone or gifted as a pair.','gold','Blush & Champagne','#D8B978','7 x 6 cm','[\"7 x 6 cm\",\"9 x 7 cm\"]',149.00,119.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.31 PM (1).jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.31 PM (1).jpeg\",\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.31 PM.jpeg\"]','Bestseller',4.9,46,0,'2026-11-09 18:48:48',150),(54,22,'Golden Hour Leather Pouch Set','Warm champagne-gold pouches with a pearlescent finish — catches the light beautifully, perfect for festive gifting.','gold','Champagne Gold','#C7A253','7 x 6 cm','[\"7 x 6 cm\",\"9 x 7 cm\"]',149.00,119.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.31 PM.jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.31 PM.jpeg\",\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.31 PM (1).jpeg\"]','New',4.7,19,0,'2026-11-09 18:48:48',150),(55,23,'Storage Envelope Clutch (Large)','A roomy envelope pouch that fits sunglasses, stationery, cables or makeup — our largest silhouette yet, same signature finish.','pink','Dusty Rose','#C97B86','17 x 6 cm','[\"17 x 6 cm\",\"12 x 7 cm\"]',249.00,199.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM (1).jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.28 PM (1).jpeg\"]','New',4.8,17,0,'2026-11-09 18:48:48',150),(56,21,'Mauve & Grey Keychain Trio','Soft scalloped mini pouches in mauve, grey and blush pink — a quieter, everyday-neutral take on our signature keychain pouch.','mauve','Mauve, Grey & Pink','#A9707B','6.5 x 6 cm','[\"6.5 x 6 cm\",\"9 x 7 cm\"]',15.00,12.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.30 PM.jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.30 PM.jpeg\"]','None',4.7,22,0,'2026-11-09 18:48:48',150),(57,22,'Champagne Shimmer Pouch','A softly shimmering champagne-gold leather pouch — same signature snap closure, dressed up for festive gifting.','gold','Champagne Shimmer','#D8B978','7 x 6 cm','[\"7 x 6 cm\",\"9 x 7 cm\"]',149.00,119.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.31 PM (1).jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.31 PM (1).jpeg\"]','None',4.8,31,0,'2026-11-09 18:48:48',150),(58,21,'Everyday Coin Keeper','A compact everyday pouch for coins, bobby pins or earbuds — clips onto any bag or belt loop with the keyring attached.','purple','Royal Purple','#6A3FA0','6.5 x 6 cm','[\"6.5 x 6 cm\",\"9 x 7 cm\"]',15.00,12.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM (1).jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.27 PM (1).jpeg\"]','None',4.6,14,0,'2026-11-09 18:48:48',150),(59,23,'Stationery & Desk Pouch','The same roomy envelope silhouette in deep navy — great for pens, chargers or makeup brushes on a desk or in a bag.','navy','Deep Navy','#32465A','17 x 6 cm','[\"17 x 6 cm\",\"12 x 7 cm\"]',249.00,199.00,'pc','/images/products/WhatsApp Image 2026-10-08 at 11.01.30 PM (1).jpeg','[\"\\/images\\/products\\/WhatsApp Image 2026-10-08 at 11.01.30 PM (1).jpeg\"]','None',4.7,11,0,'2026-11-09 18:48:48',150);
/*!40000 ALTER TABLE `products` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `rate_limits`
--

DROP TABLE IF EXISTS `rate_limits`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `rate_limits` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `bucket_key` varchar(191) NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `window_start` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_bucket` (`bucket_key`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `rate_limits`
--

LOCK TABLES `rate_limits` WRITE;
/*!40000 ALTER TABLE `rate_limits` DISABLE KEYS */;
/*!40000 ALTER TABLE `rate_limits` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `reviews`
--

DROP TABLE IF EXISTS `reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `reviews` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `product_id` int(11) DEFAULT NULL,
  `product_name` varchar(150) NOT NULL,
  `name` varchar(120) NOT NULL,
  `rating` tinyint(4) NOT NULL,
  `review_text` text NOT NULL,
  `is_verified` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `fk_reviews_user` (`user_id`),
  KEY `fk_reviews_product` (`product_id`),
  CONSTRAINT `fk_reviews_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_reviews_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `reviews`
--

LOCK TABLES `reviews` WRITE;
/*!40000 ALTER TABLE `reviews` DISABLE KEYS */;
INSERT INTO `reviews` VALUES (1,NULL,NULL,'Royal Charm Keychain Trio','Ananya Sharma',5,'These are so much prettier in person! I got the purple one on my keychain and it still looks brand new after two months of daily use. Packaging was adorable too.',1,'2026-09-18 00:00:00',1),(2,NULL,NULL,'Blossom & Champagne Duo','Priya Menon',5,'Ordered the blush and champagne pair as a gift for my sister and ended up ordering one for myself too. The leather feels genuinely premium for the price.',1,'2026-09-10 00:00:00',1),(3,NULL,NULL,'Classic Leather Pouch Collection','Kavita Reddy',4,'Lovely little pouches, use the navy one for earphones in my bag. Only wish they came slightly bigger, but perfect for what it is made for.',1,'2026-08-29 00:00:00',1),(4,NULL,NULL,'Storage Envelope Clutch (Large)','Simran Kaur',5,'I run a small jewellery page and ordered these in bulk for packaging ù customers kept messaging asking where the pouch was from! Will be reordering soon.',1,'2026-08-21 00:00:00',1),(5,NULL,NULL,'Floral Silk Keychain Set ù 5 Shades','Neha Verma',5,'Got all 5 colours to gift my bridesmaids and they were a hit. The brand was so responsive on WhatsApp through the whole ordering process.',1,'2026-08-14 00:00:00',1),(6,NULL,NULL,'Dusk Rose Leather Pouch','Divya Pillai',4,'Good quality and the mauve shade is exactly like the photos. Shipping took a few days longer than expected but worth the wait.',1,'2026-07-30 00:00:00',1),(7,NULL,NULL,'Ocean Bloom Keychain Pouch','Ritika Bansal',5,'My go-to pouch for loose change now. The fabric texture is so detailed, does not look mass produced at all ù you can tell it is handmade with care.',1,'2026-07-22 00:00:00',1),(8,NULL,NULL,'Golden Hour Leather Pouch Set','Meera Iyer',5,'Bought these for Diwali gifting to my team ù ordered 40 pieces customized with a little thank-you tag. Everyone loved them, highly recommend for corporate gifting.',0,'2026-07-05 00:00:00',1),(9,NULL,NULL,'Classic Leather Pouch Collection','Tanya Joshi',4,'Sturdy snap button, doesn\'t come loose easily. The grey one matches almost everything in my bag. Would love to see bigger sizes soon.',1,'2026-06-19 00:00:00',1),(10,NULL,NULL,'Royal Charm Keychain Trio','Pooja Nair',5,'Super affordable for the quality. I have gifted these to at least six friends now and everyone asks for the OAA Instagram page right after.',1,'2026-06-02 00:00:00',1);
/*!40000 ALTER TABLE `reviews` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `security_events`
--

DROP TABLE IF EXISTS `security_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `security_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `event_type` varchar(40) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `email` varchar(190) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `detail` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_event_type` (`event_type`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `security_events`
--

LOCK TABLES `security_events` WRITE;
/*!40000 ALTER TABLE `security_events` DISABLE KEYS */;
INSERT INTO `security_events` VALUES (1,'login_failed',NULL,'admin@oneaboveall.com','::1','','2026-11-09 19:05:07'),(2,'login_success',4,'admin@oneaboveall.com','::1','','2026-11-09 19:05:07');
/*!40000 ALTER TABLE `security_events` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `testimonials`
--

DROP TABLE IF EXISTS `testimonials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `testimonials` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_name` varchar(100) NOT NULL,
  `initials` varchar(5) DEFAULT NULL,
  `rating` tinyint(4) NOT NULL DEFAULT 5,
  `product_name` varchar(150) DEFAULT NULL,
  `review_text` text NOT NULL,
  `priority` int(11) NOT NULL DEFAULT 1,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `testimonials`
--

LOCK TABLES `testimonials` WRITE;
/*!40000 ALTER TABLE `testimonials` DISABLE KEYS */;
INSERT INTO `testimonials` VALUES (13,'Ananya Sharma','AS',5,'Royal Charm Keychain Trio','These are so much prettier in person! I got the purple one on my keychain and it still looks brand new after two months of daily use.',1,1),(14,'Simran Kaur','SK',5,'Storage Envelope Clutch','I run a small jewellery page and ordered these in bulk for packaging — customers kept asking where the pouch was from!',2,1),(15,'Kavita Reddy','KR',4,'Classic Leather Pouch Collection','Lovely little pouches, use the navy one for earphones in my bag. Quality feels genuinely premium for the price.',3,1);
/*!40000 ALTER TABLE `testimonials` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `email` varchar(150) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('user','admin') NOT NULL DEFAULT 'user',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES (3,'Sahin','nayak@gmail.com','9089898989','$2y$10$9L6BoRS.lqzTUWkdhcBIkezADd4T5A/yUprBaCsKAk7TMK.3hi5hy','user','2026-10-21 13:00:11'),(4,'Harshi','admin@oneaboveall.com',NULL,'$argon2id$v=19$m=65536,t=4,p=1$TE9hblRlR2QzSE9Uc21iTA$DFzRsn10kys09H6X4bGRuaAKzNv9GBGGp/SSRMGoAbo','admin','2026-10-21 13:08:47');
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-11-09 19:05:52
