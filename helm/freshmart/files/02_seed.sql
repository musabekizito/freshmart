INSERT INTO branches (name, location) VALUES ('Kimironko','Kigali'),('Nyamirambo','Kigali'),('Remera','Kigali');
INSERT INTO categories (name) VALUES ('Fruits & Vegetables'),('Dairy'),('Bakery'),('Beverages');
INSERT INTO suppliers (name, phone) VALUES ('Rwanda Fresh Farms','0788000001');
INSERT INTO products (category_id, supplier_id, sku, barcode, name, unit_price, cost_price) VALUES
 (1,1,'TOM-001','6001','Tomatoes 1kg',1200,800),(2,1,'MLK-001','6002','Milk 1L',1000,750),
 (3,1,'BRD-001','6003','Bread Loaf',900,600),(4,1,'WTR-001','6004','Water 1.5L',800,500);
INSERT INTO inventory (branch_id, product_id, quantity) SELECT b.id, p.id, 100 FROM branches b CROSS JOIN products p;
INSERT INTO customers (full_name, phone) VALUES ('Walk-in Loyalty Demo','0788123456');
