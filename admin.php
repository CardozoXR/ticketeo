<?php
/**
 * admin.php - CRUD de categorias, productos y productos_evento
 * BD: ticketeo | conexión: conn.php (soporta $pdo (PDO) o $conn (mysqli))
 */
require_once __DIR__ . '/conn/conn.php';

/* ---------- CONFIG (ajusta si tus nombres son distintos) ---------- */
$EVENTOS_TABLE  = 'eventos';
$EVENTOS_ID     = 'id';
$EVENTOS_NOMBRE = 'nombre';
$IMG_DIR        = '';

/* ---------- Capa de base de datos (PDO o mysqli) ---------- */
$__db = null;
foreach (['pdo', 'conn', 'conexion', 'mysqli', 'db', 'link'] as $v) {
    if (isset($$v) && ($$v instanceof PDO || $$v instanceof mysqli)) { $__db = $$v; break; }
}
if (!$__db) { die('No encontré la conexión en conn.php (esperaba $pdo o $conn).'); }
if ($__db instanceof PDO) { $__db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
else { mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT); $__db->set_charset('utf8mb4'); }

function db_all($sql, $p = []) {
    global $__db;
    if ($__db instanceof PDO) { $st = $__db->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); }
    $st = $__db->prepare($sql);
    if ($p) { $st->bind_param(str_repeat('s', count($p)), ...$p); }
    $st->execute();
    $r = $st->get_result();
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}
function db_run($sql, $p = []) {
    global $__db;
    if ($__db instanceof PDO) { $st = $__db->prepare($sql); $st->execute($p); return $st->rowCount(); }
    $st = $__db->prepare($sql);
    if ($p) { $st->bind_param(str_repeat('s', count($p)), ...$p); }
    $st->execute();
    return $st->affected_rows;
}
function db_val($sql, $p = []) {
    $r = db_all($sql, $p);
    return $r ? array_values($r[0])[0] : null;
}
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/* ---------- AJAX (orden y mostrar/ocultar) ---------- */
if (isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    try {
        if ($_POST['ajax'] === 'pe_order') {
            $ids = json_decode($_POST['ids'] ?? '[]', true) ?: [];
            foreach ($ids as $i => $id) {
                db_run('UPDATE productos_evento SET orden=? WHERE id=?', [$i + 1, (int)$id]);
            }
            echo json_encode(['ok' => true]);
        } elseif ($_POST['ajax'] === 'pe_toggle') {
            $id = (int)$_POST['id'];
            db_run('UPDATE productos_evento SET disponible = IF(disponible=1,0,1) WHERE id=?', [$id]);
            echo json_encode(['ok' => true, 'disponible' => (int)db_val('SELECT disponible FROM productos_evento WHERE id=?', [$id])]);
        } elseif ($_POST['ajax'] === 'prod_toggle') {
            $id = (int)$_POST['id'];
            db_run('UPDATE productos SET activo = IF(activo=1,0,1) WHERE id=?', [$id]);
            echo json_encode(['ok' => true, 'activo' => (int)db_val('SELECT activo FROM productos WHERE id=?', [$id])]);
        } else {
            echo json_encode(['ok' => false]);
        }
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/* ---------- Estado ---------- */
$tabs = ['categorias' => 'Categorías', 'productos' => 'Productos', 'productos_evento' => 'Productos por evento'];
$t    = $_GET['t'] ?? 'categorias';
if (!isset($tabs[$t])) $t = 'categorias';
$ev   = (int)($_GET['ev'] ?? 0);
$edit = (int)($_GET['edit'] ?? 0);
$msg  = $_GET['msg'] ?? '';
$err  = '';

/* ---------- Acciones POST ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['action'] ?? '';
    try {
        $redir = "?t=$t";
        switch ($a) {
            case 'cat_save':
                $id = (int)($_POST['id'] ?? 0);
                $n  = trim($_POST['nombre'] ?? '');
                if ($n === '') throw new Exception('El nombre es obligatorio.');
                $o = ($_POST['orden'] ?? '') !== '' ? (int)$_POST['orden'] : (int)db_val('SELECT COALESCE(MAX(orden),0)+1 FROM categorias');
                if ($id) db_run('UPDATE categorias SET nombre=?, orden=? WHERE id=?', [$n, $o, $id]);
                else     db_run('INSERT INTO categorias (nombre, orden) VALUES (?,?)', [$n, $o]);
                $redir = '?t=categorias&msg=' . urlencode('Categoría guardada');
                break;

            case 'cat_del':
                db_run('DELETE FROM categorias WHERE id=?', [(int)$_POST['id']]);
                $redir = '?t=categorias&msg=' . urlencode('Categoría eliminada');
                break;

            case 'prod_save':
                $id  = (int)($_POST['id'] ?? 0);
                $cat = (int)($_POST['categoria_id'] ?? 0);
                $n   = trim($_POST['nombre'] ?? '');
                $img = trim($_POST['img'] ?? '');
                $act = isset($_POST['activo']) ? 1 : 0;
                if ($n === '' || !$cat) throw new Exception('Categoría y nombre son obligatorios.');
                if ($id) db_run('UPDATE productos SET categoria_id=?, nombre=?, img=?, activo=? WHERE id=?', [$cat, $n, $img, $act, $id]);
                else     db_run('INSERT INTO productos (categoria_id, nombre, img, activo) VALUES (?,?,?,?)', [$cat, $n, "imgs/".$img, $act]);
                $redir = '?t=productos&msg=' . urlencode('Producto guardado');
                break;

            case 'prod_del':
                db_run('DELETE FROM productos WHERE id=?', [(int)$_POST['id']]);
                $redir = '?t=productos&msg=' . urlencode('Producto eliminado');
                break;

            case 'pe_save':
                $id  = (int)($_POST['id'] ?? 0);
                $evp = (int)($_POST['evento_id'] ?? 0);
                $pid = (int)($_POST['producto_id'] ?? 0);
                $pr  = $_POST['precio'] ?? '';
                $et  = trim($_POST['etiqueta'] ?? '');
                $et  = $et === '' ? null : $et;
                $dis = isset($_POST['disponible']) ? 1 : 0;
                if (!$evp) throw new Exception('Selecciona un evento.');
                if ($pr === '' || !is_numeric($pr)) throw new Exception('El precio es obligatorio y debe ser numérico.');
                if ($id) {
                    db_run('UPDATE productos_evento SET precio=?, etiqueta=?, disponible=? WHERE id=?', [$pr, $et, $dis, $id]);
                } else {
                    if (!$pid) throw new Exception('Selecciona un producto.');
                    $cat = (int)db_val('SELECT categoria_id FROM productos WHERE id=?', [$pid]);
                    $ord = (int)db_val('SELECT COALESCE(MAX(pe.orden),0)+1 FROM productos_evento pe JOIN productos p ON p.id=pe.producto_id WHERE pe.evento_id=? AND p.categoria_id=?', [$evp, $cat]);
                    db_run('INSERT INTO productos_evento (evento_id, producto_id, precio, etiqueta, orden, disponible) VALUES (?,?,?,?,?,?)', [$evp, $pid, $pr, $et, $ord, $dis]);
                }
                $redir = "?t=productos_evento&ev=$evp&msg=" . urlencode('Guardado');
                break;

            case 'pe_del':
                db_run('DELETE FROM productos_evento WHERE id=?', [(int)$_POST['id']]);
                $redir = '?t=productos_evento&ev=' . (int)$_POST['evento_id'] . '&msg=' . urlencode('Eliminado del evento');
                break;
        }
        header("Location: $redir");
        exit;
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

/* ---------- Datos para la vista ---------- */
$categorias = db_all('SELECT * FROM categorias ORDER BY orden, id');
$catMap = [];
foreach ($categorias as $c) $catMap[$c['id']] = $c['nombre'];

$eventos = [];
try {
    $eventos = db_all("SELECT `$EVENTOS_ID` AS id, `$EVENTOS_NOMBRE` AS nombre FROM `$EVENTOS_TABLE` ORDER BY `$EVENTOS_ID` DESC");
} catch (Throwable $e) {
    if ($t === 'productos_evento') $err = 'No pude leer la tabla de eventos: ' . $e->getMessage() . ' (revisa la config al inicio de admin.php)';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Admin · Ticketeo</title>
<style>
  :root{--bg:#f4f5f7;--card:#fff;--tx:#1d2330;--mut:#6b7385;--bd:#e2e5ec;--pri:#4f46e5;--pri2:#4338ca;--ok:#16a34a;--bad:#dc2626;--warn:#f59e0b}
  *{box-sizing:border-box}
  body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--tx)}
  header{background:#111827;color:#fff;padding:0 20px}
  header .in{max-width:1100px;margin:auto;display:flex;align-items:center;gap:24px;flex-wrap:wrap}
  header h1{font-size:17px;margin:0;padding:16px 0}
  nav{display:flex;gap:4px;flex-wrap:wrap}
  nav a{color:#c7cbd6;text-decoration:none;padding:16px 16px;font-size:14px;border-bottom:3px solid transparent}
  nav a:hover{color:#fff}
  nav a.on{color:#fff;border-bottom-color:var(--pri)}
  main{max-width:1100px;margin:24px auto;padding:0 16px}
  .card{background:var(--card);border:1px solid var(--bd);border-radius:12px;padding:20px;margin-bottom:20px}
  h2{margin:0 0 14px;font-size:17px}
  h3{margin:0 0 10px;font-size:15px}
  form.row{display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end}
  label{display:flex;flex-direction:column;gap:4px;font-size:12px;color:var(--mut);font-weight:600}
  input[type=text],input[type=number],select{padding:9px 10px;border:1px solid var(--bd);border-radius:8px;font-size:14px;background:#fff;min-width:140px}
  input:focus,select:focus{outline:2px solid #c7d2fe;border-color:var(--pri)}
  .chk{flex-direction:row;align-items:center;gap:6px;font-size:14px;color:var(--tx);padding-bottom:9px}
  button,.btn{cursor:pointer;border:0;border-radius:8px;padding:9px 14px;font-size:14px;font-weight:600;background:var(--pri);color:#fff;text-decoration:none;display:inline-block}
  button:hover,.btn:hover{background:var(--pri2)}
  .btn.sec{background:#e5e7eb;color:var(--tx)} .btn.sec:hover{background:#d1d5db}
  .btn.del{background:#fee2e2;color:var(--bad)} .btn.del:hover{background:#fecaca}
  .btn.sm,button.sm{padding:6px 10px;font-size:12px}
  table{width:100%;border-collapse:collapse;font-size:14px}
  th{text-align:left;font-size:12px;color:var(--mut);text-transform:uppercase;letter-spacing:.04em;padding:8px 10px;border-bottom:1px solid var(--bd)}
  td{padding:10px;border-bottom:1px solid var(--bd);vertical-align:middle}
  tr:last-child td{border-bottom:0}
  .acts{display:flex;gap:6px;justify-content:flex-end}
  .acts form{margin:0}
  .thumb{width:44px;height:44px;border-radius:8px;object-fit:cover;background:#eef0f4;border:1px solid var(--bd)}
  .badge{display:inline-block;font-size:12px;padding:3px 9px;border-radius:99px;font-weight:600}
  .badge.on{background:#dcfce7;color:var(--ok)} .badge.off{background:#fee2e2;color:var(--bad)}
  .flash{padding:11px 14px;border-radius:8px;margin-bottom:16px;font-size:14px}
  .flash.ok{background:#dcfce7;color:#166534} .flash.err{background:#fee2e2;color:#991b1b}
  .muted{color:var(--mut);font-size:13px}
  .imgrow{display:flex;gap:6px;align-items:center}
  .imgrow input[type=text]{min-width:160px}
  .imgrow input[type=file]{display:none}
  .pickrow{display:flex;align-items:center;gap:10px}
  .thumb.lg{width:56px;height:56px}
  /* sortable */
  .group{margin-bottom:22px}
  .group h3{display:flex;align-items:center;gap:8px}
  .group h3 small{color:var(--mut);font-weight:400}
  .sortable{display:flex;flex-direction:column;gap:8px;min-height:20px}
  .item{display:flex;align-items:center;gap:12px;background:#fff;border:1px solid var(--bd);border-radius:10px;padding:10px 12px;cursor:grab}
  .item.dragging{opacity:.4;border-style:dashed}
  .item.hidden-item{background:#f9fafb}
  .item.hidden-item .name,.item.hidden-item .thumb{opacity:.45}
  .handle{color:#9aa1b2;font-size:18px;user-select:none;line-height:1}
  .item .name{font-weight:600}
  .item .meta{font-size:12px;color:var(--mut)}
  .item .grow{flex:1;min-width:0}
  .price{font-weight:700;white-space:nowrap}
  .tag{background:#fef3c7;color:#92400e;font-size:11px;padding:2px 8px;border-radius:99px;font-weight:600;margin-left:6px}
  .toast{position:fixed;bottom:20px;right:20px;background:#111827;color:#fff;padding:10px 16px;border-radius:8px;font-size:14px;opacity:0;transition:.25s;pointer-events:none}
  .toast.show{opacity:1}
</style>
</head>
<body>
<header><div class="in">
  <h1>🎟️ Admin Ticketeo</h1>
  <nav>
    <?php foreach ($tabs as $k => $label): ?>
      <a href="?t=<?= $k ?>" class="<?= $t === $k ? 'on' : '' ?>"><?= h($label) ?></a>
    <?php endforeach; ?>
  </nav>
</div></header>

<main>
<?php if ($msg): ?><div class="flash ok"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>

<?php /* =========================== CATEGORIAS =========================== */ if ($t === 'categorias'):
    $row = $edit ? (db_all('SELECT * FROM categorias WHERE id=?', [$edit])[0] ?? null) : null; ?>
  <div class="card">
    <h2><?= $row ? 'Editar categoría #' . (int)$row['id'] : 'Nueva categoría' ?></h2>
    <form method="post" class="row">
      <input type="hidden" name="action" value="cat_save">
      <input type="hidden" name="id" value="<?= $row ? (int)$row['id'] : 0 ?>">
      <label>Nombre <input type="text" name="nombre" value="<?= h($row['nombre'] ?? '') ?>" required></label>
      <label>Orden <input type="number" name="orden" value="<?= h($row['orden'] ?? '') ?>" placeholder="auto"></label>
      <button type="submit"><?= $row ? 'Actualizar' : 'Agregar' ?></button>
      <?php if ($row): ?><a class="btn sec" href="?t=categorias">Cancelar</a><?php endif; ?>
    </form>
  </div>
  <div class="card">
    <h2>Categorías (<?= count($categorias) ?>)</h2>
    <table>
      <tr><th>ID</th><th>Nombre</th><th>Orden</th><th></th></tr>
      <?php foreach ($categorias as $c): ?>
      <tr>
        <td><?= (int)$c['id'] ?></td>
        <td><?= h($c['nombre']) ?></td>
        <td><?= h($c['orden']) ?></td>
        <td><div class="acts">
          <a class="btn sec sm" href="?t=categorias&edit=<?= (int)$c['id'] ?>">Editar</a>
          <form method="post" onsubmit="return confirm('¿Eliminar la categoría «<?= h(addslashes($c['nombre'])) ?>»?')">
            <input type="hidden" name="action" value="cat_del"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn del sm">Eliminar</button>
          </form>
        </div></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$categorias): ?><tr><td colspan="4" class="muted">Sin categorías todavía.</td></tr><?php endif; ?>
    </table>
  </div>

<?php /* =========================== PRODUCTOS =========================== */ elseif ($t === 'productos'):
    $row = $edit ? (db_all('SELECT * FROM productos WHERE id=?', [$edit])[0] ?? null) : null;
    $fcat = (int)($_GET['cat'] ?? 0);
    $productos = $fcat
        ? db_all('SELECT * FROM productos WHERE categoria_id=? ORDER BY nombre', [$fcat])
        : db_all('SELECT p.* FROM productos p LEFT JOIN categorias c ON c.id=p.categoria_id ORDER BY c.orden, p.nombre'); ?>
  <div class="card">
    <h2><?= $row ? 'Editar producto #' . (int)$row['id'] : 'Nuevo producto' ?></h2>
    <form method="post" class="row">
      <input type="hidden" name="action" value="prod_save">
      <input type="hidden" name="id" value="<?= $row ? (int)$row['id'] : 0 ?>">
      <label>Categoría
        <select name="categoria_id" required>
          <option value="">— elegir —</option>
          <?php foreach ($categorias as $c): ?>
            <option value="<?= (int)$c['id'] ?>" <?= ($row['categoria_id'] ?? $fcat) == $c['id'] ? 'selected' : '' ?>><?= h($c['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Nombre <input type="text" name="nombre" value="<?= h($row['nombre'] ?? '') ?>" required></label>
      <label>Imagen (nombre en <?= h($IMG_DIR) ?>)
        <div class="imgrow">
          <img id="imgPrev" class="thumb" alt="" <?= !empty($row['img']) ? 'src="' . h($IMG_DIR . $row['img']) . '"' : '' ?>>
          <input type="text" name="img" id="imgName" value="<?= h($row['img'] ?? '') ?>" placeholder="ejemplo.png">
          <input type="file" id="imgFile" accept="image/*">
          <button type="button" class="btn sec sm" onclick="document.getElementById('imgFile').click()">Elegir archivo</button>
        </div>
      </label>
      <label class="chk"><input type="checkbox" name="activo" value="1" <?= (!$row || $row['activo']) ? 'checked' : '' ?>> Activo</label>
      <button type="submit"><?= $row ? 'Actualizar' : 'Agregar' ?></button>
      <?php if ($row): ?><a class="btn sec" href="?t=productos">Cancelar</a><?php endif; ?>
    </form>
  </div>
  <div class="card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px">
      <h2 style="margin:0">Productos (<?= count($productos) ?>)</h2>
      <form method="get" class="row" style="align-items:center">
        <input type="hidden" name="t" value="productos">
        <select name="cat" onchange="this.form.submit()">
          <option value="0">Todas las categorías</option>
          <?php foreach ($categorias as $c): ?>
            <option value="<?= (int)$c['id'] ?>" <?= $fcat == $c['id'] ? 'selected' : '' ?>><?= h($c['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
    </div>
    <table>
      <tr><th>ID</th><th></th><th>Nombre</th><th>Categoría</th><th>Imagen</th><th>Activo</th><th></th></tr>
      <?php foreach ($productos as $p): ?>
      <tr>
        <td><?= (int)$p['id'] ?></td>
        <td><?php if ($p['img']): ?><img class="thumb" src="<?= h($IMG_DIR . $p['img']) ?>" alt="" onerror="this.style.visibility='hidden'"><?php endif; ?></td>
        <td><?= h($p['nombre']) ?></td>
        <td><?= h($catMap[$p['categoria_id']] ?? '—') ?></td>
        <td class="muted"><?= h($p['img']) ?></td>
        <td>
          <span class="badge <?= $p['activo'] ? 'on' : 'off' ?>" style="cursor:pointer" title="Clic para cambiar"
                onclick="toggleProd(this, <?= (int)$p['id'] ?>)"><?= $p['activo'] ? 'Activo' : 'Inactivo' ?></span>
        </td>
        <td><div class="acts">
          <a class="btn sec sm" href="?t=productos&edit=<?= (int)$p['id'] ?>">Editar</a>
          <form method="post" onsubmit="return confirm('¿Eliminar «<?= h(addslashes($p['nombre'])) ?>»?')">
            <input type="hidden" name="action" value="prod_del"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
            <button class="btn del sm">Eliminar</button>
          </form>
        </div></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$productos): ?><tr><td colspan="7" class="muted">Sin productos.</td></tr><?php endif; ?>
    </table>
  </div>

<?php /* =========================== PRODUCTOS_EVENTO =========================== */ else:
    $row = null;
    if ($edit) {
        $row = db_all('SELECT pe.*, p.nombre AS pnombre FROM productos_evento pe JOIN productos p ON p.id=pe.producto_id WHERE pe.id=?', [$edit])[0] ?? null;
        if ($row && !$ev) $ev = (int)$row['evento_id'];
    }
?>
  <div class="card">
    <h2>1. Selecciona el evento</h2>
    <form method="get" class="row">
      <input type="hidden" name="t" value="productos_evento">
      <label>Evento
        <select name="ev" onchange="this.form.submit()">
          <option value="0">— elegir evento —</option>
          <?php foreach ($eventos as $e): ?>
            <option value="<?= (int)$e['id'] ?>" <?= $ev == $e['id'] ? 'selected' : '' ?>>#<?= (int)$e['id'] ?> · <?= h($e['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </form>
  </div>

<?php if ($ev):
    $disponibles = db_all('SELECT p.id, p.nombre, p.img, p.categoria_id FROM productos p LEFT JOIN categorias c ON c.id=p.categoria_id
                           WHERE p.activo=1 AND p.id NOT IN (SELECT producto_id FROM productos_evento WHERE evento_id=?)
                           ORDER BY c.orden, p.nombre', [$ev]);
    $items = db_all('SELECT pe.*, p.nombre AS pnombre, p.img, p.categoria_id, c.nombre AS cnombre
                     FROM productos_evento pe
                     JOIN productos p ON p.id=pe.producto_id
                     LEFT JOIN categorias c ON c.id=p.categoria_id
                     WHERE pe.evento_id=?
                     ORDER BY c.orden, c.id, pe.orden, pe.id', [$ev]);
    $grupos = [];
    foreach ($items as $it) { $grupos[(int)$it['categoria_id']]['nombre'] = $it['cnombre'] ?? 'Sin categoría'; $grupos[(int)$it['categoria_id']]['items'][] = $it; }
?>
  <div class="card">
    <h2>2. <?= $row ? 'Editar «' . h($row['pnombre']) . '»' : 'Agregar producto al evento' ?></h2>
    <form method="post" class="row">
      <input type="hidden" name="action" value="pe_save">
      <input type="hidden" name="id" value="<?= $row ? (int)$row['id'] : 0 ?>">
      <input type="hidden" name="evento_id" value="<?= $ev ?>">
      <?php if (!$row): ?>
      <label>Producto
        <div class="pickrow">
        <img id="pePrev" class="thumb lg" alt="" style="visibility:hidden">
        <select name="producto_id" id="peSelect" required>
          <option value="">— elegir —</option>
          <?php
            $lastCat = null;
            foreach ($disponibles as $d):
                if ($lastCat !== $d['categoria_id']) { if ($lastCat !== null) echo '</optgroup>'; echo '<optgroup label="' . h($catMap[$d['categoria_id']] ?? 'Sin categoría') . '">'; $lastCat = $d['categoria_id']; }
          ?>
            <option value="<?= (int)$d['id'] ?>" data-img="<?= h($d['img']) ?>"><?= h($d['nombre']) ?></option>
          <?php endforeach; if ($lastCat !== null) echo '</optgroup>'; ?>
        </select>
        </div>
      </label>
      <?php endif; ?>
      <label>Precio <input type="number" step="0.01" min="0" name="precio" value="<?= h($row['precio'] ?? '') ?>" required></label>
      <label>Etiqueta <input type="text" name="etiqueta" value="<?= h($row['etiqueta'] ?? '') ?>" placeholder="ej: Nuevo, Oferta"></label>
      <label class="chk"><input type="checkbox" name="disponible" value="1" <?= (!$row || $row['disponible']) ? 'checked' : '' ?>> Disponible</label>
      <button type="submit"><?= $row ? 'Actualizar' : 'Agregar' ?></button>
      <?php if ($row): ?><a class="btn sec" href="?t=productos_evento&ev=<?= $ev ?>">Cancelar</a><?php endif; ?>
    </form>
    <?php if (!$row && !$disponibles): ?><p class="muted" style="margin:10px 0 0">Todos los productos activos ya están en este evento.</p><?php endif; ?>
  </div>

  <div class="card">
    <h2>3. Productos del evento <span class="muted">· arrastra para ordenar dentro de cada categoría</span></h2>
    <?php if (!$grupos): ?><p class="muted">Este evento aún no tiene productos.</p><?php endif; ?>
    <?php foreach ($grupos as $cid => $g): ?>
      <div class="group">
        <h3><?= h($g['nombre']) ?> <small>(<?= count($g['items']) ?>)</small></h3>
        <div class="sortable">
          <?php foreach ($g['items'] as $it): ?>
          <div class="item <?= $it['disponible'] ? '' : 'hidden-item' ?>" draggable="true" data-id="<?= (int)$it['id'] ?>">
            <span class="handle">⠿</span>
            <?php if ($it['img']): ?><img class="thumb" src="<?= h($IMG_DIR . $it['img']) ?>" alt="" onerror="this.style.visibility='hidden'"><?php endif; ?>
            <div class="grow">
              <div class="name"><?= h($it['pnombre']) ?><?php if ($it['etiqueta']): ?><span class="tag"><?= h($it['etiqueta']) ?></span><?php endif; ?></div>
              <div class="meta">orden <span class="ord"><?= (int)$it['orden'] ?></span></div>
            </div>
            <div class="price">$<?= number_format((float)$it['precio'], 2) ?></div>
            <button type="button" class="btn sm <?= $it['disponible'] ? '' : 'sec' ?>" onclick="toggleDisp(this)"><?= $it['disponible'] ? '👁 Mostrando' : '🚫 Oculto' ?></button>
            <a class="btn sec sm" href="?t=productos_evento&ev=<?= $ev ?>&edit=<?= (int)$it['id'] ?>">Editar</a>
            <form method="post" style="margin:0" onsubmit="return confirm('¿Quitar este producto del evento?')">
              <input type="hidden" name="action" value="pe_del"><input type="hidden" name="id" value="<?= (int)$it['id'] ?>"><input type="hidden" name="evento_id" value="<?= $ev ?>">
              <button class="btn del sm">Quitar</button>
            </form>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php endif; ?>
</main>

<div class="toast" id="toast"></div>

<script>
const IMG_DIR = "imgs/" + <?= json_encode($IMG_DIR) ?>;

function toast(msg){const t=document.getElementById('toast');t.textContent=msg;t.classList.add('show');clearTimeout(t._h);t._h=setTimeout(()=>t.classList.remove('show'),1600);}
async function post(data){
  const r = await fetch('admin.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data)});
  return r.json();
}

/* ---- Selector de archivo: solo rellena el nombre ---- */
const fileIn=document.getElementById('imgFile'), nameIn=document.getElementById('imgName'), prev=document.getElementById('imgPrev');
if(fileIn){
  fileIn.addEventListener('change',()=>{ if(fileIn.files[0]){ nameIn.value=fileIn.files[0].name; updPrev(); } });
  nameIn.addEventListener('input',updPrev);
  function updPrev(){ prev.src = nameIn.value ? IMG_DIR+nameIn.value : ''; }
}

/* ---- Logo del producto seleccionado (productos por evento) ---- */
const peSel=document.getElementById('peSelect'), pePrev=document.getElementById('pePrev');
if(peSel){
  peSel.addEventListener('change',()=>{
    const img=peSel.selectedOptions[0]?.dataset.img;
    if(img){ pePrev.src=img; pePrev.style.visibility='visible'; }
    else { pePrev.removeAttribute('src'); pePrev.style.visibility='hidden'; }
  });
  pePrev.onerror=()=>{ pePrev.style.visibility='hidden'; };
}

/* ---- Activo/Inactivo de producto ---- */
async function toggleProd(el,id){
  const r=await post({ajax:'prod_toggle',id});
  if(r.ok){ el.textContent=r.activo?'Activo':'Inactivo'; el.className='badge '+(r.activo?'on':'off'); }
  else toast('Error: '+(r.error||''));
}

/* ---- Mostrar / ocultar en evento ---- */
async function toggleDisp(btn){
  const item=btn.closest('.item');
  const r=await post({ajax:'pe_toggle',id:item.dataset.id});
  if(!r.ok){ toast('Error: '+(r.error||'')); return; }
  item.classList.toggle('hidden-item', !r.disponible);
  btn.textContent = r.disponible ? '👁 Mostrando' : '🚫 Oculto';
  btn.classList.toggle('sec', !r.disponible);
  toast(r.disponible ? 'Ahora se muestra' : 'Ahora está oculto');
}

/* ---- Drag & drop por categoría ---- */
document.querySelectorAll('.sortable').forEach(list=>{
  let dragged=null;
  list.addEventListener('dragstart',e=>{
    dragged=e.target.closest('.item'); if(!dragged) return;
    dragged.classList.add('dragging'); e.dataTransfer.effectAllowed='move';
    e.dataTransfer.setData('text/plain',dragged.dataset.id);
  });
  list.addEventListener('dragover',e=>{
    if(!dragged || dragged.parentNode!==list) return;
    e.preventDefault();
    const after=[...list.querySelectorAll('.item:not(.dragging)')].reduce((closest,child)=>{
      const box=child.getBoundingClientRect(), off=e.clientY-box.top-box.height/2;
      return (off<0 && off>closest.off)?{off,el:child}:closest;
    },{off:-Infinity}).el;
    if(after==null) list.appendChild(dragged); else list.insertBefore(dragged,after);
  });
  list.addEventListener('dragend',async ()=>{
    if(!dragged) return;
    dragged.classList.remove('dragging'); dragged=null;
    const ids=[...list.querySelectorAll('.item')].map(i=>i.dataset.id);
    list.querySelectorAll('.item .ord').forEach((s,i)=>s.textContent=i+1);
    const r=await post({ajax:'pe_order',ids:JSON.stringify(ids)});
    toast(r.ok?'Orden guardado ✓':'Error al guardar el orden');
  });
});
</script>
</body>
</html>