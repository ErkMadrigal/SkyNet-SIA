<?php

namespace App\Libraries;

/**
 * Envío de checadas (app + biométrico) al webhook de Grupo SS:
 *   POST {GSS_API_URL}/api/external/v1/webhooks/check-ins   header X-Api-Key = GSS_CHECADAS_KEY
 *
 * Flujo (lo corre un cron cada 5 min):
 *   1) encolar(): copia a checadas_gss_cola las checadas nuevas (asistencias de la app, sin cierres del sistema,
 *      y marcaciones del biométrico) desde GSS_CHECADAS_DESDE.
 *   2) enviar(): manda lotes de hasta 500. 200 => cada checada aceptada/duplicada queda 'enviada'; las que vienen en
 *      rejected quedan 'rechazada' con su errorCode (no se reintentan). 429/503/500/sin respuesta => reintento con
 *      Retry-After o 1, 5, 15, 60 min. 400/401/403/413 => se detiene y se reporta (no se reintenta igual).
 *   La sede/punto salen de servicios.gss_site_id / gss_point_id (ver mapearSedes()). Sin sede => 'sin_sede' y se
 *   reintenta solo cuando el servicio ya tiene su id.
 */
class ChecadasGssLibrary
{
    private const TZ = 'America/Mexico_City';

    private static function cfg(): array
    {
        return [
            'url'   => rtrim((string)env('GSS_API_URL', ''), '/'),
            'key'   => (string)env('GSS_CHECADAS_KEY', ''),
            // Llave de la API de coordenadas/sedes (distinta de la de checadas). Si no se define, se usa la de checadas.
            'key_coord' => (string)(env('GSS_COORDENADAS_KEY', '') ?: env('GSS_CHECADAS_KEY', '')),
            'desde' => (string)env('GSS_CHECADAS_DESDE', ''),
        ];
    }

    public static function configurado(): bool
    {
        $c = self::cfg();
        // GSS_CHECADAS_DESDE: "2026-11-30" (desde las 00:00) o "2026-11-30 20:08:49" (desde esa hora)
        return $c['url'] !== '' && $c['key'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $c['desde']) === 1;
    }

    /** Corrida completa. @return array resumen */
    public static function correr(): array
    {
        if (!self::configurado()) {
            return ['ok' => false, 'mensaje' => 'Falta GSS_API_URL, GSS_CHECADAS_KEY o GSS_CHECADAS_DESDE (AAAA-MM-DD) en el .env: envío apagado'];
        }
        $db = \Config\Database::connect();
        $nuevas = self::encolar($db);
        $env    = self::enviar($db);
        return ['ok' => $env['ok'], 'encoladas' => $nuevas] + $env;
    }

    /* ───────────────────────── 1) ENCOLAR ───────────────────────── */

    public static function encolar($db): int
    {
        $desdeCfg = self::cfg()['desde'];
        $desde    = substr($desdeCfg, 0, 10);                                   // fecha (usa el índice)
        $desdeDT  = strlen($desdeCfg) > 10 ? (strlen($desdeCfg) === 16 ? $desdeCfg . ':00' : $desdeCfg) : $desde . ' 00:00:00';   // fecha y hora exactas
        $n = 0;

        // App: entradas (1) y salidas (2) reales; los cierres automáticos del sistema NO son checadas
        $cur = (int)($db->query("SELECT COALESCE(MAX(id_origen),0) m FROM checadas_gss_cola WHERE origen='app'")->getRow()->m ?? 0);
        $filtroSistema = $db->fieldExists('origen', 'asistencias') ? "AND (a.origen IS NULL OR a.origen <> 'sistema')" : '';
        $retardo = $db->fieldExists('minutos_retardo', 'asistencias') ? 'a.minutos_retardo' : '0';
        $rows = $db->query("
            SELECT a.id, a.id_empleado, a.id_ubicacion, a.fecha, a.hora, a.id_status, a.latitud, a.longitud, {$retardo} AS retardo
            FROM asistencias a
            WHERE a.id > ? AND a.fecha >= ? AND CONCAT(a.fecha,' ',a.hora) >= ? AND a.id_status IN (1,2) {$filtroSistema}
            ORDER BY a.id LIMIT 3000", [$cur, $desde, $desdeDT])->getResultArray();
        foreach ($rows as $r) {
            $tipo = (int)$r['id_status'] === 1 ? 'ENTRADA' : 'SALIDA';
            $db->query("INSERT IGNORE INTO checadas_gss_cola
                (origen,id_origen,id_empleado,id_ubicacion,fecha,hora,tipo,late_min,latitud,longitud)
                VALUES ('app',?,?,?,?,?,?,?,?,?)",
                [(int)$r['id'], (int)$r['id_empleado'], $r['id_ubicacion'] ?: null, $r['fecha'], $r['hora'], $tipo,
                 $tipo === 'ENTRADA' ? max(0, (int)$r['retardo']) : 0,
                 is_numeric($r['latitud']) ? $r['latitud'] : null, is_numeric($r['longitud']) ? $r['longitud'] : null]);
            $n += $db->affectedRows() > 0 ? 1 : 0;
        }

        // Biométrico: el equipo no distingue entrada/salida; se alterna según si ya hay una entrada abierta del turno
        $cur = (int)($db->query("SELECT COALESCE(MAX(id_origen),0) m FROM checadas_gss_cola WHERE origen='bio'")->getRow()->m ?? 0);
        $rows = $db->query("
            SELECT b.id, b.id_empleado, b.fecha, b.hora, e.id_turno, e.id_ubicacion_principal AS ubic
            FROM biometrico_logs b LEFT JOIN empleados e ON e.id = b.id_empleado
            WHERE b.id > ? AND b.fecha >= ? AND CONCAT(b.fecha,' ',b.hora) >= ?
            ORDER BY b.id LIMIT 3000", [$cur, $desde, $desdeDT])->getResultArray();
        foreach ($rows as $r) {
            if (!$r['id_empleado']) {
                $db->query("INSERT IGNORE INTO checadas_gss_cola (origen,id_origen,fecha,hora,tipo,estado,ultimo_error)
                            VALUES ('bio',?,?,?,'ENTRADA','omitida','Marcación sin empleado ligado (id_biometrico)')",
                           [(int)$r['id'], $r['fecha'], $r['hora']]);
                continue;
            }
            // ASIPONA: solo se manda la ENTRADA y la SALIDA de cada turno (Mañana 6-14, Tarde 14-22, Noche 22-6);
            // las demás marcaciones (por cada puerta que cruza) quedan 'omitida' y no se envían
            if (self::esAsipona($db, (int)$r['id_empleado'])) {
                [$tA, $lateA, $motivoA] = self::tipoAsipona($db, (int)$r['id_empleado'], $r['fecha'], $r['hora']);
                if ($tA === null) {
                    $db->query("INSERT IGNORE INTO checadas_gss_cola (origen,id_origen,id_empleado,id_ubicacion,fecha,hora,tipo,estado,ultimo_error,late_min)
                                VALUES ('bio',?,?,?,?,?,'ENTRADA','omitida',?,0)",
                               [(int)$r['id'], (int)$r['id_empleado'], $r['ubic'] ?: null, $r['fecha'], $r['hora'], $motivoA]);
                    continue;
                }
                $db->query("INSERT IGNORE INTO checadas_gss_cola
                    (origen,id_origen,id_empleado,id_ubicacion,fecha,hora,tipo,late_min)
                    VALUES ('bio',?,?,?,?,?,?,?)",
                    [(int)$r['id'], (int)$r['id_empleado'], $r['ubic'] ?: null, $r['fecha'], $r['hora'], $tA, $lateA]);
                $n += $db->affectedRows() > 0 ? 1 : 0;
                continue;
            }
            $tipo = self::tipoBio($db, (int)$r['id_empleado'], $r['fecha'], $r['hora'], (int)($r['id_turno'] ?? 0));
            $db->query("INSERT IGNORE INTO checadas_gss_cola
                (origen,id_origen,id_empleado,id_ubicacion,fecha,hora,tipo,late_min)
                VALUES ('bio',?,?,?,?,?,?,0)",
                [(int)$r['id'], (int)$r['id_empleado'], $r['ubic'] ?: null, $r['fecha'], $r['hora'], $tipo]);
            $n += $db->affectedRows() > 0 ? 1 : 0;
        }
        return $n;
    }

    /* ─────────────── ASIPONA: entrada/salida por turno ─────────────── */

    /** Inicio de cada turno en minutos del día: Mañana 06:00, Tarde 14:00, Noche 22:00 (8 h cada uno). */
    private const ASIPONA_INICIOS = [360, 840, 1320];
    private const ASIPONA_DURACION_MIN = 480;
    private static array $cacheAsipona = [];

    /** ¿El empleado es de una zona ASIPONA? (por la zona de su servicio principal). */
    private static function esAsipona($db, int $idEmp): bool
    {
        if (!isset(self::$cacheAsipona[$idEmp])) {
            try {
                $r = $db->query("SELECT 1 FROM empleados e
                                 JOIN servicios s ON s.id = e.id_ubicacion_principal
                                 JOIN zonas z ON z.id = s.id_zona
                                 WHERE e.id = ? AND z.zona LIKE '%ASIPONA%' LIMIT 1", [$idEmp])->getRowArray();
                self::$cacheAsipona[$idEmp] = (bool)$r;
            } catch (\Throwable $e) { self::$cacheAsipona[$idEmp] = false; }
        }
        return self::$cacheAsipona[$idEmp];
    }

    /** Inicio de turno (DateTime) más cercano a la hora de una entrada. */
    private static function inicioTurnoCercano(\DateTime $t): \DateTime
    {
        $tz = new \DateTimeZone(self::TZ);
        $mejor = null; $dif = PHP_INT_MAX;
        foreach ([-1, 0, 1] as $d) {
            foreach (self::ASIPONA_INICIOS as $s) {
                $c = new \DateTime($t->format('Y-m-d') . ' 00:00:00', $tz);
                $c->modify(sprintf('%+d day', $d))->modify("+{$s} minutes");
                $x = abs($c->getTimestamp() - $t->getTimestamp());
                if ($x < $dif) { $dif = $x; $mejor = $c; }
            }
        }
        return $mejor;
    }

    /**
     * Clasifica una marcación del biométrico de un empleado de ASIPONA.
     *  - Con entrada abierta: la marcación en la ventana de salida (1 h antes a 3 h después del fin del turno) es la SALIDA
     *    (la primera); las anteriores son marcaciones intermedias y se omiten.
     *  - Sin entrada abierta: la marcación en la ventana de entrada (1 h 30 antes a 2 h después del inicio) es la ENTRADA,
     *    con los minutos de retardo respecto al inicio del turno.
     *  - Cualquier otra se omite. Tras una SALIDA se omiten las marcaciones de las 2 h siguientes.
     * @return array{0:?string,1:int,2:?string} [tipo|null, retardo_min, motivo si se omite]
     */
    private static function tipoAsipona($db, int $idEmp, string $fecha, string $hora): array
    {
        $tz = new \DateTimeZone(self::TZ);
        $m  = new \DateTime("$fecha $hora", $tz);

        $u = $db->query("SELECT tipo, fecha, hora FROM checadas_gss_cola
                         WHERE id_empleado = ? AND estado <> 'omitida' AND CONCAT(fecha,' ',hora) < ?
                         ORDER BY fecha DESC, hora DESC, id DESC LIMIT 1", [$idEmp, "$fecha $hora"])->getRowArray();
        if ($u) {
            $ult   = new \DateTime($u['fecha'] . ' ' . $u['hora'], $tz);
            $horas = ($m->getTimestamp() - $ult->getTimestamp()) / 3600;
            if ($u['tipo'] === 'ENTRADA' && $horas <= 14) {
                $fin = self::inicioTurnoCercano($ult)->modify('+' . self::ASIPONA_DURACION_MIN . ' minutes');
                $a = (clone $fin)->modify('-60 minutes');
                $b = (clone $fin)->modify('+180 minutes');
                if ($m >= $a && $m <= $b) return ['SALIDA', 0, null];
                if ($m < $a) return [null, 0, 'Marcación intermedia del turno (aún no es hora de salida)'];
                // pasó la ventana de salida sin checar: esa entrada quedó vencida y esta marcación se evalúa como entrada nueva
            } elseif ($u['tipo'] === 'SALIDA' && $horas < 2) {
                return [null, 0, 'Ya registró su salida hace menos de 2 h'];
            }
        }

        foreach ([-1, 0, 1] as $d) {
            foreach (self::ASIPONA_INICIOS as $s) {
                $ini = new \DateTime($fecha . ' 00:00:00', $tz);
                $ini->modify(sprintf('%+d day', $d))->modify("+{$s} minutes");
                $a = (clone $ini)->modify('-90 minutes');
                $b = (clone $ini)->modify('+120 minutes');
                if ($m >= $a && $m <= $b) {
                    return ['ENTRADA', max(0, (int)floor(($m->getTimestamp() - $ini->getTimestamp()) / 60)), null];
                }
            }
        }
        return [null, 0, 'Marcación fuera de las ventanas de entrada/salida del turno'];
    }

    /** ENTRADA si no hay una entrada abierta (la última checada fue SALIDA, o ya pasó la duración del turno + 4 h). */
    private static function tipoBio($db, int $idEmp, string $fecha, string $hora, int $idTurno): string
    {
        $u = $db->query("SELECT tipo, fecha, hora FROM checadas_gss_cola
                         WHERE id_empleado = ? AND estado <> 'omitida' AND CONCAT(fecha,' ',hora) < ?
                         ORDER BY fecha DESC, hora DESC, id DESC LIMIT 1", [$idEmp, "$fecha $hora"])->getRowArray();
        if (!$u || $u['tipo'] === 'SALIDA') return 'ENTRADA';
        $durH = $idTurno ? (TurnosLibrary::duracionHoras($idTurno) ?? 12.0) : 12.0;
        $ent  = new \DateTime($u['fecha'] . ' ' . $u['hora']);
        $act  = new \DateTime("$fecha $hora");
        $horas = ($act->getTimestamp() - $ent->getTimestamp()) / 3600;
        return $horas <= $durH + 4 ? 'SALIDA' : 'ENTRADA';
    }

    /* ───────────────────────── 2) ENVIAR ───────────────────────── */

    /**
     * Tiempo real: se llama justo después de registrar una checada (app o biométrico). Encola lo nuevo y manda
     * SOLO esas checadas, con timeout corto para no frenar la respuesta. Si falla (429/503/red), queda en la cola
     * y el cron la reintenta. Nunca lanza excepción: no debe romper el registro de la asistencia.
     */
    public static function tiempoReal(): void
    {
        try {
            if (!self::configurado()) return;
            $db = \Config\Database::connect();
            $antes = (int)($db->query('SELECT COALESCE(MAX(id),0) m FROM checadas_gss_cola')->getRow()->m ?? 0);
            self::encolar($db);
            $ids = array_column($db->query("SELECT id FROM checadas_gss_cola WHERE id > ? AND estado IN ('pendiente','sin_sede')", [$antes])->getResultArray(), 'id');
            if ($ids) self::enviar($db, 1, 4, array_map('intval', $ids));
        } catch (\Throwable $e) {
            log_message('error', 'GSS tiempo real: ' . $e->getMessage());
        }
    }

    public static function enviar($db, int $maxLotes = 20, int $timeout = 10, ?array $soloIds = null): array
    {
        $c = self::cfg();
        $mx = new \DateTimeZone(self::TZ);
        $lim45 = (new \DateTime('now', $mx))->modify('-44 days')->format('Y-m-d');

        // Lo que ya no se puede mandar (más de 45 días)
        $db->query("UPDATE checadas_gss_cola SET estado='vencida', ultimo_error='Más de 45 días' WHERE estado IN ('pendiente','reintento','sin_sede') AND fecha < ?", [$lim45]);

        $enviadas = $rechazadas = $sinSede = 0; $error = null; $lotes = 0;
        while ($lotes < $maxLotes) {
            $rows = $db->query("
                SELECT q.*, e.curp, CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS nombre_completo,
                       s.servicio, s.gss_site_id, s.gss_point_id, s.latitud AS s_lat, s.longitud AS s_lng
                FROM checadas_gss_cola q
                LEFT JOIN empleados e ON e.id = q.id_empleado
                LEFT JOIN servicios s ON s.id = q.id_ubicacion
                WHERE q.estado IN ('pendiente','reintento','sin_sede')
                  AND (q.proximo_intento IS NULL OR q.proximo_intento <= NOW())
                  AND CONCAT(q.fecha, ' ', q.hora) <= ?
                  " . ($soloIds !== null ? 'AND q.id IN (' . implode(',', array_map('intval', $soloIds ?: [0])) . ')' : '') . "
                ORDER BY q.fecha, q.hora, q.id LIMIT 500", [(new \DateTime('now', $mx))->modify('+2 minutes')->format('Y-m-d H:i:s')])->getResultArray();
            if (!$rows) break;

            $lote = []; $items = [];
            foreach ($rows as $r) {
                $lat = is_numeric($r['latitud']) ? (float)$r['latitud'] : (is_numeric($r['s_lat']) ? (float)$r['s_lat'] : null);
                $lng = is_numeric($r['longitud']) ? (float)$r['longitud'] : (is_numeric($r['s_lng']) ? (float)$r['s_lng'] : null);
                // CURP y nombre son obligatorios para Grupo SS: sin ellos no se manda (se rechazaría sin remedio)
                if (strlen(trim((string)$r['curp'])) !== 18 || trim((string)$r['nombre_completo']) === '') {
                    $db->query("UPDATE checadas_gss_cola SET estado='rechazada', ultimo_error='Empleado sin CURP válida o sin nombre' WHERE id = ?", [$r['id']]);
                    $rechazadas++; continue;
                }
                if (empty($r['gss_site_id'])) {
                    // sin sede: se deja 'sin_sede' y se vuelve a intentar en 30 min (cuando ya la mapeen)
                    $db->query("UPDATE checadas_gss_cola SET estado='sin_sede', proximo_intento = DATE_ADD(NOW(), INTERVAL 30 MINUTE),
                                ultimo_error = ? WHERE id = ?", ['El servicio ' . ($r['servicio'] ?? '(sin servicio)') . ' no tiene gss_site_id', $r['id']]);
                    $sinSede++; continue;
                }
                if ($lat === null || $lng === null) {
                    $db->query("UPDATE checadas_gss_cola SET estado='rechazada', ultimo_error='Sin ubicación' WHERE id = ?", [$r['id']]);
                    $rechazadas++; continue;
                }
                $it = [
                    'id' => str_pad((string)$r['id_empleado'], 6, '0', STR_PAD_LEFT),
                    'curp' => strtoupper((string)$r['curp']),
                    'employeeName' => trim((string)$r['nombre_completo']),
                    'date' => $r['fecha'], 'time' => substr($r['hora'], 0, 8), 'timeZone' => self::TZ,
                    'type' => $r['tipo'],
                    'siteId' => $r['gss_site_id'],
                    'siteName' => (string)$r['servicio'],
                    'approximateLocation' => ['latitude' => round($lat, 6), 'longitude' => round($lng, 6)],
                ];
                if (!empty($r['gss_point_id'])) $it['pointId'] = $r['gss_point_id'];
                if ($r['tipo'] === 'ENTRADA') $it['lateMinutes'] = max(0, (int)$r['late_min']);
                $lote[] = $it; $items[] = $r;
            }
            if (!$lote) continue;   // todo el bloque quedó sin sede/ubicación (ya salió de la cola de este ciclo): siguiente bloque

            [$code, $body, $retryAfter] = self::post($c['url'] . '/api/external/v1/webhooks/check-ins', $c['key'], ['checkIns' => $lote], $timeout);
            $lotes++;
            $ids = array_column($items, 'id');

            if ($code === 200 && is_array($body) && ($body['success'] ?? false)) {
                $rej = [];
                foreach (($body['data']['rejected'] ?? []) as $x) $rej[(int)($x['index'] ?? -1)] = (string)($x['errorCode'] ?? 'REJECTED');
                foreach ($items as $i => $r) {
                    if (isset($rej[$i])) {
                        $db->query("UPDATE checadas_gss_cola SET estado='rechazada', ultimo_error=?, intentos=intentos+1 WHERE id=?", [$rej[$i], $r['id']]);
                        $rechazadas++;
                    } else {
                        $db->query("UPDATE checadas_gss_cola SET estado='enviada', enviada_at=NOW(), ultimo_error=NULL, intentos=intentos+1 WHERE id=?", [$r['id']]);
                        $enviadas++;
                    }
                }
                continue;
            }

            if (in_array($code, [429, 503, 500, 502, 504, 0], true)) {
                foreach ($items as $r) {
                    $min = $retryAfter !== null ? max(1, (int)ceil($retryAfter / 60)) : [1, 5, 15, 60][min((int)$r['intentos'], 3)];
                    $db->query("UPDATE checadas_gss_cola SET estado='reintento', intentos=intentos+1,
                                proximo_intento = DATE_ADD(NOW(), INTERVAL ? MINUTE), ultimo_error=? WHERE id=?",
                               [$min, 'HTTP ' . $code, $r['id']]);
                }
                $error = "HTTP {$code}: se reintenta más tarde";
                break;
            }

            // 400 / 401 / 403 / 413 ...: no se arregla reintentando igual
            $error = "HTTP {$code} " . ($body['errorCode'] ?? '') . ' ' . ($body['message'] ?? '');
            log_message('error', 'GSS checadas: ' . $error);
            break;
        }

        return [
            'ok' => $error === null, 'enviadas' => $enviadas, 'rechazadas' => $rechazadas,
            'sin_sede' => $sinSede, 'lotes' => $lotes, 'error' => $error,
            'pendientes' => (int)($db->query("SELECT COUNT(*) c FROM checadas_gss_cola WHERE estado IN ('pendiente','reintento','sin_sede')")->getRow()->c ?? 0),
        ];
    }

    /** @return array{0:int,1:?array,2:?int} [http, json, retry-after segundos] */
    private static function post(string $url, string $key, array $payload, int $timeout = 10): array
    {
        $ra = null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Api-Key: ' . $key],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$ra) {
                if (stripos($h, 'retry-after:') === 0) $ra = (int)trim(substr($h, 12));
                return strlen($h);
            },
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = is_string($resp) ? json_decode($resp, true) : null;
        return [$code, is_array($j) ? $j : null, $ra];
    }

    /* ───────────────────────── Sedes ───────────────────────── */

    /**
     * Busca en la API de Grupo SS (GET /sites?q=) cada servicio sin gss_site_id y, si el nombre coincide exacto,
     * guarda el id de la sede y el del punto más cercano a las coordenadas del servicio.
     * @return array{revisados:int,mapeados:int,sin_coincidencia:string[],ambiguos:string[],error:?string}
     */
    public static function mapearSedes(bool $simular = true, int $limite = 100): array
    {
        $c = self::cfg();
        $db = \Config\Database::connect();
        $out = ['revisados' => 0, 'mapeados' => 0, 'sin_coincidencia' => [], 'ambiguos' => [], 'descartados_por_distancia' => [], 'sin_verificar' => [], 'error' => null, 'detalle' => []];
        if ($c['url'] === '' || $c['key_coord'] === '') { $out['error'] = 'Falta GSS_API_URL o GSS_COORDENADAS_KEY'; return $out; }

        $servs = $db->query("SELECT id, servicio, latitud, longitud FROM servicios
                             WHERE estatus = 1 AND (gss_site_id IS NULL OR gss_site_id = '') AND CHAR_LENGTH(servicio) >= 3
                             ORDER BY (id IN (SELECT DISTINCT id_ubicacion FROM checadas_gss_cola WHERE estado = 'sin_sede' AND id_ubicacion IS NOT NULL)) DESC, id
                             LIMIT " . max(1, min(250, $limite)))->getResultArray();
        @set_time_limit(120);
        foreach ($servs as $s) {
            $out['revisados']++;
            $ch = curl_init($c['url'] . '/api/external/v1/sites?limit=20&q=' . rawurlencode($s['servicio']));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => ['X-Api-Key: ' . $c['key_coord']]]);
            $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            if ($code !== 200) { $out['error'] = "HTTP {$code} al buscar sedes"; break; }
            $j = json_decode((string)$resp, true);
            $sitios = array_values(array_filter($j['data'] ?? [], fn($x) => mb_strtolower(trim($x['name'] ?? '')) === mb_strtolower(trim($s['servicio']))));
            if (count($sitios) === 0) { $out['sin_coincidencia'][] = $s['id'] . ' ' . $s['servicio']; usleep(220000); continue; }
            if (count($sitios) > 1)  { $out['ambiguos'][] = $s['id'] . ' ' . $s['servicio']; usleep(220000); continue; }

            // Mismo nombre no basta (hay sedes de otros clientes con el mismo nombre): el punto más cercano debe
            // estar a ≤ 500 m de las coordenadas del servicio. Sin coordenadas de alguno de los dos lados no se puede verificar.
            $site = $sitios[0]; $pid = null; $best = null;
            if (is_numeric($s['latitud']) && is_numeric($s['longitud'])) {
                foreach (($site['coordinates'] ?? []) as $p) {
                    $km = self::km((float)$s['latitud'], (float)$s['longitud'], (float)$p['latitude'], (float)$p['longitude']);
                    if ($best === null || $km < $best) { $best = $km; $pid = $p['id']; }
                }
            }
            if ($best === null) { $out['sin_verificar'][] = "{$s['id']} {$s['servicio']} → {$site['code']} (sin coordenadas para comparar)"; usleep(220000); continue; }
            if ($best > 0.5)    { $out['descartados_por_distancia'][] = "{$s['id']} {$s['servicio']} → {$site['code']} (a " . round($best, 1) . ' km)'; usleep(220000); continue; }
            $out['detalle'][] = "{$s['id']} {$s['servicio']} → {$site['code']} (a " . round($best * 1000) . ' m)';
            if (!$simular) {
                $db->query('UPDATE servicios SET gss_site_id = ?, gss_point_id = ? WHERE id = ?', [$site['id'], $pid, $s['id']]);
            }
            $out['mapeados']++;
            usleep(220000);   // ≤ 300 por minuto
        }
        return $out;
    }

    /**
     * Manda a Grupo SS las coordenadas de cada servicio YA cruzado (con gss_site_id) que aún no tiene gss_point_id:
     * PUT /sites/{siteId}/coordinates con un punto {name: servicio, latitude, longitude}. Con la respuesta guarda el
     * id del punto en servicios.gss_point_id (lo necesita el webhook de checadas). Con $simular no manda ni guarda.
     * @return array
     */
    public static function enviarCoordenadas(bool $simular = true, int $limite = 50): array
    {
        $c = self::cfg();
        $db = \Config\Database::connect();
        $out = ['revisados' => 0, 'enviados' => 0, 'sin_coordenadas' => [], 'errores' => [], 'detalle' => []];
        if ($c['url'] === '' || $c['key_coord'] === '') { $out['errores'][] = 'Falta GSS_API_URL o GSS_COORDENADAS_KEY'; return $out; }
        @set_time_limit(120);

        $rows = $db->query("SELECT id, servicio, latitud, longitud, gss_site_id FROM servicios
                            WHERE estatus = 1 AND gss_site_id IS NOT NULL AND gss_site_id <> '' AND (gss_point_id IS NULL OR gss_point_id = '')
                            ORDER BY id LIMIT " . max(1, min(200, $limite)))->getResultArray();
        foreach ($rows as $s) {
            $out['revisados']++;
            if (!is_numeric($s['latitud']) || !is_numeric($s['longitud']) || abs((float)$s['latitud']) > 90 || abs((float)$s['longitud']) > 180) {
                $out['sin_coordenadas'][] = $s['id'] . ' ' . $s['servicio']; continue;
            }
            $lat = round((float)$s['latitud'], 6); $lng = round((float)$s['longitud'], 6);
            if ($simular) { $out['detalle'][] = "{$s['id']} {$s['servicio']} → sede {$s['gss_site_id']} ({$lat}, {$lng})"; $out['enviados']++; continue; }

            $ch = curl_init($c['url'] . '/api/external/v1/sites/' . rawurlencode($s['gss_site_id']) . '/coordinates');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Api-Key: ' . $c['key_coord']],
                CURLOPT_POSTFIELDS => json_encode(['points' => [['name' => mb_substr((string)$s['servicio'], 0, 255), 'latitude' => $lat, 'longitude' => $lng]]], JSON_UNESCAPED_UNICODE),
            ]);
            $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            $j = json_decode((string)$resp, true);
            if ($code === 429) { $out['errores'][] = 'HTTP 429: se pasó el límite, vuelve a correrlo en 1 minuto'; break; }
            if ($code !== 200 || !is_array($j)) {
                $out['errores'][] = "{$s['id']} {$s['servicio']}: HTTP {$code} " . ($j['errorCode'] ?? '') . ' ' . ($j['message'] ?? ''); usleep(220000); continue;
            }
            // El punto recién guardado es el que trae las mismas coordenadas (6 decimales)
            $pid = null;
            foreach (($j['data']['coordinates'] ?? []) as $p) {
                if (abs($p['latitude'] - $lat) < 0.0000011 && abs($p['longitude'] - $lng) < 0.0000011) { $pid = $p['id']; break; }
            }
            if ($pid) { $db->query('UPDATE servicios SET gss_point_id = ? WHERE id = ?', [$pid, $s['id']]); $out['enviados']++; $out['detalle'][] = "{$s['id']} {$s['servicio']} → punto {$pid}"; }
            else { $out['errores'][] = "{$s['id']} {$s['servicio']}: se envió pero no se encontró el punto en la respuesta"; }
            usleep(220000);   // ≤ 300 por minuto
        }
        return $out;
    }

    /** Distancia en km entre dos coordenadas (haversine). */
    private static function km(float $la1, float $lo1, float $la2, float $lo2): float
    {
        $r = 6371.0; $dLa = deg2rad($la2 - $la1); $dLo = deg2rad($lo2 - $lo1);
        $a = sin($dLa / 2) ** 2 + cos(deg2rad($la1)) * cos(deg2rad($la2)) * sin($dLo / 2) ** 2;
        return 2 * $r * asin(min(1, sqrt($a)));
    }

    public static function resumen(): array
    {
        $db = \Config\Database::connect();
        $e = $db->query("SELECT estado, COUNT(*) c FROM checadas_gss_cola GROUP BY estado")->getResultArray();
        $err = $db->query("SELECT ultimo_error, COUNT(*) c FROM checadas_gss_cola WHERE estado IN ('rechazada','sin_sede','reintento') AND ultimo_error IS NOT NULL
                           GROUP BY ultimo_error ORDER BY c DESC LIMIT 15")->getResultArray();
        return ['por_estado' => array_column($e, 'c', 'estado'), 'motivos' => $err, 'configurado' => self::configurado()];
    }
}
