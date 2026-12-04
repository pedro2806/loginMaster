<?php
/**
 * auth.php — validación central de sesión para loginMaster.
 *
 * Como en trace (trace/auth.php): la sesión PHP la pone login.php
 * ($_SESSION['noEmpleado']) y el login además deja la cookie persistente
 * noEmpleadoL (Path /, la pone index.php con JS). Antes, cada vista de
 * loginMaster revisaba solo la cookie, en silencio y sin mensaje:
 * inicio.php hacía window.location.assign("index.php") si noEmpleadoL
 * estaba vacía, y la sesión PHP podía morir antes (php.ini fija
 * session.gc_maxlifetime = 2880, 48 min) sin que nadie lo avisara.
 *
 * Reglas (mismo patrón que trace):
 *  1. La sesión dura 12 h (43200 s),
 *     con el mismo almacén que ya usa
 *     loginMaster (/var/cpanel/php/sessions/ea-php82) cuando ese
 *     directorio existe en el servidor. En local (WAMP) no se fuerza el
 *     save_path, para no romper la sesión local.
 *  2. La caducidad se verifica AQUÍ con la última actividad guardada en
 *     la sesión (lm_ultima_actividad), no solo con gc_maxlifetime: el
 *     recolector de PHP borra el archivo de sesión solo de vez en
 *     cuando, así que una sesión vencida puede seguir leyéndose. Si
 *     pasa el tiempo sin actividad, la sesión se destruye y se borran
 *     las cookies de identidad, y se va al login con mensaje. Cada
 *     petición válida refresca la última actividad.
 *  3. La sesión sola no basta: la cookie noEmpleadoL debe estar
 *     presente y ser el mismo número que la sesión. Si la cookie
 *     caducó o se borró, la sesión ya no vale aunque siga viva, se
 *     destruye y se va al login con mensaje. Así nunca se queda el
 *     inicio en "Usuario Desconocido": sin cookie, al login.
 *  4. Si no hay sesión, se restaura SOLO desde la cookie noEmpleadoL,
 *     solo si es solo dígitos. La cookie noEmpleado sin sufijo NO se
 *     acepta: la pone el JS de inicio.php (syncCookieNoEmpleado) para el
 *     endpoint de Sala de Juntas y no tiene expires, así que nunca
 *     caduca y reviviría la sesión aunque todo lo demás ya venció.
 *     La cookie no se valida contra BD aquí, igual que en trace.
 *  5. Si no hay sesión ni cookie válida, la sesión caducó: se niega y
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

define('LOGINMASTER_SESSION_LIFETIME', 43200); // 12 horas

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

function loginMasterCerrarSesion(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    // Borrar las cookies de identidad para que no revivan la sesión.
    foreach (['noEmpleadoL', 'noEmpleado'] as $cookieName) {
        setcookie($cookieName, '', time() - 3600, '/');
    }
}

function loginMasterNoEmpleado(): string
{
    $ahora = time();
    $noEmpleado = trim((string)($_SESSION['noEmpleado'] ?? ''));
    if ($noEmpleado !== '' && ctype_digit($noEmpleado)) {
        $ultimo = (int)($_SESSION['lm_ultima_actividad'] ?? 0);
        if ($ultimo > 0 && ($ahora - $ultimo) > LOGINMASTER_SESSION_LIFETIME) {
            // Vencida por inactividad: el recolector de PHP no la borró,
            // así que se destruye aquí y se va al login con mensaje.
            loginMasterCerrarSesion();
            return '';
        }
        // La sesión sola no basta (ver regla 3): sin la cookie
        // noEmpleadoL, o con otro número, el login ya terminó aunque
        // la sesión siga viva. Sin cookie, al login con mensaje.
        $cookie = trim((string)($_COOKIE['noEmpleadoL'] ?? ''));
        if ($cookie === '' || !ctype_digit($cookie) || $cookie !== $noEmpleado) {
            loginMasterCerrarSesion();
            return '';
        }
        $_SESSION['lm_ultima_actividad'] = $ahora;
        return $noEmpleado;
    }

    // Fallback: la sesión PHP murió o nunca se compartió, pero el login
    // sigue vigente por su cookie persistente noEmpleadoL (Path /), que
    // sí tiene vencimiento. La cookie sin sufijo no se acepta (ver regla 4).
    $desdeCookie = trim((string)($_COOKIE['noEmpleadoL'] ?? ''));
    if ($desdeCookie !== '' && ctype_digit($desdeCookie)) {
        $_SESSION['noEmpleado'] = $desdeCookie;
        $_SESSION['lm_ultima_actividad'] = $ahora;
        return $desdeCookie;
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
