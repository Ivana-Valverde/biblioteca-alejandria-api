<?php
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . "/../conexion.php";

$pdo = getPDO();
$method = $_SERVER["REQUEST_METHOD"];

const MAX_RESERVAS_ACTIVAS = 3;

/* =========================================================
 * GET: Listar reservas
 * - Si llega ?uid_lector=..., filtra por ese lector
 * - Si no llega uid_lector, devuelve todas
 * ========================================================= */
if ($method === "GET") {
    $uidLector = trim($_GET["uid_lector"] ?? "");

    $sql = "SELECT
                r.id_reserva,
                r.uid_lector,
                r.nombre_lector,
                r.id_libro,
                l.titulo AS titulo_libro,
                r.fecha_reserva,
                r.estado_reserva
            FROM reservas r
            INNER JOIN libros l ON r.id_libro = l.id_libro";

    if ($uidLector !== "") {
        $sql .= " WHERE r.uid_lector = :uid_lector ORDER BY r.id_reserva DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([":uid_lector" => $uidLector]);
    } else {
        $sql .= " ORDER BY r.id_reserva DESC";
        $stmt = $pdo->query($sql);
    }

    echo json_encode([
        "ok" => true,
        "data" => $stmt->fetchAll()
    ]);
    exit;
}

/* =========================================================
 * POST: Registrar nueva reserva
 * Reglas:
 * 1. Libro existente
 * 2. No tener ya una reserva PENDIENTE del mismo libro
 * 3. Máximo 3 reservas PENDIENTES por lector
 * ========================================================= */
if ($method === "POST") {
    $input = json_decode(file_get_contents("php://input"), true) ?? [];
    $uidLector = trim($input["uid_lector"] ?? "");
    $nombreLector = trim($input["nombre_lector"] ?? "");
    $idLibro = (int)($input["id_libro"] ?? 0);

    if ($uidLector === "" || $nombreLector === "" || $idLibro <= 0) {
        http_response_code(400);
        echo json_encode([
            "ok" => false,
            "error" => "Faltan campos obligatorios: uid_lector, nombre_lector, id_libro"
        ]);
        exit;
    }

    try {
        $stmtLibro = $pdo->prepare(
            "SELECT id_libro, titulo
             FROM libros
             WHERE id_libro = :id_libro"
        );
        $stmtLibro->execute([":id_libro" => $idLibro]);
        $libro = $stmtLibro->fetch();

        if (!$libro) {
            http_response_code(404);
            echo json_encode(["ok" => false, "error" => "El libro no existe"]);
            exit;
        }

        $stmtDup = $pdo->prepare(
            "SELECT COUNT(*) AS total
             FROM reservas
             WHERE uid_lector = :uid_lector
               AND id_libro = :id_libro
               AND estado_reserva = 'PENDIENTE'"
        );
        $stmtDup->execute([
            ":uid_lector" => $uidLector,
            ":id_libro" => $idLibro
        ]);
        if ((int)$stmtDup->fetchColumn() > 0) {
            http_response_code(409);
            echo json_encode([
                "ok" => false,
                "error" => "Ya tienes una reserva pendiente para este libro"
            ]);
            exit;
        }

        $stmtCupo = $pdo->prepare(
            "SELECT COUNT(*) AS pendientes
             FROM reservas
             WHERE uid_lector = :uid_lector
               AND estado_reserva = 'PENDIENTE'"
        );
        $stmtCupo->execute([":uid_lector" => $uidLector]);
        if ((int)$stmtCupo->fetchColumn() >= MAX_RESERVAS_ACTIVAS) {
            http_response_code(409);
            echo json_encode([
                "ok" => false,
                "error" => "Has alcanzado el límite máximo de " . MAX_RESERVAS_ACTIVAS . " reservas pendientes"
            ]);
            exit;
        }

        $stmtInsert = $pdo->prepare(
            "INSERT INTO reservas (
                uid_lector, nombre_lector, id_libro, fecha_reserva, estado_reserva
             ) VALUES (
                :uid_lector, :nombre_lector, :id_libro, NOW(), 'PENDIENTE'
             )"
        );
        $stmtInsert->execute([
            ":uid_lector" => $uidLector,
            ":nombre_lector" => $nombreLector,
            ":id_libro" => $idLibro
        ]);

        $idReserva = (int)$pdo->lastInsertId();

        http_response_code(201);
        echo json_encode([
            "ok" => true,
            "id_reserva" => $idReserva,
            "estado_reserva" => "PENDIENTE",
            "mensaje" => "Reserva registrada correctamente"
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            "ok" => false,
            "error" => "Error al registrar la reserva"
        ]);
    }
    exit;
}

/* =========================================================
 * PUT: Actualizar estado de una reserva
 * Estados válidos: PENDIENTE, ATENDIDA, CANCELADA
 * ========================================================= */
if ($method === "PUT") {
    $input = json_decode(file_get_contents("php://input"), true) ?? [];
    $idReserva = (int)($input["id_reserva"] ?? 0);
    $estadoReserva = strtoupper(trim($input["estado_reserva"] ?? ""));

    $estadosValidos = ["PENDIENTE", "ATENDIDA", "CANCELADA"];

    if ($idReserva <= 0 || !in_array($estadoReserva, $estadosValidos, true)) {
        http_response_code(400);
        echo json_encode([
            "ok" => false,
            "error" => "Datos inválidos: indique id_reserva y estado_reserva (PENDIENTE, ATENDIDA o CANCELADA)"
        ]);
        exit;
    }

    try {
        $stmtBuscar = $pdo->prepare(
            "SELECT id_reserva, estado_reserva
             FROM reservas
             WHERE id_reserva = :id_reserva"
        );
        $stmtBuscar->execute([":id_reserva" => $idReserva]);
        $reserva = $stmtBuscar->fetch();

        if (!$reserva) {
            http_response_code(404);
            echo json_encode(["ok" => false, "error" => "Reserva no encontrada"]);
            exit;
        }

        $stmtUpdate = $pdo->prepare(
            "UPDATE reservas
             SET estado_reserva = :estado_reserva
             WHERE id_reserva = :id_reserva"
        );
        $stmtUpdate->execute([
            ":estado_reserva" => $estadoReserva,
            ":id_reserva" => $idReserva
        ]);

        echo json_encode([
            "ok" => true,
            "id_reserva" => $idReserva,
            "estado_reserva" => $estadoReserva,
            "mensaje" => "Estado de reserva actualizado correctamente"
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            "ok" => false,
            "error" => "Error al actualizar la reserva"
        ]);
    }
    exit;
}

http_response_code(405);
echo json_encode(["ok" => false, "error" => "Método no permitido"]);
