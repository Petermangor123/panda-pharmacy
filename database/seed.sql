-- Panda Pharmacy starter catalogue.
-- Import database/schema.sql first. This file can be imported again; it clears these tables first.
-- Password hashes are random. This file does not contain a usable staff password.
-- Set one with: php app/cli/set_staff_password.php user@example.com
-- Catalogue prices below are historical SSP figures.
-- They are stored with price_currency SSP and are not selling prices in GHS.
-- Enter GH₵ prices in the administrator product form. No exchange rate is applied.
-- Delivery assumption: one flat fee for delivery inside Juba, stored in settings.delivery_fee.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

TRUNCATE TABLE support_posts;
TRUNCATE TABLE support_threads;
TRUNCATE TABLE product_reviews;
TRUNCATE TABLE staff_alerts;
TRUNCATE TABLE order_batch_allocations;
TRUNCATE TABLE product_batches;
TRUNCATE TABLE customer_notifications;
TRUNCATE TABLE admin_notification_reads;
TRUNCATE TABLE admin_notifications;
TRUNCATE TABLE stock_movements;
TRUNCATE TABLE stock_adjustments;
TRUNCATE TABLE stock_receipts;
TRUNCATE TABLE suppliers;
TRUNCATE TABLE order_status_history;
TRUNCATE TABLE management_audit_events;
TRUNCATE TABLE payments;
TRUNCATE TABLE prescriptions;
TRUNCATE TABLE order_items;
TRUNCATE TABLE orders;
TRUNCATE TABLE order_counters;
TRUNCATE TABLE products;
TRUNCATE TABLE customer_addresses;
TRUNCATE TABLE clinic_profiles;
TRUNCATE TABLE categories;
TRUNCATE TABLE users;
TRUNCATE TABLE settings;

SET FOREIGN_KEY_CHECKS = 1;

INSERT INTO settings (setting_key, setting_value) VALUES
('currency_code', 'GHS'),
('currency_name', 'Ghanaian Cedi'),
('currency_symbol', 'GH₵'),
('delivery_fee', '5000.00'),
('delivery_fee_currency', 'SSP'),
('delivery_fee_archived_ssp', '5000.00'),
('delivery_area', 'Juba'),
('pharmacy_name', 'Panda Pharmacy'),
('pharmacy_phone', '+211 912 000 000'),
('pharmacy_address', 'Munuki, Juba, South Sudan'),
('pharmacy_hours', 'Mon-Sat 08:00-20:00, Sun 09:00-14:00'),
('expiry_warning_days', '30'),
('commission_rate_bps', '500');

INSERT INTO order_counters (counter_name, next_number) VALUES ('order', 10);

INSERT INTO users (full_name, email, phone, password_hash, role, status) VALUES
('Panda Administrator', 'admin@panda.com', '+211 912 000 001', '$2y$10$SBj9Xw2A4daRf7oG6/5pR.h0RDBWgX1G9M1/4tsLRSVuerfzBdIRy', 'admin', 'active'),
('Panda Pharmacist', 'pharmacist@panda.com', '+211 912 000 002', '$2y$10$P2lVHqmuKis2vu13Y7ygXOYVXXqel09YKyyJ40ZaovKAFkFHBQllS', 'pharmacist', 'active'),
('Demo Customer', 'customer@pandapharmacy.local', '+211 912 000 003', '$2y$10$66FuktV9JNLHI/nubIDIse/8ljBrBBfB.RrtgqG95leeQbEFadJhe', 'customer', 'active'),
('Juba City Clinic User', 'clinic@pandapharmacy.local', '+211 912 000 004', '$2y$10$FwxorIjkIG7VxGkDFjIAouQyWWEa.4zKmMaItVRIW9el4GcwSuMmW', 'clinic', 'active'),
('Pending Clinic User', 'clinic.pending@pandapharmacy.local', '+211 912 000 005', '$2y$10$OSZelL2dyJSpba2ki6U38OgaQ7g7V5jWUtjwufWM98Kx6dkWMaH.q', 'clinic', 'pending');

INSERT INTO clinic_profiles (user_id, approved_by, facility_name, facility_type, registration_no, contact_person, address, approved_at)
SELECT u.user_id, admin.user_id, 'Juba City Health Centre', 'Clinic', 'MOH-JUB-2024-0142', 'Grace Lado', 'Hai Cinema, Juba, South Sudan', NOW()
FROM users u
JOIN users admin ON admin.email = 'admin@panda.com'
WHERE u.email = 'clinic@pandapharmacy.local';

INSERT INTO clinic_profiles (user_id, approved_by, facility_name, facility_type, registration_no, contact_person, address, approved_at)
SELECT u.user_id, NULL, 'Munuki Family Clinic', 'Clinic', 'MOH-JUB-2026-PENDING', 'Peter Wani', 'Munuki, Juba, South Sudan', NULL
FROM users u
WHERE u.email = 'clinic.pending@pandapharmacy.local';

INSERT INTO categories (name, description, is_active) VALUES
('Pain and Fever', 'Pain relief and fever medicines for everyday use.', 1),
('Antibiotics', 'Antibacterial medicines supplied only with a valid prescription.', 1),
('Vitamins and Supplements', 'Vitamins, minerals, and oral rehydration.', 1),
('First Aid', 'Dressings, antiseptics, and basic wound care.', 1),
('Chronic Care', 'Medicines commonly used for ongoing conditions. Prescription required.', 1),
('Mother and Baby', 'Prenatal supplements and child health items.', 1),
('Archived', 'Inactive category. Hidden from the public catalogue.', 0);

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Paracetamol 500mg Tablets (20)', 'Tablets for relief of mild pain and fever. Pack of 20 tablets.', 3500.00, 120, 20, 0, NULL, 1
FROM categories c WHERE c.name = 'Pain and Fever';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Ibuprofen 400mg Tablets (20)', 'Anti-inflammatory tablets for pain and fever. Pack of 20 tablets.', 4800.00, 40, 15, 0, NULL, 1
FROM categories c WHERE c.name = 'Pain and Fever';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Paediatric Paracetamol Suspension 100ml', 'Liquid paracetamol for children. Check the label for the correct dose.', 6200.00, 8, 10, 0, NULL, 1
FROM categories c WHERE c.name = 'Pain and Fever';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Amoxicillin 500mg Capsules (21)', 'Antibiotic capsules. A pharmacist must approve the prescription before this item can be paid for.', 18500.00, 30, 10, 1, NULL, 1
FROM categories c WHERE c.name = 'Antibiotics';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Azithromycin 250mg Tablets (6)', 'Antibiotic tablets. Prescription required.', 24000.00, 0, 8, 1, NULL, 1
FROM categories c WHERE c.name = 'Antibiotics';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Vitamin C 500mg Tablets (30)', 'Vitamin C supplement. Bottle of 30 tablets.', 9500.00, 55, 12, 0, NULL, 1
FROM categories c WHERE c.name = 'Vitamins and Supplements';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Oral Rehydration Salts (10 sachets)', 'Sachets for mixing an oral rehydration drink. Box of 10.', 4000.00, 70, 15, 0, NULL, 1
FROM categories c WHERE c.name = 'Vitamins and Supplements';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Sterile Gauze and Bandage Pack', 'Basic sterile dressing pack for minor wound care.', 7500.00, 25, 8, 0, NULL, 1
FROM categories c WHERE c.name = 'First Aid';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Antiseptic Solution 100ml', 'Antiseptic liquid for cleaning minor cuts. Bottle of 100ml.', 5500.00, 18, 8, 0, NULL, 1
FROM categories c WHERE c.name = 'First Aid';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Cough Syrup 100ml (discontinued)', 'Inactive product. It is hidden from the shop.', 3000.00, 4, 5, 0, NULL, 0
FROM categories c WHERE c.name = 'First Aid';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Metformin 500mg Tablets (30)', 'Tablets used in ongoing care. Prescription required before payment.', 14000.00, 22, 10, 1, NULL, 1
FROM categories c WHERE c.name = 'Chronic Care';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Amlodipine 5mg Tablets (30)', 'Tablets used in ongoing care. Prescription required before payment.', 16500.00, 16, 8, 1, NULL, 1
FROM categories c WHERE c.name = 'Chronic Care';

INSERT INTO products (category_id, name, description, price, stock_qty, reorder_level, requires_prescription, image_path, is_active)
SELECT c.category_id, 'Prenatal Multivitamin Tablets (30)', 'Multivitamin tablets for pregnancy. Bottle of 30 tablets.', 22000.00, 12, 6, 0, NULL, 1
FROM categories c WHERE c.name = 'Mother and Baby';

INSERT INTO stock_movements (product_id, order_id, changed_by, change_qty, reason)
SELECT p.product_id, NULL, u.user_id, p.stock_qty, 'restock'
FROM products p
JOIN users u ON u.email = 'admin@panda.com'
WHERE p.stock_qty > 0;

INSERT INTO product_batches (product_id, batch_code, expiry_date, quantity)
SELECT product_id, 'UNRECORDED', NULL, stock_qty
FROM products
WHERE stock_qty > 0;

UPDATE products
SET price_currency = 'SSP', archived_ssp_price = price
WHERE archived_ssp_price IS NULL;
