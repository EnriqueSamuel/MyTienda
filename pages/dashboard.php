
<?php

require_once __DIR__ . '/../config/database.php';

$tituloPagina = 'Inicio';

// Ventas del día
$stmt = $conexion->query("
    SELECT
        COUNT(*) AS cantidad,
        COALESCE(SUM(total), 0) AS total
    FROM ventas
    WHERE estado = 'completada'
    AND DATE(fecha) = CURDATE()
");

$ventasDia = $stmt->fetch();

// Productos registrados
$stmt = $conexion->query("
    SELECT COUNT(*)
    FROM productos
    WHERE activo = 1
");

$totalProductos = (int) $stmt->fetchColumn();

// Productos con poco inventario
$stmt = $conexion->query("
    SELECT COUNT(*)
    FROM productos
    WHERE activo = 1
    AND existencia <= stock_minimo
");

$productosBajos = (int) $stmt->fetchColumn();

// Usuarios activos
$stmt = $conexion->query("
    SELECT COUNT(*)
    FROM usuarios
    WHERE activo = 1
");

$totalUsuarios = (int) $stmt->fetchColumn();

// Últimas ventas
$stmt = $conexion->query("
    SELECT
        v.id,
        v.fecha,
        v.total,
        v.metodo_pago,
        u.nombre AS vendedor
    FROM ventas v
    INNER JOIN usuarios u ON v.usuario_id = u.id
    WHERE v.estado = 'completada'
    ORDER BY v.fecha DESC
    LIMIT 5
");

$ultimasVentas = $stmt->fetchAll();

require __DIR__ . '/../includes/header.php';

?>

<div class="mb-4">
    <h2 class="fw-bold">¡Bienvenido a Mi Tienda!</h2>
    <p class="text-secondary">
        Este es el resumen de tu negocio.
    </p>
</div>

<div class="row g-3">

    <div class="col-12 col-md-6 col-xl-3">
        <div class="stat-card p-4">
            <div class="d-flex justify-content-between">
                <span class="stat-label">Ventas de hoy</span>
                <i class="bi bi-currency-dollar fs-4 text-success"></i>
            </div>

            <p class="stat-value">
                $<?= number_format((float)$ventasDia['total'], 2) ?>
            </p>

            <small class="text-secondary">
                <?= (int)$ventasDia['cantidad'] ?> ventas realizadas
            </small>
        </div>
    </div>

    <div class="col-12 col-md-6 col-xl-3">
        <div class="stat-card p-4">
            <div class="d-flex justify-content-between">
                <span class="stat-label">Productos</span>
                <i class="bi bi-box-seam fs-4 text-primary"></i>
            </div>

            <p class="stat-value"><?= $totalProductos ?></p>

            <small class="text-secondary">
                Productos registrados
            </small>
        </div>
    </div>

    <div class="col-12 col-md-6 col-xl-3">
        <div class="stat-card p-4">
            <div class="d-flex justify-content-between">
                <span class="stat-label">Stock bajo</span>
                <i class="bi bi-exclamation-triangle fs-4 text-warning"></i>
            </div>

            <p class="stat-value"><?= $productosBajos ?></p>

            <small class="text-secondary">
                Productos por revisar
            </small>
        </div>
    </div>

    <div class="col-12 col-md-6 col-xl-3">
        <div class="stat-card p-4">
            <div class="d-flex justify-content-between">
                <span class="stat-label">Usuarios activos</span>
                <i class="bi bi-people fs-4 text-info"></i>
            </div>

            <p class="stat-value"><?= $totalUsuarios ?></p>

            <small class="text-secondary">
                Cuentas del sistema
            </small>
        </div>
    </div>

</div>

<div class="content-card mt-4 p-4">

    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h5 class="fw-bold mb-1">Últimas ventas</h5>
            <small class="text-secondary">
                Movimientos recientes de tu negocio
            </small>
        </div>

        <a href="/MiTienda/pages/ventas.php"
           class="btn btn-tienda btn-sm">
            Ver ventas
        </a>
    </div>

    <div class="table-responsive">

        <table class="table align-middle">

            <thead>
                <tr>
                    <th>Folio</th>
                    <th>Fecha</th>
                    <th>Vendedor</th>
                    <th>Método de pago</th>
                    <th>Total</th>
                </tr>
            </thead>

            <tbody>

                <?php if (empty($ultimasVentas)): ?>

                    <tr>
                        <td colspan="5" class="text-center py-4 text-secondary">
                            Todavía no hay ventas registradas.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($ultimasVentas as $venta): ?>

                        <tr>
                            <td>#<?= (int)$venta['id'] ?></td>

                            <td>
                                <?= date('d/m/Y H:i', strtotime($venta['fecha'])) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($venta['vendedor']) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(ucfirst($venta['metodo_pago'])) ?>
                            </td>

                            <td class="fw-bold">
                                $<?= number_format((float)$venta['total'], 2) ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
