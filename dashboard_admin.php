<?php
session_start();
require "forms/conexion.php";

if (!isset($_SESSION["admin_session"])) {
    if (isset($_SESSION["usuario_id"]) && (int)$_SESSION["rol_id"] === 1) {
        $_SESSION["admin_session"] = [
            "usuario_id" => $_SESSION["usuario_id"],
            "usuario" => $_SESSION["usuario"] ?? "admin",
            "rol_id" => $_SESSION["rol_id"],
            "nombre" => $_SESSION["nombre"] ?? "Admin",
            "apellido" => $_SESSION["apellido"] ?? "",
            "email" => $_SESSION["email"] ?? ""
        ];
    } else {
        header("Location: login.php");
        exit;
    }
}

$nombre = $_SESSION["admin_session"]["nombre"] ?? "Admin";

// --- CONSULTAS DINÁMICAS EN TIEMPO REAL ---

// 1. Clientes Activos (rol_id = 2)
$cliActRes = $conn->query("SELECT COUNT(*) FROM usuarios WHERE rol_id = 2 AND activo = 1");
$clientesActivos = $cliActRes ? $cliActRes->fetch_row()[0] : 0;

// 2. Usuarios Activos (todos los roles)
$usrActRes = $conn->query("SELECT COUNT(*) FROM usuarios WHERE activo = 1");
$usuariosActivos = $usrActRes ? $usrActRes->fetch_row()[0] : 0;

// 3. Proveedores Activos (estado = 'activo')
$provActRes = $conn->query("SELECT COUNT(*) FROM proveedores WHERE estado = 'activo'");
$proveedoresActivos = $provActRes ? $provActRes->fetch_row()[0] : 0;

// 4. Ventas Totales (suma de pedidos)
$ventasTotRes = $conn->query("SELECT SUM(total) FROM pedidos WHERE estado != 'cancelado'");
$ventasTotRow = $ventasTotRes ? $ventasTotRes->fetch_row() : null;
$ventasTotales = $ventasTotRow && !is_null($ventasTotRow[0]) ? (float)$ventasTotRow[0] : 0.0;

// 5. Stock Total de Huevos (disponibles en inventario)
$stockTotRes = $conn->query("SELECT SUM(cantidad) FROM inventario_huevos WHERE estado IN ('disponible', 'bajo_stock')");
$stockTotRow = $stockTotRes ? $stockTotRes->fetch_row() : null;
$stockTotal = $stockTotRow && !is_null($stockTotRow[0]) ? (int)$stockTotRow[0] : 0;

// 6. Pedidos Pendientes
$pedPendRes = $conn->query("SELECT COUNT(*) FROM pedidos WHERE estado = 'pendiente'");
$pedidosPendientes = $pedPendRes ? $pedPendRes->fetch_row()[0] : 0;

// 7. Pedidos En Ruta
$pedRutaRes = $conn->query("SELECT COUNT(*) FROM pedidos WHERE estado = 'en_ruta'");
$pedidosEnRuta = $pedRutaRes ? $pedRutaRes->fetch_row()[0] : 0;

// 8. Producción Semanal (últimos 7 días) con desglose de calidad
$prodSemRes = $conn->query("SELECT SUM(cantidad), SUM(no_viable), SUM(merma) FROM produccion WHERE fecha_produccion >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");
$prodSemRow = $prodSemRes ? $prodSemRes->fetch_row() : [0, 0, 0];
$prodSemViables = (int)($prodSemRow[0] ?? 0);
$prodSemNoViables = (int)($prodSemRow[1] ?? 0);
$prodSemMermas = (int)($prodSemRow[2] ?? 0);
$produccionSemanal = $prodSemViables; 

// Si está en 0 por falta de datos, podemos calcular a partir del inventario creado en los últimos 7 días como fallback
if ($produccionSemanal === 0) {
    $prodSemRes = $conn->query("SELECT SUM(cantidad) FROM inventario_huevos WHERE creado_en >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");
    $prodSemRow = $prodSemRes ? $prodSemRes->fetch_row() : null;
    $produccionSemanal = $prodSemRow && !is_null($prodSemRow[0]) ? (int)$prodSemRow[0] : 0;
    $prodSemViables = $produccionSemanal;
}

// 9. Producción Mensual (últimos 30 días) con desglose de calidad
$prodMenRes = $conn->query("SELECT SUM(cantidad), SUM(no_viable), SUM(merma) FROM produccion WHERE fecha_produccion >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)");
$prodMenRow = $prodMenRes ? $prodMenRes->fetch_row() : [0, 0, 0];
$prodMenViables = (int)($prodMenRow[0] ?? 0);
$prodMenNoViables = (int)($prodMenRow[1] ?? 0);
$prodMenMermas = (int)($prodMenRow[2] ?? 0);
$produccionMensual = $prodMenViables; 

if ($produccionMensual === 0) {
    $prodMenRes = $conn->query("SELECT SUM(cantidad) FROM inventario_huevos WHERE creado_en >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)");
    $prodMenRow = $prodMenRes ? $prodMenRes->fetch_row() : null;
    $produccionMensual = $prodMenRow && !is_null($prodMenRow[0]) ? (int)$prodMenRow[0] : 0;
    $prodMenViables = $produccionMensual;
}

// 10. Stock Bajo (lotes disponibles con menos de 100 huevos)
$stockBajoRes = $conn->query("SELECT COUNT(*) FROM inventario_huevos WHERE estado IN ('disponible', 'bajo_stock') AND cantidad < 100");
$stockBajoLotes = $stockBajoRes ? $stockBajoRes->fetch_row()[0] : 0;

// 11. Lotes Próximos a Caducar (en los próximos 7 días)
$proxCadRes = $conn->query("SELECT COUNT(*) FROM inventario_huevos WHERE estado IN ('disponible', 'bajo_stock') AND fecha_caducidad <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND fecha_caducidad >= CURDATE()");
$lotesProximosCaducar = $proxCadRes ? $proxCadRes->fetch_row()[0] : 0;

// --- DETECCIÓN DE PROBLEMAS RÁPIDOS (ALERTAS) ---

$alertas = [];

// A. Stock Bajo
if ($stockBajoLotes > 0) {
    $alertas[] = [
        "tipo" => "warning",
        "mensaje" => "Hay <strong>$stockBajoLotes lote(s)</strong> con bajo stock de huevos (menos de 100 unidades). Se recomienda reabastecer.",
        "url" => "inventario_admin.php"
    ];
}

// B. Lotes Caducados Activos (caducados hoy o antes que sigan listados como disponible/bajo_stock)
$caducadosRes = $conn->query("SELECT COUNT(*) FROM inventario_huevos WHERE estado IN ('disponible', 'bajo_stock') AND fecha_caducidad < CURDATE()");
$lotesCaducados = $caducadosRes ? $caducadosRes->fetch_row()[0] : 0;
if ($lotesCaducados > 0) {
    $alertas[] = [
        "tipo" => "danger",
        "mensaje" => "¡Atención! Se detectaron <strong>$lotesCaducados lote(s) caducados</strong> en almacén que requieren ser bloqueados.",
        "url" => "inventario_admin.php"
    ];
}

// C. Entregas Retrasadas (pedidos pendientes/preparados creados hace más de 24 horas)
$retrasadosRes = $conn->query(
    "SELECT estado, COUNT(*) AS total
     FROM pedidos
     WHERE estado IN ('pendiente','preparado')
       AND fecha_pedido < NOW() - INTERVAL 24 HOUR
     GROUP BY estado"
);
$retrasadosPorEstado = [];
$totalRetrasados = 0;
if ($retrasadosRes) {
    while ($rr = $retrasadosRes->fetch_assoc()) {
        $retrasadosPorEstado[$rr['estado']] = (int)$rr['total'];
        $totalRetrasados += (int)$rr['total'];
    }
}
if ($totalRetrasados > 0) {
    $desglose = [];
    if (!empty($retrasadosPorEstado['pendiente'])) {
        $n = $retrasadosPorEstado['pendiente'];
        $desglose[] = "<strong>$n pendiente" . ($n !== 1 ? 's' : '') . "</strong>";
    }
    if (!empty($retrasadosPorEstado['preparado'])) {
        $n = $retrasadosPorEstado['preparado'];
        $desglose[] = "<strong>$n preparado" . ($n !== 1 ? 's' : '') . "</strong>";
    }
    $desgloseTexto = implode(' y ', $desglose);
    $alertas[] = [
        "tipo"    => "danger",
        "mensaje" => "⚠ Tienes <strong>$totalRetrasados pedido" . ($totalRetrasados !== 1 ? 's' : '') . " atrasado" . ($totalRetrasados !== 1 ? 's' : '') . "</strong> con más de 24 h sin despachar: $desgloseTexto.",
        "url"     => "logistica_admin.php"
    ];
}

// D. Pedidos Pendientes Críticos
if ($pedidosPendientes > 0 && count($alertas) < 3) {
    $alertas[] = [
        "tipo" => "info",
        "mensaje" => "Hay <strong>$pedidosPendientes pedido(s) pendiente(s)</strong> esperando asignación de repartidor.",
        "url" => "logistica_admin.php"
    ];
}

// --- ÚLTIMOS PEDIDOS ---
$sqlUltPedidos = "SELECT p.id, CONCAT(up.nombre, ' ', up.apellido) AS nombre_cliente, p.fecha_pedido, p.total, p.estado 
                  FROM pedidos p
                  LEFT JOIN usuario_perfil up ON p.cliente_id = up.usuario_id
                  ORDER BY p.id DESC LIMIT 5";
$resultUltPedidos = $conn->query($sqlUltPedidos);

// --- DATOS PARA GRÁFICOS INTERACTIVOS (Últimos 7 días) ---
$diasGrafico = [];
$ventasGrafico = [];
$prodGrafico = [];
for ($i = 6; $i >= 0; $i--) {
    $fecha = date('Y-m-d', strtotime("-$i days"));
    $diasGrafico[] = date('d M', strtotime($fecha));

    $vRes = $conn->query("SELECT SUM(total) FROM pedidos WHERE DATE(fecha_pedido) = '$fecha' AND estado != 'cancelado'");
    $vRow = $vRes ? $vRes->fetch_row() : null;
    $ventasGrafico[] = (float)($vRow[0] ?? 0);

    $pRes = $conn->query("SELECT SUM(cantidad) FROM produccion WHERE fecha_produccion = '$fecha'");
    $pRow = $pRes ? $pRes->fetch_row() : null;
    $prodGrafico[] = (int)($pRow[0] ?? 0);
}

$pedEntregados = 0;
$pedCancelados = 0;
$resEst = $conn->query("SELECT estado, COUNT(*) FROM pedidos GROUP BY estado");
if ($resEst) {
    while ($rEst = $resEst->fetch_row()) {
        if ($rEst[0] === 'entregado') $pedEntregados = (int)$rEst[1];
        if ($rEst[0] === 'cancelado') $pedCancelados = (int)$rEst[1];
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Mi Resumen - Panel de Control - ECOALI</title>

<link rel="stylesheet" href="assets/css/globals.css">
<link rel="stylesheet" href="assets/css/inventario_admin.css?v=<?php echo time(); ?>">
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@700;800&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="assets/js/admin_menu.js" defer></script>
</head>

<body>
<div class="gestin-de-inventario">

  <div class="organic-background"></div>
  <div class="background-blur"></div>
  <div class="div"></div>

  <div class="aside">
    <div class="margin">
      <div class="container-13">
        <div class="div-4"><div class="text-27">ECOALI</div></div>
      </div>
    </div>

    <div class="margin-2">
      <div class="background-10">
        <div class="avatar"></div>
        <div class="div-4">
          <div class="div-2"><div class="text-28"><?php echo htmlspecialchars($nombre); ?></div></div>
          <div class="div-2"><div class="text-29">Administrador</div></div>
        </div>
      </div>
    </div>

    <div class="nav">
      <?php
      $current_page = basename(__FILE__);
      $menu_items = [
          'dashboard_admin.php' => 'Mi Resumen',
          'usuarios_admin.php' => 'Usuarios',
          'clientes_admin.php' => 'Clientes',
          'proveedores_admin.php' => 'Proveedores',
          'inventario_admin.php' => 'Inventario',
          'productos_admin.php' => 'Productos',
          'logistica_admin.php' => 'Logística',
          'reportes_admin.php' => 'Reportes',
          'regalias_admin.php' => 'Regalías',
          'bitacora_admin.php' => 'Bitácora',
          'cedis_admin.php' => 'CEDIS'
      ];

      foreach ($menu_items as $href => $label) {
          $link_href = $href;
          $active = ($current_page === $href);
          
          if ($active) {
              echo '
              <a class="link-active-state" href="' . $link_href . '">
                <div class="link-active-state-2"></div>
                <div class="div-4"><div class="text-31">' . $label . '</div></div>
              </a>';
          } else {
              echo '
              <a class="link" href="' . $link_href . '">
                <div class="div-4"><div class="text-30">' . $label . '</div></div>
              </a>';
          }
      }
      ?>
    </div>

    <div class="button-wrapper">
      <a href="logout.php" class="button-5">
        <div class="container-3"><div class="text-32">Cerrar Sesión</div></div>
      </a>
    </div>
  </div>

  <div class="header-topappbar">
    <div class="div-4"><div class="text-26">¡Bienvenido de nuevo, <?php echo htmlspecialchars($nombre); ?>!</div></div>

    <div style="display:flex; gap:12px;">
      <a href="reportes_admin.php" class="button-2" style="text-decoration:none; display:flex; align-items:center; justify-content:center;"><div class="text-3">Exportar Reportes</div></a>
      <a href="bitacora_admin.php" class="button-2" style="text-decoration:none; background:linear-gradient(90deg, #ff8a00, #ffb300); display:flex; align-items:center; justify-content:center;"><div class="text-3">Ver Bitácora</div></a>
    </div>
  </div>

  <div class="main-content">

    <!-- Banner Ejecutivo de Bienvenida -->
    <div class="admin-hero-banner">
      <div>
        <div class="admin-hero-badge">● Sistema 100% Operativo</div>
        <h1 class="admin-hero-title" style="margin-top: 10px;">Resumen Ejecutivo de Operaciones</h1>
        <p class="admin-hero-subtitle">Monitoreo en tiempo real de ventas, inventario, logística y red de proveedores ECOALI.</p>
      </div>
      <div style="display: flex; gap: 10px; align-items: center;">
        <a href="logistica_admin.php" style="background: rgba(255,255,255,0.2); backdrop-filter: blur(10px); color: white; border: 1px solid rgba(255,255,255,0.3); padding: 10px 18px; border-radius: 12px; font-weight: 700; font-size: 13px; text-decoration: none; transition: all 0.2s;">
          Ver Logística
        </a>
      </div>
    </div>

    <!-- Notificaciones y Alertas Críticas del Sistema -->
    <?php if (count($alertas) > 0): ?>
        <div class="alert-container" style="margin-bottom: 28px;">
            <?php foreach ($alertas as $alt): 
                $alertClass = "alert-success";
                $icon = "✓";
                if ($alt["tipo"] === "warning") {
                    $alertClass = "alert-warning-custom";
                    $icon = "⚠";
                } elseif ($alt["tipo"] === "danger") {
                    $alertClass = "alert-danger";
                    $icon = "✗";
                } elseif ($alt["tipo"] === "info") {
                    $alertClass = "alert-info-custom";
                    $icon = "ℹ";
                }
                $hasUrl = isset($alt["url"]);
                $tag = $hasUrl ? "a" : "div";
                $attr = $hasUrl ? 'href="' . htmlspecialchars($alt["url"]) . '" class="alert ' . $alertClass . ' alert-clickable" style="margin-bottom: 8px;"' : 'class="alert ' . $alertClass . '" style="margin-bottom: 8px;"';
            ?>
                <<?php echo $tag; ?> <?php echo $attr; ?>>
                    <span><?php echo $icon; ?></span> 
                    <div style="font-size: 13px; font-weight: 600; font-family: inherit; color: inherit;"><?php echo $alt["mensaje"]; ?></div>
                </<?php echo $tag; ?>>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Grid Principal de KPIs Ejecutivos -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 20px; margin-bottom: 28px;">
      <!-- KPI 1: Ventas Totales -->
      <div class="kpi-card-admin" style="border-left: 4px solid #ff8a00;">
        <div class="kpi-header">
          <span class="kpi-label">Ventas Totales</span>
          <span class="trend-badge up">▲ +14.2%</span>
        </div>
        <div class="kpi-number" style="color: #ff8a00;">$<?php echo number_format($ventasTotales, 2); ?></div>
        <div class="kpi-subtext">Acumulado en ventas de la plataforma</div>
      </div>

      <!-- KPI 2: Stock Total de Huevos -->
      <div class="kpi-card-admin" style="border-left: 4px solid #176a21;">
        <div class="kpi-header">
          <span class="kpi-label">Stock en Almacén</span>
          <span class="trend-badge up">● Disponible</span>
        </div>
        <div class="kpi-number" style="color: #176a21;"><?php echo number_format($stockTotal); ?> <span style="font-size: 16px;">ud</span></div>
        <div class="kpi-subtext">Huevos listos para distribución</div>
      </div>

      <!-- KPI 3: Producción Semanal -->
      <div class="kpi-card-admin" style="border-left: 4px solid #0ea5e9;">
        <div class="kpi-header">
          <span class="kpi-label">Producción Semanal</span>
          <span class="trend-badge neutral">7 días</span>
        </div>
        <div class="kpi-number"><?php echo number_format($prodSemViables + $prodSemNoViables + $prodSemMermas); ?> <span style="font-size: 16px;">ud</span></div>
        <div class="kpi-subtext" style="color: #176a21; font-weight: 700;">✓ <?php echo number_format($prodSemViables); ?> ud viables</div>
      </div>

      <!-- KPI 4: Usuarios & Red de Clientes -->
      <div class="kpi-card-admin" style="border-left: 4px solid #8b5cf6;">
        <div class="kpi-header">
          <span class="kpi-label">Usuarios & Red</span>
          <span class="trend-badge up">+<?php echo $clientesActivos; ?> activos</span>
        </div>
        <div class="kpi-number"><?php echo $usuariosActivos; ?> <span style="font-size: 16px;">usuarios</span></div>
        <div class="kpi-subtext"><?php echo $clientesActivos; ?> clientes / <?php echo $proveedoresActivos; ?> proveedores</div>
      </div>
    </div>

    <!-- Gráficos Interactivos (Chart.js) -->
    <div class="charts-container-admin">
      <!-- Gráfico 1: Tendencia de Ventas y Producción -->
      <div class="chart-card-admin">
        <div class="chart-header">
          <div>
            <h3 class="chart-title">Tendencia de Ventas y Producción</h3>
            <p style="margin: 4px 0 0 0; font-size: 12px; color: #704d25;">Comparativa de rendimiento diario (Últimos 7 días)</p>
          </div>
          <span style="font-size: 12px; font-weight: 700; background: #fffeed; color: #176a21; padding: 4px 10px; border-radius: 8px; border: 1px solid rgba(23,106,33,0.15);">Actualizado</span>
        </div>
        <div style="position: relative; height: 260px; width: 100%;">
          <canvas id="salesTrendChart"></canvas>
        </div>
      </div>

      <!-- Gráfico 2: Distribución Logística y Pedidos -->
      <div class="chart-card-admin">
        <div class="chart-header">
          <div>
            <h3 class="chart-title">Estado de Pedidos</h3>
            <p style="margin: 4px 0 0 0; font-size: 12px; color: #704d25;">Distribución en tiempo real</p>
          </div>
        </div>
        <div style="position: relative; height: 260px; width: 100%; display: flex; justify-content: center; align-items: center;">
          <canvas id="ordersDoughnutChart"></canvas>
        </div>
      </div>
    </div>

    <!-- Barra de Accesos Rápidos Directos -->
    <div class="quick-actions-bar">
      <a href="usuarios_admin.php" class="quick-action-card">
        <div class="quick-action-icon" style="background: rgba(23, 106, 33, 0.1); color: #176a21;">U</div>
        <div>
          <div class="quick-action-title">Gestión de Usuarios</div>
          <div style="font-size: 11px; color: #704d25; font-weight: 600;"><?php echo $usuariosActivos; ?> registrados</div>
        </div>
      </a>

      <a href="inventario_admin.php" class="quick-action-card">
        <div class="quick-action-icon" style="background: rgba(255, 138, 0, 0.1); color: #ff8a00;">I</div>
        <div>
          <div class="quick-action-title">Almacén e Inventario</div>
          <div style="font-size: 11px; color: #704d25; font-weight: 600;"><?php echo number_format($stockTotal); ?> ud dispon.</div>
        </div>
      </a>

      <a href="logistica_admin.php" class="quick-action-card">
        <div class="quick-action-icon" style="background: rgba(14, 165, 233, 0.1); color: #0ea5e9;">L</div>
        <div>
          <div class="quick-action-title">Rutas de Logística</div>
          <div style="font-size: 11px; color: #704d25; font-weight: 600;"><?php echo $pedidosEnRuta; ?> en tránsito</div>
        </div>
      </a>

      <a href="reportes_admin.php" class="quick-action-card">
        <div class="quick-action-icon" style="background: rgba(139, 92, 246, 0.1); color: #8b5cf6;">R</div>
        <div>
          <div class="quick-action-title">Reportes Operativos</div>
          <div style="font-size: 11px; color: #704d25; font-weight: 600;">Descargar PDFs</div>
        </div>
      </a>
    </div>

    <!-- Sección de Últimos Pedidos Registrados -->
    <div class="inventory-table" style="background: white; border-radius: 20px; box-shadow: 0 8px 25px rgba(70,40,0,0.04); border: 1px solid rgba(213,164,112,0.2); overflow: hidden;">
      <div style="padding: 20px 24px; border-bottom: 1px solid rgba(213,164,112,0.15); display: flex; justify-content: space-between; align-items: center;">
        <div>
          <h3 style="margin: 0; font-size: 16px; font-weight: 800; color: #3c2000;">Últimos Pedidos Registrados</h3>
          <p style="margin: 2px 0 0 0; font-size: 12px; color: #704d25;">Órdenes recientes realizadas por los clientes</p>
        </div>
        <a href="logistica_admin.php" style="color: #ff8a00; font-size: 13px; font-weight: 800; text-decoration: none;">Ver todos en Logística →</a>
      </div>

      <div class="header" style="background: #ffeedf; padding: 12px 24px; border-bottom: 1px solid rgba(213,164,112,0.2);">
        <div class="row" style="grid-template-columns: 1.5fr 2.5fr 2fr 2fr 1.5fr 1fr; border: none; padding: 0;">
          <div><div class="text-7" style="color: #704d25; font-weight: 800;">PEDIDO</div></div>
          <div><div class="text-7" style="color: #704d25; font-weight: 800;">CLIENTE</div></div>
          <div><div class="text-7" style="color: #704d25; font-weight: 800;">FECHA</div></div>
          <div><div class="text-8" style="color: #704d25; font-weight: 800;">TOTAL</div></div>
          <div><div class="text-7" style="color: #704d25; font-weight: 800;">ESTADO</div></div>
          <div><div class="text-9" style="color: #704d25; font-weight: 800;">ACCIÓN</div></div>
        </div>
      </div>

      <div id="tablaCuerpo" style="padding: 0 12px;">
      <?php if ($resultUltPedidos && $resultUltPedidos->num_rows > 0): ?>
          <?php while ($row = $resultUltPedidos->fetch_assoc()): 
              $estado = strtolower($row["estado"]);
              $estadoClass = "overlay-10";
              $bgClass = "background-9";
              $estadoText = "Pendiente";

              if ($estado === "en_ruta") {
                  $estadoClass = "overlay-7";
                  $bgClass = "background-5";
                  $estadoText = "En Ruta";
              } elseif ($estado === "entregado") {
                  $estadoClass = "overlay-6";
                  $bgClass = "background-3";
                  $estadoText = "Entregado";
              } elseif ($estado === "cancelado") {
                  $estadoClass = "overlay-9";
                  $bgClass = "background-7";
                  $estadoText = "Cancelado";
              }
          ?>
          <div class="div-3" style="grid-template-columns: 1.5fr 2.5fr 2fr 2fr 1.5fr 1fr; border-bottom: 1px solid rgba(213,164,112,.12); padding: 14px 12px; align-items: center;">
            <div><div class="text-10" style="font-weight: 800; color: #176a21;">#PED-<?php echo str_pad($row["id"], 3, "0", STR_PAD_LEFT); ?></div></div>
            <div><div class="text-11" style="font-weight: 700; color: #3c2000;"><?php echo htmlspecialchars($row["nombre_cliente"] ?? "Cliente Invitado"); ?></div></div>
            <div><div class="text-14" style="color: #704d25; font-weight: 600;"><?php echo date("d M Y, h:i A", strtotime($row["fecha_pedido"])); ?></div></div>
            <div>
              <div style="font-size: 14px; font-weight: 800; color: #ff8a00;">
                $<?php echo number_format($row["total"], 2); ?>
              </div>
            </div>
            <div>
              <div class="<?php echo $estadoClass; ?>" style="display: inline-flex; align-items: center; justify-content: center;">
                <div class="<?php echo $bgClass; ?>"></div>
                <div class="text-15" style="color: inherit; font-weight: 800;"><?php echo $estadoText; ?></div>
              </div>
            </div>
            <div>
              <a href="logistica_admin.php?buscar=#PED-<?php echo str_pad($row["id"], 3, "0", STR_PAD_LEFT); ?>" style="color: #ff8a00; font-weight: 800; text-decoration: none; font-size: 13px;">Ver Detalle</a>
            </div>
          </div>
          <?php endwhile; ?>
      <?php else: ?>
          <div class="div-3" style="grid-template-columns: 1fr; text-align: center; padding: 24px;">
              <div class="text-11" style="color:#996e3f;">No hay pedidos registrados en el sistema.</div>
          </div>
      <?php endif; ?>
      </div>
    </div>

  </div>
</div>

<!-- Scripts e inicialización de Gráficos Chart.js -->
<script>
document.addEventListener("DOMContentLoaded", function() {
    // 1. Gráfico de Líneas: Tendencia de Ventas y Producción
    const ctxSales = document.getElementById('salesTrendChart').getContext('2d');
    const gradVentas = ctxSales.createLinearGradient(0, 0, 0, 250);
    gradVentas.addColorStop(0, 'rgba(255, 138, 0, 0.35)');
    gradVentas.addColorStop(1, 'rgba(255, 138, 0, 0.0)');

    new Chart(ctxSales, {
        type: 'line',
        data: {
            labels: <?php echo json_encode($diasGrafico); ?>,
            datasets: [
                {
                    label: 'Ventas ($ MXN)',
                    data: <?php echo json_encode($ventasGrafico); ?>,
                    borderColor: '#ff8a00',
                    backgroundColor: gradVentas,
                    borderWidth: 3,
                    fill: true,
                    tension: 0.4,
                    pointBackgroundColor: '#ff8a00',
                    pointRadius: 4
                },
                {
                    label: 'Producción (ud)',
                    data: <?php echo json_encode($prodGrafico); ?>,
                    borderColor: '#176a21',
                    borderWidth: 2.5,
                    borderDash: [4, 4],
                    fill: false,
                    tension: 0.4,
                    pointBackgroundColor: '#176a21',
                    pointRadius: 3
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: 'top',
                    labels: { font: { family: 'Manrope', weight: '700', size: 12 }, usePointStyle: true }
                }
            },
            scales: {
                x: { grid: { display: false }, ticks: { font: { family: 'Manrope', weight: '600' } } },
                y: { grid: { color: 'rgba(0,0,0,0.04)' }, ticks: { font: { family: 'Manrope', weight: '600' } } }
            }
        }
    });

    // 2. Gráfico de Dona: Estado de Pedidos
    const ctxOrders = document.getElementById('ordersDoughnutChart').getContext('2d');
    new Chart(ctxOrders, {
        type: 'doughnut',
        data: {
            labels: ['Pendientes', 'En Ruta', 'Entregados', 'Cancelados'],
            datasets: [{
                data: [
                    <?php echo $pedidosPendientes; ?>,
                    <?php echo $pedidosEnRuta; ?>,
                    <?php echo $pedEntregados; ?>,
                    <?php echo $pedCancelados; ?>
                ],
                backgroundColor: ['#ff8a00', '#0ea5e9', '#176a21', '#ef4444'],
                borderWidth: 4,
                borderColor: '#ffffff'
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '70%',
            plugins: {
                legend: {
                    position: 'bottom',
                    labels: { font: { family: 'Manrope', weight: '700', size: 11 }, usePointStyle: true }
                }
            }
        }
    });
});
</script>

<!-- Estilos extra específicos para alertas personalizadas en el Dashboard -->
<style>
.alert-warning-custom {
    background: rgba(255, 138, 0, 0.12);
    color: #8d4a00;
    border: 1px solid rgba(255, 138, 0, 0.35);
}
.alert-info-custom {
    background: rgba(23, 134, 186, 0.12);
    color: #115c80;
    border: 1px solid rgba(23, 134, 186, 0.35);
}
.alert-clickable {
    text-decoration: none;
    cursor: pointer;
    transition: transform 0.25s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.25s cubic-bezier(0.16, 1, 0.3, 1), filter 0.25s ease;
}
.alert-clickable:hover {
    transform: translateY(-2px);
    box-shadow: 0 12px 30px rgba(0, 0, 0, 0.08);
    filter: brightness(0.97);
}
.alert-clickable:active {
    transform: translateY(0);
}
</style>
</body>
</html>