
<?php
$tituloPagina = $tituloPagina ?? 'Mi Tienda';
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title><?= htmlspecialchars($tituloPagina) ?> | Mi Tienda</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;500;600;700;800;900&display=swap"
          rel="stylesheet">

    <link href="/MiTienda/assets/css/style.css" rel="stylesheet">
</head>

<body>

<?php require __DIR__ . '/sidebar.php'; ?>

<div class="main-content">

    <header class="topbar d-flex align-items-center justify-content-between">

        <div class="d-flex align-items-center gap-3">
            <button class="btn btn-light d-md-none"
                    id="menuToggle"
                    type="button">
                <i class="bi bi-list fs-4"></i>
            </button>

            <div>
                <h5 class="mb-0 fw-bold">
                    <?= htmlspecialchars($tituloPagina) ?>
                </h5>
                <small class="text-secondary">
                    Tu tiendita, bien organizada.
                </small>
            </div>
        </div>

        <div class="text-end">
            <span class="fw-semibold">
                <?= htmlspecialchars($_SESSION['usuario']['nombre']) ?>
            </span>
            <div class="small text-secondary">
                <?= date('d/m/Y') ?>
            </div>
        </div>

    </header>

    <main class="page-content">
