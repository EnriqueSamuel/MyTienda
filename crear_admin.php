
<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

$mensaje = '';
$error = '';

try {
    $consulta = $conexion->query("SELECT COUNT(*) FROM usuarios");
    $totalUsuarios = (int) $consulta->fetchColumn();
} catch (PDOException $e) {
    error_log($e->getMessage());
    exit('No se pudo comprobar el estado de los usuarios.');
}

if ($totalUsuarios > 0) {
    exit('Ya existe un usuario. El registro inicial está deshabilitado.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verificarToken()) {
        $error = 'La solicitud no es válida. Recarga la página.';
    } else {
        $nombre = trim($_POST['nombre'] ?? '');
        $usuario = trim($_POST['usuario'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirmar = $_POST['confirmar'] ?? '';

        if ($nombre === '' || $usuario === '' || $password === '') {
            $error = 'Completa todos los campos.';
        } elseif (strlen($usuario) < 4 || strlen($usuario) > 50) {
            $error = 'El usuario debe tener entre 4 y 50 caracteres.';
        } elseif (strlen($password) < 10) {
            $error = 'La contraseña debe tener al menos 10 caracteres.';
        } elseif ($password !== $confirmar) {
            $error = 'Las contraseñas no coinciden.';
        } else {
            try {
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $sql = "INSERT INTO usuarios (nombre, usuario, password, rol)
                        VALUES (:nombre, :usuario, :password, 'admin')";

                $stmt = $conexion->prepare($sql);
                $stmt->execute([
                    ':nombre' => $nombre,
                    ':usuario' => $usuario,
                    ':password' => $hash
                ]);

                $mensaje = 'Administrador creado correctamente. Ya puedes iniciar sesión.';
            } catch (PDOException $e) {
                error_log($e->getMessage());
                $error = 'No se pudo crear el administrador. Comprueba los datos.';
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
    <title>Crear administrador | Mi Tienda</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
    <main class="container py-5" style="max-width: 520px;">
        <div class="card shadow-sm border-0">
            <div class="card-body p-4">
                <h1 class="h3 mb-2">Mi Tienda</h1>
                <p class="text-secondary">Registro del administrador inicial</p>

                <?php if ($mensaje): ?>
                    <div class="alert alert-success">
                        <?= htmlspecialchars($mensaje) ?>
                        <a href="login.php" class="alert-link">Ir al inicio de sesión</a>
                    </div>
                <?php endif; ?>

                <?php if ($error): ?>
                    <div class="alert alert-danger">
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <?php if ($totalUsuarios === 0 && !$mensaje): ?>
                    <form method="POST">
                        <input type="hidden" name="csrf_token"
                               value="<?= htmlspecialchars(tokenCSRF()) ?>">

                        <div class="mb-3">
                            <label class="form-label">Nombre completo</label>
                            <input type="text" name="nombre" class="form-control"
                                   maxlength="100" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Nombre de usuario</label>
                            <input type="text" name="usuario" class="form-control"
                                   minlength="4" maxlength="50" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Contraseña</label>
                            <input type="password" name="password" class="form-control"
                                   minlength="10" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Confirmar contraseña</label>
                            <input type="password" name="confirmar" class="form-control"
                                   minlength="10" required>
                        </div>

                        <button class="btn btn-success w-100" type="submit">
                            Crear administrador
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </main>
</body>
</html>