<?php
/**
 * acciones_vista_como.php — Endpoint JSON de "Ver messbook como otra persona"
 * (includes/vista_como.php, js/vista_como.js).
 *
 *   entrar — los datos de sesión de la persona (noEmpleado) y el número real de
 *            quien la va a ver. Funciona también si ya está viendo a alguien
 *            más: brinca de una persona a otra.
 *   salir  — los datos de sesión de quien está viendo de verdad (VC_COOKIE).
 *
 * Este archivo NO escribe cookies. Regresa los datos y js/vista_como.js los
 * escribe igual que index.php al iniciar sesión (mismos nombres, path,
 * codificación y duración). Así hay un solo formato de sesión.
 *
 * Las dos acciones son sólo para BI (vcPuedeUsar), con el noEmpleado REAL, y
 * quedan registradas en accesos_historial (accion 'vista_como' /
 * 'vista_como_fin'): quién vio a quién y cuándo.
 *
 * CREDENCIAL: las cookies noEmpleadoL y VC_COOKIE, sin firma, como el resto del
 * portal.
 */

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0');
// ../incidencias/conn.php imprime saltos de línea: que no se cuelen antes del JSON.
ob_start();

require_once __DIR__ . '/includes/vista_como.php';

function vcResponder(bool $success, string $message = '', array $extra = []): void {
    ob_end_clean();
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

/** El error real va al log; a quien lo usa, un mensaje que entienda. */
function vcFallo(string $mensaje, Throwable $e): void {
    error_log('messbook acciones_vista_como: ' . $e->getMessage());
    vcResponder(false, $mensaje);
}

/**
 * Renglón en accesos_historial, con las columnas de registrarAcceso() de
 * login.php. Quien actúa es el usuario REAL; `entrada_login` dice a quién vio.
 * Si falla, se registra en el log y se sigue: la bitácora no detiene el cambio.
 */
function vcRegistrar(mysqli $conn, ?array $real, string $noReal, string $accion, string $resultado, ?string $motivo, string $detalle): void {
    try {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
        if (strpos($ip, ',') !== false) $ip = trim(explode(',', $ip)[0]);
        $ip        = substr($ip, 0, 45);
        $navegador = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);
        $idUsuario = $real ? (int)$real['id'] : null;
        $usuario   = $real ? (string)$real['usuario'] : null;
        $noEmp     = (int)$noReal;
        $detalle   = mb_substr($detalle, 0, 150, 'UTF-8');

        $stmt = $conn->prepare('INSERT INTO mess_rrhh.accesos_historial
                                    (id_usuario, usuario, noEmpleado, entrada_login, resultado, motivo, ip, navegador, fecha_acceso, accion)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)');
        $stmt->bind_param('isissssss', $idUsuario, $usuario, $noEmp, $detalle, $resultado, $motivo, $ip, $navegador, $accion);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('messbook acciones_vista_como: no se registró en accesos_historial: ' . $e->getMessage());
    }
}

/** Lo que va a las cookies: los datos de sesión sin `es_agente`. */
function vcSesion(array $datos): array {
    unset($datos['es_agente']);
    return $datos;
}


// ── Credencial ───────────────────────────────────────────────────────────────
$noReal = vcNoEmpleadoReal();
if ($noReal === '') vcResponder(false, 'Tu sesión expiró. Vuelve a iniciar sesión.', ['expirada' => true]);

try {
    require_once __DIR__ . '/../incidencias/conn.php';
    mysqli_set_charset($conn, 'utf8mb4');
    $puede = vcPuedeUsar($conn, $noReal);
    $real  = vcDatosSesion($conn, $noReal);
} catch (Throwable $e) {
    vcFallo('No pudimos revisar tu permiso. Inténtalo de nuevo en un momento.', $e);
}

$accion = (string)($_POST['accion'] ?? '');


// ── entrar ───────────────────────────────────────────────────────────────────
if ($accion === 'entrar') {
    $noDestino = vcNumero($_POST['noEmpleado'] ?? '');
    if (!$puede) {
        vcRegistrar($conn, $real, $noReal, 'vista_como', 'fallido', 'sin_permiso', $noReal . ' → ' . $noDestino);
        vcResponder(false, 'No tienes permiso para ver messbook como otra persona.');
    }
    if ($noDestino === '') vcResponder(false, 'Falta el número de empleado.');
    if ($noDestino === $noReal) vcResponder(false, 'Esa cuenta es la tuya. Para regresar a ella usa «Volver a mi usuario».');

    try {
        $destino = vcDatosSesion($conn, $noDestino);
    } catch (Throwable $e) {
        vcFallo('No pudimos cargar los datos de esa persona.', $e);
    }
    if (!$destino) vcResponder(false, 'Esa persona no tiene una cuenta activa en messbook.');
    // Los agentes de IA (tipo_usr = 'AGENTE') no entran al portal: no hay nada que ver como ellos.
    if ($destino['es_agente']) vcResponder(false, 'Las cuentas de los agentes de IA no entran a messbook.');

    vcRegistrar($conn, $real, $noReal, 'vista_como', 'exito', null,
                $noReal . ' → ' . $noDestino . ' ' . $destino['nombre_completo']);
    vcResponder(true, '', ['sesion' => vcSesion($destino), 'origen' => $noReal]);
}


// ── salir ────────────────────────────────────────────────────────────────────
// Si el modo ya no está activo, igual regresa los datos propios: volver dos
// veces (dos pestañas abiertas) no es error.
if ($accion === 'salir') {
    if (!$puede || !$real) {
        vcResponder(false, 'No pudimos regresarte a tu usuario. Cierra sesión y vuelve a entrar.');
    }
    $noViendo = vcNumero($_COOKIE['noEmpleadoL'] ?? '');
    vcRegistrar($conn, $real, $noReal, 'vista_como_fin', 'exito', null, $noReal . ' ← ' . $noViendo);
    vcResponder(true, '', ['sesion' => vcSesion($real)]);
}

vcResponder(false, 'Acción no válida.');
