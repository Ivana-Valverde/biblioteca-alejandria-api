<?php
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}

require_once __DIR__ . "/../conexion.php";
if (file_exists(__DIR__ . "/../auth_firebase.php")) {
    require_once __DIR__ . "/../auth_firebase.php";
}

function responderJson(int $statusCode, bool $ok, $data = null, ?string $mensaje = null, ?string $error = null): void {
    http_response_code($statusCode);
    echo json_encode([
        "ok" => $ok,
        "data" => $data,
        "mensaje" => $mensaje,
        "error" => $error
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function obtenerJsonBody(): array {
    $raw = file_get_contents("php://input");
    if (!$raw) {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

// Si tu auth_firebase.php expone una función de validación, descomenta y adapta aquí:
// if (function_exists("verificarTokenFirebase")) {
//     verificarTokenFirebase();
// }

if (!isset($pdo) || !($pdo instanceof PDO)) {
    responderJson(500, false, null, null, "Conexión PDO no disponible en conexion.php");
}

$method = $_SERVER["REQUEST_METHOD"];

try {
    switch ($method) {
        case "GET": {
            $uidLector = isset($_GET["uid_lector"]) ? trim((string)$_GET["uid_lector"]) : "";

            $sql = "SELECT
                        r.id_reserva,
                        r.uid_lector,
                        r.nombre_lector,
                        r.id_libro,
                        l.titulo AS titulo_libro,
                        r.fecha_reserva,
                        r.estado_reserva
                    FROM reservas r
                    LEFT JOIN libros l ON r.id_libro = l.id_libro";

            $params = [];
            if ($uidLector !== "") {
                $sql .= " WHERE r.uid_lector = :uid_lector";
                $params[":uid_lector"] = $uidLector;
            }
            $sql .= " ORDER BY r.id_reserva DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($filas as &$fila) {
                $fila["id_reserva"] = (int)$fila["id_reserva"];
                $fila["id_libro"] = (int)$fila["id_libro"];
            }

            responderJson(200, true, $filas, "Reservas obtenidas correctamente", null);
        }

        case "POST": {
            $body = obtenerJsonBody();
            $uidLector = trim((string)($body["uid_lector"] ?? ""));
            $nombreLector = trim((string)($body["nombre_lector"] ?? ""));
            $idLibro = isset($body["id_libro"]) ? (int)$body["id_libro"] : 0;

            if ($uidLector === "" || $nombreLector === "" || $idLibro <= 0) {
                responderJson(400, false, null, null, "Faltan datos obligatorios: uid_lector, nombre_lector o id_libro");
            }

            $checkLibro = $pdo->prepare("SELECT id_libro FROM libros WHERE id_libro = :id_libro LIMIT 1");
            $checkLibro->execute([":id_libro" => $idLibro]);
            if (!$checkLibro->fetch()) {
                responderJson(404, false, null, null, "El libro indicado no existe");
            }

            $stmt = $pdo->prepare(
                "INSERT INTO reservas (uid_lector, nombre_lector, id_libro, estado_reserva)
                 VALUES (:uid_lector, :nombre_lector, :id_libro, 'PENDIENTE')"
            );
            $stmt->execute([
                ":uid_lector" => $uidLector,
                ":nombre_lector" => $nombreLector,
                ":id_libro" => $idLibro
            ]);

            $nuevoId = (int)$pdo->lastInsertId();
            responderJson(201, true, ["id_reserva" => $nuevoId], "Reserva registrada correctamente", null);
        }

        case "PUT": {
            $body = obtenerJsonBody();
            $idReserva = isset($body["id_reserva"]) ? (int)$body["id_reserva"] : 0;
            $estadoReserva = strtoupper(trim((string)($body["estado_reserva"] ?? "")));

            $estadosPermitidos = ["PENDIENTE", "ATENDIDA", "CANCELADA"];
            if ($idReserva <= 0 || !in_array($estadoReserva, $estadosPermitidos, true)) {
                responderJson(400, false, null, null, "Datos inválidos para actualizar reserva (id_reserva o estado_reserva)");
            }

            $stmt = $pdo->prepare(
                "UPDATE reservas
                 SET estado_reserva = :estado_reserva
                 WHERE id_reserva = :id_reserva"
            );
            $stmt->execute([
                ":estado_reserva" => $estadoReserva,
                ":id_reserva" => $idReserva
            ]);

            if ($stmt->rowCount() === 0) {
                $existe = $pdo->prepare("SELECT id_reserva FROM reservas WHERE id_reserva = :id_reserva LIMIT 1");
                $existe->execute([":id_reserva" => $idReserva]);
                if (!$existe->fetch()) {
                    responderJson(404, false, null, null, "La reserva no existe");
                }
            }

            responderJson(200, true, ["id_reserva" => $idReserva, "estado_reserva" => $estadoReserva], "Estado de reserva actualizado", null);
        }

        default:
            responderJson(405, false, null, null, "Método HTTP no permitido");
    }
} catch (Throwable $e) {
    responderJson(500, false, null, null, "Error en servidor: " . $e->getMessage());
}
