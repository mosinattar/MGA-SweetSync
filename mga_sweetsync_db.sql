-- MGA SweetSync Bakery Management System
-- Database setup script

CREATE DATABASE IF NOT EXISTS mga_sweetsync_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE mga_sweetsync_db;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(191) NOT NULL,
    phone VARCHAR(20) NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('customer', 'admin') NOT NULL DEFAULT 'customer',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    description TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_slug (slug),
    INDEX idx_categories_is_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id INT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    slug VARCHAR(180) NOT NULL,
    description TEXT NULL,
    price DECIMAL(10,2) NOT NULL,
    image VARCHAR(255) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_products_slug (slug),
    INDEX idx_products_category (category_id),
    INDEX idx_products_is_active (is_active),
    INDEX idx_products_name (name),
    CONSTRAINT fk_products_category
        FOREIGN KEY (category_id)
        REFERENCES categories (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cart (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cart_user (user_id),
    CONSTRAINT fk_cart_user
        FOREIGN KEY (user_id)
        REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cart_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cart_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cart_items_cart_product (cart_id, product_id),
    INDEX idx_cart_items_product (product_id),
    CONSTRAINT fk_cart_items_cart
        FOREIGN KEY (cart_id)
        REFERENCES cart (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_cart_items_product
        FOREIGN KEY (product_id)
        REFERENCES products (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT chk_cart_items_quantity CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    order_number VARCHAR(30) NOT NULL,
    subtotal DECIMAL(10,2) NOT NULL,
    delivery_charge DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(10,2) NOT NULL,
    delivery_name VARCHAR(100) NOT NULL,
    delivery_phone VARCHAR(20) NOT NULL,
    delivery_address VARCHAR(255) NOT NULL,
    delivery_city VARCHAR(100) NOT NULL,
    delivery_state VARCHAR(100) NOT NULL,
    delivery_pincode VARCHAR(20) NOT NULL,
    order_status ENUM(
        'pending',
        'confirmed',
        'preparing',
        'out_for_delivery',
        'delivered',
        'cancelled'
    ) NOT NULL DEFAULT 'pending',
    payment_status ENUM(
        'pending',
        'paid',
        'failed',
        'refunded',
        'cancelled'
    ) NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_orders_order_number (order_number),
    INDEX idx_orders_user (user_id),
    INDEX idx_orders_statuses (order_status, payment_status),
    INDEX idx_orders_created_at (created_at),
    CONSTRAINT fk_orders_user
        FOREIGN KEY (user_id)
        REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT chk_orders_subtotal CHECK (subtotal >= 0),
    CONSTRAINT chk_orders_delivery_charge CHECK (delivery_charge >= 0),
    CONSTRAINT chk_orders_total CHECK (total_amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NULL,
    product_name VARCHAR(150) NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    subtotal DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_order_items_order (order_id),
    INDEX idx_order_items_product (product_id),
    CONSTRAINT fk_order_items_order
        FOREIGN KEY (order_id)
        REFERENCES orders (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_order_items_product
        FOREIGN KEY (product_id)
        REFERENCES products (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL,
    CONSTRAINT chk_order_items_quantity CHECK (quantity > 0),
    CONSTRAINT chk_order_items_price CHECK (price >= 0),
    CONSTRAINT chk_order_items_subtotal CHECK (subtotal >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    payment_gateway VARCHAR(50) NOT NULL,
    gateway_order_id VARCHAR(191) NULL,
    gateway_payment_id VARCHAR(191) NULL,
    gateway_signature VARCHAR(255) NULL,
    amount DECIMAL(10,2) NOT NULL,
    payment_status ENUM(
        'pending',
        'paid',
        'failed',
        'refunded',
        'cancelled'
    ) NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payments_gateway_order (gateway_order_id),
    UNIQUE KEY uq_payments_gateway_payment (gateway_payment_id),
    INDEX idx_payments_order (order_id),
    INDEX idx_payments_status (payment_status),
    CONSTRAINT fk_payments_order
        FOREIGN KEY (order_id)
        REFERENCES orders (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT chk_payments_amount CHECK (amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Safe category inserts: repeated imports do not create duplicates.
INSERT INTO categories (name, slug, description, is_active)
SELECT 'Cakes', 'cakes', 'Celebration cakes and indulgent chocolate favourites.', 1
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE slug = 'cakes');

INSERT INTO categories (name, slug, description, is_active)
SELECT 'Donuts', 'donuts', 'Fresh glazed donuts and colourful bakery favourites.', 1
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE slug = 'donuts');

INSERT INTO categories (name, slug, description, is_active)
SELECT 'Pastries', 'pastries', 'Light, flaky pastries baked for everyday sweet moments.', 1
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE slug = 'pastries');

INSERT INTO categories (name, slug, description, is_active)
SELECT 'Cookies', 'cookies', 'Classic and chocolate cookies with a fresh-baked crunch.', 1
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE slug = 'cookies');

-- Safe product inserts: each product is identified by its unique slug.
INSERT INTO products (category_id, name, slug, description, price, image, is_active)
SELECT c.id,
       'Chocolate Truffle Cake',
       'chocolate-truffle-cake',
       'Rich chocolate sponge layered with smooth chocolate cream.',
       850.00,
       NULL,
       1
FROM categories c
WHERE c.slug = 'cakes'
  AND NOT EXISTS (
      SELECT 1 FROM products p WHERE p.slug = 'chocolate-truffle-cake'
  );

INSERT INTO products (category_id, name, slug, description, price, image, is_active)
SELECT c.id,
       'Black Forest Cake',
       'black-forest-cake',
       'Chocolate layers, whipped cream and cherries in a classic favourite.',
       920.00,
       NULL,
       1
FROM categories c
WHERE c.slug = 'cakes'
  AND NOT EXISTS (
      SELECT 1 FROM products p WHERE p.slug = 'black-forest-cake'
  );

INSERT INTO products (category_id, name, slug, description, price, image, is_active)
SELECT c.id,
       'Strawberry Glazed Donut',
       'strawberry-glazed-donut',
       'Soft baked donut topped with strawberry glaze and sprinkles.',
       120.00,
       NULL,
       1
FROM categories c
WHERE c.slug = 'donuts'
  AND NOT EXISTS (
      SELECT 1 FROM products p WHERE p.slug = 'strawberry-glazed-donut'
  );

INSERT INTO products (category_id, name, slug, description, price, image, is_active)
SELECT c.id,
       'Chocolate Donut',
       'chocolate-donut',
       'Fluffy donut finished with rich Belgian chocolate glaze.',
       135.00,
       NULL,
       1
FROM categories c
WHERE c.slug = 'donuts'
  AND NOT EXISTS (
      SELECT 1 FROM products p WHERE p.slug = 'chocolate-donut'
  );

INSERT INTO products (category_id, name, slug, description, price, image, is_active)
SELECT c.id,
       'Butter Croissant',
       'butter-croissant',
       'Golden flaky pastry with a delicate buttery centre.',
       180.00,
       NULL,
       1
FROM categories c
WHERE c.slug = 'pastries'
  AND NOT EXISTS (
      SELECT 1 FROM products p WHERE p.slug = 'butter-croissant'
  );

INSERT INTO products (category_id, name, slug, description, price, image, is_active)
SELECT c.id,
       'Chocolate Chip Cookies',
       'chocolate-chip-cookies',
       'Crisp-edged cookies packed with rich chocolate chips.',
       220.00,
       NULL,
       1
FROM categories c
WHERE c.slug = 'cookies'
  AND NOT EXISTS (
      SELECT 1 FROM products p WHERE p.slug = 'chocolate-chip-cookies'
  );
