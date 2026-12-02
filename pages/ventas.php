<?php
require_once __DIR__ . '/../includes/auth.php';
requerirRol(['admin', 'cajero']);

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('America/Mexico_City');

/* =========================================
   PROCESAR UNA VENTA
========================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['accion'] ?? '') === 'procesar_venta') {

    header('Content-Type: application/json; charset=utf-8');

    try {
        if (!verificarToken()) {
            throw new RuntimeException('La sesión expiró. Recarga la página.');
        }

        $productosJson = $_POST['productos'] ?? '';
        $productosRecibidos = json_decode($productosJson, true);

        if (!is_array($productosRecibidos) || count($productosRecibidos) === 0) {
            throw new RuntimeException('Agrega al menos un producto al carrito.');
        }

        $metodoPago = $_POST['metodo_pago'] ?? '';

        if (!in_array($metodoPago, ['efectivo', 'tarjeta', 'transferencia'], true)) {
            throw new RuntimeException('Selecciona un método de pago válido.');
        }

        $recibido = filter_var(
            $_POST['recibido'] ?? null,
            FILTER_VALIDATE_FLOAT
        );

        if ($recibido === false || $recibido < 0) {
            throw new RuntimeException('La cantidad recibida no es válida.');
        }

        // Consolidar productos repetidos y validar cantidades.
        $cantidades = [];

        foreach ($productosRecibidos as $item) {
            $id = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
            $cantidad = filter_var($item['cantidad'] ?? null, FILTER_VALIDATE_FLOAT);

            if (!$id || $cantidad === false || $cantidad <= 0) {
                throw new RuntimeException('Hay un producto o cantidad no válida.');
            }

            $cantidades[$id] = ($cantidades[$id] ?? 0) + $cantidad;
        }

        if (count($cantidades) > 100) {
            throw new RuntimeException('La venta supera el límite de 100 productos diferentes.');
        }

        $usuarioId = (int)$_SESSION['usuario']['id'];

        $conexion->beginTransaction();

        $detalles = [];
        $subtotal = 0;
        $impuestoTotal = 0;

        // Consultar y bloquear productos para evitar ventas simultáneas
        // que consuman más existencias de las disponibles.
        foreach ($cantidades as $productoId => $cantidad) {
            $stmt = $conexion->prepare(
                "SELECT id, nombre, precio_venta, existencia, impuesto, unidad
                 FROM productos
                 WHERE id = ? AND activo = 1
                 FOR UPDATE"
            );
            $stmt->execute([$productoId]);
            $producto = $stmt->fetch();

            if (!$producto) {
                throw new RuntimeException('Uno de los productos ya no está disponible.');
            }

            $existenciaAnterior = (float)$producto['existencia'];

            if ($cantidad > $existenciaAnterior + 0.000001) {
                throw new RuntimeException(
                    'No hay suficiente existencia de ' . $producto['nombre'] .
                    '. Disponible: ' . $existenciaAnterior . ' ' . $producto['unidad']
                );
            }

            $precio = (float)$producto['precio_venta'];
            $tasaImpuesto = (float)$producto['impuesto'];

            $importe = round($cantidad * $precio, 2);
            $impuestoLinea = round($importe * $tasaImpuesto / 100, 2);

            $subtotal += $importe;
            $impuestoTotal += $impuestoLinea;

            $detalles[] = [
                'id' => (int)$producto['id'],
                'nombre' => $producto['nombre'],
                'cantidad' => $cantidad,
                'precio' => $precio,
                'impuesto' => $tasaImpuesto,
                'subtotal' => $importe,
                'existencia_anterior' => $existenciaAnterior,
                'existencia_nueva' => round($existenciaAnterior - $cantidad, 3)
            ];
        }

        $subtotal = round($subtotal, 2);
        $impuestoTotal = round($impuestoTotal, 2);
        $total = round($subtotal + $impuestoTotal, 2);

        if ($metodoPago === 'efectivo') {
            if ($recibido < $total) {
                throw new RuntimeException('El efectivo recibido no alcanza para cubrir la venta.');
            }

            $cambio = round($recibido - $total, 2);
        } else {
            // En tarjeta y transferencia se registra el importe exacto.
            $recibido = $total;
            $cambio = 0;
        }

        // Crear encabezado de venta.
        $stmt = $conexion->prepare(
            "INSERT INTO ventas
            (usuario_id, subtotal, impuesto, total, metodo_pago,
             recibido, cambio, estado)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'completada')"
        );

        $stmt->execute([
            $usuarioId,
            $subtotal,
            $impuestoTotal,
            $total,
            $metodoPago,
            $recibido,
            $cambio
        ]);

        $ventaId = (int)$conexion->lastInsertId();

        // Guardar detalles y actualizar inventario.
        foreach ($detalles as $detalle) {
            $stmt = $conexion->prepare(
                "INSERT INTO detalle_ventas
                (venta_id, producto_id, nombre_producto, cantidad,
                 precio_unitario, impuesto, subtotal)
                VALUES (?, ?, ?, ?, ?, ?, ?)"
            );

            $stmt->execute([
                $ventaId,
                $detalle['id'],
                $detalle['nombre'],
                $detalle['cantidad'],
                $detalle['precio'],
                $detalle['impuesto'],
                $detalle['subtotal']
            ]);

            $stmt = $conexion->prepare(
                "UPDATE productos SET existencia = ? WHERE id = ?"
            );

            $stmt->execute([
                $detalle['existencia_nueva'],
                $detalle['id']
            ]);

            $stmt = $conexion->prepare(
                "INSERT INTO movimientos_inventario
                (producto_id, usuario_id, tipo, cantidad,
                 existencia_anterior, existencia_nueva, observaciones)
                VALUES (?, ?, 'venta', ?, ?, ?, ?)"
            );

            $stmt->execute([
                $detalle['id'],
                $usuarioId,
                $detalle['cantidad'],
                $detalle['existencia_anterior'],
                $detalle['existencia_nueva'],
                'Venta #' . $ventaId
            ]);
        }

        // Si hay una caja abierta, registrar únicamente el efectivo
        // como entrada de dinero físico.
        if ($metodoPago === 'efectivo') {
            $stmt = $conexion->query(
                "SELECT id FROM cajas
                 WHERE estado = 'abierta'
                 ORDER BY id DESC
                 LIMIT 1
                 FOR UPDATE"
            );

            $caja = $stmt->fetch();

            if ($caja) {
                $stmt = $conexion->prepare(
                    "INSERT INTO movimientos_caja
                    (caja_id, usuario_id, tipo, concepto, monto)
                    VALUES (?, ?, 'ingreso', ?, ?)"
                );

                $stmt->execute([
                    $caja['id'],
                    $usuarioId,
                    'Venta #' . $ventaId,
                    $total
                ]);
            }
        }

        $conexion->commit();

        echo json_encode([
            'success' => true,
            'mensaje' => 'Venta registrada correctamente.',
            'venta_id' => $ventaId,
            'total' => $total,
            'cambio' => $cambio
        ]);

    } catch (Throwable $e) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        http_response_code(400);

        echo json_encode([
            'success' => false,
            'mensaje' => $e instanceof PDOException
                ? 'No se pudo registrar la venta. Revisa la base de datos e intenta nuevamente.'
                : $e->getMessage()
        ]);
    }

    exit;
}

/* =========================================
   CATÁLOGO DE PRODUCTOS
========================================= */
$stmt = $conexion->query(
    "SELECT id, nombre, codigo_barras, precio_venta,
            existencia, unidad, impuesto, imagen
     FROM productos
     WHERE activo = 1
     ORDER BY nombre"
);

$productos = $stmt->fetchAll();

/* =========================================
   ÚLTIMAS VENTAS
========================================= */
$stmt = $conexion->query(
    "SELECT v.id, v.fecha, v.total, v.metodo_pago,
            v.estado, u.nombre AS vendedor
     FROM ventas v
     INNER JOIN usuarios u ON u.id = v.usuario_id
     ORDER BY v.id DESC
     LIMIT 10"
);

$ventasRecientes = $stmt->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <h2 class="fw-bold mb-1">Punto de venta</h2>
            <p class="text-muted mb-0">Registra las compras de tus clientes.</p>
        </div>
        <span class="badge bg-success fs-6">Caja de ventas</span>
    </div>

    <div class="row g-4">

        <!-- CATÁLOGO -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3">
                    <h5 class="fw-bold mb-0">Productos disponibles</h5>
                </div>

                <div class="card-body">
                    <input type="search" id="buscarProducto"
                           class="form-control mb-3"
                           placeholder="Buscar por nombre o código de barras...">

                    <div class="row g-3" id="catalogoProductos">

                        <?php foreach ($productos as $p): ?>
                            <?php $agotado = (float)$p['existencia'] <= 0; ?>

                            <div class="col-sm-6 col-xl-4 producto-card"
                                 data-nombre="<?= e(mb_strtolower($p['nombre'])) ?>"
                                 data-codigo="<?= e(mb_strtolower($p['codigo_barras'] ?? '')) ?>">

                                <div class="card h-100 border shadow-sm">
                                    <div class="card-body">
                                        <?php if ($p['imagen']): ?>
                                            <img src="../<?= e($p['imagen']) ?>"
                                                 alt=""
                                                 class="img-fluid rounded mb-2"
                                                 style="height:90px;width:100%;object-fit:contain;">
                                        <?php else: ?>
                                            <div class="bg-light rounded d-flex justify-content-center align-items-center mb-2"
                                                 style="height:90px;">
                                                <i class="bi bi-box-seam fs-1 text-secondary"></i>
                                            </div>
                                        <?php endif; ?>

                                        <h6 class="fw-bold mb-1"><?= e($p['nombre']) ?></h6>

                                        <div class="text-success fw-bold mb-1">
                                            $<?= number_format((float)$p['precio_venta'], 2) ?>
                                        </div>

                                        <small class="text-muted d-block mb-2">
                                            Existencia:
                                            <?= number_format((float)$p['existencia'], 3) ?>
                                            <?= e($p['unidad']) ?>
                                        </small>

                                        <button type="button"
                                                class="btn btn-sm btn-success w-100 agregar-producto"
                                                data-id="<?= (int)$p['id'] ?>"
                                                <?= $agotado ? 'disabled' : '' ?>>
                                            <i class="bi bi-plus-lg me-1"></i>
                                            <?= $agotado ? 'Agotado' : 'Agregar' ?>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>

                        <?php if (!$productos): ?>
                            <div class="col-12 text-center text-muted py-4">
                                Todavía no hay productos registrados.
                            </div>
                        <?php endif; ?>

                    </div>
                    <div id="sinResultados" class="text-center text-muted py-4 d-none">
                        No se encontraron productos.
                    </div>
                </div>
            </div>
        </div>

        <!-- CARRITO -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3 d-flex justify-content-between">
                    <h5 class="fw-bold mb-0">
                        <i class="bi bi-cart3 me-2"></i>Carrito
                    </h5>
                    <button type="button" class="btn btn-sm btn-outline-danger"
                            id="vaciarCarrito">
                        Vaciar
                    </button>
                </div>

                <div class="card-body">
                    <div id="carritoVacio" class="text-center text-muted py-4">
                        <i class="bi bi-cart-x fs-1 d-block mb-2"></i>
                        Agrega productos para comenzar.
                    </div>

                    <div class="table-responsive">
                        <table class="table align-middle" id="tablaCarrito">
                            <thead>
                                <tr>
                                    <th>Producto</th>
                                    <th style="width:90px;">Cantidad</th>
                                    <th>Importe</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="contenidoCarrito"></tbody>
                        </table>
                    </div>

                    <hr>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Subtotal</span>
                        <strong id="subtotal">$0.00</strong>
                    </div>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Impuestos</span>
                        <strong id="impuestos">$0.00</strong>
                    </div>

                    <div class="d-flex justify-content-between fs-4 fw-bold">
                        <span>Total</span>
                        <span class="text-success" id="total">$0.00</span>
                    </div>

                    <hr>

                    <form id="formVenta">
                        <input type="hidden" name="csrf_token"
                               value="<?= e(tokenCSRF()) ?>">
                        <input type="hidden" name="accion" value="procesar_venta">
                        <input type="hidden" name="productos" id="productosJson">

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Método de pago</label>
                            <select name="metodo_pago" id="metodoPago"
                                    class="form-select" required>
                                <option value="efectivo">Efectivo</option>
                                <option value="tarjeta">Tarjeta</option>
                                <option value="transferencia">Transferencia</option>
                            </select>
                        </div>

                        <div class="mb-3" id="campoRecibido">
                            <label class="form-label fw-semibold">Efectivo recibido</label>
                            <input type="number" name="recibido" id="recibido"
                                   class="form-control" min="0" step="0.01"
                                   placeholder="0.00">
                        </div>

                        <div class="d-flex justify-content-between mb-3">
                            <span>Cambio</span>
                            <strong class="text-success" id="cambio">$0.00</strong>
                        </div>

                        <button type="submit" id="btnCobrar"
                                class="btn btn-success btn-lg w-100">
                            <i class="bi bi-cash-coin me-2"></i>
                            Confirmar venta
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- HISTORIAL -->
    <div class="card border-0 shadow-sm mt-4">
        <div class="card-header bg-white py-3">
            <h5 class="fw-bold mb-0">Últimas ventas</h5>
        </div>

        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th>Folio</th>
                            <th>Fecha</th>
                            <th>Vendedor</th>
                            <th>Pago</th>
                            <th>Total</th>
                            <th>Estado</th>
                            <th>Ticket</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$ventasRecientes): ?>
                            <tr>
                                <td colspan="7" class="text-center text-muted py-3">
                                    Todavía no hay ventas registradas.
                                </td>
                            </tr>
                        <?php endif; ?>

                        <?php foreach ($ventasRecientes as $v): ?>
                            <tr>
                                <td>#<?= (int)$v['id'] ?></td>
                                <td><?= date('d/m/Y H:i', strtotime($v['fecha'])) ?></td>
                                <td><?= e($v['vendedor']) ?></td>
                                <td><?= e(ucfirst($v['metodo_pago'])) ?></td>
                                <td class="fw-bold">
                                    $<?= number_format((float)$v['total'], 2) ?>
                                </td>
                                <td>
                                    <?php if ($v['estado'] === 'completada'): ?>
                                        <span class="badge bg-success">Completada</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger">Cancelada</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a class="btn btn-sm btn-outline-secondary"
                                       target="_blank"
                                       href="ticket.php?id=<?= (int)$v['id'] ?>">
                                        <i class="bi bi-printer"></i>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div>

<script>
const productosDisponibles = <?= json_encode(
    $productos,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?>;

const carrito = new Map();

const formatoDinero = cantidad =>
    '$' + Number(cantidad).toFixed(2);

const buscarProducto = document.getElementById('buscarProducto');
const catalogo = document.getElementById('catalogoProductos');
const sinResultados = document.getElementById('sinResultados');

function obtenerProducto(id) {
    return productosDisponibles.find(p => Number(p.id) === Number(id));
}

function agregarProducto(id) {
    const producto = obtenerProducto(id);

    if (!producto || Number(producto.existencia) <= 0) return;

    if (carrito.has(Number(id))) {
        const item = carrito.get(Number(id));
        const nuevaCantidad = item.cantidad + 1;

        if (nuevaCantidad > Number(producto.existencia)) {
            alert('No hay suficiente existencia de este producto.');
            return;
        }

        item.cantidad = nuevaCantidad;
    } else {
        carrito.set(Number(id), {
            producto,
            cantidad: 1
        });
    }

    renderCarrito();
}

function cambiarCantidad(id, cantidad) {
    const item = carrito.get(Number(id));

    if (!item) return;

    cantidad = Number(cantidad);

    if (!Number.isFinite(cantidad) || cantidad <= 0) {
        carrito.delete(Number(id));
    } else if (cantidad > Number(item.producto.existencia)) {
        alert('La cantidad supera la existencia disponible.');
        item.cantidad = Number(item.producto.existencia);
    } else {
        item.cantidad = cantidad;
    }

    renderCarrito();
}

function quitarProducto(id) {
    carrito.delete(Number(id));
    renderCarrito();
}

function calcularTotales() {
    let subtotal = 0;
    let impuestos = 0;

    for (const item of carrito.values()) {
        const importe = item.cantidad * Number(item.producto.precio_venta);
        subtotal += importe;
        impuestos += importe * Number(item.producto.impuesto) / 100;
    }

    subtotal = Math.round((subtotal + Number.EPSILON) * 100) / 100;
    impuestos = Math.round((impuestos + Number.EPSILON) * 100) / 100;

    return {
        subtotal,
        impuestos,
        total: Math.round((subtotal + impuestos + Number.EPSILON) * 100) / 100
    };
}

function actualizarCambio() {
    const totales = calcularTotales();
    const recibido = Number(document.getElementById('recibido').value || 0);
    const cambio = Math.max(0, recibido - totales.total);

    document.getElementById('cambio').textContent = formatoDinero(cambio);
}

function renderCarrito() {
    const tbody = document.getElementById('contenidoCarrito');
    tbody.innerHTML = '';

    document.getElementById('carritoVacio').classList.toggle('d-none', carrito.size > 0);
    document.getElementById('tablaCarrito').classList.toggle('d-none', carrito.size === 0);

    for (const [id, item] of carrito.entries()) {
        const tr = document.createElement('tr');

        const nombre = document.createElement('td');
        const nombreStrong = document.createElement('strong');
        nombreStrong.textContent = item.producto.nombre;
        nombre.appendChild(nombreStrong);

        const precio = document.createElement('div');
        precio.className = 'small text-muted';
        precio.textContent = formatoDinero(item.producto.precio_venta);
        nombre.appendChild(precio);

        const cantidad = document.createElement('td');
        const input = document.createElement('input');
        input.type = 'number';
        input.min = '1';
        input.step = '1';
        input.max = item.producto.existencia;
        input.value = item.cantidad;
        input.className = 'form-control form-control-sm';
        input.addEventListener('change', () => cambiarCantidad(id, input.value));
        cantidad.appendChild(input);

        const importe = document.createElement('td');
        importe.textContent = formatoDinero(
            item.cantidad * Number(item.producto.precio_venta)
        );

        const acciones = document.createElement('td');
        const quitar = document.createElement('button');
        quitar.type = 'button';
        quitar.className = 'btn btn-sm btn-outline-danger';
        quitar.innerHTML = '<i class="bi bi-x-lg"></i>';
        quitar.addEventListener('click', () => quitarProducto(id));
        acciones.appendChild(quitar);

        tr.append(nombre, cantidad, importe, acciones);
        tbody.appendChild(tr);
    }

    const totales = calcularTotales();

    document.getElementById('subtotal').textContent = formatoDinero(totales.subtotal);
    document.getElementById('impuestos').textContent = formatoDinero(totales.impuestos);
    document.getElementById('total').textContent = formatoDinero(totales.total);

    document.getElementById('productosJson').value = JSON.stringify(
        Array.from(carrito.entries()).map(([id, item]) => ({
            id,
            cantidad: item.cantidad
        }))
    );

    actualizarCambio();
}

document.querySelectorAll('.agregar-producto').forEach(boton => {
    boton.addEventListener('click', () => agregarProducto(boton.dataset.id));
});

buscarProducto.addEventListener('input', () => {
    const texto = buscarProducto.value
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();

    let encontrados = 0;

    document.querySelectorAll('.producto-card').forEach(card => {
        const nombre = (card.dataset.nombre || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase();

        const codigo = (card.dataset.codigo || '')
            .toLowerCase()
            .trim();

        const coincide = nombre.includes(texto) || codigo.includes(texto);

        card.classList.toggle('d-none', !coincide);

        if (coincide) encontrados++;
    });

    sinResultados.classList.toggle('d-none', encontrados > 0);
});

document.getElementById('vaciarCarrito').addEventListener('click', () => {
    carrito.clear();
    renderCarrito();
});

document.getElementById('recibido').addEventListener('input', actualizarCambio);

document.getElementById('metodoPago').addEventListener('change', () => {
    const efectivo = document.getElementById('metodoPago').value === 'efectivo';
    document.getElementById('campoRecibido').classList.toggle('d-none', !efectivo);
    document.getElementById('recibido').required = efectivo;
    actualizarCambio();
});

document.getElementById('formVenta').addEventListener('submit', async event => {
    event.preventDefault();

    if (carrito.size === 0) {
        alert('Agrega productos al carrito.');
        return;
    }

    const totales = calcularTotales();
    const metodo = document.getElementById('metodoPago').value;
    const recibido = Number(document.getElementById('recibido').value || 0);

    if (metodo === 'efectivo' && recibido < totales.total) {
        alert('El efectivo recibido no alcanza para cubrir la venta.');
        return;
    }

    if (!confirm('¿Confirmar la venta por ' + formatoDinero(totales.total) + '?')) {
        return;
    }

    const boton = document.getElementById('btnCobrar');
    boton.disabled = true;
    boton.textContent = 'Registrando venta...';

    try {
        const datos = new FormData(event.target);

        const respuesta = await fetch('ventas.php', {
            method: 'POST',
            body: datos
        });

        const resultado = await respuesta.json();

        if (!respuesta.ok || !resultado.success) {
            throw new Error(resultado.mensaje || 'No se pudo registrar la venta.');
        }

        alert(
            '¡Venta registrada!\n' +
            'Folio: #' + resultado.venta_id + '\n' +
            'Total: ' + formatoDinero(resultado.total) + '\n' +
            'Cambio: ' + formatoDinero(resultado.cambio)
        );

        window.location.href = 'ticket.php?id=' + resultado.venta_id;

    } catch (error) {
        alert(error.message);
        boton.disabled = false;
        boton.innerHTML = '<i class="bi bi-cash-coin me-2"></i> Confirmar venta';
    }
});

renderCarrito();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
