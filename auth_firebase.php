<?php

function obtenerBearerToken(): ?string {
    $headers = function_exists("getallheaders") ? getallheaders() : [];
    $authHeader = $headers["Authorization"]
        ?? $headers["authorization"]
        ?? $_SERVER["HTTP_AUTHORIZATION"]
        ?? $_SERVER["REDIRECT_HTTP_AUTHORIZATION"]
        ?? "";

    if (preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $matches)) {
        return trim($matches[1]);
    }
    return null;
}

/**
 * Valida el idToken de Firebase contra accounts:lookup y devuelve el array del usuario (incluye 'localId').
 */
function requerirUsuarioFirebase(): array {
    $token = obtenerBearerToken();
    if (!$token) {
        http_response_code(401);
        echo json_encode(["ok" => false, "error" => "Token de autenticación faltante"]);
        exit;
    }

    $apiKey = trim(getenv("FIREBASE_WEB_API_KEY") ?: "");
    if ($apiKey === "") {
        http_response_code(500);
        echo json_encode(["ok" => false, "error" => "Falta configurar FIREBASE_WEB_API_KEY en el servidor"]);
        exit;
    }

    $url = "https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=" . urlencode($apiKey);
    $payload = json_encode(["idToken" => $token]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ["Content-Type: application/json"],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false || $curlError !== "") {
        http_response_code(502);
        echo json_encode(["ok" => false, "error" => "No se pudo verificar el token con Firebase"]);
        exit;
    }

    $data = json_decode($response, true);
    if ($httpCode !== 200 || empty($data["users"][0]["localId"])) {
        http_response_code(401);
        echo json_encode(["ok" => false, "error" => "Token inválido o expirado"]);
        exit;
    }

    return $data["users"][0];
}

/**
 * Exige que el usuario autenticado tenga su UID en la variable de entorno ADMIN_UIDS.
 */
function requerirAdminFirebase(): array {
    $usuario = requerirUsuarioFirebase();
    $uid = $usuario["localId"];

    $rawAdmins = getenv("ADMIN_UIDS") ?: "";
    $adminUids = array_filter(array_map("trim", explode(",", $rawAdmins)));

    if (!in_array($uid, $adminUids, true)) {
        http_response_code(403);
        echo json_encode(["ok" => false, "error" => "Acceso denegado: se requiere rol de administrador"]);
        exit;
    }

    return $usuario;
}