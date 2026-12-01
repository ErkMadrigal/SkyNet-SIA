-- Borrar 29 empleados de 'empleados mal.xlsx' (100067 a 100096; el 100071 NO está en la lista y no se toca).
-- Correr TODO de una vez, en la misma conexión (Ctrl+Shift+Enter). Solo borra si el número Y la CURP coinciden.

SET SQL_SAFE_UPDATES = 0;

-- 1) Respaldo
CREATE TABLE IF NOT EXISTS empleados_mal_resp LIKE empleados;
INSERT IGNORE INTO empleados_mal_resp
  SELECT * FROM empleados WHERE id IN (100067,100068,100069,100070,100072,100073,100074,100075,100076,100077,100078,100079,100080,100081,100082,100083,100084,100085,100086,100087,100088,100089,100090,100091,100092,100093,100094,100095,100096);

-- 2) Lista de lo que se borra (id + CURP)
DROP TEMPORARY TABLE IF EXISTS tmp_borrar;
CREATE TEMPORARY TABLE tmp_borrar (id INT PRIMARY KEY, curp VARCHAR(18));
INSERT INTO tmp_borrar VALUES
  (100067,'ZEVM731111HVZPLR09'),
  (100068,'LUEF961203HVZNSR00'),
  (100069,'MULF761004HVZXPR08'),
  (100070,'AACA700731HVZLRL08'),
  (100072,'CALJ040622MCHBPTA6'),
  (100073,'SAAA670903HVZRLN08'),
  (100074,'POAM730419HVZRVG11'),
  (100075,'CEVB670903MVZRLN09'),
  (100076,'LOSG080509HVZPRBA2'),
  (100077,'MEGT830920MVZNRM01'),
  (100078,'FOGJ631217HGRLRS04'),
  (100079,'AIGM871206HVZRNN00'),
  (100080,'GUGR720409MVZNMS04'),
  (100081,'BACS800426HVZRNR03'),
  (100082,'TIHJ740830HVZRRN02'),
  (100083,'SARS741226MVZLJS03'),
  (100084,'TESA720330HOCRLL01'),
  (100085,'RIMN901115HVZVRF06'),
  (100086,'GAAM780929HVZLCG03'),
  (100087,'SAMR730102HOCNRB07'),
  (100088,'MAMM740507HVZRRR02'),
  (100089,'SAJE860228MOCNSL03'),
  (100090,'PALR990406MVZRRC01'),
  (100091,'MARZ801108HVZRMC09'),
  (100092,'AUDJ900624MPLGZH03'),
  (100093,'CATM070813MVZSGRA9'),
  (100094,'PISF670627HVZTNR19'),
  (100095,'GUPR760411HVZZNM06'),
  (100096,'PEAR011207MTCRRSA7');

-- 3) Revisión antes de borrar: debe dar 29 en 'coinciden'
SELECT (SELECT COUNT(*) FROM tmp_borrar) AS en_lista,
       (SELECT COUNT(*) FROM empleados e JOIN tmp_borrar t ON t.id = e.id AND t.curp COLLATE utf8mb4_unicode_ci = e.curp COLLATE utf8mb4_unicode_ci) AS coinciden;

-- 4) Borrado (si coinciden = 29); tablas hijas primero
START TRANSACTION;
DELETE FROM empleado_rostro_embeddings WHERE id_empleado IN (SELECT id FROM tmp_borrar);
-- Si el siguiente da error 1451, agrega aquí un DELETE de la tabla que mencione, igual que la de arriba.
DELETE e FROM empleados e JOIN tmp_borrar t ON t.id = e.id AND t.curp COLLATE utf8mb4_unicode_ci = e.curp COLLATE utf8mb4_unicode_ci;
SELECT ROW_COUNT() AS borrados;   -- debe dar 29
-- COMMIT;     <- quita los dos guiones y córrelo solo si borrados = 29
-- ROLLBACK;   <- o este, si algo no cuadra

SET SQL_SAFE_UPDATES = 1;
