
<?php
require_once __DIR__ . '/../includes/auth.php';
requerirLogin();
require_once __DIR__ . '/../config/database.php';

$usuarioId = (int)($_SESSION['usuario']['id'] ?? $_SESSION['usuario_id'] ?? 0);

if ($usuarioId <= 0) {
    exit('No se pudo identificar al usuario de la sesión.');
}

$mensaje = '';
$error = '';

function responderCompra($ok, $mensaje, $codigo = 200) {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => $ok,
        'mensaje' => $mensaje
    ]);
    exit;
}

// Registrar compra
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'registrar') {
    try {
        verificarToken($_POST['csrf'] ?? '');

        $proveedorId = (int)($_POST['proveedor_id'] ?? 0);
        $detalles = json_decode($_POST['detalles'] ?? '[]', true);

        if (!is_array($detalles) || count($detalles) === 0) {
            responderCompra(false, 'Agrega al menos un producto.');
        }

        if ($proveedorId > 0) {
            $stmt = $conexion->prepare("SELECT id FROM proveedores WHERE id = ?");
            $stmt->execute([$proveedorId]);

            if (!$stmt->fetch()) {
                responderCompra(false, 'El proveedor seleccionado no existe.');
            }
        } else {
            $proveedorId = null;
        }

        $conexion->beginTransaction();

        $productosCompra = [];
        $subtotal = 0;

        foreach ($detalles as $detalle) {
            $productoId = (int)($detalle['id'] ?? 0);
            $cantidad = (float)($detalle['cantidad'] ?? 0);
            $precio = (float)($detalle['precio'] ?? -1);

            if ($productoId <= 0 || !is_finite($cantidad) ||
                !is_finite($precio) || $cantidad <= 0 || $precio < 0) {
                throw new Exception('Hay productos con cantidades o precios inválidos.');
            }

            $stmt = $conexion->prepare(
                "SELECT id, nombre, existencia
                 FROM productos
                 WHERE id = ? AND activo = 1
                 FOR UPDATE"
            );
            $stmt->execute([$productoId]);
            $producto = $stmt->fetch();

            if (!$producto) {
                throw new Exception('Uno de los productos ya no está disponible.');
            }

            $importe = round($cantidad * $precio, 2);
            $subtotal += $importe;

            if (!isset($productosCompra[$productoId])) {
                $productosCompra[$productoId] = [
                    'producto' => $producto,
                    'cantidad' => 0,
                    'precio' => $precio
                ];
            }

            // Consolidar productos repetidos.
            $productosCompra[$productoId]['cantidad'] += $cantidad;
            $productosCompra[$productoId]['precio'] = $precio;
        }

        $subtotal = 0;

        foreach ($productosCompra as $item) {
            $subtotal += round($item['cantidad'] * $item['precio'], 2);
        }

        $subtotal = round($subtotal, 2);

        $stmt = $conexion->prepare(
            "INSERT INTO compras (proveedor_id, usuario_id, subtotal, total)
             VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$proveedorId, $usuarioId, $subtotal, $subtotal]);

        $compraId = (int)$conexion->lastInsertId();

        foreach ($productosCompra as $productoId => $item) {
            $producto = $item['producto'];
            $cantidad = $item['cantidad'];
            $precio = $item['precio'];

            $existenciaAnterior = (float)$producto['existencia'];
            $existenciaNueva = $existenciaAnterior + $cantidad;
            $importe = round($cantidad * $precio, 2);

            $stmt = $conexion->prepare(
                "INSERT INTO detalle_compras
                 (compra_id, producto_id, cantidad, precio_compra, subtotal)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $compraId,
                $productoId,
                $cantidad,
                $precio,
                $importe
            ]);

            $stmt = $conexion->prepare(
                "UPDATE productos
                 SET existencia = ?, precio_compra = ?
                 WHERE id = ?"
            );
            $stmt->execute([$existenciaNueva, $precio, $productoId]);

            $stmt = $conexion->prepare(
                "INSERT INTO movimientos_inventario
                 (producto_id, usuario_id, tipo, cantidad,
                  existencia_anterior, existencia_nueva, observaciones)
                 VALUES (?, ?, 'compra', ?, ?, ?, ?)"
            );
            $stmt->execute([
                $productoId,
                $usuarioId,
                $cantidad,
                $existenciaAnterior,
                $existenciaNueva,
                'Compra #' . $compraId
            ]);
        }

        $conexion->commit();

        responderCompra(true, 'Compra registrada correctamente. Folio #' . $compraId);

    } catch (Throwable $e) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        if ($e instanceof PDOException) {
            error_log($e->getMessage());
            responderCompra(false, 'No se pudo registrar la compra. Revisa los datos e inténtalo de nuevo.');
        }

        responderCompra(false, $e->getMessage());
    }
}

// Datos para mostrar
$stmt = $conexion->query(
    "SELECT id, nombre, telefono
     FROM proveedores
     ORDER BY nombre"
);
$proveedores = $stmt->fetchAll();

$stmt = $conexion->query(
    "SELECT id, nombre, codigo_barras, unidad, precio_compra, existencia
     FROM productos
     WHERE activo = 1
     ORDER BY nombre"
);
$productos = $stmt->fetchAll();

$stmt = $conexion->query(
    "SELECT c.id, c.fecha, c.subtotal, c.total, c.estado,
            p.nombre AS proveedor,
            u.nombre AS usuario,
            COUNT(d.id) AS cantidad_productos
     FROM compras c
     LEFT JOIN proveedores p ON p.id = c.proveedor_id
     INNER JOIN usuarios u ON u.id = c.usuario_id
     LEFT JOIN detalle_compras d ON d.compra_id = c.id
     GROUP BY c.id, c.fecha, c.subtotal, c.total, c.estado,
              p.nombre, u.nombre
     ORDER BY c.fecha DESC
     LIMIT 50"
);
$historial = $stmt->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h3 class="fw-bold mb-1">Compras</h3>
        <p class="text-muted mb-0">Registra las compras y abastece tu tiendita.</p>
    </div>
    <button class="btn btn-tienda" onclick="limpiarCompra()">
        <i class="bi bi-plus-lg me-1"></i> Nueva compra
    </button>
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-8">
        <div class="content-card p-3 p-md-4">
            <h5 class="fw-bold mb-3">Registrar compra</h5>

            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Proveedor</label>
                    <select class="form-select" id="proveedor">
                        <option value="">Compra sin proveedor</option>
                        <?php foreach ($proveedores as $p): ?>
                            <option value="<?= (int)$p['id'] ?>">
                                <?= e($p['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-semibold">Buscar producto</label>
                    <input type="text" class="form-control"
                           id="buscarCompra"
                           placeholder="Nombre o código de barras">
                </div>
            </div>

            <div class="table-responsive mb-3">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th style="width:110px">Cantidad</th>
                            <th style="width:130px">Precio compra</th>
                            <th>Importe</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="carritoCompra">
                        <tr>
                            <td colspan="5" class="text-center text-muted py-4">
                                Busca un producto para comenzar.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div id="resultadosCompra" class="list-group mb-3"></div>

            <div class="d-flex justify-content-between align-items-center border-top pt-3">
                <span class="fw-bold">Total de compra</span>
                <h3 class="fw-bold mb-0" id="totalCompra">$0.00</h3>
            </div>

            <button class="btn btn-tienda w-100 mt-3"
                    id="btnRegistrar" onclick="registrarCompra()">
                <i class="bi bi-check-circle me-1"></i> Registrar compra
            </button>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="content-card p-3 p-md-4">
            <h5 class="fw-bold mb-3">Productos disponibles</h5>

            <div class="small text-muted mb-3">
                <?= count($productos) ?> productos registrados
            </div>

            <div style="max-height:450px;overflow-y:auto">
                <?php foreach ($productos as $p): ?>
                    <button type="button"
                            class="btn btn-light border w-100 text-start mb-2 p-3"
                            onclick="agregarProducto(<?= (int)$p['id'] ?>)">
                        <div class="fw-bold"><?= e($p['nombre']) ?></div>
                        <small class="text-muted">
                            <?= e($p['codigo_barras'] ?: 'Sin código') ?>
                            · Existencia: <?= e($p['existencia']) ?> <?= e($p['unidad']) ?>
                        </small>
                    </button>
                <?php endforeach; ?>

                <?php if (!$productos): ?>
                    <p class="text-muted">No hay productos registrados.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="content-card p-3 p-md-4">
    <h5 class="fw-bold mb-3">Historial de compras</h5>

    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Folio</th>
                    <th>Fecha</th>
                    <th>Proveedor</th>
                    <th>Usuario</th>
                    <th>Productos</th>
                    <th>Total</th>
                    <th>Estado</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($historial as $c): ?>
                    <tr>
                        <td>#<?= (int)$c['id'] ?></td>
                        <td><?= date('d/m/Y H:i', strtotime($c['fecha'])) ?></td>
                        <td><?= e($c['proveedor'] ?: 'Sin proveedor') ?></td>
                        <td><?= e($c['usuario']) ?></td>
                        <td><?= (int)$c['cantidad_productos'] ?></td>
                        <td class="fw-bold">$<?= number_format((float)$c['total'], 2) ?></td>
                        <td>
                            <span class="badge bg-success">
                                <?= e(ucfirst($c['estado'])) ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php if (!$historial): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">
                            Todavía no hay compras registradas.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const productosCompra = <?= json_encode(
    $productos,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?>;

const tokenCompra = <?= json_encode(tokenCSRF()) ?>;
const carritoCompra = new Map();

const dineroCompra = cantidad =>
    new Intl.NumberFormat('es-MX', {
        style: 'currency',
        currency: 'MXN'
    }).format(cantidad);

function agregarProducto(id) {
    const producto = productosCompra.find(p => Number(p.id) === Number(id));
    if (!producto) return;

    if (carritoCompra.has(Number(id))) {
        carritoCompra.get(Number(id)).cantidad++;
    } else {
        carritoCompra.set(Number(id), {
            id: Number(id),
            nombre: producto.nombre,
            unidad: producto.unidad,
            cantidad: 1,
            precio: Number(producto.precio_compra)
        });
    }

    dibujarCarrito();
}

function dibujarCarrito() {
    const tbody = document.getElementById('carritoCompra');
    tbody.innerHTML = '';

    let total = 0;

    if (carritoCompra.size === 0) {
        tbody.innerHTML = `
            <tr><td colspan="5" class="text-center text-muted py-4">
                No hay productos agregados.
            </td></tr>`;
    }

    carritoCompra.forEach(item => {
        const importe = item.cantidad * item.precio;
        total += importe;

        const fila = document.createElement('tr');

        const nombre = document.createElement('td');
        nombre.textContent = item.nombre;

        const cantidad = document.createElement('td');
        const inputCantidad = document.createElement('input');
        inputCantidad.type = 'number';
        inputCantidad.min = '1';
        inputCantidad.step = '1';
        inputCantidad.className = 'form-control form-control-sm';
        inputCantidad.value = item.cantidad;
        inputCantidad.addEventListener('change', () => {
            const valor = Number(inputCantidad.value);
            if (!Number.isFinite(valor) || valor <= 0) {
                carritoCompra.delete(item.id);
            } else {
                item.cantidad = valor;
            }
            dibujarCarrito();
        });
        cantidad.appendChild(inputCantidad);

        const precio = document.createElement('td');
        const inputPrecio = document.createElement('input');
        inputPrecio.type = 'number';
        inputPrecio.min = '0';
        inputPrecio.step = '0.01';
        inputPrecio.className = 'form-control form-control-sm';
        inputPrecio.value = item.precio.toFixed(2);
        inputPrecio.addEventListener('change', () => {
            const valor = Number(inputPrecio.value);
            if (!Number.isFinite(valor) || valor < 0) return;
            item.precio = valor;
            dibujarCarrito();
        });
        precio.appendChild(inputPrecio);

        const importeTd = document.createElement('td');
        importeTd.textContent = dineroCompra(importe);

        const eliminar = document.createElement('td');
        const boton = document.createElement('button');
        boton.type = 'button';
        boton.className = 'btn btn-sm btn-outline-danger';
        boton.innerHTML = '<i class="bi bi-trash"></i>';
        boton.title = 'Eliminar producto';
        boton.addEventListener('click', () => {
            carritoCompra.delete(item.id);
            dibujarCarrito();
        });
        eliminar.appendChild(boton);

        fila.append(nombre, cantidad, precio, importeTd, eliminar);
        tbody.appendChild(fila);
    });

    document.getElementById('totalCompra').textContent = dineroCompra(total);
}

function buscarProductosCompra() {
    const texto = document.getElementById('buscarCompra').value
        .trim().toLowerCase();

    const resultados = document.getElementById('resultadosCompra');
    resultados.innerHTML = '';

    if (!texto) return;

    const encontrados = productosCompra.filter(p =>
        p.nombre.toLowerCase().includes(texto) ||
        (p.codigo_barras || '').toLowerCase().includes(texto)
    ).slice(0, 8);

    encontrados.forEach(p => {
        const boton = document.createElement('button');
        boton.type = 'button';
        boton.className = 'list-group-item list-group-item-action';
        boton.textContent = p.nombre + ' — ' +
            (p.codigo_barras || 'Sin código') +
            ' — Existencia: ' + p.existencia;
        boton.addEventListener('click', () => {
            agregarProducto(p.id);
            document.getElementById('buscarCompra').value = '';
            resultados.innerHTML = '';
        });
        resultados.appendChild(boton);
    });

    if (!encontrados.length) {
        resultados.textContent = 'No se encontraron productos.';
    }
}

document.getElementById('buscarCompra')
    .addEventListener('input', buscarProductosCompra);

async function registrarCompra() {
    if (carritoCompra.size === 0) {
        alert('Agrega productos antes de registrar la compra.');
        return;
    }

    const detalles = Array.from(carritoCompra.values()).map(item => ({
        id: item.id,
        cantidad: item.cantidad,
        precio: item.precio
    }));

    const datos = new FormData();
    datos.append('accion', 'registrar');
    datos.append('csrf', tokenCompra);
    datos.append('proveedor_id', document.getElementById('proveedor').value);
    datos.append('detalles', JSON.stringify(detalles));

    const boton = document.getElementById('btnRegistrar');
    boton.disabled = true;
    boton.textContent = 'Registrando...';

    try {
        const respuesta = await fetch(window.location.href, {
            method: 'POST',
            body: datos
        });

        const resultado = await respuesta.json();

        if (!respuesta.ok || !resultado.ok) {
            throw new Error(resultado.mensaje || 'No se pudo registrar la compra.');
        }

        alert(resultado.mensaje);
        window.location.reload();

    } catch (error) {
        alert(error.message);
        boton.disabled = false;
        boton.innerHTML = '<i class="bi bi-check-circle me-1"></i> Registrar compra';
    }
}

function limpiarCompra() {
    carritoCompra.clear();
    document.getElementById('proveedor').value = '';
    document.getElementById('buscarCompra').value = '';
    document.getElementById('resultadosCompra').innerHTML = '';
    dibujarCarrito();
}

dibujarCarrito();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
