
<?php
require_once __DIR__ . '/../includes/auth.php';
requerirRol(['admin', 'cajero']);

require_once __DIR__ . '/../config/database.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id) {
    http_response_code(400);
    exit('Folio no válido.');
}

$stmt = $conexion->prepare(
    "SELECT v.*, u.nombre AS vendedor
     FROM ventas v
     INNER JOIN usuarios u ON u.id = v.usuario_id
     WHERE v.id = ?"
);
$stmt->execute([$id]);
$venta = $stmt->fetch();

if (!$venta) {
    http_response_code(404);
    exit('No se encontró la venta.');
}

$stmt = $conexion->prepare(
    "SELECT nombre_producto, cantidad, precio_unitario,
            impuesto, subtotal
     FROM detalle_ventas
     WHERE venta_id = ?
     ORDER BY id"
);
$stmt->execute([$id]);
$detalles = $stmt->fetchAll();

function e($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function moneda($valor): string {
    return '$' . number_format((float)$valor, 2);
}

$fecha = date('d/m/Y H:i', strtotime($venta['fecha']));
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticket #<?= (int)$venta['id'] ?> - Mi Tienda</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 25px;
            background: #f3f3f3;
            color: #222;
            font-family: Arial, sans-serif;
        }

        .ticket {
            width: 100%;
            max-width: 380px;
            margin: auto;
            padding: 25px;
            background: white;
            box-shadow: 0 2px 12px #00000015;
        }

        .center { text-align: center; }

        h2 {
            margin: 0 0 5px;
            color: #183D32;
        }

        .muted {
            color: #666;
            font-size: 12px;
        }

        hr {
            border: 0;
            border-top: 1px dashed #999;
            margin: 15px 0;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }

        th, td {
            padding: 7px 2px;
            text-align: left;
            vertical-align: top;
        }

        .right { text-align: right; }

        .total {
            font-size: 20px;
            font-weight: bold;
            color: #183D32;
        }

        .acciones {
            max-width: 380px;
            margin: 15px auto;
            display: flex;
            gap: 10px;
        }

        .acciones button, .acciones a {
            flex: 1;
            padding: 11px;
            border: 0;
            border-radius: 6px;
            text-align: center;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
        }

        .imprimir {
            color: white;
            background: #183D32;
        }

        .volver {
            color: #183D32;
            background: #e8eee9;
        }

        @media print {
            body {
                padding: 0;
                background: white;
            }

            .ticket {
                max-width: 100%;
                padding: 0;
                box-shadow: none;
            }

            .acciones { display: none; }
        }
    </style>
</head>

<body>

<div class="ticket">

    <div class="center">
        <h2>Mi Tienda</h2>
        <div class="muted">Tu tiendita, bien organizada.</div>
        <p class="muted">COMPROBANTE DE VENTA</p>
    </div>

    <hr>

    <p>
        <strong>Folio:</strong> #<?= (int)$venta['id'] ?><br>
        <strong>Fecha:</strong> <?= e($fecha) ?><br>
        <strong>Atendió:</strong> <?= e($venta['vendedor']) ?>
    </p>

    <hr>

    <table>
        <thead>
            <tr>
                <th>Producto</th>
                <th class="right">Cant.</th>
                <th class="right">Importe</th>
            </tr>
        </thead>

        <tbody>
            <?php foreach ($detalles as $d): ?>
                <tr>
                    <td>
                        <?= e($d['nombre_producto']) ?>
                        <div class="muted">
                            <?= moneda($d['precio_unitario']) ?> c/u
                        </div>
                    </td>
                    <td class="right">
                        <?= number_format((float)$d['cantidad'], 3) ?>
                    </td>
                    <td class="right">
                        <?= moneda($d['subtotal']) ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <hr>

    <table>
        <tr>
            <td>Subtotal</td>
            <td class="right"><?= moneda($venta['subtotal']) ?></td>
        </tr>

        <tr>
            <td>Impuestos</td>
            <td class="right"><?= moneda($venta['impuesto']) ?></td>
        </tr>

        <tr class="total">
            <td>TOTAL</td>
            <td class="right"><?= moneda($venta['total']) ?></td>
        </tr>
    </table>

    <hr>

    <p>
        <strong>Pago:</strong> <?= e(ucfirst($venta['metodo_pago'])) ?><br>
        <strong>Recibido:</strong> <?= moneda($venta['recibido']) ?><br>
        <strong>Cambio:</strong> <?= moneda($venta['cambio']) ?>
    </p>

    <hr>

    <div class="center">
        <strong>¡Gracias por tu compra!</strong>
        <p class="muted">
            Vuelve pronto.<br>
            Este documento es un comprobante interno,
            no es un CFDI.
        </p>
    </div>

</div>

<div class="acciones">
    <button class="imprimir" onclick="window.print()">
        Imprimir ticket
    </button>

    <a class="volver" href="ventas.php">
        Volver a ventas
    </a>
</div>

</body>
</html>
