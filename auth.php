<?php
/**
 * auth.php — validación central de sesión para loginMaster.
 *
 * Como en trace (trace/auth.php): la sesión PHP la pone login.php
 * ($_SESSION['noEmpleado']) y el login además deja la cookie persistente
 * noEmpleadoL (Path /, ~27.75 h, la pone index.php con JS). Antes, cada
 * vista de loginMaster revisaba solo la cookie, en silencio y sin mensaje:
 * inicio.php hacía window.location.assign("index.php") si noEmpleadoL
 * estaba vacía, y la sesión PHP podía morir antes (php.ini fija
 * session.gc_maxlifetime = 2880, 48 min) sin que nadie lo avisara.
 *
 * Reglas (mismo patrón que trace):
 *  1. La sesión dura 1 min (60 s) — PRUEBA TEMPORAL, regresar a 12 h,
 *     con el mismo almacén que ya usa
 *     loginMaster (/var/cpanel/php/sessions/ea-php82) cuando ese
 *     directorio existe en el servidor. En local (WAMP) no se fuerza el
 *     save_path, para no romper la sesión local.
 *  2. Si $_SESSION['noEmpleado'] ya existe y es numérico, se acepta.
 *  3. Si no, se restaura desde la cookie noEmpleadoL (o noEmpleado),
 *     solo si es solo dígitos, igual que hace inicio.php de loginMaster
 *     y traceNoEmpleado() en trace. La cookie no se valida contra BD
 *     aquí, igual que en trace.
 *  4. Si no hay sesión ni cookie válida, la sesión caducó: se niega y
 *     se hace exit SIEMPRE, con mensaje y al login (index.php):
 *     - AJAX/JSON -> 401 con JSON {success:false,
 *       message:'Tu sesión caducó. Vuelve a iniciar sesión.',
 *       redirect:'index.php?sesion=caducada'} para que el JS muestre
 *       el mensaje y redirija al login.
 *     - Vista normal -> header('Location: index.php?sesion=caducada')
 *       + fallback JS + exit. index.php lee ?sesion=caducada y muestra
 *       el aviso con SweetAlert2.
 *
 * Incluir como PRIMERA línea en las vistas, antes de cualquier salida
 * (HTML, echo o header), por ejemplo en inicio.php:
 *   <?php require_once __DIR__ . '/auth.php'; loginMasterRequireLogin(); ?>
 *
 * No emite salida en el camino feliz. No toca el login (index.php /
 * login.php) ni el cierre de sesión (logout.php).
 */

define('LOGINMASTER_SESSION_LIFETIME', 60); // 1 minuto — PRUEBA TEMPORAL, regresar a 12 h

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', (string)LOGINMASTER_SESSION_LIFETIME);
    ini_set('session.cookie_lifetime', (string)LOGINMASTER_SESSION_LIFETIME);
    ini_set('session.cookie_path', '/');
    $loginMasterSessionPath = '/var/cpanel/php/sessions/ea-php82';
    if (is_dir($loginMasterSessionPath)) {
        ini_set('session.save_path', $loginMasterSessionPath);
    }
    session_start();
}

function loginMasterNoEmpleado(): string
{
    $noEmpleado = trim((string)($_SESSION['noEmpleado'] ?? ''));
    if ($noEmpleado !== '' && ctype_digit($noEmpleado)) {
        return $noEmpleado;
    }

    // Fallback: la sesión PHP murió o nunca se compartió, pero el login
    // sigue vigente por su cookie persistente noEmpleadoL (Path /).
    foreach (['noEmpleadoL', 'noEmpleado'] as $cookieName) {
        $desdeCookie = trim((string)($_COOKIE[$cookieName] ?? ''));
        if ($desdeCookie !== '' && ctype_digit($desdeCookie)) {
            $_SESSION['noEmpleado'] = $desdeCookie;
            return $desdeCookie;
        }
    }

    return '';
}

function loginMasterRequireLogin(): void
{
    if (loginMasterNoEmpleado() !== '') {
        return;
    }

    $mensaje = 'Tu sesión caducó. Vuelve a iniciar sesión.';
    $destino = 'index.php?sesion=caducada';

    $esAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (isset($_SERVER['HTTP_ACCEPT']) && strpos((string)$_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

    if ($esAjax) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $mensaje, 'redirect' => $destino]);
        exit;
    }

    header('Location: ' . $destino);
    echo '<script>window.location.assign("' . $destino . '")</script>';
    exit;
}
