-- Índices para que la campanita y los paneles de Grupo SS no se pongan lentos.
-- Si alguno marca "Duplicate key name", ese índice ya existe: ignóralo y sigue con el siguiente.
CREATE INDEX idx_wel_resultado ON webhook_empleados_log (resultado, created_at);
CREATE INDEX idx_wel_empleado  ON webhook_empleados_log (id_empleado);
CREATE INDEX idx_cola_estado   ON checadas_gss_cola (estado, created_at);
CREATE INDEX idx_cola_fecha    ON checadas_gss_cola (fecha);
