<?php
require_once __DIR__ . "/../conexion.php";
require_once __DIR__ . "/../auth_firebase.php";
$admin = requerirAdminFirebase();

$pdo = getPDO();
$method = $_SERVER["REQUEST_METHOD"];

if ($method === "GET") {
    $stmt = $pdo->query("SELECT id_autor, nombre_autor, nacionalidad FROM autores ORDER BY nombre_autor ASC");
    echo json_encode([
        "ok" => true,
        "data" => $stmt->fetchAll()
    ]);
    exit;
}

if ($method === "POST") {
    $input = json_decode(file_get_contents("php://input"), true) ?? [];
    $nombre = trim($input["nombre_autor"] ?? "");
    $nacionalidad = isset($input["nacionalidad"]) ? trim($input["nacionalidad"]) : null;
    if ($nacionalidad === "") {
        $nacionalidad = null;
    }

    if ($nombre === "") {
        http_response_code(400);
        echo json_encode(["ok" => false, "error" => "El campo nombre_autor es obligatorio"]);
        exit;
    }

    $stmt = $pdo->prepare("INSERT INTO autores (nombre_autor, nacionalidad) VALUES (:nombre, :nac)");
    $stmt->execute([
        ":nombre" => $nombre,
        ":nac" => $nacionalidad
    ]);

    http_response_code(201);
    echo json_encode([
        "ok" => true,
        "id_autor" => (int)$pdo->lastInsertId(),
        "mensaje" => "Autor registrado correctamente"
    ]);
    exit;
}

http_response_code(405);
echo json_encode(["ok" => false, "error" => "Método no permitido"]);