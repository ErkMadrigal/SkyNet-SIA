-- ============================================================
-- Quitar columnas sin uso de `empleados`  (CORRER AL FINAL DEL DÍA)
-- Antes: 1) respaldo hecho  2) backend ya subido y probado
-- ============================================================

-- PASO 1: revisa si alguna columna tiene índice o llave foránea
-- (si sale algo, hay que quitar ese índice/FK antes: DROP INDEX x ON empleados; / DROP FOREIGN KEY y)
SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'empleados'
  AND COLUMN_NAME IN ('rfc','nss','CP_fiscal','alergias','tipoSangre','escolaridad','parentesco',
                      'nombreEmergencia','telefonoEmergencia','fecha_ingreso','fecha_efectiva','id_puesto',
                      'id_periocidad','clave_interbancaria','id_banco','modo_sueldo','salario_mensual',
                      'fronterizo','dispersion_alterna','carga_masiva','origen_carga_temporal','lote_importacion',
                      'gerente','permitir_salida_anticipada');

SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'empleados' AND REFERENCED_TABLE_NAME IS NOT NULL;

-- PASO 2: ve cuáles existen realmente (las que no salgan, quítalas del ALTER)
SELECT COLUMN_NAME FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'empleados'
  AND COLUMN_NAME IN ('rfc','nss','CP_fiscal','alergias','tipoSangre','escolaridad','parentesco',
                      'nombreEmergencia','telefonoEmergencia','fecha_ingreso','fecha_efectiva','id_puesto',
                      'id_periocidad','clave_interbancaria','id_banco','modo_sueldo','salario_mensual',
                      'fronterizo','dispersion_alterna','carga_masiva','origen_carga_temporal','lote_importacion',
                      'gerente','permitir_salida_anticipada');

-- PASO 3: el borrado (irreversible; solo se recupera con el respaldo)
ALTER TABLE empleados
  DROP COLUMN rfc,
  DROP COLUMN nss,
  DROP COLUMN CP_fiscal,
  DROP COLUMN alergias,
  DROP COLUMN tipoSangre,
  DROP COLUMN escolaridad,
  DROP COLUMN parentesco,
  DROP COLUMN nombreEmergencia,
  DROP COLUMN telefonoEmergencia,
  DROP COLUMN fecha_ingreso,
  DROP COLUMN fecha_efectiva,
  DROP COLUMN id_puesto,
  DROP COLUMN id_periocidad,
  DROP COLUMN clave_interbancaria,
  DROP COLUMN id_banco,
  DROP COLUMN modo_sueldo,
  DROP COLUMN salario_mensual,
  DROP COLUMN fronterizo,
  DROP COLUMN dispersion_alterna,
  DROP COLUMN carga_masiva,
  DROP COLUMN origen_carga_temporal,
  DROP COLUMN lote_importacion,
  DROP COLUMN gerente,
  DROP COLUMN permitir_salida_anticipada;
