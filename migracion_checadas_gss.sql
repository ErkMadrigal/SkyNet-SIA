-- Envío de checadas a Grupo SS (webhook check-ins). Correr una sola vez.

-- 1) Ids de la sede y del punto en el sistema de Grupo SS, por servicio de SIAG
ALTER TABLE servicios
  ADD COLUMN gss_site_id  CHAR(36) NULL,
  ADD COLUMN gss_point_id CHAR(36) NULL;

-- 2) Cola de envío (una fila por checada)
CREATE TABLE IF NOT EXISTS checadas_gss_cola (
  id              BIGINT AUTO_INCREMENT PRIMARY KEY,
  origen          ENUM('app','bio') NOT NULL,
  id_origen       BIGINT NOT NULL,                 -- asistencias.id o biometrico_logs.id
  id_empleado     INT NULL,
  id_ubicacion    INT NULL,
  fecha           DATE NOT NULL,
  hora            TIME NOT NULL,
  tipo            ENUM('ENTRADA','SALIDA') NOT NULL,
  late_min        INT NOT NULL DEFAULT 0,
  latitud         DECIMAL(10,7) NULL,
  longitud        DECIMAL(10,7) NULL,
  estado          ENUM('pendiente','reintento','sin_sede','enviada','rechazada','omitida','vencida') NOT NULL DEFAULT 'pendiente',
  intentos        INT NOT NULL DEFAULT 0,
  proximo_intento DATETIME NULL,
  ultimo_error    VARCHAR(255) NULL,
  enviada_at      DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_origen (origen, id_origen),
  KEY idx_estado (estado, proximo_intento),
  KEY idx_emp (id_empleado, fecha, hora)
);

-- .env del servidor (agregar):
--   GSS_API_URL=https://dev-api.grupo-ss.mx        (producción: https://api.grupo-ss.mx)
--   GSS_CHECADAS_KEY=<llave de checadas>
--   GSS_CHECADAS_DESDE=2026-12-01                   (fecha de arranque; sin esto el envío queda apagado)
-- Cron cPanel cada 5 min:
--   curl -s "https://serprosep.vinculasag.com/api/v1/mantenimiento/enviar-checadas?key=CRON_KEY"
