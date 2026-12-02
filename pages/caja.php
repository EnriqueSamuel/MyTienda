
<?php
require_once __DIR__ . '/../includes/auth.php';
requerirLogin();
require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('America/Mexico_City');

$usuarioId = (int)($_SESSION['usuario']['id'] ?? $_SESSION['usuario_id'] ?? 0);

if ($usuarioId <= 0) {
    exit('No se pudo identificar al usuario de la sesión.');
}

function responderCaja($ok, $mensaje, $codigo = 200) {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => $ok,
        'mensaje' => $mensaje
    ]);
    exit;
}

function dineroCaja($valor) {
    return '$' . number_format((float)$valor, 2);
}

// --------------------------------------------------
// ACCIONES DE CAJA
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verificarToken($_POST['csrf'] ?? '');

        $accion = $_POST['accion'] ?? '';

        // ABRIR CAJA
        if ($accion === 'abrir') {
            $montoInicial = filter_var(
                $_POST['monto_inicial'] ?? null,
                FILTER_VALIDATE_FLOAT
            );

            if ($montoInicial === false || !is_finite((float)$montoInicial) || $montoInicial < 0) {
                responderCaja(false, 'Ingresa un monto inicial válido.');
            }

            $conexion->beginTransaction();

            $stmt = $conexion->query(
                "SELECT id FROM cajas
                 WHERE estado = 'abierta'
                 ORDER BY id DESC
                 LIMIT 1
                 FOR UPDATE"
            );

            if ($stmt->fetch()) {
                $conexion->rollBack();
                responderCaja(false, 'Ya existe una caja abierta. Debes cerrarla antes de abrir otra.');
            }

            $stmt = $conexion->prepare(
                "INSERT INTO cajas (usuario_id, monto_inicial, estado)
                 VALUES (?, ?, 'abierta')"
            );
            $stmt->execute([$usuarioId, round((float)$montoInicial, 2)]);

            $conexion->commit();

            responderCaja(true, 'Caja abierta correctamente.');
        }

        // REGISTRAR INGRESO O GASTO
        if ($accion === 'movimiento') {
            $tipo = $_POST['tipo'] ?? '';
            $concepto = trim($_POST['concepto'] ?? '');
            $monto = filter_var($_POST['monto'] ?? null, FILTER_VALIDATE_FLOAT);

            if (!in_array($tipo, ['ingreso', 'gasto'], true)) {
                responderCaja(false, 'Tipo de movimiento inválido.');
            }

            if ($concepto === '' || mb_strlen($concepto) > 150) {
                responderCaja(false, 'Escribe un concepto de máximo 150 caracteres.');
            }

            if ($monto === false || !is_finite((float)$monto) || $monto <= 0) {
                responderCaja(false, 'Ingresa un monto válido mayor que cero.');
            }

            $conexion->beginTransaction();

            $stmt = $conexion->query(
                "SELECT id FROM cajas
                 WHERE estado = 'abierta'
                 ORDER BY id DESC
                 LIMIT 1
                 FOR UPDATE"
            );
            $caja = $stmt->fetch();

            if (!$caja) {
                $conexion->rollBack();
                responderCaja(false, 'Primero debes abrir la caja.');
            }

            $stmt = $conexion->prepare(
                "INSERT INTO movimientos_caja
                 (caja_id, usuario_id, tipo, concepto, monto)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $caja['id'],
                $usuarioId,
                $tipo,
                $concepto,
                round((float)$monto, 2)
            ]);

            $conexion->commit();

            responderCaja(true, 'Movimiento registrado correctamente.');
        }

        // CERRAR CAJA
        if ($accion === 'cerrar') {
            $montoReal = filter_var(
                $_POST['monto_real'] ?? null,
                FILTER_VALIDATE_FLOAT
            );

            if ($montoReal === false || !is_finite((float)$montoReal) || $montoReal < 0) {
                responderCaja(false, 'Ingresa el efectivo contado correctamente.');
            }

            $conexion->beginTransaction();

            $stmt = $conexion->query(
                "SELECT * FROM cajas
                 WHERE estado = 'abierta'
                 ORDER BY id DESC
                 LIMIT 1
                 FOR UPDATE"
            );
            $caja = $stmt->fetch();

            if (!$caja) {
                $conexion->rollBack();
                responderCaja(false, 'No hay una caja abierta para cerrar.');
            }

            $stmt = $conexion->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN tipo = 'ingreso' THEN monto ELSE 0 END), 0) AS ingresos,
                    COALESCE(SUM(CASE WHEN tipo = 'gasto' THEN monto ELSE 0 END), 0) AS gastos
                 FROM movimientos_caja
                 WHERE caja_id = ?"
            );
            $stmt->execute([$caja['id']]);
            $movimientos = $stmt->fetch();

            $esperado = round(
                (float)$caja['monto_inicial']
                + (float)$movimientos['ingresos']
                - (float)$movimientos['gastos'],
                2
            );

            $real = round((float)$montoReal, 2);
            $diferencia = round($real - $esperado, 2);

            $stmt = $conexion->prepare(
                "UPDATE cajas
                 SET fecha_cierre = NOW(),
                     monto_esperado = ?,
                     monto_real = ?,
                     diferencia = ?,
                     estado = 'cerrada'
                 WHERE id = ?"
            );
            $stmt->execute([
                $esperado,
                $real,
                $diferencia,
                $caja['id']
            ]);

            $conexion->commit();

            responderCaja(
                true,
                'Caja cerrada. Efectivo esperado: ' . dineroCaja($esperado) .
                '. Diferencia: ' . dineroCaja($diferencia)
            );
        }

        responderCaja(false, 'Acción no reconocida.');

    } catch (Throwable $e) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        error_log($e->getMessage());

        responderCaja(
            false,
            $e instanceof PDOException
                ? 'Ocurrió un error de base de datos. Revisa los datos e inténtalo nuevamente.'
                : $e->getMessage()
        );
    }
}

// --------------------------------------------------
// CONSULTA DE CAJA ABIERTA
// --------------------------------------------------

$stmt = $conexion->query(
    "SELECT c.*, u.nombre AS usuario
     FROM cajas c
     INNER JOIN usuarios u ON u.id = c.usuario_id
     WHERE c.estado = 'abierta'
     ORDER BY c.id DESC
     LIMIT 1"
);
$cajaAbierta = $stmt->fetch();

$movimientos = [
    'ingresos' => 0,
    'gastos' => 0
];

$movimientosRecientes = [];

$efectivoEsperado = 0;

if ($cajaAbierta) {
    $stmt = $conexion->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN tipo = 'ingreso' THEN monto ELSE 0 END), 0) AS ingresos,
            COALESCE(SUM(CASE WHEN tipo = 'gasto' THEN monto ELSE 0 END), 0) AS gastos
         FROM movimientos_caja
         WHERE caja_id = ?"
    );
    $stmt->execute([$cajaAbierta['id']]);
    $movimientos = $stmt->fetch();

    $efectivoEsperado = (float)$cajaAbierta['monto_inicial']
        + (float)$movimientos['ingresos']
        - (float)$movimientos['gastos'];

    $stmt = $conexion->prepare(
        "SELECT m.*, u.nombre AS usuario
         FROM movimientos_caja m
         INNER JOIN usuarios u ON u.id = m.usuario_id
         WHERE m.caja_id = ?
         ORDER BY m.fecha DESC
         LIMIT 15"
    );
    $stmt->execute([$cajaAbierta['id']]);
    $movimientosRecientes = $stmt->fetchAll();
}

// --------------------------------------------------
// REPORTES POR FECHAS
// --------------------------------------------------

$fechaHoy = date('Y-m-d');
$fechaInicio = $_GET['desde'] ?? date('Y-m-01');
$fechaFin = $_GET['hasta'] ?? $fechaHoy;

$fechaValida = function ($fecha) {
    $d = DateTime::createFromFormat('!Y-m-d', $fecha);
    return $d && $d->format('Y-m-d') === $fecha;
};

if (!$fechaValida($fechaInicio)) {
    $fechaInicio = date('Y-m-01');
}

if (!$fechaValida($fechaFin)) {
    $fechaFin = $fechaHoy;
}

if ($fechaInicio > $fechaFin) {
    [$fechaInicio, $fechaFin] = [$fechaFin, $fechaInicio];
}

$inicioSQL = $fechaInicio . ' 00:00:00';
$finSQL = date('Y-m-d', strtotime($fechaFin . ' +1 day')) . ' 00:00:00';

// Resumen de ventas
$stmt = $conexion->prepare(
    "SELECT
        COUNT(*) AS operaciones,
        COALESCE(SUM(subtotal), 0) AS subtotal,
        COALESCE(SUM(impuesto), 0) AS impuestos,
        COALESCE(SUM(total), 0) AS total,
        COALESCE(SUM(CASE WHEN metodo_pago = 'efectivo' THEN total ELSE 0 END), 0) AS efectivo,
        COALESCE(SUM(CASE WHEN metodo_pago = 'tarjeta' THEN total ELSE 0 END), 0) AS tarjeta,
        COALESCE(SUM(CASE WHEN metodo_pago = 'transferencia' THEN total ELSE 0 END), 0) AS transferencia
     FROM ventas
     WHERE estado = 'completada'
       AND fecha >= ? AND fecha < ?"
);
$stmt->execute([$inicioSQL, $finSQL]);
$resumenVentas = $stmt->fetch();

// Compras del periodo
$stmt = $conexion->prepare(
    "SELECT COUNT(*) AS operaciones,
            COALESCE(SUM(total), 0) AS total
     FROM compras
     WHERE estado = 'registrada'
       AND fecha >= ? AND fecha < ?"
);
$stmt->execute([$inicioSQL, $finSQL]);
$resumenCompras = $stmt->fetch();

// Ventas por día
$stmt = $conexion->prepare(
    "SELECT DATE(fecha) AS dia,
            COUNT(*) AS operaciones,
            SUM(total) AS total
     FROM ventas
     WHERE estado = 'completada'
       AND fecha >= ? AND fecha < ?
     GROUP BY DATE(fecha)
     ORDER BY dia DESC
     LIMIT 15"
);
$stmt->execute([$inicioSQL, $finSQL]);
$ventasPorDia = $stmt->fetchAll();

// Productos más vendidos
$stmt = $conexion->prepare(
    "SELECT dv.nombre_producto,
            SUM(dv.cantidad) AS cantidad,
            SUM(dv.subtotal) AS total
     FROM detalle_ventas dv
     INNER JOIN ventas v ON v.id = dv.venta_id
     WHERE v.estado = 'completada'
       AND v.fecha >= ? AND v.fecha < ?
     GROUP BY dv.producto_id, dv.nombre_producto
     ORDER BY cantidad DESC
     LIMIT 10"
);
$stmt->execute([$inicioSQL, $finSQL]);
$productosVendidos = $stmt->fetchAll();

// Últimos cierres
$stmt = $conexion->query(
    "SELECT c.*, u.nombre AS usuario
     FROM cajas c
     INNER JOIN usuarios u ON u.id = c.usuario_id
     WHERE c.estado = 'cerrada'
     ORDER BY c.fecha_cierre DESC
     LIMIT 8"
);
$ultimosCierres = $stmt->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h3 class="fw-bold mb-1">Caja y reportes</h3>
        <p class="text-muted mb-0">Controla el efectivo y consulta el rendimiento de tu tiendita.</p>
    </div>
    <span class="badge text-bg-light border p-2">
        <?= date('d/m/Y') ?>
    </span>
</div>

<!-- ESTADO DE CAJA -->
<div class="content-card p-3 p-md-4 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h5 class="fw-bold mb-1">Control de caja</h5>
            <p class="text-muted mb-0 small">Apertura, movimientos y cierre de efectivo.</p>
        </div>

        <?php if ($cajaAbierta): ?>
            <span class="badge text-bg-success p-2">
                <i class="bi bi-unlock me-1"></i> Caja abierta
            </span>
        <?php else: ?>
            <span class="badge text-bg-secondary p-2">
                <i class="bi bi-lock me-1"></i> Caja cerrada
            </span>
        <?php endif; ?>
    </div>

    <?php if (!$cajaAbierta): ?>

        <div class="row align-items-center g-3">
            <div class="col-md-7">
                <h6 class="fw-bold">La caja está cerrada</h6>
                <p class="text-muted mb-0">
                    Registra el efectivo inicial para comenzar a operar.
                </p>
            </div>

            <div class="col-md-5">
                <label class="form-label fw-semibold">Efectivo inicial (MXN)</label>
                <div class="input-group">
                    <span class="input-group-text">$</span>
                    <input type="number" id="montoInicial"
                           class="form-control" min="0" step="0.01"
                           placeholder="Ej. 500.00">
                    <button class="btn btn-tienda" onclick="abrirCaja()">
                        Abrir caja
                    </button>
                </div>
            </div>
        </div>

    <?php else: ?>

        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-lg-3">
                <div class="stat-card p-3">
                    <div class="stat-label">Efectivo inicial</div>
                    <div class="stat-value">
                        <?= dineroCaja($cajaAbierta['monto_inicial']) ?>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-lg-3">
                <div class="stat-card p-3">
                    <div class="stat-label">Ingresos registrados</div>
                    <div class="stat-value text-success">
                        <?= dineroCaja($movimientos['ingresos']) ?>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-lg-3">
                <div class="stat-card p-3">
                    <div class="stat-label">Gastos y retiros</div>
                    <div class="stat-value text-danger">
                        <?= dineroCaja($movimientos['gastos']) ?>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-lg-3">
                <div class="stat-card p-3">
                    <div class="stat-label">Efectivo esperado</div>
                    <div class="stat-value">
                        <?= dineroCaja($efectivoEsperado) ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="small text-muted mb-3">
            Caja #<?= (int)$cajaAbierta['id'] ?> ·
            Apertura: <?= date('d/m/Y H:i', strtotime($cajaAbierta['fecha_apertura'])) ?> ·
            Responsable: <?= e($cajaAbierta['usuario']) ?>
        </div>

        <div class="row g-3">
            <div class="col-lg-7">
                <h6 class="fw-bold mb-3">Registrar movimiento</h6>

                <div class="row g-2">
                    <div class="col-sm-4">
                        <label class="form-label">Tipo</label>
                        <select class="form-select" id="tipoMovimiento">
                            <option value="ingreso">Ingreso</option>
                            <option value="gasto">Gasto / retiro</option>
                        </select>
                    </div>

                    <div class="col-sm-4">
                        <label class="form-label">Monto</label>
                        <input type="number" class="form-control"
                               id="montoMovimiento" min="0.01" step="0.01"
                               placeholder="0.00">
                    </div>

                    <div class="col-sm-4">
                        <label class="form-label">Concepto</label>
                        <input type="text" class="form-control"
                               id="conceptoMovimiento"
                               maxlength="150"
                               placeholder="Ej. Cambio">
                    </div>

                    <div class="col-12">
                        <button class="btn btn-tienda"
                                onclick="registrarMovimiento()">
                            <i class="bi bi-plus-circle me-1"></i>
                            Guardar movimiento
                        </button>
                    </div>
                </div>
            </div>

            <div class="col-lg-5">
                <h6 class="fw-bold mb-3">Cerrar caja</h6>
                <p class="small text-muted">
                    Cuenta el efectivo físico y escribe el total. El sistema calculará la diferencia.
                </p>

                <label class="form-label">Efectivo contado (MXN)</label>
                <div class="input-group">
                    <span class="input-group-text">$</span>
                    <input type="number" id="montoReal"
                           class="form-control" min="0" step="0.01"
                           placeholder="0.00">
                    <button class="btn btn-danger" onclick="cerrarCaja()">
                        Cerrar
                    </button>
                </div>
            </div>
        </div>

        <hr>

        <h6 class="fw-bold mb-3">Movimientos recientes</h6>

        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Concepto</th>
                        <th>Usuario</th>
                        <th>Tipo</th>
                        <th class="text-end">Monto</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($movimientosRecientes as $m): ?>
                        <tr>
                            <td><?= date('d/m H:i', strtotime($m['fecha'])) ?></td>
                            <td><?= e($m['concepto']) ?></td>
                            <td><?= e($m['usuario']) ?></td>
                            <td>
                                <?php if ($m['tipo'] === 'ingreso'): ?>
                                    <span class="badge text-bg-success">Ingreso</span>
                                <?php else: ?>
                                    <span class="badge text-bg-danger">Gasto</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end fw-bold">
                                <?= dineroCaja($m['monto']) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$movimientosRecientes): ?>
                        <tr>
                            <td colspan="5" class="text-center text-muted py-3">
                                Todavía no hay movimientos manuales registrados.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php endif; ?>
</div>

<!-- REPORTES -->
<div class="content-card p-3 p-md-4 mb-4">
    <div class="mb-3">
        <h5 class="fw-bold mb-1">Reportes del negocio</h5>
        <p class="text-muted small mb-0">
            Consulta ventas, compras y productos vendidos por periodo.
        </p>
    </div>

    <form method="GET" class="row g-2 align-items-end mb-4">
        <div class="col-sm-5 col-md-4">
            <label class="form-label">Desde</label>
            <input type="date" name="desde" class="form-control"
                   value="<?= e($fechaInicio) ?>">
        </div>

        <div class="col-sm-5 col-md-4">
            <label class="form-label">Hasta</label>
            <input type="date" name="hasta" class="form-control"
                   value="<?= e($fechaFin) ?>">
        </div>

        <div class="col-sm-2 col-md-4">
            <button class="btn btn-tienda w-100">
                <i class="bi bi-search me-1"></i> Consultar
            </button>
        </div>
    </form>

    <div class="small text-muted mb-3">
        Periodo: <?= date('d/m/Y', strtotime($fechaInicio)) ?>
        al <?= date('d/m/Y', strtotime($fechaFin)) ?>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3">
            <div class="stat-card p-3">
                <div class="stat-label">Ventas realizadas</div>
                <div class="stat-value">
                    <?= (int)$resumenVentas['operaciones'] ?>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-xl-3">
            <div class="stat-card p-3">
                <div class="stat-label">Total vendido</div>
                <div class="stat-value text-success">
                    <?= dineroCaja($resumenVentas['total']) ?>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-xl-3">
            <div class="stat-card p-3">
                <div class="stat-label">Compras realizadas</div>
                <div class="stat-value">
                    <?= (int)$resumenCompras['operaciones'] ?>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-xl-3">
            <div class="stat-card p-3">
                <div class="stat-label">Total comprado</div>
                <div class="stat-value">
                    <?= dineroCaja($resumenCompras['total']) ?>
                </div>
            </div>
        </div>
    </div>

    <h6 class="fw-bold mb-3">Ventas por método de pago</h6>

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="p-3 rounded border bg-light">
                <div class="text-muted small">Efectivo</div>
                <div class="fs-5 fw-bold">
                    <?= dineroCaja($resumenVentas['efectivo']) ?>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="p-3 rounded border bg-light">
                <div class="text-muted small">Tarjeta</div>
                <div class="fs-5 fw-bold">
                    <?= dineroCaja($resumenVentas['tarjeta']) ?>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="p-3 rounded border bg-light">
                <div class="text-muted small">Transferencia</div>
                <div class="fs-5 fw-bold">
                    <?= dineroCaja($resumenVentas['transferencia']) ?>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <h6 class="fw-bold mb-3">Ventas por día</h6>

            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Fecha</th>
                            <th>Operaciones</th>
                            <th class="text-end">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ventasPorDia as $v): ?>
                            <tr>
                                <td><?= date('d/m/Y', strtotime($v['dia'])) ?></td>
                                <td><?= (int)$v['operaciones'] ?></td>
                                <td class="text-end fw-bold">
                                    <?= dineroCaja($v['total']) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$ventasPorDia): ?>
                            <tr>
                                <td colspan="3" class="text-center text-muted">
                                    No hay ventas en este periodo.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="col-lg-6">
            <h6 class="fw-bold mb-3">Productos más vendidos</h6>

            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th>Cantidad</th>
                            <th class="text-end">Importe</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($productosVendidos as $p): ?>
                            <tr>
                                <td><?= e($p['nombre_producto']) ?></td>
                                <td><?= number_format((float)$p['cantidad'], 3) ?></td>
                                <td class="text-end fw-bold">
                                    <?= dineroCaja($p['total']) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$productosVendidos): ?>
                            <tr>
                                <td colspan="3" class="text-center text-muted">
                                    No hay productos vendidos en este periodo.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- HISTORIAL DE CIERRES -->
<div class="content-card p-3 p-md-4">
    <h5 class="fw-bold mb-3">Últimos cierres de caja</h5>

    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Caja</th>
                    <th>Responsable</th>
                    <th>Apertura</th>
                    <th>Cierre</th>
                    <th>Esperado</th>
                    <th>Real</th>
                    <th>Diferencia</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($ultimosCierres as $c): ?>
                    <tr>
                        <td>#<?= (int)$c['id'] ?></td>
                        <td><?= e($c['usuario']) ?></td>
                        <td><?= date('d/m/Y H:i', strtotime($c['fecha_apertura'])) ?></td>
                        <td><?= $c['fecha_cierre'] ? date('d/m/Y H:i', strtotime($c['fecha_cierre'])) : '—' ?></td>
                        <td><?= dineroCaja($c['monto_esperado']) ?></td>
                        <td><?= dineroCaja($c['monto_real']) ?></td>
                        <td class="fw-bold <?= (float)$c['diferencia'] < 0 ? 'text-danger' : ((float)$c['diferencia'] > 0 ? 'text-success' : '') ?>">
                            <?= dineroCaja($c['diferencia']) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php if (!$ultimosCierres): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-3">
                            Todavía no hay cierres registrados.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const csrfCaja = <?= json_encode(tokenCSRF()) ?>;

async function enviarAccionCaja(datos) {
    datos.append('csrf', csrfCaja);

    const respuesta = await fetch(window.location.pathname + window.location.search, {
        method: 'POST',
        body: datos
    });

    const resultado = await respuesta.json();

    if (!respuesta.ok || !resultado.ok) {
        throw new Error(resultado.mensaje || 'No se pudo completar la operación.');
    }

    alert(resultado.mensaje);
    window.location.reload();
}

async function abrirCaja() {
    const monto = document.getElementById('montoInicial').value;

    if (monto === '' || !Number.isFinite(Number(monto)) || Number(monto) < 0) {
        alert('Ingresa un monto inicial válido.');
        return;
    }

    const datos = new FormData();
    datos.append('accion', 'abrir');
    datos.append('monto_inicial', monto);

    try {
        await enviarAccionCaja(datos);
    } catch (error) {
        alert(error.message);
    }
}

async function registrarMovimiento() {
    const tipo = document.getElementById('tipoMovimiento').value;
    const monto = document.getElementById('montoMovimiento').value;
    const concepto = document.getElementById('conceptoMovimiento').value.trim();

    if (!concepto || monto === '' ||
        !Number.isFinite(Number(monto)) || Number(monto) <= 0) {
        alert('Completa el concepto y escribe un monto válido.');
        return;
    }

    const datos = new FormData();
    datos.append('accion', 'movimiento');
    datos.append('tipo', tipo);
    datos.append('monto', monto);
    datos.append('concepto', concepto);

    try {
        await enviarAccionCaja(datos);
    } catch (error) {
        alert(error.message);
    }
}

async function cerrarCaja() {
    const monto = document.getElementById('montoReal').value;

    if (monto === '' || !Number.isFinite(Number(monto)) || Number(monto) < 0) {
        alert('Ingresa el efectivo contado.');
        return;
    }

    if (!confirm('¿Seguro que deseas cerrar la caja? Esta acción no se puede deshacer desde esta pantalla.')) {
        return;
    }

    const datos = new FormData();
    datos.append('accion', 'cerrar');
    datos.append('monto_real', monto);

    try {
        await enviarAccionCaja(datos);
    } catch (error) {
        alert(error.message);
    }
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
