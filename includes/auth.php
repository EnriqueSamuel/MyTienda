<?php

// Configuración segura de sesiones
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');

    $https = isset($_SERVER['HTTPS']) &&
             $_SERVER['HTTPS'] !== 'off';

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}

// Crear token CSRF
function tokenCSRF(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

// Comprobar token CSRF
function verificarToken(): bool
{
    $token = $_POST['csrf_token'] ?? '';

    return isset($_SESSION['csrf_token']) &&
           is_string($token) &&
           hash_equals($_SESSION['csrf_token'], $token);
}

// Comprobar si hay una sesión activa
function estaAutenticado(): bool
{
    return isset($_SESSION['usuario']);
}

// Proteger páginas privadas
function requerirLogin(): void
{
    if (!estaAutenticado()) {
        header('Location: /MiTienda/login.php');
        exit;
    }
}

// Comprobar el rol del usuario
function requerirRol(array $roles): void
{
    requerirLogin();

    $rol = $_SESSION['usuario']['rol'] ?? '';

    if (!in_array($rol, $roles, true)) {
        http_response_code(403);
        exit('No tienes permiso para acceder a esta sección.');
    }
}
if (!function_exists('e')) {
    function e($valor) {
        return htmlspecialchars(
            (string)($valor ?? ''),
            ENT_QUOTES,
            'UTF-8'
        );
    }
}