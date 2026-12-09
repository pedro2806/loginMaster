<?php
/**
 * vista_como.php — "Ver messbook como otra persona", para BI.
 *
 * Sirve para revisar cambios tal como los ve alguien más, sin pedirle su
 * contraseña y sin que su pop-up de avisos quede aceptado a su nombre.
 *
 * Cómo funciona: la sesión del portal son las cookies que escribe index.php al
 * entrar (noEmpleadoL, id_usuarioL, ... y las *BI de Tickets). Todo el portal,
 * sus pestañas embebidas y las tarjetas de Sistemas leen esas cookies. Por eso
 * "ver como" no es un filtro: CAMBIA esas cookies por las de la otra persona
 * (js/vista_como.js, con los datos de acciones_vista_como.php). La cookie
 * VC_COOKIE guarda el noEmpleado de quien está viendo de verdad. Mientras
 * exista y sea distinta de noEmpleadoL, el modo está activo, y con ella se
 * vuelve al usuario propio.
 *
 * Desde auth.php (dic-2026) también hay sesión PHP, y debe tener el mismo
 * noEmpleado que la cookie noEmpleadoL. acciones_vista_como.php la cambia junto
 * con las cookies (vcPonerSesion), al entrar y al salir.
 *
 * Dos fuentes para "quién está viendo de verdad", cada una para lo suyo:
 *  - VC_COOKIE (vcActivo, vcModoActivo, vcNoEmpleadoReal): sólo para PINTAR el
 *    letrero y APAGAR pop-ups y avisos. No va firmada, pero ponerla a mano sólo
 *    le bloquea a uno sus propios pop-ups. Y sigue sirviendo aunque se pierda la
 *    sesión PHP: ahí lo seguro es seguir bloqueando.
 *  - La sesión PHP (VC_SESION, vcOrigenSesion): para DAR una identidad, o sea a
 *    quién regresa «Volver a mi usuario» y quién puede brincar a otra persona.
 *    Vive en el servidor, así que no se puede editar en el navegador como la
 *    cookie.
 */

const VC_DEPTOS = [27];             // BI: quien puede ver como otra persona
const VC_COOKIE = 'vcOrigenL';      // noEmpleado real mientras dura el modo (para pintar y bloquear)
const VC_SESION = 'vistaComo';      // en $_SESSION: ['origen' => real, 'viendo' => a quién] (para dar identidad)

/** El número si tiene forma de noEmpleado; si no, ''. */
function vcNumero($valor): string {
    $valor = trim((string)$valor);
    return preg_match('/^\d{1,11}$/', $valor) ? $valor : '';
}

/** Quién está viendo de verdad: el origen si el modo está activo; si no, el de la sesión. */
function vcNoEmpleadoReal(): string {
    $origen = vcNumero($_COOKIE[VC_COOKIE] ?? '');
    return $origen !== '' ? $origen : vcNumero($_COOKIE['noEmpleadoL'] ?? '');
}

/**
 * Quién está viendo de verdad según la sesión PHP; '' si la sesión no tiene el
 * modo. Lo usa acciones_vista_como.php para entrar y salir. Necesita la sesión
 * abierta (auth.php).
 *
 * Sólo vale si la sesión sigue en la persona que se está viendo y VC_COOKIE
 * dice el mismo origen. logout.php borra las cookies pero no destruye la
 * sesión: si después entra otra persona en ese navegador, login.php cambia
 * $_SESSION['noEmpleado'] e index.php borra VC_COOKIE. Con esta revisión, la
 * marca que quedó vieja no la regresa a la cuenta de BI; se descarta.
 */
function vcOrigenSesion(): string {
    $vc = $_SESSION[VC_SESION] ?? null;
    if (!is_array($vc)) return '';
    $origen  = vcNumero($vc['origen'] ?? '');
    $viendo  = vcNumero($vc['viendo'] ?? '');
    $vigente = $origen !== '' && $viendo !== ''
        && vcNumero($_SESSION['noEmpleado'] ?? '') === $viendo
        && vcNumero($_COOKIE[VC_COOKIE] ?? '') === $origen;
    if (!$vigente) {
        unset($_SESSION[VC_SESION]);
        return '';
    }
    return $origen;
}

/** ¿Está viendo como otra persona? (por la cookie: para pintar y bloquear) */
function vcActivo(): bool {
    $origen = vcNumero($_COOKIE[VC_COOKIE] ?? '');
    return $origen !== '' && $origen !== vcNumero($_COOKIE['noEmpleadoL'] ?? '');
}

/**
 * ¿Está viendo como otra persona alguien que SÍ puede? Es lo que usan
 * inicio.php (letrero, pop-ups apagados) y acciones_avisos.php (avisos en
 * solo lectura). Una VC_COOKIE puesta a mano por alguien fuera de BI no
 * cuenta: para el portal esa persona está en su sesión normal.
 */
function vcModoActivo(mysqli $conn): bool {
    return vcActivo() && vcPuedeUsar($conn, vcNoEmpleadoReal());
}

/** ¿Puede usar "ver como"? BI (VC_DEPTOS), con cuenta activa. Va con el noEmpleado REAL. */
function vcPuedeUsar(mysqli $conn, string $noEmpleado): bool {
    if (vcNumero($noEmpleado) === '') return false;
    $deptos = implode(',', array_map('intval', VC_DEPTOS));
    $stmt = $conn->prepare("SELECT 1 FROM mess_rrhh.usuarios
                             WHERE noEmpleado = ? AND estatus = 1 AND departamento IN ($deptos) LIMIT 1");
    $stmt->bind_param('s', $noEmpleado);
    $stmt->execute();
    $si = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $si;
}

/**
 * Los datos de sesión de un empleado activo, con la MISMA forma que regresa
 * login.php al entrar. js/vista_como.js los escribe en las cookies igual que
 * index.php. Agrega `es_agente`, que no va a las cookies. null si no hay
 * cuenta activa con ese número.
 */
function vcDatosSesion(mysqli $conn, string $noEmpleado): ?array {
    if (vcNumero($noEmpleado) === '') return null;
    // El mismo SELECT de login.php, pero por noEmpleado en vez de usuario o correo.
    $stmt = $conn->prepare("SELECT u.id_usuario, u.usuario, u.nombre, u.noEmpleado, u.rol, u.correo, u.foto,
                                   u.nombres, u.apellidos, u.tipo_usr,
                                   k.Password_KPI
                              FROM mess_rrhh.usuarios u
                              LEFT JOIN mess_rrhh.accesos_kpis k ON u.correo = k.Correo
                             WHERE u.noEmpleado = ? AND u.estatus = 1
                             LIMIT 1");
    $stmt->bind_param('s', $noEmpleado);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return null;

    $nombreCompleto = trim(($row['nombres'] ?? '') . ' ' . ($row['apellidos'] ?? ''));
    if ($nombreCompleto === '') $nombreCompleto = $row['nombre'];
    return [
        'id'              => $row['id_usuario'],
        'usuario'         => $row['usuario'],
        'nombre'          => $row['nombre'],
        'nombres'         => $row['nombres'] ?? '',
        'apellidos'       => $row['apellidos'] ?? '',
        'nombre_completo' => $nombreCompleto,
        'noEmpleado'      => $row['noEmpleado'],
        'rol'             => $row['rol'],
        'email'           => $row['correo'],
        'foto'            => $row['foto'],
        'kpis'            => $row['Password_KPI'],
        'es_agente'       => strtoupper(trim((string)$row['tipo_usr'])) === 'AGENTE',
    ];
}
