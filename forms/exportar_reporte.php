<?php
session_start();
require_once "conexion.php";

if (!isset($_SESSION["usuario_id"]) || (int)$_SESSION["rol_id"] !== 3) {
    die("No autorizado");
}

$usuario_id = $_SESSION["usuario_id"];

// Obtener proveedor_id
$stmtProv = $conn->prepare("SELECT id, nombre_empresa FROM proveedores WHERE usuario_id = ?");
$stmtProv->bind_param("i", $usuario_id);
$stmtProv->execute();
$resProv = $stmtProv->get_result();
if ($resProv->num_rows === 0) {
    die("Error: Proveedor no encontrado.");
}
$provRow = $resProv->fetch_assoc();
$proveedor_id = (int)$provRow["id"];
$nombre_empresa = $provRow["nombre_empresa"];
$stmtProv->close();

// Headers para forzar descarga como XLS (Excel lo abre renderizando el HTML)
header('Content-Type: application/vnd.ms-excel; charset=utf-8');
header('Content-Disposition: attachment; filename=Reporte_EcoAli_' . date('Y-m-d') . '.xls');

// Imprimir BOM para UTF-8
echo "\xEF\xBB\xBF";

// Iniciar HTML
echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
echo '<head><meta charset="UTF-8"></head>';
echo '<body>';

// Título del reporte
echo '<table border="1">';
echo '<tr><th colspan="7" style="font-size:18px; background-color:#176a21; color:white;">REPORTE DE OPERACIONES - ECOALI</th></tr>';
echo '<tr><th colspan="2" style="text-align:left;">Proveedor:</th><td colspan="5">' . htmlspecialchars($nombre_empresa) . '</td></tr>';
echo '<tr><th colspan="2" style="text-align:left;">Fecha de Generación:</th><td colspan="5">' . date('d/m/Y H:i:s') . '</td></tr>';
echo '<tr><td colspan="7"></td></tr>';

// 1. Resumen General
echo '<tr><th colspan="7" style="background-color:#f2f2f2;">RESUMEN GENERAL</th></tr>';
echo '<tr><th colspan="4">Concepto</th><th colspan="3">Total</th></tr>';

$stmtH1 = $conn->prepare("SELECT COALESCE(SUM(cantidad), 0), COALESCE(SUM(no_viable), 0), COALESCE(SUM(merma), 0) FROM produccion WHERE proveedor_id = ?");
$stmtH1->bind_param("i", $proveedor_id);
$stmtH1->execute();
$resH1 = $stmtH1->get_result()->fetch_row();
echo '<tr><td colspan="4">Huevos Cosechados (Viables)</td><td colspan="3">' . $resH1[0] . '</td></tr>';
echo '<tr><td colspan="4">Huevos No Viables</td><td colspan="3">' . $resH1[1] . '</td></tr>';
echo '<tr><td colspan="4">Mermas (Rotos)</td><td colspan="3">' . $resH1[2] . '</td></tr>';
$stmtH1->close();

$stmtH2 = $conn->prepare("SELECT COALESCE(SUM(cantidad), 0) FROM inventario_huevos WHERE proveedor_id = ? AND estado IN ('activo', 'proximo_caducar', 'disponible', 'bajo_stock')");
$stmtH2->bind_param("i", $proveedor_id);
$stmtH2->execute();
echo '<tr><td colspan="4">Huevos Disponibles en Almacén</td><td colspan="3">' . $stmtH2->get_result()->fetch_row()[0] . '</td></tr>';
$stmtH2->close();

echo '<tr><td colspan="7"></td></tr>';

// 2. Detalle de Lotes Activos
echo '<tr><th colspan="7" style="background-color:#f2f2f2;">DETALLE DE LOTES EN ALMACÉN</th></tr>';
echo '<tr>
        <th style="background-color:#e2e8f0;">Código de Lote</th>
        <th style="background-color:#e2e8f0;">Producto</th>
        <th style="background-color:#e2e8f0;">Granja</th>
        <th style="background-color:#e2e8f0;">Cantidad</th>
        <th style="background-color:#e2e8f0;">Fecha Postura</th>
        <th style="background-color:#e2e8f0;">Fecha Caducidad</th>
        <th style="background-color:#e2e8f0;">Estado</th>
      </tr>';

$stmtL = $conn->prepare("SELECT ih.codigo_lote, p.nombre AS producto, g.nombre AS granja, ih.cantidad, ih.fecha_postura, ih.fecha_caducidad, ih.estado 
                         FROM inventario_huevos ih 
                         INNER JOIN productos p ON ih.producto_id = p.id 
                         LEFT JOIN granjas g ON ih.granja_id = g.id 
                         WHERE ih.proveedor_id = ? AND ih.cantidad > 0 
                         ORDER BY ih.fecha_caducidad ASC");
$stmtL->bind_param("i", $proveedor_id);
$stmtL->execute();
$resL = $stmtL->get_result();
while ($row = $resL->fetch_assoc()) {
    echo '<tr>';
    echo '<td>' . htmlspecialchars($row['codigo_lote']) . '</td>';
    echo '<td>' . htmlspecialchars($row['producto']) . '</td>';
    echo '<td>' . htmlspecialchars($row['granja'] ?? 'N/A') . '</td>';
    echo '<td>' . $row['cantidad'] . '</td>';
    echo '<td>' . $row['fecha_postura'] . '</td>';
    echo '<td>' . $row['fecha_caducidad'] . '</td>';
    echo '<td>' . strtoupper($row['estado']) . '</td>';
    echo '</tr>';
}
$stmtL->close();

echo '<tr><td colspan="7"></td></tr>';

// 3. Entregas Recientes
echo '<tr><th colspan="7" style="background-color:#f2f2f2;">ÚLTIMAS ENTREGAS AL CEDIS</th></tr>';
echo '<tr>
        <th colspan="2" style="background-color:#e2e8f0;">ID Entrega</th>
        <th colspan="2" style="background-color:#e2e8f0;">CEDIS</th>
        <th colspan="2" style="background-color:#e2e8f0;">Fecha Solicitud</th>
        <th style="background-color:#e2e8f0;">Estado</th>
      </tr>';

$stmtE = $conn->prepare("SELECT e.id, c.nombre AS cedis, e.fecha_solicitud, e.estado 
                         FROM entregas_cedis e 
                         INNER JOIN cedis c ON e.cedis_id = c.id 
                         WHERE e.proveedor_id = ? 
                         ORDER BY e.id DESC LIMIT 20");
$stmtE->bind_param("i", $proveedor_id);
$stmtE->execute();
$resE = $stmtE->get_result();
while ($row = $resE->fetch_assoc()) {
    echo '<tr>';
    echo '<td colspan="2">ENT-' . str_pad($row['id'], 3, '0', STR_PAD_LEFT) . '</td>';
    echo '<td colspan="2">' . htmlspecialchars($row['cedis']) . '</td>';
    echo '<td colspan="2">' . $row['fecha_solicitud'] . '</td>';
    echo '<td>' . strtoupper($row['estado']) . '</td>';
    echo '</tr>';
}
$stmtE->close();

echo '</table>';
echo '</body></html>';
exit;
?>
