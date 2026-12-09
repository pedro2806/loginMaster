<?php
/**
 * acciones_vista_como.php — Endpoint JSON de "Ver messbook como otra persona"
 * (includes/vista_como.php, js/vista_como.js).
 *
 *   entrar — los datos de sesión de la persona (noEmpleado) y el número real de
 *            quien la va a ver. Funciona también si ya está viendo a alguien
 *            más: brinca de una persona a otra.
 *   salir  — los datos de sesión de quien está viendo de verdad (el origen que
 *            guarda la sesión PHP, vcOrigenSesion).
 *
 * Este archivo NO escribe cookies. Regresa los datos y js/vista_como.js los
 * escribe igual que index.php al iniciar sesión (mismos nombres, path,
 * codificación y duración). Así hay un solo formato de sesión.
 *
 * Lo que SÍ cambia aquí es la sesión PHP (vcPonerSesion). auth.php (la usa
 * inicio.php) pide que $_SESSION['noEmpleado'] y la cookie noEmpleadoL sean el
 * mismo número; si no, da la sesión por caducada, la destruye y manda al login.
 * Como js/vista_como.js cambia noEmpleadoL, la sesión se pasa aquí al mismo
 * número, antes de que el JS escriba las cookies.
 *
 * Las dos acciones son sólo para BI (vcPuedeUsar), con el noEmpleado REAL, y
 * quedan registradas en accesos_historial (accion 'vista_como' /
 * 'vista_como_fin'): quién vio a quién y cuándo.
 *
 * CREDENCIAL: quién está en la sesión, con las reglas de auth.php
 * (loginMasterNoEmpleado). Con el modo activo, quién está viendo de verdad sale
 * de la sesión PHP (VC_SESION), no de VC_COOKIE. Si la cookie dice que hay
 * modo y la sesión no lo sabe (se perdió la sesión, o la cookie se puso a
 * mano), no hay forma segura de saber a quién regresar: se cierra la sesión y
 * se manda al login. Ojo: auth.php todavía revive la sesión desde noEmpleadoL,
 * que no va firmada (ver project-security-issues).
 */

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0');
// ../incidencias/conn.php imprime saltos de línea: que no se cuelen antes del JSON.
ob_start();

require_once __DIR__ . '/includes/vista_como.php';
// La sesión PHP con la misma configuración que inicio.php (duración, almacén) y
// sus mismas reglas (loginMasterNoEmpleado, abajo). No se usa
// loginMasterRequireLogin() porque redirige con HTML; aquí se responde JSON.
require_once __DIR__ . '/auth.php';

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

/**
 * La sesión PHP pasa a la persona de $datos (vcDatosSesion), con los mismos
 * campos que guarda login.php al entrar, y cuenta como actividad para auth.php.
 * Así, cuando js/vista_como.js reescriba noEmpleadoL, la sesión y la cookie
 * dicen lo mismo y auth.php no la da por caducada.
 *
 * $origen = quién está viendo de verdad (al entrar o brincar): queda en
 * VC_SESION. Sin $origen (al salir) se quita la marca del modo.
 */
function vcPonerSesion(array $datos, string $origen = ''): void {
    $_SESSION['id_usuario']          = $datos['id'];
    $_SESSION['usuario']             = $datos['usuario'];
    $_SESSION['nombre']              = $datos['nombre'];
    $_SESSION['rol']                 = $datos['rol'];
    $_SESSION['noEmpleado']          = (string)$datos['noEmpleado'];
    $_SESSION['lm_ultima_actividad'] = time();
    if ($origen !== '') {
        $_SESSION[VC_SESION] = ['origen' => $origen, 'viendo' => (string)$datos['noEmpleado']];
    } else {
        unset($_SESSION[VC_SESION]);
    }
}

/** Sesión caducada o sin forma segura de saber a quién regresar: al login, como auth.php. */
function vcExpirada(): void {
    vcResponder(false, 'Tu sesión caducó. Vuelve a iniciar sesión.',
                ['expirada' => true, 'redirect' => 'index.php?sesion=caducada']);
}


// ── Credencial ───────────────────────────────────────────────────────────────
// Quién está en la sesión ahora, con las mismas reglas que inicio.php.
$noSesion = loginMasterNoEmpleado();
if ($noSesion === '') vcExpirada();

// Quién está viendo de verdad. Fuera del modo es quien está en la sesión; con
// el modo activo, el origen que guarda la sesión. Si VC_COOKIE dice que hay
// modo y la sesión no lo sabe, no se le cree a la cookie: al login.
$noReal = vcOrigenSesion();
if ($noReal === '') {
    if (vcActivo()) {
        loginMasterCerrarSesion();
        vcExpirada();
    }
    $noReal = $noSesion;
}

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
    vcPonerSesion($destino, $noReal);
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
    vcPonerSesion($real);
    vcResponder(true, '', ['sesion' => vcSesion($real)]);
}

vcResponder(false, 'Acción no válida.');
