<?php
/**
 * --------------------------------------------------------------------------------
 * ECOALI - DASHBOARD PRINCIPAL DEL PROVEEDOR
 * --------------------------------------------------------------------------------
 */

session_start();
require_once "forms/conexion.php";

// 1. CONTROL DE ACCESO
if (!isset($_SESSION["usuario_id"]) || (int)$_SESSION["rol_id"] !== 3) {
    header("Location: login.php");
    exit;
}

$usuario_id = $_SESSION["usuario_id"];

// 2. OBTENER PERFIL DEL PROVEEDOR
$stmtProv = $conn->prepare("SELECT * FROM proveedores WHERE usuario_id = ?");
$stmtProv->bind_param("i", $usuario_id);
$stmtProv->execute();
$resProv = $stmtProv->get_result();
if ($resProv->num_rows === 0) {
    die("Error: Su usuario no está vinculado a ningún proveedor avícola en el sistema.");
}
$proveedor = $resProv->fetch_assoc();
$proveedor_id = (int)$proveedor["id"];
$nombre_empresa = $proveedor["nombre_empresa"] ?? "Granja EcoAli";

$fechaHoy = date('Y-m-d');
$fechaLimite = date('Y-m-d', strtotime('+1 day')); // Próximo a caducar en 1 día o menos

// 3. OBTENER MÉTRICAS DEL PROVEEDOR

// A. Total huevos producidos (Historial total)
$stmtProd = $conn->prepare("SELECT SUM(cantidad), SUM(no_viable), SUM(merma) FROM produccion WHERE proveedor_id = ?");
$stmtProd->bind_param("i", $proveedor_id);
$stmtProd->execute();
$resProd = $stmtProd->get_result();
$prodRow = $resProd->fetch_row();
$huevosProducidos = (int)($prodRow[0] ?? 0);
$huevosNoViables = (int)($prodRow[1] ?? 0);
$huevosMermas = (int)($prodRow[2] ?? 0);
$stmtProd->close();

// B. Total huevos disponibles (Stock actual en lotes activos/próximos)
$stmtStock = $conn->prepare("SELECT SUM(cantidad) FROM inventario_huevos WHERE proveedor_id = ? AND estado IN ('activo', 'proximo_caducar', 'disponible', 'bajo_stock')");
$stmtStock->bind_param("i", $proveedor_id);
$stmtStock->execute();
$resStock = $stmtStock->get_result();
$huevosDisponibles = (int)($resStock->fetch_row()[0] ?? 0);
$stmtStock->close();

// C. Producción semanal
$stmtSem = $conn->prepare("SELECT SUM(cantidad) FROM produccion WHERE proveedor_id = ? AND fecha_produccion >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");
$stmtSem->bind_param("i", $proveedor_id);
$stmtSem->execute();
$resSem = $stmtSem->get_result();
$prodSemanal = (int)($resSem->fetch_row()[0] ?? 0);
$stmtSem->close();

// D. Producción mensual
$stmtMen = $conn->prepare("SELECT SUM(cantidad) FROM produccion WHERE proveedor_id = ? AND fecha_produccion >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)");
$stmtMen->bind_param("i", $proveedor_id);
$stmtMen->execute();
$resMen = $stmtMen->get_result();
$prodMensual = (int)($resMen->fetch_row()[0] ?? 0);
$stmtMen->close();

// E. Lotes activos
$stmtLAct = $conn->prepare("SELECT COUNT(*) FROM inventario_huevos WHERE proveedor_id = ? AND estado = 'activo' AND cantidad > 0");
$stmtLAct->bind_param("i", $proveedor_id);
$stmtLAct->execute();
$resLAct = $stmtLAct->get_result();
$lotesActivos = (int)($resLAct->fetch_row()[0] ?? 0);
$stmtLAct->close();

// F. Lotes próximos a caducar (≤ 1 día)
$stmtLProx = $conn->prepare("SELECT COUNT(*) FROM inventario_huevos WHERE proveedor_id = ? AND estado = 'proximo_caducar' AND cantidad > 0");
$stmtLProx->bind_param("i", $proveedor_id);
$stmtLProx->execute();
$resLProx = $stmtLProx->get_result();
$lotesProximos = (int)($resLProx->fetch_row()[0] ?? 0);
$stmtLProx->close();

// G. Lotes caducados
$stmtLCad = $conn->prepare("SELECT COUNT(*) FROM inventario_huevos WHERE proveedor_id = ? AND estado = 'caducado'");
$stmtLCad->bind_param("i", $proveedor_id);
$stmtLCad->execute();
$resLCad = $stmtLCad->get_result();
$lotesCaducados = (int)($resLCad->fetch_row()[0] ?? 0);
$stmtLCad->close();

// H. Entregas pendientes al CEDIS
$stmtEntPend = $conn->prepare("SELECT COUNT(*) FROM entregas_cedis WHERE proveedor_id = ? AND estado = 'pendiente'");
$stmtEntPend->bind_param("i", $proveedor_id);
$stmtEntPend->execute();
$resEntPend = $stmtEntPend->get_result();
$entregasPendientes = (int)($resEntPend->fetch_row()[0] ?? 0);
$stmtEntPend->close();

// I. Entregas en ruta
$stmtEntRuta = $conn->prepare("SELECT COUNT(*) FROM entregas_cedis WHERE proveedor_id = ? AND estado = 'en_ruta'");
$stmtEntRuta->bind_param("i", $proveedor_id);
$stmtEntRuta->execute();
$resEntRuta = $stmtEntRuta->get_result();
$entregasEnRuta = (int)($resEntRuta->fetch_row()[0] ?? 0);
$stmtEntRuta->close();

// J. Entregas recibidas
$stmtEntRec = $conn->prepare("SELECT COUNT(*) FROM entregas_cedis WHERE proveedor_id = ? AND estado = 'recibido'");
$stmtEntRec->bind_param("i", $proveedor_id);
$stmtEntRec->execute();
$resEntRec = $stmtEntRec->get_result();
$entregasRecibidas = (int)($resEntRec->fetch_row()[0] ?? 0);
$stmtEntRec->close();




// 4. TABLAR DE INFORMACIÓN RECIENTE

// L. Lógica de Tendencias (Últimos 15 días vs 15 días anteriores)
$dias_periodo = 15;
$fecha_fin_actual = date('Y-m-d');
$fecha_inicio_actual = date('Y-m-d', strtotime("-$dias_periodo days"));
$fecha_fin_anterior = date('Y-m-d', strtotime("-" . ($dias_periodo + 1) . " days"));
$fecha_inicio_anterior = date('Y-m-d', strtotime("-" . ($dias_periodo * 2) . " days"));

function calcularTendencia($actual, $anterior) {
    if ($anterior == 0) return $actual > 0 ? 100 : 0;
    return (($actual - $anterior) / $anterior) * 100;
}

// 1. Producción (Huevos Aptos, Totales, Cajas, Conos)
$stmtT1 = $conn->prepare("SELECT 
    COALESCE(SUM(CASE WHEN fecha_produccion BETWEEN ? AND ? THEN cantidad ELSE 0 END), 0) as aptos_actual,
    COALESCE(SUM(CASE WHEN fecha_produccion BETWEEN ? AND ? THEN cantidad ELSE 0 END), 0) as aptos_anterior,
    COALESCE(SUM(CASE WHEN fecha_produccion BETWEEN ? AND ? THEN (cantidad + no_viable + merma) ELSE 0 END), 0) as tot_actual,
    COALESCE(SUM(CASE WHEN fecha_produccion BETWEEN ? AND ? THEN (cantidad + no_viable + merma) ELSE 0 END), 0) as tot_anterior
    FROM produccion WHERE proveedor_id = ?");
$stmtT1->bind_param("ssssssssi", 
    $fecha_inicio_actual, $fecha_fin_actual, 
    $fecha_inicio_anterior, $fecha_fin_anterior,
    $fecha_inicio_actual, $fecha_fin_actual, 
    $fecha_inicio_anterior, $fecha_fin_anterior, 
    $proveedor_id
);
$stmtT1->execute();
$resT1 = $stmtT1->get_result()->fetch_assoc();
$huevosAptosActual = (int)$resT1['aptos_actual'];
$huevosAptosAnterior = (int)$resT1['aptos_anterior'];
$tendenciaHuevosAptos = calcularTendencia($huevosAptosActual, $huevosAptosAnterior);

$huevosTotalesActual = (int)$resT1['tot_actual'];
$huevosTotalesAnterior = (int)$resT1['tot_anterior'];
$tendenciaHuevosTotales = calcularTendencia($huevosTotalesActual, $huevosTotalesAnterior);

$cajasActual = (int)floor($huevosAptosActual / 360);
$cajasAnterior = (int)floor($huevosAptosAnterior / 360);
$tendenciaCajas = calcularTendencia($cajasActual, $cajasAnterior);

$conosActual = (int)floor(($huevosAptosActual % 360) / 30);
$conosAnterior = (int)floor(($huevosAptosAnterior % 360) / 30);
$tendenciaConos = calcularTendencia($conosActual, $conosAnterior);

$prodActual = $huevosTotalesActual;
$stmtT1->close();

// 2. Ganancia Estimada y Alimento Consumido
$stmtT2 = $conn->prepare("SELECT 
    COALESCE(SUM(CASE WHEN pr.fecha_produccion BETWEEN ? AND ? THEN pr.cantidad * p.precio ELSE 0 END), 0) as ing_actual,
    COALESCE(SUM(CASE WHEN pr.fecha_produccion BETWEEN ? AND ? THEN pr.cantidad * p.precio ELSE 0 END), 0) as ing_anterior,
    COALESCE(SUM(CASE WHEN pr.fecha_produccion BETWEEN ? AND ? THEN pr.costo_alimento ELSE 0 END), 0) as alimento_actual,
    COALESCE(SUM(CASE WHEN pr.fecha_produccion BETWEEN ? AND ? THEN pr.costo_alimento ELSE 0 END), 0) as alimento_anterior
    FROM produccion pr INNER JOIN productos p ON pr.producto_id = p.id WHERE pr.proveedor_id = ?");
$stmtT2->bind_param("ssssssssi", $fecha_inicio_actual, $fecha_fin_actual, $fecha_inicio_anterior, $fecha_fin_anterior, $fecha_inicio_actual, $fecha_fin_actual, $fecha_inicio_anterior, $fecha_fin_anterior, $proveedor_id);
$stmtT2->execute();
$resT2 = $stmtT2->get_result()->fetch_assoc();

$ingresosActual = (float)$resT2['ing_actual'];
$ingresosAnterior = (float)$resT2['ing_anterior'];

$alimentoActual = (float)$resT2['alimento_actual'];
$alimentoAnterior = (float)$resT2['alimento_anterior'];
$tendenciaAlimento = calcularTendencia($alimentoActual, $alimentoAnterior);

$gananciaActual = $ingresosActual - $alimentoActual;
$gananciaAnterior = $ingresosAnterior - $alimentoAnterior;
$tendenciaGanancia = calcularTendencia($gananciaActual, $gananciaAnterior);

$precioPromedio = $huevosAptosActual > 0 ? ($ingresosActual / $huevosAptosActual) : 2.77;
$otrosCostos = 0.00;
$stmtT2->close();

// 3. Recolección (Rutas/Entregas)
$stmtT3 = $conn->prepare("SELECT 
    COALESCE(SUM(CASE WHEN fecha_solicitud BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) as actual,
    COALESCE(SUM(CASE WHEN fecha_solicitud BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) as anterior
    FROM entregas_cedis WHERE proveedor_id = ?");
$stmtT3->bind_param("ssssi", $fecha_inicio_actual, $fecha_fin_actual, $fecha_inicio_anterior, $fecha_fin_anterior, $proveedor_id);
$stmtT3->execute();
$resT3 = $stmtT3->get_result()->fetch_assoc();
$rutasActual = (int)$resT3['actual'];
$rutasAnterior = (int)$resT3['anterior'];
$tendenciaRutas = calcularTendencia($rutasActual, $rutasAnterior);
$stmtT3->close();

// A. Últimos 5 lotes registrados
$lotesList = [];
$stmtL = $conn->prepare("SELECT ih.*, p.nombre AS producto_nombre, g.nombre AS granja_nombre 
                         FROM inventario_huevos ih 
                         INNER JOIN productos p ON ih.producto_id = p.id 
                         LEFT JOIN granjas g ON ih.granja_id = g.id 
                         WHERE ih.proveedor_id = ? 
                         ORDER BY ih.id DESC LIMIT 5");
$stmtL->bind_param("i", $proveedor_id);
$stmtL->execute();
$resL = $stmtL->get_result();
while ($row = $resL->fetch_assoc()) {
    $lotesList[] = $row;
}
$stmtL->close();

// B. Últimas 5 entregas al CEDIS
$entregasList = [];
$stmtE = $conn->prepare("SELECT e.*, c.nombre AS cedis_nombre, u.usuario AS repartidor_nombre
                         FROM entregas_cedis e
                         INNER JOIN cedis c ON e.cedis_id = c.id
                         LEFT JOIN usuarios u ON e.repartidor_id = u.id
                         WHERE e.proveedor_id = ?
                         ORDER BY e.id DESC LIMIT 5");
$stmtE->bind_param("i", $proveedor_id);
$stmtE->execute();
$resE = $stmtE->get_result();
while ($row = $resE->fetch_assoc()) {
    $entregasList[] = $row;
}
$stmtE->close();

// C. Alertas de caducidad (Lotes próximos a caducar o caducados con stock > 0)
$alertasCaducidad = [];
$stmtA = $conn->prepare("SELECT ih.*, p.nombre AS producto_nombre 
                         FROM inventario_huevos ih
                         INNER JOIN productos p ON ih.producto_id = p.id
                         WHERE ih.proveedor_id = ? AND ih.cantidad > 0 AND ih.estado IN ('proximo_caducar', 'caducado')
                         ORDER BY ih.fecha_caducidad ASC LIMIT 5");
$stmtA->bind_param("i", $proveedor_id);
$stmtA->execute();
$resA = $stmtA->get_result();
while ($row = $resA->fetch_assoc()) {
    $alertasCaducidad[] = $row;
}
$stmtA->close();

// D. Resumen de producción por granja
$granjaResumen = [];
$stmtG = $conn->prepare("SELECT g.nombre AS granja_nombre, g.identificacion, COALESCE(SUM(p.cantidad), 0) AS total_producido, g.stock_cartones
                         FROM granjas g
                         LEFT JOIN produccion p ON g.id = p.granja_id
                         WHERE g.proveedor_id = ?
                         GROUP BY g.id ORDER BY total_producido DESC");
$stmtG->bind_param("i", $proveedor_id);
$stmtG->execute();
$resG = $stmtG->get_result();
while ($row = $resG->fetch_assoc()) {
    $granjaResumen[] = $row;
}
$stmtG->close();

$current_page = basename(__FILE__);
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Dashboard Proveedor - ECOALI</title>
  <link rel="stylesheet" href="assets/css/globals.css">
  <link rel="stylesheet" href="assets/css/proveedor.css?v=<?php echo time(); ?>">
  <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@700;800&display=swap" rel="stylesheet">
  <style>
    .kpi-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
      gap: 20px;
      margin-bottom: 30px;
    }
    .kpi-card {
      background: white;
      border-radius: 16px;
      padding: 24px;
      box-shadow: 0 4px 15px rgba(0,0,0,0.03);
      border: 1px solid rgba(0,0,0,0.05);
      display: flex;
      flex-direction: column;
    }
    .kpi-title {
      font-size: 14px;
      font-weight: 700;
      color: #1e293b;
      margin-bottom: 15px;
    }
    .kpi-icon-wrapper {
      width: 60px;
      height: 60px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      margin-bottom: 15px;
      font-size: 30px;
    }
    .icon-egg { background: #fff7ed; }
    .icon-money { background: #ecfdf5; }
    .icon-feed { background: #fef3c7; }
    .icon-truck { background: #f0f9ff; }
    .kpi-value {
      font-size: 32px;
      font-weight: 800;
      color: #0f172a;
      line-height: 1.1;
      margin-bottom: 4px;
    }
    .kpi-unit {
      font-size: 14px;
      color: #64748b;
      font-weight: 500;
      margin-bottom: 15px;
    }
    .kpi-trend {
      font-size: 13px;
      font-weight: 700;
      display: flex;
      align-items: center;
      gap: 4px;
    }
    .trend-up { color: #10b981; }
    .trend-down { color: #ef4444; }
    .trend-neutral { color: #94a3b8; }
    .trend-text { color: #64748b; font-weight: 500; font-size: 12px; }
  </style>
</head>
<body>

<div class="provider-container">
  
  <!-- Sidebar -->
  <aside class="sidebar">
    <div class="brand">🌱 ECOALI</div>

    <div class="profile-card">
      <div class="avatar">👨‍🌾</div>
      <div class="info">
        <h4><?php echo htmlspecialchars($nombre_empresa); ?></h4>
        <p>Granjero Proveedor</p>
      </div>
    </div>

    <nav class="sidebar-menu">
      <a href="dashboard_proveedor.php" class="menu-link <?php echo ($current_page === 'dashboard_proveedor.php') ? 'active' : ''; ?>">
        <span>🚜</span> <span>Mi Resumen</span>
      </a>
      <a href="produccion_proveedor.php" class="menu-link <?php echo ($current_page === 'produccion_proveedor.php') ? 'active' : ''; ?>">
        <span>🥚</span> <span>Registrar Postura (Recolección)</span>
      </a>
      <a href="lotes_proveedor.php" class="menu-link <?php echo ($current_page === 'lotes_proveedor.php') ? 'active' : ''; ?>">
        <span>📦</span> <span>Mis Lotes de Huevos</span>
      </a>
      <a href="inventario_proveedor.php" class="menu-link <?php echo ($current_page === 'inventario_proveedor.php') ? 'active' : ''; ?>">
        <span>🧺</span> <span>Mi Almacén (Stock)</span>
      </a>
      <a href="entregas_proveedor.php" class="menu-link <?php echo ($current_page === 'entregas_proveedor.php') ? 'active' : ''; ?>">
        <span>🚚</span> <span>Enviar al CEDIS (Entregas)</span>
      </a>
      <a href="trazabilidad_proveedor.php" class="menu-link <?php echo ($current_page === 'trazabilidad_proveedor.php') ? 'active' : ''; ?>">
        <span>🔍</span> <span>Origen y Calidad</span>
      </a>
      <a href="reportes_proveedor.php" class="menu-link <?php echo ($current_page === 'reportes_proveedor.php') ? 'active' : ''; ?>">
        <span>📊</span> <span>Mis Reportes</span>
      </a>
      <a href="editar_perfil.php" class="menu-link <?php echo ($current_page === 'editar_perfil.php') ? 'active' : ''; ?>">
        <span>⚙️</span> <span>Mi Perfil y Granjas</span>
      </a>
    </nav>

    <div class="sidebar-footer">
      <a href="logout.php" style="text-decoration:none;">
        <button class="logout-btn">
          <span>🚪</span> Salir (Cerrar Sesión)
        </button>
      </a>
    </div>
  </aside>

  <!-- Main Content -->
  <main class="main-content">
    <header class="app-header" style="display: flex; justify-content: space-between; align-items: center; background: transparent; border: none; padding-bottom: 0;">
      <div>
        <h1 style="font-size: 26px; font-weight: 800; color: #0f172a; margin: 0;">Dashboard</h1>
      </div>
      <div style="display: flex; align-items: center; gap: 8px; color: #334155; font-weight: 600; font-size: 14px; background: white; padding: 8px 16px; border-radius: 8px; border: 1px solid #e2e8f0; cursor: pointer;">
        <span>📅</span> Últimos 15 días <span>⌄</span>
      </div>
    </header>

    <!-- Tarjetas Principales (KPIs - Diapositiva 4) -->
    <div class="kpi-grid">
      <!-- 1. Ganancia Estimada -->
      <div class="kpi-card">
        <div class="kpi-title">Ganancia estimada</div>
        <div class="kpi-icon-wrapper icon-money">💲</div>
        <div class="kpi-value">$ <?php echo number_format($gananciaActual); ?></div>
        <div class="kpi-unit">MXN</div>
        <div class="kpi-trend <?php echo $tendenciaGanancia > 0 ? 'trend-up' : ($tendenciaGanancia < 0 ? 'trend-down' : 'trend-neutral'); ?>">
          <?php echo $tendenciaGanancia > 0 ? '▲' : ($tendenciaGanancia < 0 ? '▼' : '−'); ?> <?php echo number_format(abs($tendenciaGanancia), 1); ?>%
          <span class="trend-text">vs. periodo anterior</span>
        </div>
      </div>

      <!-- 2. Huevos Aptos para Consumo -->
      <div class="kpi-card">
        <div class="kpi-title">Huevos aptos para consumo</div>
        <div class="kpi-icon-wrapper icon-egg">🥚</div>
        <div class="kpi-value"><?php echo number_format($huevosAptosActual); ?></div>
        <div class="kpi-unit">Huevos</div>
        <div class="kpi-trend <?php echo $tendenciaHuevosAptos > 0 ? 'trend-up' : ($tendenciaHuevosAptos < 0 ? 'trend-down' : 'trend-neutral'); ?>">
          <?php echo $tendenciaHuevosAptos > 0 ? '▲' : ($tendenciaHuevosAptos < 0 ? '▼' : '−'); ?> <?php echo number_format(abs($tendenciaHuevosAptos), 1); ?>%
          <span class="trend-text">vs. periodo anterior</span>
        </div>
      </div>

      <!-- 3. Cajas Registradas -->
      <div class="kpi-card">
        <div class="kpi-title">Cajas registradas</div>
        <div class="kpi-icon-wrapper" style="background: rgba(217, 119, 6, 0.1); color: #d97706;">📦</div>
        <div class="kpi-value"><?php echo number_format($cajasActual); ?></div>
        <div class="kpi-unit">Cajas</div>
        <div class="kpi-trend <?php echo $tendenciaCajas > 0 ? 'trend-up' : ($tendenciaCajas < 0 ? 'trend-down' : 'trend-neutral'); ?>">
          <?php echo $tendenciaCajas > 0 ? '▲' : ($tendenciaCajas < 0 ? '▼' : '−'); ?> <?php echo number_format(abs($tendenciaCajas), 1); ?>%
          <span class="trend-text">vs. periodo anterior</span>
        </div>
      </div>

      <!-- 4. Conos Registrados -->
      <div class="kpi-card">
        <div class="kpi-title">Conos registrados</div>
        <div class="kpi-icon-wrapper" style="background: rgba(14, 165, 233, 0.1); color: #0ea5e9;">🗼</div>
        <div class="kpi-value"><?php echo number_format($conosActual); ?></div>
        <div class="kpi-unit">Conos</div>
        <div class="kpi-trend <?php echo $tendenciaConos > 0 ? 'trend-up' : ($tendenciaConos < 0 ? 'trend-down' : 'trend-neutral'); ?>">
          <?php echo $tendenciaConos > 0 ? '▲' : ($tendenciaConos < 0 ? '▼' : '−'); ?> <?php echo number_format(abs($tendenciaConos), 1); ?>%
          <span class="trend-text">vs. periodo anterior</span>
        </div>
      </div>

      <!-- 5. Huevos Registrados -->
      <div class="kpi-card">
        <div class="kpi-title">Huevos registrados</div>
        <div class="kpi-icon-wrapper icon-egg">🥚</div>
        <div class="kpi-value"><?php echo number_format($huevosTotalesActual); ?></div>
        <div class="kpi-unit">Huevos</div>
        <div class="kpi-trend <?php echo $tendenciaHuevosTotales > 0 ? 'trend-up' : ($tendenciaHuevosTotales < 0 ? 'trend-down' : 'trend-neutral'); ?>">
          <?php echo $tendenciaHuevosTotales > 0 ? '▲' : ($tendenciaHuevosTotales < 0 ? '▼' : '−'); ?> <?php echo number_format(abs($tendenciaHuevosTotales), 1); ?>%
          <span class="trend-text">vs. periodo anterior</span>
        </div>
      </div>

      <!-- 6. Descuento por Alimento -->
      <div class="kpi-card">
        <div class="kpi-title">Descuento por alimento</div>
        <div class="kpi-icon-wrapper icon-feed">🌽</div>
        <div class="kpi-value">$ <?php echo number_format($alimentoActual); ?></div>
        <div class="kpi-unit">MXN</div>
        <div class="kpi-trend <?php echo $tendenciaAlimento > 0 ? 'trend-up' : ($tendenciaAlimento < 0 ? 'trend-down' : 'trend-neutral'); ?>">
          <?php echo $tendenciaAlimento > 0 ? '▲' : ($tendenciaAlimento < 0 ? '▼' : '−'); ?> <?php echo number_format(abs($tendenciaAlimento), 1); ?>%
          <span class="trend-text">vs. periodo anterior</span>
        </div>
      </div>
    </div>

    <!-- Barra: Resumen de Resultados (Diapositiva 4) -->
    <div class="card" style="padding: 20px 24px; margin-bottom: 30px; background: white; border-radius: 16px; border: 1px solid #e2e8f0; box-shadow: 0 4px 15px rgba(0,0,0,0.02);">
      <h3 style="margin-top: 0; margin-bottom: 14px; font-size: 15px; font-weight: 800; color: #0f172a;">Resumen de resultados</h3>
      <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px;">
        <!-- Item 1: Huevos Aptos -->
        <div style="display: flex; align-items: center; gap: 10px;">
          <span style="font-size: 24px;">🥚</span>
          <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;"><?php echo number_format($huevosAptosActual); ?></div>
            <div style="font-size: 12px; color: #64748b; font-weight: 600;">Huevos aptos</div>
          </div>
        </div>
        <span style="font-size: 20px; font-weight: 700; color: #94a3b8;">×</span>
        
        <!-- Item 2: Precio Promedio -->
        <div style="display: flex; align-items: center; gap: 10px;">
          <span style="font-size: 24px;">💲</span>
          <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">$ <?php echo number_format($precioPromedio, 2); ?></div>
            <div style="font-size: 12px; color: #64748b; font-weight: 600;">Precio promedio</div>
          </div>
        </div>
        <span style="font-size: 20px; font-weight: 700; color: #94a3b8;">−</span>
        
        <!-- Item 3: Costo de Alimento -->
        <div style="display: flex; align-items: center; gap: 10px;">
          <span style="font-size: 24px;">🌽</span>
          <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">$ <?php echo number_format($alimentoActual); ?></div>
            <div style="font-size: 12px; color: #64748b; font-weight: 600;">Costo de alimento</div>
          </div>
        </div>
        <span style="font-size: 20px; font-weight: 700; color: #94a3b8;">−</span>
        
        <!-- Item 4: Otros Costos -->
        <div style="display: flex; align-items: center; gap: 10px;">
          <span style="font-size: 24px;">🚚</span>
          <div>
            <div style="font-size: 16px; font-weight: 800; color: #0f172a;">$ <?php echo number_format($otrosCostos, 2); ?></div>
            <div style="font-size: 12px; color: #64748b; font-weight: 600;">Otros costos</div>
          </div>
        </div>
        <span style="font-size: 20px; font-weight: 700; color: #94a3b8;">=</span>
        
        <!-- Resultado: Ganancia Estimada -->
        <div style="display: flex; align-items: center; gap: 10px; background: #f0fdf4; padding: 10px 18px; border-radius: 12px; border: 1px solid #bbf7d0;">
          <span style="font-size: 24px;">💲</span>
          <div>
            <div style="font-size: 18px; font-weight: 800; color: #166534;">$ <?php echo number_format($gananciaActual); ?></div>
            <div style="font-size: 12px; font-weight: 700; color: #15803d;">Ganancia estimada</div>
          </div>
        </div>
      </div>
      <div style="margin-top: 12px; font-size: 11.5px; color: #94a3b8; font-weight: 600;">Cálculo basado en producción apta para consumo</div>
    </div>

    <!-- Gráficos Interactivos -->
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
      <h2 style="margin: 0; font-size: 18px; color: var(--text-dark);">Análisis de Producción</h2>
      <div class="chart-filters" style="display: flex; gap: 10px; background: white; padding: 4px; border-radius: 8px; border: 1px solid var(--glass-border);">
        <button class="filter-btn active" data-filter="7d" style="border: none; background: var(--primary); color: white; padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; transition: all 0.2s;">7 Días</button>
        <button class="filter-btn" data-filter="30d" style="border: none; background: transparent; color: var(--text-medium); padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; transition: all 0.2s;">30 Días</button>
        <button class="filter-btn" data-filter="1y" style="border: none; background: transparent; color: var(--text-medium); padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; transition: all 0.2s;">1 Año</button>
      </div>
    </div>
    <div class="charts-grid" style="display: grid; grid-template-columns: 2fr 1fr; gap: 24px; margin-bottom: 30px;">
      <div class="card chart-card" style="padding: 20px;">
        <h3 style="margin-top: 0; margin-bottom: 15px; font-size: 15px; color: var(--text-dark);">Tendencia de Producción (Últimos 7 días)</h3>
        <div style="position: relative; height: 250px; width: 100%;">
          <canvas id="trendChart"></canvas>
        </div>
      </div>
      <div class="card chart-card" style="padding: 20px;">
        <h3 style="margin-top: 0; margin-bottom: 15px; font-size: 15px; color: var(--text-dark);">Distribución de Calidad (Global)</h3>
        <div style="position: relative; height: 250px; width: 100%; display: flex; justify-content: center;">
          <canvas id="qualityChart"></canvas>
        </div>
      </div>
    </div>

    <!-- Guía Rápida para el Granjero 🌾 -->
    <div class="card" style="padding: 24px; margin-bottom: 30px; background: linear-gradient(to right, #effeed, #fffaf7); border: 1px solid rgba(23,106,33,0.12);">
      <h3 style="margin-top: 0; margin-bottom: 8px; color: var(--secondary); display: flex; align-items: center; gap: 8px;">
        <span>🌾</span> Guía Rápida para el Granjero
      </h3>
      <p style="font-size: 13.5px; color: var(--text-medium); margin-bottom: 20px;">Sigue estos 3 sencillos pasos para registrar y mandar tus huevos a la ciudad:</p>
      
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px;">
        <!-- Paso 1 -->
        <div style="background: white; padding: 18px; border-radius: 16px; border: 1px solid var(--glass-border); display: flex; gap: 14px; align-items: flex-start; box-shadow: 0 4px 10px rgba(0,0,0,0.02);">
          <div style="background: rgba(255, 138, 0, 0.1); color: var(--primary); width: 36px; height: 36px; border-radius: 50%; display: grid; place-items: center; font-size: 18px; font-weight: 800; flex-shrink: 0;">1</div>
          <div>
            <h4 style="margin: 0 0 6px; color: var(--text-dark); font-size: 14px; font-weight: 800;">Registra lo Recolectado</h4>
            <p style="margin: 0; font-size: 12.5px; color: var(--text-medium); line-height: 1.5;">Ve a <strong>Registrar Postura 🥚</strong> y anota los huevos obtenidos hoy y su granja.</p>
          </div>
        </div>
        
        <!-- Paso 2 -->
        <div style="background: white; padding: 18px; border-radius: 16px; border: 1px solid var(--glass-border); display: flex; gap: 14px; align-items: flex-start; box-shadow: 0 4px 10px rgba(0,0,0,0.02);">
          <div style="background: rgba(23, 106, 33, 0.1); color: var(--secondary); width: 36px; height: 36px; border-radius: 50%; display: grid; place-items: center; font-size: 18px; font-weight: 800; flex-shrink: 0;">2</div>
          <div>
            <h4 style="margin: 0 0 6px; color: var(--text-dark); font-size: 14px; font-weight: 800;">Revisa tu Almacén</h4>
            <p style="margin: 0; font-size: 12.5px; color: var(--text-medium); line-height: 1.5;">Mira en <strong>Mi Almacén (Stock) 🧺</strong> para ver todos tus paquetes listos y verificar sus fechas de vencimiento.</p>
          </div>
        </div>
        
        <!-- Paso 3 -->
        <div style="background: white; padding: 18px; border-radius: 16px; border: 1px solid var(--glass-border); display: flex; gap: 14px; align-items: flex-start; box-shadow: 0 4px 10px rgba(0,0,0,0.02);">
          <div style="background: rgba(255, 138, 0, 0.1); color: var(--primary); width: 36px; height: 36px; border-radius: 50%; display: grid; place-items: center; font-size: 18px; font-weight: 800; flex-shrink: 0;">3</div>
          <div>
            <h4 style="margin: 0 0 6px; color: var(--text-dark); font-size: 14px; font-weight: 800;">Envía a la Ciudad</h4>
            <p style="margin: 0; font-size: 12.5px; color: var(--text-medium); line-height: 1.5;">Usa <strong>Enviar al CEDIS (Entregas) 🚚</strong> para programar el camión de recogida para tus lotes.</p>
          </div>
        </div>
      </div>
    </div>

    <!-- Alertas Críticas (Insumos o Caducidad) -->
    <?php
    $bajoInsumo = false;
    foreach ($granjaResumen as $g) {
        if ($g["stock_cartones"] < 30) {
            $bajoInsumo = true;
            break;
        }
    }
    if ($bajoInsumo || !empty($alertasCaducidad)):
    ?>
      <div class="card" style="border-left: 5px solid var(--primary); background: rgba(255, 138, 0, 0.02); padding: 24px;">
        <h3 style="margin-bottom: 15px; color: var(--text-dark); display: flex; align-items: center; gap: 8px;">
          <span>⚠️</span> Alertas Críticas de Operación
        </h3>
        <div style="display: flex; flex-direction: column; gap: 12px;">
          <!-- Alertas de Insumos -->
          <?php foreach ($granjaResumen as $gr): ?>
            <?php if ($gr["stock_cartones"] < 30): ?>
              <div style="display: flex; justify-content: space-between; align-items: center; padding: 12px 18px; background: white; border-radius: 12px; border: 1px solid rgba(176, 37, 0, 0.2);">
                <div>
                  <strong style="color: #b02500;">Insumos bajos: <?php echo htmlspecialchars($gr["granja_nombre"]); ?></strong>
                  <span style="font-size:12px; color: var(--text-medium); margin-left: 10px;">Código: <?php echo htmlspecialchars($gr["identificacion"]); ?></span>
                </div>
                <span class="badge-status caducado">Stock cartones: <?php echo $gr["stock_cartones"]; ?> ud</span>
              </div>
            <?php endif; ?>
          <?php endforeach; ?>

          <!-- Alertas de Caducidad -->
          <?php foreach ($alertasCaducidad as $ac): ?>
            <div style="display: flex; justify-content: space-between; align-items: center; padding: 12px 18px; background: white; border-radius: 12px; border: 1px solid rgba(213, 164, 112, 0.15);">
              <div>
                <strong>Lote próximo a vencer o vencido: <?php echo htmlspecialchars($ac["codigo_lote"]); ?></strong>
                <span style="font-size:12px; color: var(--text-medium); margin-left: 10px;"><?php echo htmlspecialchars($ac["producto_nombre"]); ?></span>
              </div>
              <span class="badge-status <?php echo $ac["estado"] === 'caducado' ? 'caducado' : 'bajo_stock'; ?>">
                <?php echo $ac["estado"] === 'caducado' ? 'CADUCADO' : 'VENCE: ' . date("d/m/Y", strtotime($ac["fecha_caducidad"])); ?> (<?php echo $ac["cantidad"]; ?> ud)
              </span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <div class="dashboard-layout">
      <!-- Izquierda: Lotes y Entregas -->
      <div>
        <div class="card">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3>Últimos Lotes Creados</h3>
            <a href="lotes_proveedor.php" style="color: var(--secondary); font-size: 13px; font-weight: 800; text-decoration: none;">Ver todos ➔</a>
          </div>
          <div class="table-responsive">
            <table class="data-table">
              <thead>
                <tr>
                  <th>Lote</th>
                  <th>Granja</th>
                  <th>Cantidad</th>
                  <th>Caducidad</th>
                  <th>Estado</th>
                </tr>
              </thead>
              <tbody>
                <?php if (!empty($lotesList)): ?>
                  <?php foreach ($lotesList as $l): ?>
                    <tr>
                      <td><strong><?php echo htmlspecialchars($l["codigo_lote"]); ?></strong></td>
                      <td>🚜 <?php echo htmlspecialchars($l["granja_nombre"] ?? "N/A"); ?></td>
                      <td><?php echo number_format($l["cantidad"]); ?> ud</td>
                      <td><?php echo date("d/m/Y", strtotime($l["fecha_caducidad"])); ?></td>
                      <td><span class="badge-status <?php echo strtolower($l["estado"]); ?>"><?php echo htmlspecialchars($l["estado"]); ?></span></td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr>
                    <td colspan="5" style="text-align: center; color: var(--text-medium); padding: 20px;">No has registrado lotes aún.</td>
                  </tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3>Últimas Solicitudes al CEDIS</h3>
            <a href="entregas_proveedor.php" style="color: var(--secondary); font-size: 13px; font-weight: 800; text-decoration: none;">Ver todas ➔</a>
          </div>
          <div class="table-responsive">
            <table class="data-table">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>CEDIS</th>
                  <th>Solicitado</th>
                  <th>Repartidor</th>
                  <th>Estado</th>
                </tr>
              </thead>
              <tbody>
                <?php if (!empty($entregasList)): ?>
                  <?php foreach ($entregasList as $e): ?>
                    <tr>
                      <td>#ENT-<?php echo str_pad($e["id"], 3, "0", STR_PAD_LEFT); ?></td>
                      <td>🏢 <?php echo htmlspecialchars($e["cedis_nombre"]); ?></td>
                      <td><?php echo date("d/m/Y", strtotime($e["fecha_solicitud"])); ?></td>
                      <td>🚚 <?php echo htmlspecialchars($e["repartidor_nombre"] ?? "Pendiente"); ?></td>
                      <td><span class="badge-status <?php echo strtolower($e["estado"]); ?>"><?php echo htmlspecialchars($e["estado"]); ?></span></td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr>
                    <td colspan="5" style="text-align: center; color: var(--text-medium); padding: 20px;">No has solicitado entregas al CEDIS aún.</td>
                  </tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- Derecha: Resumen por granjas y alertas -->
      <div>
        <div class="card">
          <h3>Resumen de Producción por Granja</h3>
          <p style="font-size: 13px; color: var(--text-medium); margin-top: -10px; margin-bottom: 20px;">Producción acumulada y estado de insumos de tus instalaciones.</p>
          <?php if (!empty($granjaResumen)): ?>
            <div style="display: flex; flex-direction: column; gap: 16px;">
              <?php foreach ($granjaResumen as $gr): ?>
                <div class="farm-item">
                  <div class="farm-icon">🚜</div>
                  <div style="flex: 1;">
                    <h4 style="color: var(--text-dark); font-size: 14px; font-weight: 700;"><?php echo htmlspecialchars($gr["granja_nombre"]); ?></h4>
                    <p style="font-size: 12px; color: var(--text-medium);">Código: <?php echo htmlspecialchars($gr["identificacion"]); ?></p>
                  </div>
                  <div style="text-align: right;">
                    <strong style="color: var(--secondary); font-size: 14px;"><?php echo number_format($gr["total_producido"]); ?> ud</strong>
                    <div style="font-size: 10px; color: <?php echo $gr["stock_cartones"] < 30 ? '#b02500' : 'var(--text-medium)'; ?>; font-weight: bold;">
                      Insumo: <?php echo $gr["stock_cartones"]; ?> cartones
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <div style="text-align: center; padding: 20px; color: var(--text-medium);">No tienes granjas registradas.</div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </main>

  <!-- Mobile Navigation -->
  <nav class="mobile-nav">
    <a href="dashboard_proveedor.php" class="mobile-nav-btn active">
      <span>🚜</span>
      <span>Mi Resumen</span>
    </a>
    <a href="produccion_proveedor.php" class="mobile-nav-btn">
      <span>🥚</span>
      <span>Postura</span>
    </a>
    <a href="inventario_proveedor.php" class="mobile-nav-btn">
      <span>🧺</span>
      <span>Almacén</span>
    </a>
    <a href="entregas_proveedor.php" class="mobile-nav-btn">
      <span>🚚</span>
      <span>Entregas</span>
    </a>
    <a href="editar_perfil.php" class="mobile-nav-btn">
      <span>⚙️</span>
      <span>Perfil</span>
    </a>
  </nav>

</div>

<!-- ASISTENTE VIRTUAL ACCESIBLE: DOÑA ALI PARA GRANJEROS -->
<div id="dona-ali-container" style="position:fixed; bottom:80px; right:24px; z-index:99999; display:flex; flex-direction:column; align-items:flex-end; gap:12px; font-family:inherit;">
  
  <!-- Burbuja de Diálogo de Doña Ali -->
  <div id="dona-ali-bubble" style="display:none; width:300px; background:white; border-radius:20px; border:1px solid rgba(213, 164, 112, 0.25); box-shadow:0 10px 30px rgba(0,0,0,0.15); padding:20px; flex-direction:column; gap:12px; transition:all 0.3s ease;">
    <!-- Encabezado de la Burbuja -->
    <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid rgba(213,164,112,0.15); padding-bottom:8px;">
      <span style="font-weight:800; color:var(--text-dark); font-size:14px; display:inline-flex; align-items:center; gap:6px;">👵 Doña Ali Asistente</span>
      <button onclick="toggleDonaAliBubble()" style="background:none; border:none; font-size:18px; cursor:pointer; color:var(--text-medium); line-height:1;">×</button>
    </div>
    
    <!-- Texto de Respuesta -->
    <p id="dona-ali-text" style="margin:0; font-size:13px; color:var(--text-medium); line-height:1.6; font-weight:700;">¡Hola, granjero! Soy Doña Ali. Estoy aquí para ayudarte a manejar tus huevos y registros. Haz clic en una pregunta o cuéntame qué necesitas.</p>
    
    <!-- Opciones / Preguntas frecuentes -->
    <div id="dona-ali-options" style="display:flex; flex-direction:column; gap:8px; margin-top:8px;">
      <button onclick="askDonaAli('postura')" style="text-align:left; background:#faf7f3; border:1px solid rgba(213,164,112,0.2); padding:10px 14px; border-radius:10px; font-size:12px; font-weight:800; color:var(--text-dark); cursor:pointer; transition:all 0.2s;" onmouseover="this.style.background='#f0e8dd';" onmouseout="this.style.background='#faf7f3';">🥚 ¿Cómo registro recolección?</button>
      <button onclick="askDonaAli('lotes')" style="text-align:left; background:#faf7f3; border:1px solid rgba(213,164,112,0.2); padding:10px 14px; border-radius:10px; font-size:12px; font-weight:800; color:var(--text-dark); cursor:pointer; transition:all 0.2s;" onmouseover="this.style.background='#f0e8dd';" onmouseout="this.style.background='#faf7f3';">📦 ¿Qué es un lote?</button>
      <button onclick="askDonaAli('envio')" style="text-align:left; background:#faf7f3; border:1px solid rgba(213,164,112,0.2); padding:10px 14px; border-radius:10px; font-size:12px; font-weight:800; color:var(--text-dark); cursor:pointer; transition:all 0.2s;" onmouseover="this.style.background='#f0e8dd';" onmouseout="this.style.background='#faf7f3';">🚚 ¿Cómo envío a la ciudad?</button>
      <button onclick="askDonaAli('insumos')" style="text-align:left; background:#faf7f3; border:1px solid rgba(213,164,112,0.2); padding:10px 14px; border-radius:10px; font-size:12px; font-weight:800; color:var(--text-dark); cursor:pointer; transition:all 0.2s;" onmouseover="this.style.background='#f0e8dd';" onmouseout="this.style.background='#faf7f3';">🚜 ¿No me deja guardar postura?</button>
    </div>

    <!-- Controles de Voz -->
    <div style="display:flex; justify-content:space-between; align-items:center; margin-top:8px; border-top:1px solid rgba(213,164,112,0.1); padding-top:8px;">
      <button id="dona-ali-speak-btn" onclick="readDonaResponse()" style="background:none; border:none; cursor:pointer; font-size:12px; font-weight:800; color:var(--text-medium);" title="Escuchar respuesta">🔊 Escuchar</button>
      <button id="dona-ali-listen-btn" onclick="listenToUser()" style="background:none; border:none; cursor:pointer; font-size:12px; font-weight:800; color:#b02500;" title="Hablarle a Doña Ali">🎙️ Hablarle</button>
    </div>
  </div>

  <!-- Botón Circular Flotante (Trigger) -->
  <button onclick="toggleDonaAliBubble()" style="width:60px; height:60px; border-radius:50%; background:linear-gradient(135deg, var(--primary), #e07b00); border:none; color:white; font-size:28px; cursor:pointer; box-shadow:0 8px 25px rgba(255,138,0,0.35); display:grid; place-items:center; transition:transform 0.2s ease-in-out;" onmouseover="this.style.transform='scale(1.08)';" onmouseout="this.style.transform='scale(1)';">
    👵
  </button>
</div>

<script>
  let donaSpeechUtterance = null;
  let voiceRecognition = null;

  function toggleDonaAliBubble() {
      const bubble = document.getElementById('dona-ali-bubble');
      if (bubble.style.display === 'none' || bubble.style.display === '') {
          bubble.style.display = 'flex';
          speakText("Hola, granjero. Soy Doña Ali. ¿En qué te ayudo hoy con tus tareas del campo?");
      } else {
          bubble.style.display = 'none';
          if (window.speechSynthesis) {
              window.speechSynthesis.cancel();
          }
      }
  }

  function askDonaAli(topic) {
      const textEl = document.getElementById('dona-ali-text');
      let response = '';

      if (topic === 'postura') {
          response = 'Para registrar tus huevos recolectados del día, haz clic en el botón naranja que dice "Registrar Postura" en la esquina de arriba. Indica de qué granja provienen, el tipo de huevo, la cantidad y la fecha. El sistema calculará cuántos cartones utilizarás de forma automática.';
      } else if (topic === 'lotes') {
          response = 'Cada vez que registras una postura, el sistema crea un Lote de huevos de forma automática. Este lote tiene una etiqueta especial y una fecha de caducidad calculada de 3 días desde su postura para asegurar la frescura de los huevos.';
      } else if (topic === 'envio') {
          response = 'Ve a la pestaña "Enviar al CEDIS (Entregas)". Presiona "Solicitar Recolección", elige el centro de distribución de EcoAli al que quieres enviar y la fecha. Luego, marca las casillas de los lotes de tu almacén que vas a mandar e ingresa la cantidad de cada uno.';
      } else if (topic === 'insumos') {
          response = 'Para asegurar la calidad, cada postura debe registrarse empacada en cartones. Si tu granja tiene 0 o pocos cartones disponibles, no te dejará guardar. Puedes reabastecer cartones yendo a "Mi Perfil y Granjas" en la sección de tus granjas.';
      } else {
          response = 'Hola, hijo. Soy Doña Ali. Estoy aquí para ayudarte a manejar tus registros de postura y tus envíos.';
      }

      textEl.textContent = response;
      speakText(response);
  }

  let selectedFemaleVoice = null;
  function loadVoices() {
      if (!window.speechSynthesis) return;
      const voices = window.speechSynthesis.getVoices();
      if (!voices || voices.length === 0) return;
      const spanishVoices = voices.filter(v => v.lang.includes('es') || v.lang.includes('ES'));
      let found = spanishVoices.find(v => {
          const nameLower = v.name.toLowerCase();
          return nameLower.includes('sabina') || 
                 nameLower.includes('dalia') || 
                 nameLower.includes('yolanda') || 
                 nameLower.includes('helena') || 
                 nameLower.includes('laura') || 
                 nameLower.includes('hilda') || 
                 nameLower.includes('female') ||
                 nameLower.includes('zira') ||
                 nameLower.includes('dona') ||
                 nameLower.includes('mujer') ||
                 nameLower.includes('google');
      });
      if (!found) {
          found = spanishVoices.find(v => {
              const nameLower = v.name.toLowerCase();
              return !nameLower.includes('david') && 
                     !nameLower.includes('raul') && 
                     !nameLower.includes('carlos') && 
                     !nameLower.includes('jorge') && 
                     !nameLower.includes('male') && 
                     !nameLower.includes('hombre');
          });
      }
      if (!found && spanishVoices.length > 0) {
          found = spanishVoices[0];
      }
      selectedFemaleVoice = found;
  }
  if (window.speechSynthesis) {
      window.speechSynthesis.onvoiceschanged = loadVoices;
      loadVoices();
  }

  function speakText(text) {
      if (!window.speechSynthesis) return;
      window.speechSynthesis.cancel();
      
      donaSpeechUtterance = new SpeechSynthesisUtterance(text);
      donaSpeechUtterance.lang = 'es-MX';
      
      if (!selectedFemaleVoice) {
          loadVoices();
      }
      if (selectedFemaleVoice) {
          donaSpeechUtterance.voice = selectedFemaleVoice;
      }
      window.speechSynthesis.speak(donaSpeechUtterance);
  }

  function readDonaResponse() {
      const text = document.getElementById('dona-ali-text').textContent;
      speakText(text);
  }

  function listenToUser() {
      const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
      if (!SpeechRecognition) {
          alert("Tu navegador no soporta el reconocimiento de voz. Te recomiendo usar Google Chrome.");
          return;
      }

      const listenBtn = document.getElementById('dona-ali-listen-btn');
      listenBtn.textContent = "🎙️ Escuchando...";
      listenBtn.style.color = "var(--secondary)";

      voiceRecognition = new SpeechRecognition();
      voiceRecognition.lang = 'es-MX';
      voiceRecognition.interimResults = false;
      voiceRecognition.maxAlternatives = 1;

      voiceRecognition.start();

      voiceRecognition.onresult = function(event) {
          const phrase = event.results[0][0].transcript.toLowerCase();
          console.log("Usuario dijo: " + phrase);
          
          if (phrase.includes('postura') || phrase.includes('recolect') || phrase.includes('huevo')) {
              askDonaAli('postura');
          } else if (phrase.includes('lote') || phrase.includes('paquete')) {
              askDonaAli('lotes');
          } else if (phrase.includes('envio') || phrase.includes('enviar') || phrase.includes('cedis')) {
              askDonaAli('envio');
          } else if (phrase.includes('insumo') || phrase.includes('carton') || phrase.includes('no me deja')) {
              askDonaAli('insumos');
          } else {
              const textEl = document.getElementById('dona-ali-text');
              textEl.textContent = 'Te escuché: "' + phrase + '". ¿Me puedes preguntar de otra forma, por favor?';
              speakText(textEl.textContent);
          }
      };

      voiceRecognition.onspeechend = function() {
          listenBtn.textContent = "🎙️ Hablarle";
          listenBtn.style.color = "#b02500";
          voiceRecognition.stop();
      };

      voiceRecognition.onerror = function(event) {
          listenBtn.textContent = "🎙️ Hablarle";
          listenBtn.style.color = "#b02500";
          console.log("Error de reconocimiento: " + event.error);
      };
  }
</script>

</body>
</html>

<!-- Scripts para Gráficos -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener("DOMContentLoaded", function() {
    let trendChartInstance = null;
    let qualityChartInstance = null;

    const ctxTrend = document.getElementById('trendChart').getContext('2d');
    const ctxQuality = document.getElementById('qualityChart').getContext('2d');
    
    let gradientTrend = ctxTrend.createLinearGradient(0, 0, 0, 250);
    gradientTrend.addColorStop(0, 'rgba(255, 138, 0, 0.4)');
    gradientTrend.addColorStop(1, 'rgba(255, 138, 0, 0.0)');

    function initCharts(data) {
        if (trendChartInstance) trendChartInstance.destroy();
        if (qualityChartInstance) qualityChartInstance.destroy();

        trendChartInstance = new Chart(ctxTrend, {
            type: 'line',
            data: {
                labels: data.fechas,
                datasets: [{
                    label: 'Huevos Viables',
                    data: data.produccion,
                    borderColor: '#ff8a00',
                    backgroundColor: gradientTrend,
                    borderWidth: 3,
                    pointBackgroundColor: '#fff',
                    pointBorderColor: '#ff8a00',
                    pointBorderWidth: 2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    fill: true,
                    tension: 0.4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: 'rgba(0,0,0,0.8)',
                        padding: 10,
                        titleFont: { family: "'Plus Jakarta Sans', sans-serif", size: 13 },
                        bodyFont: { family: "'Manrope', sans-serif", size: 14, weight: 'bold' },
                        displayColors: false,
                        callbacks: {
                            label: function(context) {
                                return context.parsed.y + ' uds';
                            }
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        grid: { color: 'rgba(0,0,0,0.04)', drawBorder: false },
                        ticks: { font: { family: "'Manrope', sans-serif", size: 11 }, color: '#64748b' }
                    },
                    x: {
                        grid: { display: false, drawBorder: false },
                        ticks: { font: { family: "'Manrope', sans-serif", size: 11 }, color: '#64748b' }
                    }
                },
                interaction: {
                    intersect: false,
                    mode: 'index',
                },
            }
        });

        qualityChartInstance = new Chart(ctxQuality, {
            type: 'doughnut',
            data: {
                labels: ['Viables', 'No Viables', 'Mermas'],
                datasets: [{
                    data: [data.calidad.viables, data.calidad.noViables, data.calidad.mermas],
                    backgroundColor: ['#176a21', '#c27c0e', '#b02500'],
                    borderWidth: 0,
                    hoverOffset: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '70%',
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            usePointStyle: true,
                            padding: 15,
                            font: { family: "'Manrope', sans-serif", size: 12, weight: '600' },
                            color: '#334155'
                        }
                    },
                    tooltip: {
                        backgroundColor: 'rgba(0,0,0,0.8)',
                        padding: 10,
                        bodyFont: { family: "'Manrope', sans-serif", size: 13, weight: 'bold' },
                        callbacks: {
                            label: function(context) {
                                let label = context.label || '';
                                if (label) { label += ': '; }
                                label += context.parsed + ' uds';
                                return label;
                            }
                        }
                    }
                }
            }
        });
    }

    function loadChartData(filter) {
        fetch(`forms/get_chart_data.php?filter=${filter}`)
            .then(response => response.json())
            .then(data => {
                if(data.error) {
                    console.error(data.error);
                    return;
                }
                initCharts(data);
            })
            .catch(error => console.error('Error fetching chart data:', error));
    }

    // Event listeners para los botones de filtro
    const filterBtns = document.querySelectorAll('.filter-btn');
    filterBtns.forEach(btn => {
        btn.addEventListener('click', function() {
            // Actualizar estilos de botones
            filterBtns.forEach(b => {
                b.classList.remove('active');
                b.style.background = 'transparent';
                b.style.color = 'var(--text-medium)';
            });
            this.classList.add('active');
            this.style.background = 'var(--primary)';
            this.style.color = 'white';

            // Cargar datos
            const filter = this.getAttribute('data-filter');
            loadChartData(filter);
        });
    });

    // Carga inicial
    loadChartData('7d');
});
</script>