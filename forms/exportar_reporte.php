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

// Headers para forzar descarga como CSV (Excel lo abre por defecto)
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename=Reporte_EcoAli_' . date('Y-m-d') . '.csv');

// Crear un puntero al archivo de salida
$output = fopen('php://output', 'w');

// Añadir BOM para que Excel reconozca UTF-8 correctamente
fputs($output, $bom =(chr(0xEF) . chr(0xBB) . chr(0xBF)));

// Título del reporte
fputcsv($output, ['REPORTE DE OPERACIONES - ECOALI']);
fputcsv($output, ['Proveedor:', $nombre_empresa]);
fputcsv($output, ['Fecha de Generación:', date('d/m/Y H:i:s')]);
fputcsv($output, []);

// 1. Resumen General
fputcsv($output, ['RESUMEN GENERAL']);
fputcsv($output, ['Concepto', 'Total']);

$stmtH1 = $conn->prepare("SELECT COALESCE(SUM(cantidad), 0), COALESCE(SUM(no_viable), 0), COALESCE(SUM(merma), 0) FROM produccion WHERE proveedor_id = ?");
$stmtH1->bind_param("i", $proveedor_id);
$stmtH1->execute();
$resH1 = $stmtH1->get_result()->fetch_row();
fputcsv($output, ['Huevos Cosechados (Viables)', $resH1[0]]);
fputcsv($output, ['Huevos No Viables', $resH1[1]]);
fputcsv($output, ['Mermas (Rotos)', $resH1[2]]);
$stmtH1->close();

$stmtH2 = $conn->prepare("SELECT COALESCE(SUM(cantidad), 0) FROM inventario_huevos WHERE proveedor_id = ? AND estado IN ('activo', 'proximo_caducar', 'disponible', 'bajo_stock')");
$stmtH2->bind_param("i", $proveedor_id);
$stmtH2->execute();
fputcsv($output, ['Huevos Disponibles en Almacén', $stmtH2->get_result()->fetch_row()[0]]);
$stmtH2->close();

fputcsv($output, []);

// 2. Detalle de Lotes Activos
fputcsv($output, ['DETALLE DE LOTES EN ALMACÉN']);
fputcsv($output, ['Código de Lote', 'Producto', 'Granja', 'Cantidad', 'Fecha Postura', 'Fecha Caducidad', 'Estado']);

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
    fputcsv($output, [
        $row['codigo_lote'],
        $row['producto'],
        $row['granja'] ?? 'N/A',
        $row['cantidad'],
        $row['fecha_postura'],
        $row['fecha_caducidad'],
        strtoupper($row['estado'])
    ]);
}
$stmtL->close();

fputcsv($output, []);

// 3. Entregas Recientes
fputcsv($output, ['ÚLTIMAS ENTREGAS AL CEDIS']);
fputcsv($output, ['ID Entrega', 'CEDIS', 'Fecha Solicitud', 'Estado']);

$stmtE = $conn->prepare("SELECT e.id, c.nombre AS cedis, e.fecha_solicitud, e.estado 
                         FROM entregas_cedis e 
                         INNER JOIN cedis c ON e.cedis_id = c.id 
                         WHERE e.proveedor_id = ? 
                         ORDER BY e.id DESC LIMIT 20");
$stmtE->bind_param("i", $proveedor_id);
$stmtE->execute();
$resE = $stmtE->get_result();
while ($row = $resE->fetch_assoc()) {
    fputcsv($output, [
        'ENT-' . str_pad($row['id'], 3, '0', STR_PAD_LEFT),
        $row['cedis'],
        $row['fecha_solicitud'],
        strtoupper($row['estado'])
    ]);
}
$stmtE->close();

fclose($output);
exit;
?>
