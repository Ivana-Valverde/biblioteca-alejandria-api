<?php
require_once __DIR__ . "/../conexion.php";
require_once __DIR__ . "/../auth_firebase.php";
$admin = requerirAdminFirebase();

$pdo = getPDO();
$method = $_SERVER["REQUEST_METHOD"];

if ($method === "GET") {
    $stmt = $pdo->query("SELECT id_categoria, nombre_categoria FROM categorias ORDER BY nombre_categoria ASC");
    echo json_encode([
        "ok" => true,
        "data" => $stmt->fetchAll()
    ]);
    exit;
}

if ($method === "POST") {
    $input = json_decode(file_get_contents("php://input"), true) ?? [];
    $nombre = trim($input["nombre_categoria"] ?? "");

    if ($nombre === "") {
        http_response_code(400);
        echo json_encode(["ok" => false, "error" => "El campo nombre_categoria es obligatorio"]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO categorias (nombre_categoria) VALUES (:nombre)");
        $stmt->execute([":nombre" => $nombre]);

        http_response_code(201);
        echo json_encode([
            "ok" => true,
            "id_categoria" => (int)$pdo->lastInsertId(),
            "mensaje" => "Categoría registrada correctamente"
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() === "23000") {
            http_response_code(409);
            echo json_encode(["ok" => false, "error" => "La categoría ya existe"]);
            exit;
        }
        throw $e;
    }
    exit;
}

http_response_code(405);
echo json_encode(["ok" => false, "error" => "Método no permitido"]);