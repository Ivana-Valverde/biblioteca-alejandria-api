<?php
require_once __DIR__ . "/../conexion.php";

$pdo = getPDO();
$method = $_SERVER["REQUEST_METHOD"];

function calcularEstado(int $stock): string {
    return $stock > 0 ? "DISPONIBLE" : "AGOTADO";
}

if ($method === "GET") {
    $sql = "SELECT 
                l.id_libro,
                l.titulo,
                l.id_autor,
                a.nombre_autor,
                a.nacionalidad,
                l.id_categoria,
                c.nombre_categoria,
                l.stock,
                l.estado
            FROM libros l
            INNER JOIN autores a ON l.id_autor = a.id_autor
            INNER JOIN categorias c ON l.id_categoria = c.id_categoria
            ORDER BY l.id_libro DESC";

    $stmt = $pdo->query($sql);
    echo json_encode([
        "ok" => true,
        "data" => $stmt->fetchAll()
    ]);
    exit;
}

if ($method === "POST") {
    $input = json_decode(file_get_contents("php://input"), true) ?? [];
    $titulo = trim($input["titulo"] ?? "");
    $idAutor = (int)($input["id_autor"] ?? 0);
    $idCategoria = (int)($input["id_categoria"] ?? 0);
    $stock = max(0, (int)($input["stock"] ?? 1));

    if ($titulo === "" || $idAutor <= 0 || $idCategoria <= 0) {
        http_response_code(400);
        echo json_encode([
            "ok" => false,
            "error" => "Faltan campos obligatorios: titulo, id_autor, id_categoria"
        ]);
        exit;
    }

    $estado = calcularEstado($stock);

    try {
        $stmt = $pdo->prepare(
            "INSERT INTO libros (titulo, id_autor, id_categoria, stock, estado)
             VALUES (:titulo, :id_autor, :id_categoria, :stock, :estado)"
        );
        $stmt->execute([
            ":titulo" => $titulo,
            ":id_autor" => $idAutor,
            ":id_categoria" => $idCategoria,
            ":stock" => $stock,
            ":estado" => $estado
        ]);

        http_response_code(201);
        echo json_encode([
            "ok" => true,
            "id_libro" => (int)$pdo->lastInsertId(),
            "estado" => $estado,
            "mensaje" => "Libro registrado correctamente"
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() === "23000") {
            http_response_code(400);
            echo json_encode(["ok" => false, "error" => "Autor o categoría no válidos"]);
            exit;
        }
        throw $e;
    }
    exit;
}

if ($method === "PUT") {
    $input = json_decode(file_get_contents("php://input"), true) ?? [];
    $idLibro = (int)($input["id_libro"] ?? 0);
    $titulo = trim($input["titulo"] ?? "");
    $idAutor = (int)($input["id_autor"] ?? 0);
    $idCategoria = (int)($input["id_categoria"] ?? 0);
    $stock = max(0, (int)($input["stock"] ?? 0));

    if ($idLibro <= 0 || $titulo === "" || $idAutor <= 0 || $idCategoria <= 0) {
        http_response_code(400);
        echo json_encode([
            "ok" => false,
            "error" => "Faltan campos obligatorios para actualizar: id_libro, titulo, id_autor, id_categoria"
        ]);
        exit;
    }

    $estado = calcularEstado($stock);

    try {
        $stmt = $pdo->prepare(
            "UPDATE libros
             SET titulo = :titulo,
                 id_autor = :id_autor,
                 id_categoria = :id_categoria,
                 stock = :stock,
                 estado = :estado
             WHERE id_libro = :id_libro"
        );
        $stmt->execute([
            ":titulo" => $titulo,
            ":id_autor" => $idAutor,
            ":id_categoria" => $idCategoria,
            ":stock" => $stock,
            ":estado" => $estado,
            ":id_libro" => $idLibro
        ]);

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(["ok" => false, "error" => "Libro no encontrado"]);
            exit;
        }

        echo json_encode([
            "ok" => true,
            "estado" => $estado,
            "mensaje" => "Libro actualizado correctamente"
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() === "23000") {
            http_response_code(400);
            echo json_encode(["ok" => false, "error" => "Autor o categoría no válidos"]);
            exit;
        }
        throw $e;
    }
    exit;
}

if ($method === "DELETE") {
    $input = json_decode(file_get_contents("php://input"), true) ?? [];
    $idLibro = (int)($input["id_libro"] ?? ($_GET["id_libro"] ?? 0));

    if ($idLibro <= 0) {
        http_response_code(400);
        echo json_encode(["ok" => false, "error" => "Debe indicar id_libro"]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM libros WHERE id_libro = :id_libro");
        $stmt->execute([":id_libro" => $idLibro]);

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(["ok" => false, "error" => "Libro no encontrado"]);
            exit;
        }

        echo json_encode(["ok" => true, "mensaje" => "Libro eliminado correctamente"]);
    } catch (PDOException $e) {
        if ($e->getCode() === "23000") {
            http_response_code(409);
            echo json_encode([
                "ok" => false,
                "error" => "No se puede eliminar el libro porque tiene préstamos registrados"
            ]);
            exit;
        }
        throw $e;
    }
    exit;
}

http_response_code(405);
echo json_encode(["ok" => false, "error" => "Método no permitido"]);