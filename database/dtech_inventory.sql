-- DTech XAMPP, single-school inventory. Import from phpMyAdmin's Import tab.
-- For a fresh installation. Existing installations should keep their current database.
CREATE DATABASE IF NOT EXISTS dtech_inventory CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE dtech_inventory;
SET NAMES utf8mb4;
SET default_storage_engine = InnoDB;
CREATE TABLE IF NOT EXISTS people (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL);
CREATE TABLE IF NOT EXISTS locations (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL UNIQUE, laboratory BOOLEAN NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, login VARCHAR(100) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, role ENUM('ICT','Property','Faculty','Head') NOT NULL, person_id INT NOT NULL, admin BOOLEAN NOT NULL DEFAULT 0, enabled BOOLEAN NOT NULL DEFAULT 1, FOREIGN KEY(person_id) REFERENCES people(id));
CREATE TABLE IF NOT EXISTS lab_access (user_id INT NOT NULL, location_id INT NOT NULL, PRIMARY KEY(user_id,location_id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(location_id) REFERENCES locations(id));
CREATE TABLE IF NOT EXISTS settings (id INT PRIMARY KEY, school VARCHAR(150) NOT NULL, signatory VARCHAR(150) NOT NULL, prefix VARCHAR(25) NOT NULL, report_year INT NOT NULL);
INSERT IGNORE INTO settings VALUES(1,'School inventory office','School Head','DCP',YEAR(UTC_DATE()+INTERVAL 8 HOUR));
CREATE TABLE IF NOT EXISTS batches (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(100) NOT NULL UNIQUE);
CREATE TABLE IF NOT EXISTS deliveries (id INT AUTO_INCREMENT PRIMARY KEY, batch_id INT NOT NULL, ref VARCHAR(100) NOT NULL, received DATE NOT NULL, category VARCHAR(100) NOT NULL, model VARCHAR(150) NOT NULL, expected INT UNSIGNED NOT NULL, FOREIGN KEY(batch_id) REFERENCES batches(id), INDEX(batch_id,ref));
CREATE TABLE IF NOT EXISTS counters (name VARCHAR(16) PRIMARY KEY, value INT NOT NULL);
INSERT IGNORE INTO counters VALUES ('asset',0),('document',0);
CREATE TABLE IF NOT EXISTS assets (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(64) NOT NULL UNIQUE, delivery_id INT NOT NULL, serial VARCHAR(120) UNIQUE, missing_reason VARCHAR(255) NOT NULL DEFAULT '', warranty_start DATE, warranty_end DATE, warranty_notes VARCHAR(255) NOT NULL, location_id INT NOT NULL, state ENUM('Serviceable','For Repair','Condemned') NOT NULL DEFAULT 'Serviceable', FOREIGN KEY(delivery_id) REFERENCES deliveries(id), FOREIGN KEY(location_id) REFERENCES locations(id), INDEX(state,location_id));
CREATE TABLE IF NOT EXISTS documents (id INT AUTO_INCREMENT PRIMARY KEY, ref VARCHAR(100) NOT NULL UNIQUE, kind ENUM('ICS','PAR') NOT NULL, issued DATE NOT NULL, issuer INT NOT NULL, snapshot JSON NOT NULL, signed_at DATETIME, signed_by INT, FOREIGN KEY(issuer) REFERENCES users(id), FOREIGN KEY(signed_by) REFERENCES users(id));
CREATE TABLE IF NOT EXISTS document_lines (document_id INT NOT NULL, asset_id INT NOT NULL, snapshot JSON NOT NULL, PRIMARY KEY(document_id,asset_id), FOREIGN KEY(document_id) REFERENCES documents(id), FOREIGN KEY(asset_id) REFERENCES assets(id));
CREATE TABLE IF NOT EXISTS assignments (id INT AUTO_INCREMENT PRIMARY KEY, asset_id INT NOT NULL, document_id INT NOT NULL, holder INT NOT NULL, destination INT NOT NULL, target ENUM('Teacher','Laboratory') NOT NULL, started DATE NOT NULL, ended DATE, end_reason VARCHAR(255), end_condition VARCHAR(25), active_asset INT GENERATED ALWAYS AS (IF(ended IS NULL,asset_id,NULL)) STORED UNIQUE, FOREIGN KEY(asset_id) REFERENCES assets(id), FOREIGN KEY(document_id) REFERENCES documents(id), FOREIGN KEY(holder) REFERENCES people(id), FOREIGN KEY(destination) REFERENCES locations(id), INDEX(holder,ended));
CREATE TABLE IF NOT EXISTS tickets (id INT AUTO_INCREMENT PRIMARY KEY, asset_id INT NOT NULL, reporter INT NOT NULL, incident DATE NOT NULL, fault TEXT NOT NULL, warranty VARCHAR(45) NOT NULL, status ENUM('Open','In Progress','Resolved','Closed') NOT NULL DEFAULT 'Open', created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(asset_id) REFERENCES assets(id), FOREIGN KEY(reporter) REFERENCES users(id), INDEX(status));
CREATE TABLE IF NOT EXISTS maintenance (id INT AUTO_INCREMENT PRIMARY KEY, asset_id INT NOT NULL, ticket_id INT, actor INT NOT NULL, work_date DATE NOT NULL, diagnostics TEXT NOT NULL, action_taken TEXT NOT NULL, outcome TEXT NOT NULL, FOREIGN KEY(asset_id) REFERENCES assets(id), FOREIGN KEY(ticket_id) REFERENCES tickets(id), FOREIGN KEY(actor) REFERENCES users(id));
CREATE TABLE IF NOT EXISTS conditions (id INT AUTO_INCREMENT PRIMARY KEY, asset_id INT NOT NULL, actor INT NOT NULL, state ENUM('Serviceable','For Repair','Condemned') NOT NULL, reason VARCHAR(255) NOT NULL, verified DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(asset_id) REFERENCES assets(id), FOREIGN KEY(actor) REFERENCES users(id), INDEX(asset_id,id));
CREATE TABLE IF NOT EXISTS counts (id INT AUTO_INCREMENT PRIMARY KEY, report_year INT NOT NULL, count_date DATE NOT NULL, school VARCHAR(150) NOT NULL, started_by INT NOT NULL, finalized DATETIME, closed_by INT, FOREIGN KEY(started_by) REFERENCES users(id), FOREIGN KEY(closed_by) REFERENCES users(id));
CREATE TABLE IF NOT EXISTS observations (id INT AUTO_INCREMENT PRIMARY KEY, count_id INT NOT NULL, asset_id INT, code VARCHAR(64) NOT NULL, expected BOOLEAN NOT NULL, batch VARCHAR(100) NOT NULL, model VARCHAR(150) NOT NULL, serial VARCHAR(120), holder VARCHAR(150) NOT NULL, room VARCHAR(150) NOT NULL, state VARCHAR(25) NOT NULL, observed_room VARCHAR(150), observed_state VARCHAR(25), finding ENUM('Unverified','Matched','Mismatch','Missing','Unexpected') NOT NULL, review VARCHAR(255) NOT NULL DEFAULT '', observer INT, observed_at DATETIME, UNIQUE(count_id,code), FOREIGN KEY(count_id) REFERENCES counts(id), FOREIGN KEY(asset_id) REFERENCES assets(id), FOREIGN KEY(observer) REFERENCES users(id));
CREATE TABLE IF NOT EXISTS events (id BIGINT AUTO_INCREMENT PRIMARY KEY, asset_id INT, actor INT NOT NULL, occurred DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, kind VARCHAR(60) NOT NULL, detail TEXT NOT NULL, FOREIGN KEY(asset_id) REFERENCES assets(id), FOREIGN KEY(actor) REFERENCES users(id), INDEX(asset_id,id));
CREATE TABLE IF NOT EXISTS requests (actor INT NOT NULL, nonce CHAR(32) NOT NULL, digest CHAR(64) NOT NULL, result VARCHAR(255) NOT NULL DEFAULT '', PRIMARY KEY(actor,nonce), FOREIGN KEY(actor) REFERENCES users(id));
CREATE TABLE IF NOT EXISTS login_limits (bucket CHAR(64) PRIMARY KEY, failures INT NOT NULL, since DATETIME NOT NULL);
CREATE OR REPLACE VIEW register_units AS
SELECT a.*,b.code batch,b.id batch_id,d.ref delivery_ref,d.received,d.category,d.model,l.name room,
 s.id assignment_id,s.holder holder_id,p.name holder,s.target,s.destination,s.document_id,s.started,doc.ref document_ref
FROM assets a JOIN deliveries d ON d.id=a.delivery_id JOIN batches b ON b.id=d.batch_id
JOIN locations l ON l.id=a.location_id LEFT JOIN assignments s ON s.active_asset=a.id LEFT JOIN people p ON p.id=s.holder LEFT JOIN documents doc ON doc.id=s.document_id;

CREATE TABLE IF NOT EXISTS migrations(version VARCHAR(120) PRIMARY KEY, installed DATETIME DEFAULT CURRENT_TIMESTAMP);
START TRANSACTION;
INSERT IGNORE INTO migrations(version) VALUES ('001_inventory.sql');
INSERT INTO locations(name) SELECT 'ICT storage' WHERE NOT EXISTS (SELECT 1 FROM locations);
INSERT INTO people(name) SELECT 'School administrator' WHERE NOT EXISTS (SELECT 1 FROM users);
INSERT INTO users(login,password_hash,role,person_id,admin,enabled)
SELECT 'superadmin','$2y$12$yagxL58.LbhkccGxLrm4qOYQJRheC6usrWZ8I65l3KTpIw4085O6q','ICT',LAST_INSERT_ID(),1,1
WHERE NOT EXISTS (SELECT 1 FROM users);
COMMIT;
