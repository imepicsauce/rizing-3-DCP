-- Fictional DTech training data. Select the installed DTech database in phpMyAdmin.
-- Demo logins: sample.ict, sample.property, sample.faculty, sample.head
-- Training password: DTech-Sample-26
DELIMITER $$
CREATE PROCEDURE dtech_load_fictional_sample_v1()
seed: BEGIN
DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
START TRANSACTION;
IF EXISTS (SELECT 1 FROM batches WHERE code='SAMPLE-DCP-26') THEN
    ROLLBACK; LEAVE seed;
END IF;
INSERT INTO people (name) VALUES ('Amara Cruz');
SET @ict_person=LAST_INSERT_ID();
INSERT INTO users (login,password_hash,role,person_id) VALUES ('sample.ict','$2y$12$jf56GEABviGZfp6WiKi9z.JHNRj1n2PZCBGFzpm/JW8IX6SZ3Iu26','ICT',@ict_person);
SET @ict=LAST_INSERT_ID();
INSERT INTO people (name) VALUES ('Paolo Reyes');
SET @property_person=LAST_INSERT_ID();
INSERT INTO users (login,password_hash,role,person_id) VALUES ('sample.property','$2y$12$jf56GEABviGZfp6WiKi9z.JHNRj1n2PZCBGFzpm/JW8IX6SZ3Iu26','Property',@property_person);
SET @property=LAST_INSERT_ID();
INSERT INTO people (name) VALUES ('Mira Santos');
SET @faculty_person=LAST_INSERT_ID();
INSERT INTO users (login,password_hash,role,person_id) VALUES ('sample.faculty','$2y$12$jf56GEABviGZfp6WiKi9z.JHNRj1n2PZCBGFzpm/JW8IX6SZ3Iu26','Faculty',@faculty_person);
SET @faculty=LAST_INSERT_ID();
INSERT INTO people (name) VALUES ('Tomas Vega');
SET @head_person=LAST_INSERT_ID();
INSERT INTO users (login,password_hash,role,person_id) VALUES ('sample.head','$2y$12$jf56GEABviGZfp6WiKi9z.JHNRj1n2PZCBGFzpm/JW8IX6SZ3Iu26','Head',@head_person);
SET @head=LAST_INSERT_ID();
INSERT INTO locations (name,laboratory) VALUES ('Sample ICT storage',0);
SET @store=LAST_INSERT_ID();
INSERT INTO locations (name,laboratory) VALUES ('Sample Grade 9 classroom',0);
SET @room=LAST_INSERT_ID();
INSERT INTO locations (name,laboratory) VALUES ('Sample computer laboratory',1);
SET @lab=LAST_INSERT_ID();
INSERT INTO lab_access (user_id,location_id) VALUES (@faculty,@lab);
INSERT INTO batches (code) VALUES ('SAMPLE-DCP-26');
SET @batch=LAST_INSERT_ID();
INSERT INTO deliveries (batch_id,ref,received,category,model,expected) VALUES (@batch,'SAMPLE-DR-01','2026-06-02','Laptop','Aster SchoolBook 14',3);
SET @lt=LAST_INSERT_ID();
INSERT INTO deliveries (batch_id,ref,received,category,model,expected) VALUES (@batch,'SAMPLE-DR-02','2026-06-02','Router','Aster Network R4',1);
SET @rt=LAST_INSERT_ID();
INSERT INTO assets (code,delivery_id,serial,warranty_start,warranty_end,warranty_notes,location_id,state) VALUES ('SAMPLE-001',@lt,'SMP-SN-001','2026-06-02','2028-06-01','Fictional two-year warranty',@room,'For Repair');
SET @a1=LAST_INSERT_ID();
INSERT INTO conditions (asset_id,actor,state,reason,verified) VALUES (@a1,@ict,'Serviceable','Receipt inspection','2026-06-02 10:00:00');
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a1,@ict,'2026-06-02 10:00:00','Received','Sample DCP delivery · ICT storage');
INSERT INTO documents (ref,kind,issued,issuer,snapshot) VALUES ('SAMPLE-ICS-01','ICS','2026-06-04',@property,JSON_OBJECT('school','Sample National High School','signatory','Tomas Vega','recipient','Mira Santos','location','Sample Grade 9 classroom','target','Teacher','issuer','Paolo Reyes'));
SET @doc=LAST_INSERT_ID();
INSERT INTO document_lines (document_id,asset_id,snapshot) VALUES (@doc,@a1,JSON_OBJECT('code','SAMPLE-001','serial','SMP-SN-001','category','Laptop','model','Aster SchoolBook 14','batch','SAMPLE-DCP-26','state','Serviceable'));
INSERT INTO assignments (asset_id,document_id,holder,destination,target,started) VALUES (@a1,@doc,@faculty_person,@room,'Teacher','2026-06-04');
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a1,@property,'2026-06-04 09:00:00','Issued','SAMPLE-ICS-01 · Mira Santos · Sample Grade 9 classroom');
INSERT INTO conditions (asset_id,actor,state,reason,verified) VALUES (@a1,@property,'For Repair','Display flickers during startup','2026-11-10 11:00:00');
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a1,@property,'2026-11-10 11:00:00','Condition verified','For Repair · Display flickers during startup');
INSERT INTO assets (code,delivery_id,serial,warranty_start,warranty_end,warranty_notes,location_id,state) VALUES ('SAMPLE-002',@lt,'SMP-SN-002','2026-06-02','2028-06-01','Fictional two-year warranty',@lab,'Serviceable');
SET @a2=LAST_INSERT_ID();
INSERT INTO conditions (asset_id,actor,state,reason,verified) VALUES (@a2,@ict,'Serviceable','Receipt inspection','2026-06-02 10:00:00');
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a2,@ict,'2026-06-02 10:00:00','Received','Sample DCP delivery · ICT storage');
INSERT INTO documents (ref,kind,issued,issuer,snapshot) VALUES ('SAMPLE-PAR-01','PAR','2026-06-04',@property,JSON_OBJECT('school','Sample National High School','signatory','Tomas Vega','recipient','Mira Santos','location','Sample computer laboratory','target','Laboratory','issuer','Paolo Reyes'));
SET @doc=LAST_INSERT_ID();
INSERT INTO document_lines (document_id,asset_id,snapshot) VALUES (@doc,@a2,JSON_OBJECT('code','SAMPLE-002','serial','SMP-SN-002','category','Laptop','model','Aster SchoolBook 14','batch','SAMPLE-DCP-26','state','Serviceable'));
INSERT INTO assignments (asset_id,document_id,holder,destination,target,started) VALUES (@a2,@doc,@faculty_person,@lab,'Laboratory','2026-06-04');
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a2,@property,'2026-06-04 09:00:00','Issued','SAMPLE-PAR-01 · Mira Santos · Sample computer laboratory');
INSERT INTO assets (code,delivery_id,serial,warranty_start,warranty_end,warranty_notes,location_id,state) VALUES ('SAMPLE-003',@lt,'SMP-SN-003','2026-06-02','2028-06-01','Fictional two-year warranty',@store,'Serviceable');
SET @a3=LAST_INSERT_ID();
INSERT INTO conditions (asset_id,actor,state,reason,verified) VALUES (@a3,@ict,'Serviceable','Receipt inspection','2026-06-02 10:00:00');
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a3,@ict,'2026-06-02 10:00:00','Received','Sample DCP delivery · ICT storage');
INSERT INTO assets (code,delivery_id,serial,warranty_start,warranty_end,warranty_notes,location_id,state) VALUES ('SAMPLE-004',@rt,'SMP-SN-004','2026-06-02','2028-06-01','Fictional two-year warranty',@store,'Condemned');
SET @a4=LAST_INSERT_ID();
INSERT INTO conditions (asset_id,actor,state,reason,verified) VALUES (@a4,@ict,'Serviceable','Receipt inspection','2026-06-02 10:00:00');
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a4,@ict,'2026-06-02 10:00:00','Received','Sample DCP delivery · ICT storage');
INSERT INTO conditions (asset_id,actor,state,reason,verified) VALUES (@a4,@property,'Condemned','Severe water damage verified','2026-11-10 11:00:00');
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a4,@property,'2026-11-10 11:00:00','Condition verified','Condemned · Severe water damage verified');
INSERT INTO tickets (asset_id,reporter,incident,fault,warranty,status,created) VALUES (@a1,@faculty,'2026-11-09','Screen flickers at startup','Under warranty','In Progress','2026-11-09 08:00:00');
SET @ticket=LAST_INSERT_ID();
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a1,@faculty,'2026-11-09 08:00:00','Fault reported',CONCAT('Ticket #',@ticket,' · Screen flickers at startup'));
INSERT INTO maintenance (asset_id,ticket_id,actor,work_date,diagnostics,action_taken,outcome) VALUES (@a1,@ticket,@ict,'2026-11-10','External monitor stable','Checked display connection','Awaiting warranty assessment');
INSERT INTO events (asset_id,actor,occurred,kind,detail) VALUES (@a1,@ict,'2026-11-10 10:00:00','Technical work',CONCAT('Ticket #',@ticket,' · Awaiting warranty assessment'));
INSERT INTO counts (report_year,count_date,school,started_by,finalized,closed_by) VALUES (2026,'2026-11-20','Sample National High School',@property,'2026-11-20 16:00:00',@property);
SET @count_id=LAST_INSERT_ID();
INSERT INTO observations (count_id,asset_id,code,expected,batch,model,serial,holder,room,state,observed_room,observed_state,finding,review,observer,observed_at)
SELECT @count_id,id,code,1,batch,model,serial,COALESCE(holder,''),room,state,
CASE WHEN id=@a3 THEN NULL WHEN id=@a2 THEN 'Sample Grade 9 classroom' ELSE room END,
IF(id=@a3,NULL,state),CASE WHEN id=@a3 THEN 'Unverified' WHEN id=@a2 THEN 'Mismatch' ELSE 'Matched' END,
IF(id=@a2,'Verify room with lab custodian.',''),IF(id=@a3,NULL,@property),IF(id=@a3,NULL,'2026-11-20 10:00:00')
FROM register_units WHERE batch_id=@batch;
COMMIT;
END$$
DELIMITER ;
CALL dtech_load_fictional_sample_v1();
DROP PROCEDURE dtech_load_fictional_sample_v1;
