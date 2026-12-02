
<?php
$paginaActual = basename($_SERVER['PHP_SELF']);

$usuarioActual = $_SESSION['usuario'];
$esAdmin = $usuarioActual['rol'] === 'admin';
?>

<aside class="sidebar" id="sidebar">

    <div class="brand">
        Mi Tienda
    </div>

    <div class="menu-label">Principal</div>

    <a href="/MiTienda/index.php"
       class="menu-link <?= $paginaActual === 'index.php' ? 'active' : '' ?>">
        <i class="bi bi-house-door"></i>
        Inicio
    </a>

    <div class="menu-label">Operaciones</div>

    <a href="/MiTienda/pages/ventas.php"
       class="menu-link <?= $paginaActual === 'ventas.php' ? 'active' : '' ?>">
        <i class="bi bi-cart3"></i>
        Ventas
    </a>

    <?php if ($esAdmin): ?>

        <a href="/MiTienda/pages/productos.php"
           class="menu-link <?= $paginaActual === 'productos.php' ? 'active' : '' ?>">
            <i class="bi bi-box-seam"></i>
            Productos
        </a>

        <a href="/MiTienda/pages/compras.php"
           class="menu-link <?= $paginaActual === 'compras.php' ? 'active' : '' ?>">
            <i class="bi bi-truck"></i>
            Compras
        </a>

        <a href="/MiTienda/pages/caja.php"
           class="menu-link <?= $paginaActual === 'caja.php' ? 'active' : '' ?>">
            <i class="bi bi-cash-stack"></i>
            Caja y reportes
        </a>

    <?php endif; ?>

    <div class="menu-label">Cuenta</div>

    <div class="mt-4 px-2">
        <div class="text-white fw-bold">
            <?= htmlspecialchars($usuarioActual['nombre']) ?>
        </div>

        <small class="text-white-50">
            <?= htmlspecialchars(ucfirst($usuarioActual['rol'])) ?>
        </small>

        <form action="/MiTienda/logout.php" method="POST" class="mt-3">
            <input type="hidden" name="csrf_token"
                   value="<?= htmlspecialchars(tokenCSRF()) ?>">

            <button type="submit"
                    class="btn btn-outline-light btn-sm w-100">
                <i class="bi bi-box-arrow-right me-2"></i>
                Cerrar sesión
            </button>
        </form>
    </div>

</aside>
