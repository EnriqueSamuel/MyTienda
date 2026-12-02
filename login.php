
<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

// Si ya inició sesión, enviarlo al sistema
if (estaAutenticado()) {
    header('Location: index.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verificarToken()) {
        $error = 'La solicitud expiró. Recarga la página.';
    } else {

        $usuario = trim($_POST['usuario'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($usuario === '' || $password === '') {
            $error = 'Ingresa tu usuario y contraseña.';
        } else {
            try {
                $sql = "SELECT id, nombre, usuario, password, rol
                        FROM usuarios
                        WHERE usuario = :usuario AND activo = 1
                        LIMIT 1";

                $stmt = $conexion->prepare($sql);
                $stmt->execute([':usuario' => $usuario]);

                $datos = $stmt->fetch();

                if ($datos && password_verify($password, $datos['password'])) {

                    // Cambiar el identificador de sesión
                    session_regenerate_id(true);

                    $_SESSION['usuario'] = [
                        'id' => $datos['id'],
                        'nombre' => $datos['nombre'],
                        'usuario' => $datos['usuario'],
                        'rol' => $datos['rol']
                    ];

                    // Renovar el token CSRF
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    header('Location: index.php');
                    exit;

                } else {
                    $error = 'Usuario o contraseña incorrectos.';
                }

            } catch (PDOException $e) {
                error_log($e->getMessage());
                $error = 'Ocurrió un problema al iniciar sesión.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Iniciar sesión | Mi Tienda</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <style>
        body {
            background: #F8F6EF;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: Arial, sans-serif;
        }

        .login-card {
            width: 100%;
            max-width: 420px;
            border: none;
            border-radius: 18px;
        }

        .brand {
            color: #183D32;
            font-weight: 800;
        }

        .btn-tienda {
            background: #183D32;
            color: white;
        }

        .btn-tienda:hover {
            background: #245644;
            color: white;
        }
    </style>
</head>

<body>

    <div class="container px-3">
        <div class="card login-card shadow-sm mx-auto">
            <div class="card-body p-4 p-md-5">

                <div class="text-center mb-4">
                    <h1 class="brand">Mi Tienda</h1>
                    <p class="text-secondary mb-0">
                        Tu tiendita, bien organizada.
                    </p>
                </div>

                <h2 class="h5 text-center mb-4">Iniciar sesión</h2>

                <?php if ($error): ?>
                    <div class="alert alert-danger">
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="login.php">

                    <input type="hidden" name="csrf_token"
                           value="<?= htmlspecialchars(tokenCSRF()) ?>">

                    <div class="mb-3">
                        <label class="form-label">Usuario</label>
                        <input
                            type="text"
                            name="usuario"
                            class="form-control form-control-lg"
                            maxlength="50"
                            autocomplete="username"
                            required
                        >
                    </div>

                    <div class="mb-4">
                        <label class="form-label">Contraseña</label>
                        <input
                            type="password"
                            name="password"
                            class="form-control form-control-lg"
                            autocomplete="current-password"
                            required
                        >
                    </div>

                    <button type="submit" class="btn btn-tienda btn-lg w-100">
                        Entrar
                    </button>

                </form>

                <p class="text-center text-secondary small mt-4 mb-0">
                    Sistema de punto de venta
                </p>

            </div>
        </div>
    </div>

</body>
</html>