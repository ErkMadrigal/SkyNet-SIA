<?php

namespace App\Controllers\Api\V1;

use CodeIgniter\RESTful\ResourceController;

/**
 * Consulta de empleados (solo lectura). Sin login: requiere el header X-API-KEY con la key propia CONSULTA_API_KEY (.env).
 *
 *   GET empleados/consulta?q=...                 un solo cuadro: coincide con RFC, CURP o NSS
 *   GET empleados/consulta?rfc=&curp=&nss=       una, dos o las tres (todas las enviadas deben coincidir)
 *   GET empleados/consulta?numero=000178         por número de empleado
 *
 * Cada empleado trae también su turno: "turno" (texto del catálogo), "id_turno" y "horario"
 *   {entrada:"07:00", salida:"19:00", duracion_horas:12, cruza_dia:false}. entrada/salida van null si el turno no
 *   tiene hora fija conocida (ej. "12 X 12" sin ventana); duracion_horas sí viene.
 * Opcionales: limit (1-100, default 50), bajas=1 (incluye dados de baja).
 * Exacta si el dato viene completo, por prefijo (mín. 4 caracteres) si es parcial.
 */
class EmpleadosConsultaController extends ResourceController
{
    protected $format = 'json';

    /** Key propia de esta consulta (.env: CONSULTA_API_KEY) y, opcional, lista de IPs (CONSULTA_IPS=1.2.3.4,5.6.7.8). */
    private function autorizado(): bool
    {
        $key = (string)env('CONSULTA_API_KEY', '');
        $rec = $this->request->getHeaderLine('X-API-KEY') ?: (string)($this->request->getGet('api_key') ?? '');
        if ($key === '' || $rec === '' || !hash_equals($key, $rec)) return false;
        $ips = array_filter(array_map('trim', explode(',', (string)env('CONSULTA_IPS', ''))));
        return !$ips || in_array($this->request->getIPAddress(), $ips, true);
    }

    public function consultar()
    {
        if (!$this->autorizado()) {
            return $this->respond(['status' => 'error', 'message' => 'API Key inválida o no proporcionada'], 401);
        }
        $g = fn($k) => trim((string)($this->request->getGet($k) ?? ''));
        $filtros = array_filter(['rfc' => $g('rfc'), 'curp' => $g('curp'), 'nss' => $g('nss')], fn($v) => $v !== '');
        if ($g('numero') !== '') return $this->buscar('id', $g('numero'));
        if ($filtros) return $this->buscar('combinado', '', $filtros);   // una, dos o las tres (todas deben coincidir)
        return $this->buscar('todos', $g('q'));                          // un solo cuadro: coincide con RFC, CURP o NSS
    }

    /** Condición indexable para un campo: exacta si viene completo, por prefijo si no. */
    private function cond(string $c, string $v, array &$par): ?string
    {
        $v = strtoupper(preg_replace('/\s+/', '', urldecode($v)));
        $v = $c === 'nss' ? preg_replace('/\D/', '', $v) : preg_replace('/[^A-Z0-9Ñ&]/u', '', $v);
        if (strlen($v) < 4) return null;
        $len = ['rfc' => 12, 'curp' => 18, 'nss' => 11][$c];
        if (strlen($v) >= $len) { $par[] = $v; return "e.{$c} = ?"; }
        $par[] = $v . '%'; return "e.{$c} LIKE ?";
    }

    private function buscar(string $campo, string $valor, array $filtros = [])
    {
        $limit = max(1, min(100, (int)($this->request->getGet('limit') ?? 50)));
        $bajas = $this->request->getGet('bajas') === '1';
        $where = []; $par = [];
        $minimo = ['status' => 'error', 'message' => 'Escribe al menos 4 caracteres'];

        if ($campo === 'id') {
            $n = (int)ltrim(preg_replace('/\D/', '', $valor), '0');
            if ($n <= 0) return $this->respond(['status' => 'error', 'message' => 'Número de empleado inválido'], 422);
            $where[] = 'e.id = ?'; $par[] = $n;
        } elseif ($campo === 'todos') {
            $cs = [];
            $soloDigitos = ctype_digit(preg_replace('/\s+/', '', $valor));
            foreach (['rfc', 'curp', 'nss'] as $c) {
                if ($c === 'nss' && !$soloDigitos) continue;
                $p2 = [];
                $x = $this->cond($c, $valor, $p2);
                if ($x !== null) { $cs[] = $x; $par[] = $p2[0]; }
            }
            if (!$cs) return $this->respond($minimo, 422);
            $where[] = '(' . implode(' OR ', $cs) . ')';
        } elseif ($campo === 'combinado') {
            foreach ($filtros as $c => $v) {
                $x = $this->cond($c, $v, $par);
                if ($x === null) return $this->respond($minimo, 422);
                $where[] = $x;
            }
        } else {
            $x = $this->cond($campo, $valor, $par);
            if ($x === null) return $this->respond($minimo, 422);
            $where[] = $x;
        }
        if (!$bajas) $where[] = 'e.is_deleted = 0';

        $sql = "SELECT e.id, CONCAT_WS(' ', e.nombre, e.paterno, e.materno) AS nombreCompleto,
                       e.curp, e.rfc, e.nss, e.fotos, e.rostro_enrolado, e.alergias,
                       ms.valor AS tipoSangre, e.nombreEmergencia, e.telefonoEmergencia, mp.valor AS parentesco,
                       e.id_turno, mt.valor AS turno
                FROM empleados e
                LEFT JOIN multicatalogo ms ON ms.id = e.tipoSangre
                LEFT JOIN multicatalogo mp ON mp.id = e.parentesco
                LEFT JOIN multicatalogo mt ON mt.id = e.id_turno
                WHERE " . implode(' AND ', $where) . "
                ORDER BY e.id LIMIT {$limit}";

        try {
            $rows = \Config\Database::connect()->query($sql, $par)->getResultArray();
        } catch (\Throwable $e) {
            log_message('error', 'Consulta empleados: ' . $e->getMessage());
            return $this->respond(['status' => 'error', 'message' => 'No se pudo consultar'], 500);
        }

        $base = rtrim((string)env('FOTOS_URL', base_url('fotos/')), '/') . '/';
        $data = array_map(fn($r) => [
            'numero_empleado'    => str_pad((string)$r['id'], 6, '0', STR_PAD_LEFT),
            'id'                 => (int)$r['id'],
            'nombreCompleto'     => $r['nombreCompleto'],
            'curp'               => $r['curp'],
            'rfc'                => $r['rfc'],
            'nss'                => $r['nss'],
            // fotos guarda la URL completa; si trae solo el nombre del archivo se le antepone la base
            'foto'               => $r['fotos'] ? (preg_match('#^https?://#i', (string)$r['fotos']) ? $r['fotos'] : $base . ltrim((string)$r['fotos'], '/')) : null,
            'turno'              => $r['turno'],
            'id_turno'           => $r['id_turno'] !== null ? (int)$r['id_turno'] : null,
            'horario'            => \App\Libraries\TurnosLibrary::horario((int)($r['id_turno'] ?? 0), (string)($r['turno'] ?? '')),
            'rostro_enrolado'    => (int)$r['rostro_enrolado'] === 1,
            'alergias'           => $r['alergias'],
            'tipoSangre'         => $r['tipoSangre'],
            'nombreEmergencia'   => $r['nombreEmergencia'],
            'telefonoEmergencia' => $r['telefonoEmergencia'],
            'parentesco'         => $r['parentesco'],
        ], $rows);

        return $this->respond(['status' => 'ok', 'campo' => $campo, 'total' => count($data), 'data' => $data]);
    }
}
