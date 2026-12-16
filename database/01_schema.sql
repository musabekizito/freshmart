-- Database: freshmart_db
CREATE TABLE branches (
  id SERIAL PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE,
  location VARCHAR(150) NOT NULL, phone VARCHAR(20), created_at TIMESTAMPTZ DEFAULT now());
CREATE TABLE users (
  id SERIAL PRIMARY KEY, branch_id INT REFERENCES branches(id),
  full_name VARCHAR(100) NOT NULL, email VARCHAR(120) UNIQUE NOT NULL,
  password_hash TEXT NOT NULL, role VARCHAR(20) NOT NULL CHECK (role IN ('admin','manager','cashier','storekeeper')),
  is_active BOOLEAN DEFAULT TRUE, created_at TIMESTAMPTZ DEFAULT now());
CREATE TABLE system_logs (
  id BIGSERIAL PRIMARY KEY,
  level VARCHAR(10) NOT NULL CHECK (level IN ('info','warning','error')),
  event VARCHAR(100) NOT NULL,
  message TEXT NOT NULL,
  user_id INT REFERENCES users(id) ON DELETE SET NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now());
CREATE INDEX idx_system_logs_created_at ON system_logs (created_at DESC, id DESC);
CREATE TABLE categories (id SERIAL PRIMARY KEY, name VARCHAR(80) UNIQUE NOT NULL);
CREATE TABLE suppliers (
  id SERIAL PRIMARY KEY, name VARCHAR(120) NOT NULL, contact_person VARCHAR(100),
  phone VARCHAR(20), email VARCHAR(120), address VARCHAR(200));
CREATE TABLE products (
  id SERIAL PRIMARY KEY, category_id INT REFERENCES categories(id),
  supplier_id INT REFERENCES suppliers(id), sku VARCHAR(40) UNIQUE NOT NULL,
  barcode VARCHAR(50) UNIQUE, name VARCHAR(150) NOT NULL,
  unit_price NUMERIC(12,2) NOT NULL CHECK (unit_price >= 0),
  cost_price NUMERIC(12,2) NOT NULL DEFAULT 0, is_active BOOLEAN DEFAULT TRUE);
CREATE TABLE inventory (
  branch_id INT REFERENCES branches(id), product_id INT REFERENCES products(id),
  quantity INT NOT NULL DEFAULT 0 CHECK (quantity >= 0), reorder_level INT NOT NULL DEFAULT 10,
  updated_at TIMESTAMPTZ DEFAULT now(), PRIMARY KEY (branch_id, product_id));
CREATE TABLE stock_movements (
  id SERIAL PRIMARY KEY, branch_id INT REFERENCES branches(id), product_id INT REFERENCES products(id),
  change_qty INT NOT NULL, reason VARCHAR(20) NOT NULL CHECK (reason IN ('sale','purchase','adjustment','return')),
  reference_id INT, created_at TIMESTAMPTZ DEFAULT now());
CREATE TABLE customers (
  id SERIAL PRIMARY KEY, full_name VARCHAR(100) NOT NULL, phone VARCHAR(20) UNIQUE NOT NULL,
  email VARCHAR(120), loyalty_points INT NOT NULL DEFAULT 0, created_at TIMESTAMPTZ DEFAULT now());
CREATE TABLE sales (
  id SERIAL PRIMARY KEY, branch_id INT NOT NULL REFERENCES branches(id),
  cashier_id INT REFERENCES users(id), customer_id INT REFERENCES customers(id),
  total_amount NUMERIC(12,2) NOT NULL DEFAULT 0, created_at TIMESTAMPTZ DEFAULT now());
CREATE TABLE sale_items (
  id SERIAL PRIMARY KEY, sale_id INT NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
  product_id INT NOT NULL REFERENCES products(id), quantity INT NOT NULL CHECK (quantity > 0),
  unit_price NUMERIC(12,2) NOT NULL);
CREATE TABLE payments (
  id SERIAL PRIMARY KEY, sale_id INT NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
  method VARCHAR(20) NOT NULL CHECK (method IN ('cash','momo','card')), amount NUMERIC(12,2) NOT NULL);
CREATE TABLE loyalty_transactions (
  id SERIAL PRIMARY KEY, customer_id INT NOT NULL REFERENCES customers(id),
  sale_id INT REFERENCES sales(id), points INT NOT NULL, created_at TIMESTAMPTZ DEFAULT now());
CREATE TABLE purchase_orders (
  id SERIAL PRIMARY KEY, branch_id INT NOT NULL REFERENCES branches(id),
  supplier_id INT NOT NULL REFERENCES suppliers(id),
  status VARCHAR(20) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','ordered','received','cancelled')),
  created_at TIMESTAMPTZ DEFAULT now());
CREATE TABLE purchase_order_items (
  id SERIAL PRIMARY KEY, purchase_order_id INT NOT NULL REFERENCES purchase_orders(id) ON DELETE CASCADE,
  product_id INT NOT NULL REFERENCES products(id), quantity INT NOT NULL CHECK (quantity > 0),
  unit_cost NUMERIC(12,2) NOT NULL);
CREATE INDEX idx_sales_branch_date ON sales (branch_id, created_at);
CREATE INDEX idx_sale_items_sale ON sale_items (sale_id);
CREATE VIEW daily_sales_report AS
  SELECT s.branch_id, b.name AS branch, s.created_at::date AS sale_date,
         COUNT(*) AS transactions, SUM(s.total_amount) AS revenue
  FROM sales s JOIN branches b ON b.id = s.branch_id GROUP BY s.branch_id, b.name, s.created_at::date;
