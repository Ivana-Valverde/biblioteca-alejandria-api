<?php
require_once __DIR__ . "/../conexion.php";

$pdo = getPDO();
$method = $_SERVER["REQUEST_METHOD"];

const MAX_PRESTAMOS_ACTIVOS = 3;
const DIAS_PRESTAMO = 7;

function calcularEstadoLibro(int $stock): string {
    return $stock > 0 ? "DISPONIBLE" : "AGOTADO";
}

/* =========================================================
 * GET: Listar préstamos
 * - Si llega ?uid_lector=..., filtra por ese lector
 * - Si llega ?todos=1 o no llega uid_lector, devuelve todos
 * ========================================================= */
if ($method === "GET") {
    $uidLector = trim($_GET["uid_lector"] ?? "");

    $sql = "SELECT
                p.id_prestamo,
                p.uid_lector,
                p.nombre_lector,
                p.id_libro,
                l.titulo,
                a.nombre_autor,
                p.fecha_prestamo,
                p.fecha_limite,
                p.fecha_devolucion,
                p.estado_prestamo,
                CASE
                    WHEN p.estado_prestamo = 'ACTIVO' AND CURDATE() > p.fecha_limite THEN 1
                    ELSE 0
                END AS esta_atrasado
            FROM prestamos p
            INNER JOIN libros l ON p.id_libro = l.id_libro
            INNER JOIN autores a ON l.id_autor = a.id_autor";

    if ($uidLector !== "") {
        $sql .= " WHERE p.uid_lector = :uid_lector ORDER BY p.id_prestamo DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([":uid_lector" => $uidLector]);
    } else {
        $sql .= " ORDER BY p.id_prestamo DESC";
        $stmt = $pdo->query($sql);
    }

    echo json_encode([
        "ok" => true,
        "data" => $stmt->fetchAll()
    ]);
    exit;
}

/* =========================================================
 * POST: Registrar nuevo préstamo
 * Reglas:
 * 1. Stock > 0
 * 2. No tener el mismo libro ACTIVO dos veces
 * 3. Máximo 3 préstamos ACTIVOS por lector
 * 4. fecha_limite = fecha_prestamo + 7 días
 * 5. Transacción: INSERT préstamo + UPDATE stock/estado libro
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
        $pdo->beginTransaction();

        // 1. Bloquear y consultar libro y stock actual
        $stmtLibro = $pdo->prepare(
            "SELECT id_libro, titulo, stock, estado
             FROM libros
             WHERE id_libro = :id_libro
             FOR UPDATE"
        );
        $stmtLibro->execute([":id_libro" => $idLibro]);
        $libro = $stmtLibro->fetch();

        if (!$libro) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(["ok" => false, "error" => "El libro no existe"]);
            exit;
        }

        if ((int)$libro["stock"] <= 0) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(["ok" => false, "error" => "No hay stock disponible para este libro"]);
            exit;
        }

        // 2. Evitar préstamo duplicado ACTIVO del mismo libro por el mismo lector
        $stmtDup = $pdo->prepare(
            "SELECT COUNT(*) AS total
             FROM prestamos
             WHERE uid_lector = :uid_lector
               AND id_libro = :id_libro
               AND estado_prestamo = 'ACTIVO'"
        );
        $stmtDup->execute([
            ":uid_lector" => $uidLector,
            ":id_libro" => $idLibro
        ]);
        if ((int)$stmtDup->fetchColumn() > 0) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                "ok" => false,
                "error" => "Ya tienes un préstamo activo de este libro"
            ]);
            exit;
        }

        // 3. Validar cupo máximo de préstamos ACTIVOS por lector
        $stmtCupo = $pdo->prepare(
            "SELECT COUNT(*) AS activos
             FROM prestamos
             WHERE uid_lector = :uid_lector
               AND estado_prestamo = 'ACTIVO'"
        );
        $stmtCupo->execute([":uid_lector" => $uidLector]);
        if ((int)$stmtCupo->fetchColumn() >= MAX_PRESTAMOS_ACTIVOS) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                "ok" => false,
                "error" => "Has alcanzado el límite máximo de " . MAX_PRESTAMOS_ACTIVOS . " préstamos activos"
            ]);
            exit;
        }

        // 4. Calcular fechas (hoy y +7 días)
        $fechaPrestamo = date("Y-m-d");
        $fechaLimite = date("Y-m-d", strtotime("+" . DIAS_PRESTAMO . " days"));

        // 5. Insertar préstamo
        $stmtInsert = $pdo->prepare(
            "INSERT INTO prestamos (
                uid_lector, nombre_lector, id_libro,
                fecha_prestamo, fecha_limite, fecha_devolucion, estado_prestamo
             ) VALUES (
                :uid_lector, :nombre_lector, :id_libro,
                :fecha_prestamo, :fecha_limite, NULL, 'ACTIVO'
             )"
        );
        $stmtInsert->execute([
            ":uid_lector" => $uidLector,
            ":nombre_lector" => $nombreLector,
            ":id_libro" => $idLibro,
            ":fecha_prestamo" => $fechaPrestamo,
            ":fecha_limite" => $fechaLimite
        ]);
        $idPrestamo = (int)$pdo->lastInsertId();

        // 6. Descontar 1 al stock y actualizar estado del libro
        $nuevoStock = (int)$libro["stock"] - 1;
        $nuevoEstadoLibro = calcularEstadoLibro($nuevoStock);

        $stmtStock = $pdo->prepare(
            "UPDATE libros
             SET stock = :stock, estado = :estado
             WHERE id_libro = :id_libro"
        );
        $stmtStock->execute([
            ":stock" => $nuevoStock,
            ":estado" => $nuevoEstadoLibro,
            ":id_libro" => $idLibro
        ]);

        $pdo->commit();

        http_response_code(201);
        echo json_encode([
            "ok" => true,
            "id_prestamo" => $idPrestamo,
            "fecha_prestamo" => $fechaPrestamo,
            "fecha_limite" => $fechaLimite,
            "stock_restante" => $nuevoStock,
            "estado_libro" => $nuevoEstadoLibro,
            "mensaje" => "Préstamo registrado correctamente"
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode([
            "ok" => false,
            "error" => "Error al registrar el préstamo"
        ]);
    }
    exit;
}

/* =========================================================
 * PUT: Registrar devolución de un préstamo ACTIVO
 * - Marca estado_prestamo = 'DEVUELTO'
 * - Registra fecha_devolucion = hoy
 * - Suma 1 al stock y actualiza estado del libro
 * ========================================================= */
if ($method === "PUT") {
    $input = json_decode(file_get_contents("php://input"), true) ?? [];
    $idPrestamo = (int)($input["id_prestamo"] ?? 0);

    if ($idPrestamo <= 0) {
        http_response_code(400);
        echo json_encode(["ok" => false, "error" => "Debe indicar id_prestamo"]);
        exit;
    }

    try {
        $pdo->beginTransaction();

        $stmtPrestamo = $pdo->prepare(
            "SELECT id_prestamo, id_libro, estado_prestamo
             FROM prestamos
             WHERE id_prestamo = :id_prestamo
             FOR UPDATE"
        );
        $stmtPrestamo->execute([":id_prestamo" => $idPrestamo]);
        $prestamo = $stmtPrestamo->fetch();

        if (!$prestamo) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(["ok" => false, "error" => "Préstamo no encontrado"]);
            exit;
        }

        if ($prestamo["estado_prestamo"] !== "ACTIVO") {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(["ok" => false, "error" => "Este préstamo ya fue devuelto"]);
            exit;
        }

        $fechaDevolucion = date("Y-m-d");
        $idLibro = (int)$prestamo["id_libro"];

        $stmtUpdatePrestamo = $pdo->prepare(
            "UPDATE prestamos
             SET estado_prestamo = 'DEVUELTO',
                 fecha_devolucion = :fecha_devolucion
             WHERE id_prestamo = :id_prestamo"
        );
        $stmtUpdatePrestamo->execute([
            ":fecha_devolucion" => $fechaDevolucion,
            ":id_prestamo" => $idPrestamo
        ]);

        $stmtLibro = $pdo->prepare(
            "SELECT stock FROM libros WHERE id_libro = :id_libro FOR UPDATE"
        );
        $stmtLibro->execute([":id_libro" => $idLibro]);
        $stockActual = (int)$stmtLibro->fetchColumn();

        $nuevoStock = $stockActual + 1;
        $nuevoEstadoLibro = calcularEstadoLibro($nuevoStock);

        $stmtUpdateLibro = $pdo->prepare(
            "UPDATE libros
             SET stock = :stock, estado = :estado
             WHERE id_libro = :id_libro"
        );
        $stmtUpdateLibro->execute([
            ":stock" => $nuevoStock,
            ":estado" => $nuevoEstadoLibro,
            ":id_libro" => $idLibro
        ]);

        $pdo->commit();

        echo json_encode([
            "ok" => true,
            "id_prestamo" => $idPrestamo,
            "fecha_devolucion" => $fechaDevolucion,
            "stock_actual" => $nuevoStock,
            "estado_libro" => $nuevoEstadoLibro,
            "mensaje" => "Devolución registrada correctamente"
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode([
            "ok" => false,
            "error" => "Error al registrar la devolución"
        ]);
    }
    exit;
}

http_response_code(405);
echo json_encode(["ok" => false, "error" => "Método no permitido"]);