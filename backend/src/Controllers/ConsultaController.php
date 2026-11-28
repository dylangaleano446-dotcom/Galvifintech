<?php
declare(strict_types=1);

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Atencion al cliente (UC10 y UC11).
 * El cliente envia consultas y ve sus respuestas; el personal de GalviFintech
 * las atiende desde su panel. Las rutas de /admin pasan por SoloStaffMiddleware.
 */
final class ConsultaController extends BaseController
{
    private const MOTIVOS    = ['pago', 'acceso', 'error', 'otra'];
    private const ESTADOS    = ['abierta', 'en_curso', 'resuelta'];
    private const MAX_TEXTO  = 1000;

    /** POST /api/consultas  (UC10: el cliente envia una consulta) */
    public function crear(Request $req, Response $res): Response
    {
        if ($req->getAttribute('rol') === 'staff') {
            return $this->error($res, 'El personal de GalviFintech atiende las consultas desde el panel de administracion', 403);
        }

        $d       = $this->body($req);
        $motivo  = (string) ($d['motivo'] ?? '');
        $mensaje = trim((string) ($d['mensaje'] ?? ''));

        $errores = [];
        if (!in_array($motivo, self::MOTIVOS, true)) {
            $errores['motivo'] = 'Debe ser pago, acceso, error u otra.';
        }
        if ($mensaje === '') {
            $errores['mensaje'] = 'El mensaje es obligatorio.';
        } elseif (mb_strlen($mensaje) > self::MAX_TEXTO) {
            $errores['mensaje'] = 'Maximo ' . self::MAX_TEXTO . ' caracteres.';
        }
        if ($errores !== []) {
            return $this->error($res, 'Datos invalidos', 422, $errores);
        }

        $ins = $this->db->prepare(
            'INSERT INTO consultas (usuario_id, motivo, mensaje) VALUES (:u, :motivo, :mensaje)'
        );
        $ins->execute(['u' => $this->usuarioId($req), 'motivo' => $motivo, 'mensaje' => $mensaje]);

        return $this->json($res, [
            'id'      => (int) $this->db->lastInsertId(),
            'estado'  => 'abierta',
            'mensaje' => 'Consulta enviada. Te vamos a responder en horario de atencion.',
        ], 201);
    }

    /** GET /api/consultas  (el cliente ve solo sus consultas y las respuestas) */
    public function listarPropias(Request $req, Response $res): Response
    {
        $stmt = $this->db->prepare(
            'SELECT id, motivo, mensaje, estado, respuesta, creado_en, actualizado_en
               FROM consultas
              WHERE usuario_id = :u
              ORDER BY creado_en DESC, id DESC
              LIMIT 50'
        );
        $stmt->execute(['u' => $this->usuarioId($req)]);

        $filas = array_map(static function (array $c): array {
            $c['id'] = (int) $c['id'];
            return $c;
        }, $stmt->fetchAll());

        return $this->json($res, ['consultas' => $filas]);
    }

    /** GET /api/admin/consultas?estado=abierta  (UC11: bandeja del personal) */
    public function adminListar(Request $req, Response $res): Response
    {
        $estado = (string) ($req->getQueryParams()['estado'] ?? '');

        $sql = 'SELECT c.id, c.motivo, c.mensaje, c.estado, c.respuesta, c.creado_en, c.actualizado_en,
                       u.empresa, u.nombre, u.email
                  FROM consultas c
                  JOIN usuarios u ON u.id = c.usuario_id';
        $params = [];
        if ($estado !== '') {
            if (!in_array($estado, self::ESTADOS, true)) {
                return $this->error($res, 'Datos invalidos', 422, ['estado' => 'Debe ser abierta, en_curso o resuelta.']);
            }
            $sql .= ' WHERE c.estado = :estado';
            $params['estado'] = $estado;
        }
        // Primero las abiertas, despues las que estan en curso y al final las resueltas
        $sql .= " ORDER BY FIELD(c.estado, 'abierta', 'en_curso', 'resuelta'), c.creado_en DESC LIMIT 200";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $consultas = array_map(static function (array $c): array {
            $c['id'] = (int) $c['id'];
            return $c;
        }, $stmt->fetchAll());

        $resumen = ['abierta' => 0, 'en_curso' => 0, 'resuelta' => 0];
        foreach ($this->db->query('SELECT estado, COUNT(*) AS total FROM consultas GROUP BY estado')->fetchAll() as $f) {
            $resumen[$f['estado']] = (int) $f['total'];
        }

        return $this->json($res, ['resumen' => $resumen, 'consultas' => $consultas]);
    }

    /** PUT /api/admin/consultas/{id}  (UC11: el personal responde y cambia el estado) */
    public function adminResponder(Request $req, Response $res, array $args): Response
    {
        $id = (int) $args['id'];

        $buscar = $this->db->prepare('SELECT id, respuesta FROM consultas WHERE id = :id');
        $buscar->execute(['id' => $id]);
        $actual = $buscar->fetch();
        if (!$actual) {
            return $this->error($res, 'Consulta no encontrada', 404);
        }

        $d         = $this->body($req);
        $estado    = (string) ($d['estado'] ?? '');
        $respuesta = trim((string) ($d['respuesta'] ?? ''));
        $previa    = trim((string) ($actual['respuesta'] ?? ''));

        $errores = [];
        if (!in_array($estado, self::ESTADOS, true)) {
            $errores['estado'] = 'Debe ser abierta, en_curso o resuelta.';
        }
        if (mb_strlen($respuesta) > self::MAX_TEXTO) {
            $errores['respuesta'] = 'Maximo ' . self::MAX_TEXTO . ' caracteres.';
        }
        if ($estado === 'resuelta' && $respuesta === '' && $previa === '') {
            $errores['respuesta'] = 'Escriba la respuesta antes de marcar la consulta como resuelta.';
        }
        if ($errores !== []) {
            return $this->error($res, 'Datos invalidos', 422, $errores);
        }

        // Si no se escribe una respuesta nueva, se conserva la anterior
        $final = $respuesta !== '' ? $respuesta : ($previa !== '' ? $previa : null);

        $upd = $this->db->prepare(
            'UPDATE consultas SET estado = :estado, respuesta = :respuesta, atendido_por = :staff WHERE id = :id'
        );
        $upd->execute([
            'estado'    => $estado,
            'respuesta' => $final,
            'staff'     => $this->usuarioId($req),
            'id'        => $id,
        ]);

        return $this->json($res, ['id' => $id, 'estado' => $estado, 'mensaje' => 'Consulta actualizada.']);
    }
}
