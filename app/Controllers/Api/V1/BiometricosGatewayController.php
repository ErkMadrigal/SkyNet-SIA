<?php

namespace App\Controllers\Api\V1;

use App\Libraries\HikGatewayLibrary as GW;
use CodeIgniter\RESTful\ResourceController;

/**
 * Ver equipos y personas en los biométricos (vía gateway ISUP) y pasar personas entre equipos.
 * Solo administradores (jwt:admin).
 *
 *   GET  biometricos/gw/equipos                 equipos del gateway con estado en línea
 *   GET  biometricos/gw/personas?device=001     personas registradas en ese equipo (+ empleado SIAG ligado)
 *   POST biometricos/gw/pasar                   { origen, empleados:[no], destinos:[device] }
 */
class BiometricosGatewayController extends ResourceController
{
    protected $format = 'json';

    private function admin(): bool
    {
        $u = $this->request->jwtUser ?? null;
        return $u && (int)($u->nivel ?? 99) <= 2;
    }

    private function err(string $m, int $c = 400)
    {
        return $this->respond(['status' => 'error', 'message' => $m], $c);
    }

    private function validoDevice(string $d): bool
    {
        foreach (GW::equipos() as $e) if ($e['id'] === $d) return true;
        return false;
    }

    public function equipos()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        if (!GW::configurado()) return $this->err('Falta configurar HIKGW_URL en el .env', 503);
        $out = [];
        foreach (GW::equipos() as $e) $out[] = $e + GW::estado($e['id']);
        return $this->respond(['status' => 'ok', 'data' => $out]);
    }

    public function personas()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $d = (string)$this->request->getGet('device');
        if (!$this->validoDevice($d)) return $this->err('Equipo no válido');
        try {
            $lista = GW::personas($d);
        } catch (\Throwable $e) {
            return $this->err($e->getMessage(), 502);
        }
        // Liga con empleados de SIAG por el "ID del lector biométrico" (si existe la tabla/campo)
        $mapa = [];
        try {
            $db = \Config\Database::connect();
            $nos = array_values(array_filter(array_map(fn($p) => (string)($p['employeeNo'] ?? ''), $lista)));
            if ($nos) {
                $rows = $db->table('empleados')->select('id, id_biometrico')->whereIn('id_biometrico', $nos)->get()->getResultArray();
                foreach ($rows as $r) $mapa[(string)$r['id_biometrico']] = (int)$r['id'];
            }
        } catch (\Throwable $e) { /* el ligue es opcional */ }
        $data = array_map(fn($p) => [
            'employeeNo' => (string)($p['employeeNo'] ?? ''),
            'name'       => $p['name'] ?? '',
            'rostros'    => (int)($p['numOfFace'] ?? 0),
            'id_empleado' => $mapa[(string)($p['employeeNo'] ?? '')] ?? null,
        ], $lista);
        return $this->respond(['status' => 'ok', 'data' => $data]);
    }

    public function pasar()
    {
        if (!$this->admin()) return $this->err('Sin permiso', 403);
        $b = $this->request->getJSON(true) ?: [];
        $origen = (string)($b['origen'] ?? '');
        $emps = array_values(array_filter(array_map('strval', (array)($b['empleados'] ?? []))));
        $dest = array_values(array_filter(array_map('strval', (array)($b['destinos'] ?? [])), fn($x) => $x !== $origen));
        if (!$this->validoDevice($origen) || !$emps || !$dest) return $this->err('Datos incompletos');
        foreach ($dest as $x) if (!$this->validoDevice($x)) return $this->err('Destino no válido');
        if (count($emps) > 100) return $this->err('Máximo 100 personas por envío');
        @set_time_limit(300);

        $res = [];
        foreach ($emps as $no) {
            try {
                $u = GW::persona($origen, $no);
                if (!$u) { $res[] = ['no' => $no, 'error' => 'no existe en el equipo origen']; continue; }
                $foto = GW::rostro($origen, $no);
                foreach ($dest as $d) {
                    try { $res[] = ['no' => $no, 'nombre' => $u['name'] ?? '', 'destino' => $d, 'resultado' => GW::subir($d, $u, $foto)]; }
                    catch (\Throwable $e) { $res[] = ['no' => $no, 'nombre' => $u['name'] ?? '', 'destino' => $d, 'error' => $e->getMessage()]; }
                }
            } catch (\Throwable $e) { $res[] = ['no' => $no, 'error' => $e->getMessage()]; }
        }
        try {
            $u = $this->request->jwtUser;
            \App\Libraries\AuditLibrary::log((int)($u->id ?? 0), 'biometricos_pasar', 'biometricos', $origen,
                'Pasó ' . count($emps) . ' persona(s) de ' . $origen . ' a ' . implode(',', $dest));
        } catch (\Throwable $e) {}
        return $this->respond(['status' => 'ok', 'data' => $res]);
    }
}
