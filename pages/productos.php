<?php
require_once __DIR__ . '/../includes/auth.php';
requerirRol(['admin']);

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('America/Mexico_City');

function e($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function dinero($valor): string {
    return '$' . number_format((float)$valor, 2);
}

$mensaje = '';
$error = '';

$unidades = [
    'pieza', 'paquete', 'caja', 'kg', 'g',
    'litro', 'ml', 'botella', 'bolsa', 'docena'
];

$carpetasImagenes = __DIR__ . '/../uploads/productos/';

if (!is_dir($carpetasImagenes)) {
    mkdir($carpetasImagenes, 0755, true);
}

/* =========================================
   SUBIR Y VALIDAR FOTOGRAFÍA
========================================= */
function subirImagen(array $archivo, string $carpeta): ?string {
    if (!isset($archivo['error']) || $archivo['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($archivo['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('No se pudo subir la imagen.');
    }

    if ($archivo['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException('La imagen no debe superar los 2 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($archivo['tmp_name']);

    $tiposPermitidos = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp'
    ];

    if (!isset($tiposPermitidos[$mime])) {
        throw new RuntimeException('Solo se permiten imágenes JPG, PNG o WEBP.');
    }

    $nombre = bin2hex(random_bytes(16)) . '.' . $tiposPermitidos[$mime];

    if (!move_uploaded_file($archivo['tmp_name'], $carpeta . $nombre)) {
        throw new RuntimeException('No se pudo guardar la fotografía.');
    }

    return 'uploads/productos/' . $nombre;
}

/* =========================================
   PROCESAR FORMULARIOS
========================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verificarToken()) {
            throw new RuntimeException('La sesión del formulario expiró. Recarga la página.');
        }

        $accion = $_POST['accion'] ?? '';

        /* DESACTIVAR PRODUCTO */
        if ($accion === 'desactivar') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

            if (!$id) {
                throw new RuntimeException('Producto no válido.');
            }

            $stmt = $conexion->prepare(
                "UPDATE productos SET activo = 0 WHERE id = ?"
            );
            $stmt->execute([$id]);

            $_SESSION['flash_productos'] = 'Producto desactivado correctamente.';
            header('Location: productos.php');
            exit;
        }

        /* VALIDAR DATOS DEL PRODUCTO */
        if (!in_array($accion, ['crear', 'actualizar'], true)) {
            throw new RuntimeException('Acción no válida.');
        }

        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $nombre = trim($_POST['nombre'] ?? '');
        $codigo = trim($_POST['codigo_barras'] ?? '');
        $descripcion = trim($_POST['descripcion'] ?? '');
        $categoria = $_POST['categoria_id'] ?? '';
        $unidad = $_POST['unidad'] ?? 'pieza';

        $precioCompra = filter_var($_POST['precio_compra'] ?? null, FILTER_VALIDATE_FLOAT);
        $precioVenta = filter_var($_POST['precio_venta'] ?? null, FILTER_VALIDATE_FLOAT);
        $existencia = filter_var($_POST['existencia'] ?? null, FILTER_VALIDATE_FLOAT);
        $stockMinimo = filter_var($_POST['stock_minimo'] ?? null, FILTER_VALIDATE_FLOAT);
        $impuesto = filter_var($_POST['impuesto'] ?? null, FILTER_VALIDATE_FLOAT);

        if ($nombre === '' || mb_strlen($nombre) > 120) {
            throw new RuntimeException('Escribe un nombre válido de máximo 120 caracteres.');
        }

        if ($precioCompra === false || $precioVenta === false ||
            $existencia === false || $stockMinimo === false || $impuesto === false) {
            throw new RuntimeException('Revisa los precios, existencias e impuesto.');
        }

        if ($precioCompra < 0 || $precioVenta < 0 ||
            $existencia < 0 || $stockMinimo < 0 ||
            $impuesto < 0 || $impuesto > 100) {
            throw new RuntimeException('Los valores numéricos no pueden ser negativos y el impuesto no puede superar 100%.');
        }

        if (!in_array($unidad, $unidades, true)) {
            throw new RuntimeException('Selecciona una unidad válida.');
        }

        $categoriaId = null;

        if ($categoria !== '') {
            $categoriaId = filter_var($categoria, FILTER_VALIDATE_INT);

            if (!$categoriaId) {
                throw new RuntimeException('Selecciona una categoría válida.');
            }

            $stmt = $conexion->prepare("SELECT id FROM categorias WHERE id = ?");
            $stmt->execute([$categoriaId]);

            if (!$stmt->fetch()) {
                throw new RuntimeException('La categoría seleccionada no existe.');
            }
        }

        $codigo = $codigo !== '' ? $codigo : null;
        $usuarioId = (int)$_SESSION['usuario']['id'];

        /* BUSCAR PRODUCTO PARA EDITAR */
        $productoAnterior = null;

        if ($accion === 'actualizar') {
            if (!$id) {
                throw new RuntimeException('Producto no válido.');
            }

            $stmt = $conexion->prepare(
                "SELECT * FROM productos WHERE id = ? AND activo = 1"
            );
            $stmt->execute([$id]);
            $productoAnterior = $stmt->fetch();

            if (!$productoAnterior) {
                throw new RuntimeException('No se encontró el producto.');
            }
        }

        /* VALIDAR CÓDIGO DE BARRAS DUPLICADO */
        if ($codigo !== null) {
            $sqlCodigo = "SELECT id FROM productos WHERE codigo_barras = ?";
            $paramsCodigo = [$codigo];

            if ($accion === 'actualizar') {
                $sqlCodigo .= " AND id != ?";
                $paramsCodigo[] = $id;
            }

            $stmt = $conexion->prepare($sqlCodigo);
            $stmt->execute($paramsCodigo);

            if ($stmt->fetch()) {
                throw new RuntimeException('Ese código de barras ya está registrado.');
            }
        }

        /* FOTOGRAFÍA */
        $imagenNueva = subirImagen($_FILES['imagen'] ?? [], $carpetasImagenes);

        $imagen = $imagenNueva ??
            ($productoAnterior['imagen'] ?? null);

        /* GUARDAR CON TRANSACCIÓN */
        $conexion->beginTransaction();

        if ($accion === 'crear') {
            $stmt = $conexion->prepare(
                "INSERT INTO productos
                (categoria_id, nombre, codigo_barras, descripcion, unidad,
                 precio_compra, precio_venta, existencia, stock_minimo,
                 impuesto, imagen)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $stmt->execute([
                $categoriaId,
                $nombre,
                $codigo,
                $descripcion,
                $unidad,
                $precioCompra,
                $precioVenta,
                $existencia,
                $stockMinimo,
                $impuesto,
                $imagen
            ]);

            $productoId = (int)$conexion->lastInsertId();

            if ($existencia > 0) {
                $stmt = $conexion->prepare(
                    "INSERT INTO movimientos_inventario
                    (producto_id, usuario_id, tipo, cantidad,
                     existencia_anterior, existencia_nueva, observaciones)
                    VALUES (?, ?, 'ajuste', ?, 0, ?, 'Existencia inicial del producto')"
                );

                $stmt->execute([
                    $productoId,
                    $usuarioId,
                    $existencia,
                    $existencia
                ]);
            }

            $mensaje = 'Producto registrado correctamente.';
        } else {
            $existenciaAnterior = (float)$productoAnterior['existencia'];
            $diferencia = $existencia - $existenciaAnterior;

            $stmt = $conexion->prepare(
                "UPDATE productos SET
                categoria_id = ?, nombre = ?, codigo_barras = ?,
                descripcion = ?, unidad = ?, precio_compra = ?,
                precio_venta = ?, existencia = ?, stock_minimo = ?,
                impuesto = ?, imagen = ?
                WHERE id = ?"
            );

            $stmt->execute([
                $categoriaId,
                $nombre,
                $codigo,
                $descripcion,
                $unidad,
                $precioCompra,
                $precioVenta,
                $existencia,
                $stockMinimo,
                $impuesto,
                $imagen,
                $id
            ]);

            if (abs($diferencia) > 0.0001) {
                $stmt = $conexion->prepare(
                    "INSERT INTO movimientos_inventario
                    (producto_id, usuario_id, tipo, cantidad,
                     existencia_anterior, existencia_nueva, observaciones)
                    VALUES (?, ?, 'ajuste', ?, ?, ?, ?)"
                );

                $stmt->execute([
                    $id,
                    $usuarioId,
                    abs($diferencia),
                    $existenciaAnterior,
                    $existencia,
                    'Ajuste desde edición de producto'
                ]);
            }

            $mensaje = 'Producto actualizado correctamente.';
        }

        $conexion->commit();

        $_SESSION['flash_productos'] = $mensaje;
        header('Location: productos.php');
        exit;

    } catch (Throwable $e) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        $error = $e instanceof PDOException
            ? 'No se pudo guardar. Revisa que el código de barras no esté duplicado y que los datos sean correctos.'
            : $e->getMessage();
    }
}

/* =========================================
   MENSAJES
========================================= */
if (isset($_SESSION['flash_productos'])) {
    $mensaje = $_SESSION['flash_productos'];
    unset($_SESSION['flash_productos']);
}

/* =========================================
   CATEGORÍAS
========================================= */
$stmt = $conexion->query("SELECT id, nombre FROM categorias ORDER BY nombre");
$categorias = $stmt->fetchAll();

/* =========================================
   PRODUCTO PARA EDICIÓN
========================================= */
$productoEditar = null;
$editarId = filter_input(INPUT_GET, 'editar', FILTER_VALIDATE_INT);

if ($editarId) {
    $stmt = $conexion->prepare(
        "SELECT * FROM productos WHERE id = ? AND activo = 1"
    );
    $stmt->execute([$editarId]);
    $productoEditar = $stmt->fetch();

    if (!$productoEditar) {
        $error = 'No se encontró el producto que deseas editar.';
    }
}

/* =========================================
   BÚSQUEDA Y FILTROS
========================================= */
$busqueda = trim($_GET['buscar'] ?? '');
$filtroCategoria = filter_input(INPUT_GET, 'categoria', FILTER_VALIDATE_INT);

$sql = "SELECT p.*, c.nombre AS categoria
        FROM productos p
        LEFT JOIN categorias c ON p.categoria_id = c.id
        WHERE p.activo = 1";

$params = [];

if ($busqueda !== '') {
    $sql .= " AND (p.nombre LIKE ? OR p.codigo_barras LIKE ?)";
    $params[] = "%$busqueda%";
    $params[] = "%$busqueda%";
}

if ($filtroCategoria) {
    $sql .= " AND p.categoria_id = ?";
    $params[] = $filtroCategoria;
}

$sql .= " ORDER BY p.nombre ASC";

$stmt = $conexion->prepare($sql);
$stmt->execute($params);
$productos = $stmt->fetchAll();

$totalProductos = count($productos);
$productosBajos = 0;

foreach ($productos as $p) {
    if ((float)$p['existencia'] <= (float)$p['stock_minimo']) {
        $productosBajos++;
    }
}

require_once __DIR__ . '/../includes/header.php';

$valor = function (string $campo, $defecto = '') use ($productoEditar) {
    return e($productoEditar[$campo] ?? $defecto);
};
?>

<div class="container-fluid">

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
        <div>
            <h2 class="fw-bold mb-1">Productos e inventario</h2>
            <p class="text-muted mb-0">Administra los productos de tu tiendita.</p>
        </div>

        <a href="productos.php#formulario" class="btn btn-success">
            <i class="bi bi-plus-circle me-1"></i> Nuevo producto
        </a>
    </div>

    <?php if ($mensaje): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <?= e($mensaje) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <?= e($error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-3 mb-4">
        <div class="col-md-6 col-xl-4">
            <div class="card border-0 shadow-sm p-3">
                <div class="text-muted">Productos encontrados</div>
                <h3 class="fw-bold mb-0"><?= $totalProductos ?></h3>
            </div>
        </div>

        <div class="col-md-6 col-xl-4">
            <div class="card border-0 shadow-sm p-3">
                <div class="text-muted">Productos con stock bajo</div>
                <h3 class="fw-bold text-danger mb-0"><?= $productosBajos ?></h3>
            </div>
        </div>

        <div class="col-md-6 col-xl-4">
            <div class="card border-0 shadow-sm p-3">
                <div class="text-muted">Categorías registradas</div>
                <h3 class="fw-bold mb-0"><?= count($categorias) ?></h3>
            </div>
        </div>
    </div>

    <!-- FORMULARIO -->
    <div class="card border-0 shadow-sm mb-4" id="formulario">
        <div class="card-header bg-white py-3">
            <h5 class="mb-0 fw-bold">
                <?= $productoEditar ? 'Editar producto' : 'Registrar producto' ?>
            </h5>
        </div>

        <div class="card-body">
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= e(tokenCSRF()) ?>">
                <input type="hidden" name="accion"
                       value="<?= $productoEditar ? 'actualizar' : 'crear' ?>">
                <?php if ($productoEditar): ?>
                    <input type="hidden" name="id" value="<?= (int)$productoEditar['id'] ?>">
                <?php endif; ?>

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Nombre del producto *</label>
                        <input type="text" name="nombre" class="form-control"
                               maxlength="120" required
                               value="<?= $valor('nombre') ?>"
                               placeholder="Ej. Coca-Cola 600 ml">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Código de barras</label>
                        <input type="text" name="codigo_barras" class="form-control"
                               value="<?= $valor('codigo_barras') ?>"
                               placeholder="Opcional">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Categoría</label>
                        <select name="categoria_id" class="form-select">
                            <option value="">Sin categoría</option>
                            <?php foreach ($categorias as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>"
                                    <?= (string)($productoEditar['categoria_id'] ?? '') === (string)$cat['id'] ? 'selected' : '' ?>>
                                    <?= e($cat['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Unidad de venta *</label>
                        <select name="unidad" class="form-select" required>
                            <?php foreach ($unidades as $unidad): ?>
                                <option value="<?= e($unidad) ?>"
                                    <?= ($productoEditar['unidad'] ?? 'pieza') === $unidad ? 'selected' : '' ?>>
                                    <?= e(ucfirst($unidad)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Impuesto (%)</label>
                        <input type="number" name="impuesto" class="form-control"
                               min="0" max="100" step="0.01"
                               value="<?= $valor('impuesto', '0') ?>">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Precio de compra *</label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="number" name="precio_compra" class="form-control"
                                   min="0" step="0.01" required
                                   value="<?= $valor('precio_compra', '0') ?>">
                        </div>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Precio de venta *</label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="number" name="precio_venta" class="form-control"
                                   min="0" step="0.01" required
                                   value="<?= $valor('precio_venta') ?>">
                        </div>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Existencia *</label>
                        <input type="number" name="existencia" class="form-control"
                               min="0" step="0.001" required
                               value="<?= $valor('existencia', '0') ?>">
                        <?php if ($productoEditar): ?>
                            <small class="text-muted">Si la cambias, se registrará un ajuste de inventario.</small>
                        <?php endif; ?>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Stock mínimo</label>
                        <input type="number" name="stock_minimo" class="form-control"
                               min="0" step="0.001"
                               value="<?= $valor('stock_minimo', '0') ?>">
                    </div>

                    <div class="col-md-8">
                        <label class="form-label">Fotografía del producto</label>
                        <input type="file" name="imagen" class="form-control"
                               accept=".jpg,.jpeg,.png,.webp">
                        <small class="text-muted">JPG, PNG o WEBP. Máximo 2 MB.</small>

                        <?php if (!empty($productoEditar['imagen'])): ?>
                            <div class="mt-2">
                                <img src="../<?= e($productoEditar['imagen']) ?>"
                                     alt="Fotografía del producto"
                                     style="width:70px;height:70px;object-fit:cover;border-radius:8px;">
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="col-12">
                        <label class="form-label">Descripción</label>
                        <textarea name="descripcion" class="form-control"
                                  maxlength="255" rows="2"><?= $valor('descripcion') ?></textarea>
                    </div>

                    <div class="col-12 d-flex gap-2">
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-save me-1"></i>
                            <?= $productoEditar ? 'Guardar cambios' : 'Registrar producto' ?>
                        </button>

                        <?php if ($productoEditar): ?>
                            <a href="productos.php" class="btn btn-outline-secondary">
                                Cancelar
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- BÚSQUEDA -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3">
            <h5 class="fw-bold mb-0">Inventario registrado</h5>
        </div>

        <div class="card-body">
            <form method="GET" class="row g-2 mb-3">
                <div class="col-md-6">
                    <input type="search" name="buscar" class="form-control"
                           placeholder="Buscar por nombre o código..."
                           value="<?= e($busqueda) ?>">
                </div>

                <div class="col-md-4">
                    <select name="categoria" class="form-select">
                        <option value="">Todas las categorías</option>
                        <?php foreach ($categorias as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>"
                                <?= (string)$filtroCategoria === (string)$cat['id'] ? 'selected' : '' ?>>
                                <?= e($cat['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2 d-grid">
                    <button class="btn btn-outline-success">
                        <i class="bi bi-search me-1"></i> Buscar
                    </button>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th>Categoría</th>
                            <th>Precio</th>
                            <th>Existencia</th>
                            <th>Estado</th>
                            <th class="text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$productos): ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted py-4">
                                No hay productos registrados.
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($productos as $p): ?>
                        <?php
                            $stockBajo = (float)$p['existencia'] <= (float)$p['stock_minimo'];
                        ?>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <?php if ($p['imagen']): ?>
                                        <img src="../<?= e($p['imagen']) ?>"
                                             alt=""
                                             style="width:42px;height:42px;object-fit:cover;border-radius:8px;">
                                    <?php else: ?>
                                        <div class="bg-light rounded p-2">
                                            <i class="bi bi-box-seam"></i>
                                        </div>
                                    <?php endif; ?>

                                    <div>
                                        <strong><?= e($p['nombre']) ?></strong>
                                        <div class="small text-muted">
                                            <?= e($p['codigo_barras'] ?: 'Sin código') ?>
                                        </div>
                                    </div>
                                </div>
                            </td>

                            <td><?= e($p['categoria'] ?? 'Sin categoría') ?></td>

                            <td>
                                <strong><?= dinero($p['precio_venta']) ?></strong>
                                <div class="small text-muted">
                                    Compra: <?= dinero($p['precio_compra']) ?>
                                </div>
                            </td>

                            <td>
                                <?= number_format((float)$p['existencia'], 3) ?>
                                <?= e($p['unidad']) ?>
                            </td>

                            <td>
                                <?php if ($stockBajo): ?>
                                    <span class="badge bg-danger">Stock bajo</span>
                                <?php else: ?>
                                    <span class="badge bg-success">Disponible</span>
                                <?php endif; ?>
                            </td>

                            <td class="text-end">
                                <a href="productos.php?editar=<?= (int)$p['id'] ?>#formulario"
                                   class="btn btn-sm btn-outline-primary" title="Editar">
                                    <i class="bi bi-pencil"></i>
                                </a>

                                <form method="POST" class="d-inline"
                                      onsubmit="return confirm('¿Desactivar este producto? No se borrará su historial.');">
                                    <input type="hidden" name="csrf_token"
                                           value="<?= e(tokenCSRF()) ?>">
                                    <input type="hidden" name="accion" value="desactivar">
                                    <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger"
                                            title="Desactivar">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
