<?php
session_start();
include '../incidencias/conn.php';
if (empty($_COOKIE['noEmpleadoL'])) {
    echo '<script>window.location.assign("index.php")</script>';
    exit;
}
$empleadosAdmin = [276, 403, 569, 523, 183];
$esAdmin = isset($_COOKIE['noEmpleadoL']) && in_array($_COOKIE['noEmpleadoL'], $empleadosAdmin);

// "Ver messbook como otra persona" (BI; includes/vista_como.php). Con el modo
// activo las cookies YA son las de la otra persona, así que todo lo de abajo
// sale como ella lo ve. Aquí sólo se pinta el letrero y se apagan los pop-ups
// que la harían aceptar o "ver" algo (avisos, contraseña de fábrica,
// cumpleaños). Los avisos además quedan en solo lectura en acciones_avisos.php.
require_once __DIR__ . '/includes/vista_como.php';
$vistaComo   = false;
// Botón "Ver messbook como esta persona" del Directorio: va con quien está
// viendo DE VERDAD, así que sigue saliendo mientras ya ves como alguien más
// (se brinca de una persona a otra). acciones_vista_como.php lo revisa otra vez.
$vcReal      = vcNoEmpleadoReal();
$puedeVerComo = false;
try {
    $vistaComo    = vcModoActivo($conn);
    $puedeVerComo = vcPuedeUsar($conn, $vcReal);
} catch (Throwable $e) {
    // Sin el letrero el inicio sigue sirviendo: no se tumba por esto.
    error_log('inicio.php vista_como: ' . $e->getMessage());
}

// MessbookID: terminado pero todavía NO liberado. En false no se dibuja el dato
// en la tarjeta de perfil, ni el lápiz, ni el modal, y tampoco se le pide al
// servidor. Los endpoints de acciones_inicio.php se quedan como están (nadie los
// llama), así que para liberarlo basta con poner true aquí.
$mostrarMessbookID = false;

// Logos (portal, pie, favicon y tarjetas de Sistemas) y colores del tema: los
// de la versión de evento activa, si no los de la predeterminada, si no los de código
// (includes/tema.php). BI los cambia desde el logo de la columna
// (modalTemas.php, $puedeTema). Reemplaza al corte de Día de Muertos que vivía
// en includes/temporada.php.
require_once __DIR__ . '/includes/tema.php';
$logosTema = mbTemaLogos($conn);
$coloresTema = mbTemaColores($conn);
$puedeTema = false;
try {
    $puedeTema = mbTemaPuedeAdministrar($conn, (string)$_COOKIE['noEmpleadoL']);
} catch (Throwable $e) {
    // Sin el modal el logo sigue saliendo: no se tumba el inicio por esto.
    error_log('inicio.php tema: ' . $e->getMessage());
}

// Acceso especial a la pestaña KPI's (tabla accesos_especiales, gestionada desde modalAccesosEspeciales.php).
// El campo inf_adicional guarda el pk (contraseña) que se inyecta al iframe de KPIs.
$tieneKpis = false;
$kpisPk = '';
if (!empty($_COOKIE['noEmpleadoL'])) {
    $noEmpKpis = intval($_COOKIE['noEmpleadoL']);
    $stmtKpis = $conn->prepare("SELECT inf_adicional FROM accesos_especiales
                                WHERE noEmpleado = ? AND sistema = 'kpis' AND opcion = 'verKpis' AND estatus = 1
                                LIMIT 1");
    $stmtKpis->bind_param("i", $noEmpKpis);
    $stmtKpis->execute();
    $rowKpis = $stmtKpis->get_result()->fetch_assoc();
    if ($rowKpis) {
        $tieneKpis = true;
        $kpisPk = trim((string)$rowKpis['inf_adicional']);
    }
    $stmtKpis->close();
}

// Tableros de la pestaña KPI's, desde mess_rrhh.enlaces_kpis (Password_KPI,
// Nombre, Enlace). Antes esto se resolvía embebiendo kpis_pbi/index.php, que
// consultaba esta misma tabla y dibujaba un botón por fila; se traía además su
// propio scroll y un min-height:2000px que dejaba una franja en blanco bajo el
// tablero. Al leer la tabla aquí, el reporte de Power BI se embebe directo y
// esa página intermedia deja de hacer falta.
$kpisTableros = [];
if ($tieneKpis) {
    // El pk sale del acceso especial; la cookie queda como respaldo, igual que
    // cuando se le pasaba por querystring a la página intermedia.
    $passkpis = $kpisPk !== '' ? $kpisPk : (isset($_COOKIE['UsrKpis']) ? $_COOKIE['UsrKpis'] : '');

    // inf_adicional admite VARIAS contraseñas separadas por coma
    // ("Seguimiento_Labs26, aM04_LOP"): hay jefes que necesitan los tableros de
    // dos áreas y la tabla no tiene cómo darles dos accesos — el modal rechaza
    // la fila duplicada (modalAccesosEspeciales.php, "El usuario ya tiene este
    // acceso") y la consulta de arriba trae LIMIT 1, así que una segunda fila
    // se elegiría sin criterio definido. Se resuelve aquí, partiendo el campo.
    $kpisPks = [];
    foreach (explode(',', $passkpis) as $p) {
        $p = trim($p);
        // Se filtra con in_array en vez de array_unique al final porque hay que
        // conservar el orden en que se escribieron: de él depende cuál tablero
        // abre por defecto.
        if ($p !== '' && !in_array($p, $kpisPks, true)) {
            $kpisPks[] = $p;
        }
    }

    if ($kpisPks) {
        $marcas = implode(',', array_fill(0, count($kpisPks), '?'));
        // FIELD() ordena por la posición de la contraseña dentro del campo, así
        // que los tableros de la primera van primero. Con una sola contraseña
        // devuelve 1 para todas las filas y el orden queda igual que antes: quien
        // ya tenía acceso ve exactamente la misma lista y el mismo tablero inicial.
        $stmtTab = $conn->prepare("SELECT Nombre, Enlace FROM mess_rrhh.enlaces_kpis
                                   WHERE Password_KPI IN ($marcas)
                                   ORDER BY FIELD(Password_KPI, $marcas), id_registro");
        if ($stmtTab) {
            // Las contraseñas van dos veces: una para el IN y otra para el FIELD.
            $args  = array_merge($kpisPks, $kpisPks);
            $stmtTab->bind_param(str_repeat('s', count($args)), ...$args);
            $stmtTab->execute();
            $resTab = $stmtTab->get_result();
            $kpisVistos = [];
            while ($t = $resTab->fetch_assoc()) {
                // Dos contraseñas pueden traer el mismo reporte. El enlace es lo
                // que identifica al tablero en el selector y en los botones
                // (data-enlace), así que dejarlo repetido encendería dos botones
                // a la vez al elegirlo. Se queda el de la primera contraseña.
                if (isset($kpisVistos[$t['Enlace']])) continue;
                $kpisVistos[$t['Enlace']] = true;
                $kpisTableros[] = $t;
            }
            $stmtTab->close();
        }
    }
}

// Acceso al botón "Cotizador IA" de Sistemas, que abre MessIAs (tabla accesos,
// sistema = 'divCotizadorIA', gestionada desde el modal "ACCESOS" →
// modalAccesoSistemas.php). La pestaña Cotizaciones que usaba este mismo
// permiso se quitó el 2026-11-17: las solicitudes a los agentes viven en MessIAs.
$tieneCotizador = false;
if (!empty($_COOKIE['noEmpleadoL'])) {
    $noEmpCot = intval($_COOKIE['noEmpleadoL']);
    $stmtCot = $conn->prepare("SELECT id FROM accesos
                               WHERE noEmpleado = ? AND sistema = 'divCotizadorIA' AND estatus = 1
                               LIMIT 1");
    $stmtCot->bind_param("i", $noEmpCot);
    $stmtCot->execute();
    $tieneCotizador = (bool) $stmtCot->get_result()->fetch_assoc();
    $stmtCot->close();
}

// Acceso a la pestaña "Análisis BI" (tabla accesos, sistema = 'divAnalisisBI',
// gestionada desde el modal "ACCESOS" → modalAccesoSistemas.php).
$tieneAnalisisBI = false;
if (!empty($_COOKIE['noEmpleadoL'])) {
    $noEmpAbi = intval($_COOKIE['noEmpleadoL']);
    $stmtAbi = $conn->prepare("SELECT id FROM accesos
                               WHERE noEmpleado = ? AND sistema = 'divAnalisisBI' AND estatus = 1
                               LIMIT 1");
    $stmtAbi->bind_param("i", $noEmpAbi);
    $stmtAbi->execute();
    $tieneAnalisisBI = (bool) $stmtAbi->get_result()->fetch_assoc();
    $stmtAbi->close();
}

// Pestaña "Fotos" (álbum del evento): la ve TODO el que tenga cuenta de MESS,
// sin importar rol ni departamento (liberada el 2026-10-15; antes sólo BI,
// departamento 27, mientras se probaba).
$tieneAlbum = !empty($_COOKIE['noEmpleadoL']);

// Botón "Subir fotos" bajo la tarjeta de usuario: se ve en los MISMOS horarios
// en que se puede subir, y sube al álbum que esté recibiendo fotos en ese
// momento (includes/album.php: el del evento en su día, si no el general).
// Aquí van todos los álbumes que todavía no cierran, con sus ventanas; la
// vista elige el activo y prende o apaga el botón (pintarSubida), así cambia
// solo a las 12:00 o a medianoche aunque la página se haya abierto antes.
$albumesSubida = [];
$adminAlbum    = false;   // engrane "Administrar álbumes" (modalAlbumes.php): acceso especial album/administrarAlbumes
$verRanking    = false;   // ranking de los concursos (modalRanking, abajo): BI y RRHH
// Concursos con algo por hacer para este empleado (subir su foto o votar): se
// recuerdan en "Encuestas / Votaciones" de Mi Espacio (cargarMisEncuestas).
$concursosPendientes = [];
if ($tieneAlbum) {
    require_once __DIR__ . '/includes/album.php';
    try {
        $noEmpAlb   = (string)$_COOKIE['noEmpleadoL'];
        $adminAlbum = mbPuedeAdministrar($conn, $noEmpAlb);
        $verRanking = mbPuedeVerRanking($conn, $noEmpAlb);
        foreach (mbEventosAlbum($conn) as $idAlb => $evAlb) {
            // El concurso recibe aparte: el botón de la tarjeta no sube a él.
            if (mbEsConcurso($evAlb)) {
                $pendiente = mbPendienteConcurso($conn, $evAlb, $noEmpAlb, time());
                if ($pendiente) $concursosPendientes[] = $pendiente;
                continue;
            }
            if (!mbAlbumVigente($evAlb['ventanas'], time())) continue;
            $albumesSubida[] = [
                'id'       => $idAlb,
                'titulo'   => mbTituloAlbum($evAlb),
                'logo'     => mbLogoAlbum($evAlb),
                'fecha'    => mbFechaCorta((string)$evAlb['fecha_inicio']),
                'ventanas' => $evAlb['ventanas'],
            ];
        }
    } catch (Throwable $e) {
        // Sin el botón la pestaña sigue sirviendo: no se tumba el inicio por esto.
        error_log('inicio.php albumesSubida: ' . $e->getMessage());
    }
}

// Avisos (acciones_avisos.php, modalAvisos.php, js/avisos.js): todos los ven;
// "Crear Aviso" sólo con permiso (includes/avisos.php, avPermiso).
require_once __DIR__ . '/includes/avisos.php';
$puedeCrearAviso = false;
try {
    // Viendo como otra persona no se publica a su nombre (acciones_avisos.php lo rechaza igual).
    $puedeCrearAviso = !$vistaComo && avPermiso($conn, (string)$_COOKIE['noEmpleadoL'])['crear'];
} catch (Throwable $e) {
    // Sin el botón la pestaña sigue sirviendo: no se tumba el inicio por esto.
    error_log('inicio.php avisos: ' . $e->getMessage());
}

// Mural del mes (botón de Mi Espacio): el PDF que sube RRHH
// (uploads/mural/mural_actual.pdf). Si aún no se ha subido ninguno, el PDF
// histórico de WordPress como respaldo.
$muralLocal = __DIR__ . '/uploads/mural/mural_actual.pdf';
$muralSrc = file_exists($muralLocal)
    ? 'uploads/mural/mural_actual.pdf?v=' . filemtime($muralLocal)
    : 'https://www.mess.com.mx/wp-content/uploads/2026/05/MURAL-JUNIO_compressed.pdf';

$tieneVehiculo = false;
if (!empty($_COOKIE['noEmpleadoL'])) {
    $connCV = new mysqli("localhost", "mess_incidencias", "Pipmytrade123", "mess_control_vehicular");
    if (!$connCV->connect_error) {
        $noEmpVeh = intval($_COOKIE['noEmpleadoL']);
        $stmtVeh = $connCV->prepare(
            "SELECT 1 FROM usuarios u
             WHERE u.noEmpleado = ?
               AND (
                 EXISTS (SELECT 1 FROM inventario i WHERE i.id_usuario = u.id_usuario OR i.id_us_asignado = u.id_usuario)
                 OR EXISTS (SELECT 1 FROM prestamos p WHERE p.id_usuario = u.id_usuario AND p.estatus IN ('AUTORIZADO','EN CURSO'))
               )
             LIMIT 1"
        );
        $stmtVeh->bind_param("i", $noEmpVeh);
        $stmtVeh->execute();
        $tieneVehiculo = (bool) $stmtVeh->get_result()->fetch_assoc();
        $stmtVeh->close();
        $connCV->close();
    }
}

// Acceso a NEST (Vacantes y Contratación).
//
// Aquí se deciden DOS permisos distintos, y ninguno implica al otro:
//
//   - La CARD de "Sistemas" ya NO se calcula en este archivo. Se maneja como las
//     demás cards del portal: por la fila 'divNest' de mess_rrhh.accesos,
//     que administra el modal «Acceso a sistemas» y que revela validaOpciones()
//     con $('#' + infoAccesos.sistema).show(). Es la ÚNICA llave para entrar a
//     NEST (ver SIVAC_SISTEMA_CARD en SIVAC/auth.php).
//   - La PESTAÑA «Mis Vacantes» sigue decidiéndose por puesto (tipo_usr), porque
//     es una vista EMBEBIDA del portal y no da acceso al sistema.
//
// Hasta el 2026-09-08 las dos salían de la misma consulta a tipo_usr, y por eso
// un jefe de cualquier área veía la card y NEST lo rebotaba al portal.
//
// Liberado el 2026-09-01: se quitó la lista $empleadosSivacTab de la prueba
// cerrada, junto con su gemela SIVAC_EMPLEADOS_TAB.

// Pestaña «Mis Vacantes»: la ve quien tiene puesto de jefe. NO es lo mismo que
// entrar a NEST (eso lo decide mess_rrhh.accesos, vía el modal de sistemas).
// GEMELA de SIVAC_TIPOS_USR_JEFE en SIVAC/auth.php: si cambia una, cambia la otra.
//
// Tampoco es la gemela de puedeSolicitarVacante() en SIVAC/auth.php, que resuelve
// por jerarquía real (usuarios.jefe), por departamento de RRHH/BI y por ser dueño
// de una vacante. Ese es el gate de verdad de embed_solicitante.php; esta regla
// sólo decide si se pinta la pestaña.
$tieneSivacSolicitante = false;
$tieneNestDocs         = false;
if (!empty($_COOKIE['noEmpleadoL'])) {
    $noEmpSvc = intval($_COOKIE['noEmpleadoL']);
    $stmtSol = $conn->prepare("SELECT 1 FROM mess_rrhh.usuarios
                               WHERE noEmpleado = ? AND estatus = 1
                                 AND tipo_usr IN ('SUPER_USUARIO','JEFE','GERENTE','JEFE_LAB','JEFE_ENCARGADO')
                               LIMIT 1");
    if ($stmtSol) {
        $stmtSol->bind_param("i", $noEmpSvc);
        $stmtSol->execute();
        $tieneSivacSolicitante = (bool) $stmtSol->get_result()->fetch_assoc();
        $stmtSol->close();
    }

    // Documentos validados (alta de nómina): permiso en accesos_especiales.
    $stmtNd = $conn->prepare("SELECT 1 FROM mess_rrhh.accesos_especiales
                              WHERE noEmpleado = ? AND sistema = 'NEST'
                                AND opcion = 'verDocumentos' AND estatus = 1 LIMIT 1");
    if ($stmtNd) {
        $stmtNd->bind_param("i", $noEmpSvc);
        $stmtNd->execute();
        $tieneNestDocs = (bool) $stmtNd->get_result()->fetch_assoc();
        $stmtNd->close();
    }
}

// Fuera del if de la cookie: la vista las lee siempre, haya sesión o no.
$tieneNest      = $tieneSivacSolicitante || $tieneNestDocs;
$tieneAmbasNest = $tieneSivacSolicitante && $tieneNestDocs;

// Aviso de contraseña de fábrica: la que se asigna al alta es la parte del correo
// anterior al @. No siempre es "nombre.apellido" — hay cuentas de función como
// adm_mess, contabilidad, atc_fza o cotizaciones2, y otras de solo nombre de pila.
// Por eso se compara contra el correo y no contra un patrón de nombre.
//
// La comprobación va con password_verify contra el hash, no mirando si está en
// texto plano. Esa distinción importa: login.php cifra la contraseña vieja en el
// momento en que el empleado entra, así que para cuando carga esta página ya se
// ve hasheada aunque siga siendo la misma de siempre. Verificando el VALOR y no
// el formato, el aviso sigue funcionando en ambos casos.
$passwordEsDefault = false;
if (!empty($_COOKIE['noEmpleadoL'])) {
    $noEmpPwd = intval($_COOKIE['noEmpleadoL']);
    $stmtPwd = $conn->prepare("SELECT usuario, correo, password FROM mess_rrhh.usuarios
                               WHERE noEmpleado = ? AND estatus = 1
                               LIMIT 1");
    if ($stmtPwd) {
        $stmtPwd->bind_param("i", $noEmpPwd);
        $stmtPwd->execute();
        $rowPwd = $stmtPwd->get_result()->fetch_assoc();
        $stmtPwd->close();
        if ($rowPwd) {
            // El correo manda; el usuario solo cubre el caso de que venga vacío.
            $basePwd = ($rowPwd['correo'] !== null && $rowPwd['correo'] !== '')
                     ? $rowPwd['correo']
                     : (string) $rowPwd['usuario'];
            $esperadoPwd = strtolower(trim(explode('@', $basePwd)[0]));
            $guardadoPwd = (string) $rowPwd['password'];
            if ($esperadoPwd !== '' && $guardadoPwd !== '') {
                $esHashPwd = (strncmp($guardadoPwd, '$2y$', 4) === 0
                           || strncmp($guardadoPwd, '$2a$', 4) === 0);
                $passwordEsDefault = $esHashPwd
                    ? password_verify($esperadoPwd, $guardadoPwd)
                    : (strtolower($guardadoPwd) === $esperadoPwd);
            }
        }
    }
}

// El aviso sale UNA VEZ POR LOGIN. Se marca en la sesión de PHP y no en el
// navegador: recargar con F5 o moverse entre pestañas ya no lo repite, pero al
// volver a entrar sí reaparece, porque logout.php borra PHPSESSID (la cookie no
// es HttpOnly) y además muere al cerrar el navegador, así que el siguiente
// acceso arranca con una sesión nueva.
// Viendo como otra persona no sale, ni se marca: la sesión de PHP es la de BI.
$mostrarAvisoPwd = false;
if (!$vistaComo && $passwordEsDefault && empty($_SESSION['avisoPwdMostrado'])) {
    $mostrarAvisoPwd = true;
    $_SESSION['avisoPwdMostrado'] = true;
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title>Messbook - Inicio</title>
    <link rel="icon" type="image/png" href="<?php echo mbTemaSrc($logosTema, 'favicon'); ?>">
    <link href="vendor/fontawesome-free/css/all.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/fullcalendar@5.10.2/main.css" rel="stylesheet">
    <link href="css/sb-admin-2.min.css" rel="stylesheet">
    <link href="css/loginMaster.css?v=<?php echo filemtime(__DIR__ . '/css/loginMaster.css'); ?>" rel="stylesheet">
    <?php // Colores de la versión activa: sólo las variables que no son las de código (vacío si ninguna). ?>
    <?php echo mbTemaColoresCss($coloresTema, 'portal'); ?>
    <link href="css/modales.css" rel="stylesheet">
    <link href="vendor/datatables/dataTables.bootstrap4.min.css" rel="stylesheet">
  
</head>

<!-- sin-footer: esta vista ya no tiene el footer de ancho completo (su
     contenido pasó al pie de la columna del perfil). La clase deja que el CSS
     apague el fondo claro que ese footer tapaba, sin afectar a inicio2,
     inicioOld ni inicio_res, que comparten la hoja y sí lo conservan. -->
<body id="page-top" class="theme-light sin-footer">
    <?php if ($vistaComo): ?>
    <!-- "Ver messbook como otra persona" (includes/vista_como.php). Pestaña flotante
         en el borde derecho; el ícono la abre y la pliega. Estilo en
         css/loginMaster.css (.vista-como-barra). -->
    <div id="vistaComoBarra" class="vista-como-barra" role="status">
        <button type="button" id="vistaComoIcono" class="vista-como-barra__icono"
                aria-expanded="true" aria-controls="vistaComoPanel" title="Ocultar">
            <i class="fas fa-user-secret" aria-hidden="true"></i>
            <span class="sr-only">Viendo messbook como otra persona</span>
        </button>
        <div id="vistaComoPanel" class="vista-como-barra__panel">
            <span>
                Estás viendo messbook como
                <b><?php echo htmlspecialchars((string)($_COOKIE['nombredelusuarioL'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></b>
                (No. <?php echo htmlspecialchars((string)($_COOKIE['noEmpleadoL'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>).
                Lo que hagas, aquí y en los sistemas a los que entres, queda a su nombre.
            </span>
            <button type="button" id="vistaComoVolver" class="btn btn-sm btn-dark">
                <i class="fas fa-undo-alt mr-1" aria-hidden="true"></i>Volver a mi usuario
            </button>
        </div>
    </div>
    <script>
        (function () {
            var barra = document.getElementById('vistaComoBarra');
            var icono = document.getElementById('vistaComoIcono');
            // Si se dejó plegada, se queda así al recargar. Al entrar como
            // otra persona, js/vista_como.js borra la marca y sale abierta.
            var CLAVE = 'vcBarraPlegada';

            function plegar(si) {
                barra.classList.toggle('plegada', si);
                icono.setAttribute('aria-expanded', si ? 'false' : 'true');
                icono.title = si ? 'Viendo como otra persona: clic para ver más' : 'Ocultar';
            }

            // Antes de la primera pintura: plegada desde el inicio, sin animación.
            try { plegar(localStorage.getItem(CLAVE) === '1'); } catch (e) { plegar(false); }

            icono.addEventListener('click', function () {
                var si = !barra.classList.contains('plegada');
                plegar(si);
                try { localStorage.setItem(CLAVE, si ? '1' : '0'); } catch (e) { /* sin almacenamiento: sólo no se recuerda */ }
            });

            // vcSalir está en js/vista_como.js (se carga al final); al hacer clic ya existe.
            document.getElementById('vistaComoVolver').addEventListener('click', function () {
                var boton = this;
                boton.disabled = true;
                vcSalir().then(function (ok) { if (!ok) boton.disabled = false; });
            });
        })();
    </script>
    <?php endif; ?>
    <div id="wrapper">
        <div id="content-wrapper" class="d-flex flex-column">
            <div id="content">
                <?php include 'encabezado.php'; ?>
                <div class="container-fluid">
                    <div class="row">
                        <!-- ========== SIDEBAR PERFIL ========== -->
                        <div class="col-xl-3 col-md-4">
                            <!-- El logo bajó aquí desde el encabezado que se quitó: encabeza
                                 la columna del usuario y deja despejada la zona de pestañas.
                                 Cuál sale lo decide includes/tema.php ($logosTema); a BI el
                                 logo le abre "Logos y colores de messbook" (modalTemas.php). -->
                            <div class="text-center pt-3 pb-2">
                                <?php if ($puedeTema): ?>
                                <button type="button" class="logo-tema-caja logo-tema-btn" data-toggle="modal" data-target="#modalTemas"
                                        title="Cambiar los logos y colores de messbook" aria-label="Cambiar los logos y colores de messbook">
                                    <img src="<?php echo mbTemaSrc($logosTema, 'portal'); ?>" alt="Messbook" class="logo-encabezado">
                                </button>
                                <?php else: ?>
                                <span class="logo-tema-caja">
                                    <img src="<?php echo mbTemaSrc($logosTema, 'portal'); ?>" alt="Messbook" class="logo-encabezado">
                                </span>
                                <?php endif; ?>
                            </div>
                            <div class="profile-card text-center">
                                <div id= "info_us_card" class="stat-box" style="border: .5px solid white;">                                                   
                                    <div class="profile-avatar">
                                        <i class="fas fa-user-circle"></i>
                                    </div>
                                    <h6>
                                        <?php echo isset($_COOKIE['nombredelusuarioL']) ? htmlspecialchars($_COOKIE['nombredelusuarioL'], ENT_QUOTES, 'UTF-8') : 'Usuario Desconocido'; ?>
                                    </h6>
                                    <p class="text-muted mb-1" style="font-size:0.85rem;">
                                        No. Empleado: <?php echo isset($_COOKIE['noEmpleadoL']) ? htmlspecialchars($_COOKIE['noEmpleadoL']) : '0000'; ?>
                                    </p>
                                    <!-- MessbookID: identidad corta y algo mas informal. Se llena por
                                         JS al cargar; si el usuario no ha elegido uno, se muestra el
                                         derivado de su correo. El lapiz abre el modal para cambiarlo.
                                         Oculto hasta que se libere: ver $mostrarMessbookID arriba. -->
                                    <?php if ($mostrarMessbookID): ?>
                                    <p class="mb-2">
                                        <span id="lblMessbookID" class="messbook-id"></span>
                                        <button type="button" class="btn btn-link p-0 ml-1 messbook-id-editar"
                                                title="Cambiar mi MessbookID" aria-label="Cambiar mi MessbookID"
                                                data-toggle="modal" data-target="#modalMessbookID">
                                            <i class="fas fa-pen fa-xs"></i>
                                        </button>
                                    </p>
                                    <?php endif; ?>
                                    <div class="profile-info small mb-2">
                                        <div class="profile-info-row" title="Jefe Directo">
                                            <i class="fas fa-sitemap profile-info-icon" style="color: white !important" aria-hidden="true"></i>&nbsp;
                                            <span class="sr-only">Jefe Directo:</span>
                                            <span id="lblJefe" class="fw-semibold"></span>
                                        </div>
                                        <div class="profile-info-row" title="Área">
                                            <i class="fas fa-building profile-info-icon" style="color: white !important" aria-hidden="true"></i>
                                            <span class="sr-only">Área:</span>
                                            <span id="lblArea" class="fw-semibold"></span>
                                        </div>
                                        <div class="profile-info-row" title="Puesto">
                                            <i class="fas fa-briefcase profile-info-icon" style="color: white !important" aria-hidden="true"></i>
                                            <span class="sr-only">Puesto:</span>
                                            <span id="lblPuesto" class="fw-semibold">—</span>
                                        </div>
                                    </div>
                                </div>

                                <!-- Subir fotos al álbum que esté recibiendo ($albumesSubida):
                                     abre la cámara/galería directo. Sale oculto; el JS del
                                     álbum (pintarSubida) lo enseña sólo en horario de subida. -->
                                <?php if ($albumesSubida): ?>
                                <button type="button" id="btnSubirFotos" class="btn btn-light btn-block album-btn-tarjeta" hidden>
                                    <i class="fas fa-camera"></i> Subir fotos
                                </button>
                                <?php endif; ?>

                                <!-- Fila 1: Fecha Ingreso (full width) -->
                                <div class="row no-gutters">
                                    <div class="col-12">
                                        <div class="stat-box">
                                            <h6 id="fechaIngreso"></h6>
                                            <p>Fecha de Ingreso</p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Fila 2: Días Vacaciones · Notificaciones -->
                                <div class="row no-gutters">
                                    <div class="col-7 pr-1">
                                        <div class="stat-box" title="Días de vacaciones disponibles">
                                            <h6><span id="diasDisp">0</span></h6>
                                            <p>Días Vacaciones</p>
                                        </div>
                                    </div>
                                    <div class="col-5 pl-1">
                                        <div class="stat-box d-flex flex-column justify-content-center" style="padding: 0.25rem;">
                                            <button class="btn btn-link p-0 position-relative" type="button" id="btnNotificaciones" onclick="mostrarNotificacionesFlotantes()">
                                                <i class="fas fa-bell fa-lg" style="color: var(--text);"></i>
                                                <span id="badgeNotificaciones" class="position-absolute badge rounded-pill bg-danger text-light" style="top:-4px; right:-8px; font-size:.7rem;">0</span>
                                            </button>
                                            <p style="margin-top:.15rem;">Notificaciones</p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Botones administrativos (solo empleados permitidos) -->
                                <?php if ($esAdmin): ?>
                                    <div class="mt-3">
                                        <div class="btn-group btn-group-sm w-100 mb-2" role="group">
                                            <button type="button" class="btn btn-outline-success" data-toggle="modal" data-target="#modalEvento" onclick="limpiarModalEvento()">
                                                <i class="fas fa-plus-circle"></i> Evento
                                            </button>
                                            <button type="button" class="btn btn-outline-info" onclick="cargarListaEventos()">
                                                <i class="fas fa-list"></i> Lista
                                            </button>
                                        </div>
                                        <div class="btn-group btn-group-sm w-100" role="group">
                                            <button type="button" class="btn btn-outline-secondary" data-toggle="modal" data-target="#modalRegistrosAsistencia" onclick="abrirModalRegistrosAsistencia('', '')">
                                                <i class="fas fa-users"></i>
                                            </button>
                                            <button type="button" class="btn btn-outline-primary" data-toggle="modal" data-target="#modalAccesosEspeciales">
                                                <i class="fas fa-user-shield"></i>
                                            </button>
                                            <button type="button" class="btn btn-outline-info" data-toggle="modal" data-target="#modalAccesoSistemas">
                                                <i class="fas fa-desktop"></i>
                                            </button>
                                            <button type="button" class="btn btn-outline-primary" data-toggle="modal" data-target="#modalDashboards" title="Administrar Dashboards">
                                                <i class="fas fa-chart-pie"></i>
                                            </button>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <!-- Botones acción -->
                                <!-- Preferencia de cumpleaños: controla si los demás ven tu
                                     cumpleaños en Mi Espacio. El texto y el icono se ponen por
                                     JS al cargar, segun lo guardado. -->
                                <button type="button" id="btnCumplePref" class="btn btn-outline-light btn-block mt-2" onclick="cumpleAlternarPref()">
                                    <i class="fas fa-birthday-cake"></i> <span id="btnCumplePrefTexto">Mi cumpleaños</span>
                                </button>
                                <button class="btn btn-outline-mess-naranja btn-block mt-2" data-toggle="modal" data-target="#modalbuzon">
                                    <i class="fas fa-envelope-open-text"></i> Sugerencias
                                </button>
                                <button class="btn btn-outline-warning btn-block mt-2" data-toggle="modal" data-target="#modalCambiarContrasena">
                                    <i class="fas fa-key"></i> Password
                                </button>
                                <a class="btn btn-outline-danger btn-block mt-2" href="#" data-toggle="modal" data-target="#logoutModalN">
                                    <i class="fas fa-sign-out-alt"></i> Salir
                                </a>

                                <!-- Toggle tema claro/oscuro: [sol] [switch] [luna] -->
                                <div class="theme-toggle mt-3" id="themeToggle" role="button" tabindex="0" aria-label="Cambiar tema claro/oscuro">
                                    <i class="fas fa-sun sun"></i>
                                    <div class="switch"></div>
                                    <i class="fas fa-moon moon"></i>
                                </div>

                                <!-- Cierre de la columna del perfil: antes esto vivía en un
                                     <footer class="sticky-footer"> a lo ancho de la página.
                                     Se movió aquí para no gastar una franja completa abajo,
                                     sobre todo en móvil, donde el perfil ya es su propia
                                     pantalla. Las otras vistas (inicio2, inicioOld,
                                     inicio_res) siguen usando el footer viejo, por eso su
                                     CSS sigue en loginMaster.css. -->
                                <div class="perfil-footer text-center mt-4">
                                    <img src="<?php echo mbTemaSrc($logosTema, 'pie'); ?>" alt="Grupo Mess · Business Intelligence" class="fb-footer-logo">
                                    <div class="fb-footer-links">
                                        Business Intelligence | Messbook © <?php echo date("Y"); ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ========== CONTENIDO CON TABS ========== -->
                        <div class="col-xl-9 col-md-8 d-flex flex-column" Style="padding-left: 0px !important; background: linear-gradient(180deg, var(--marca-1) 0%, var(--marca-2) 100%) !important;">
                            <ul class="nav nav-tabs nav-tabs-main" id="mainTabs" role="tablist" style="background-color: var(--marca-1) !important;">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="tabPersonal-tab" data-toggle="tab" data-target="#tabPersonal" type="button" role="tab" title="Mi Espacio" aria-label="Mi Espacio">
                                    <i class="fas fa-user-cog"></i><span class="tab-label"> Mi Espacio</span>
                                    <span class="tab-badge"></span>
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabSistemas-tab" data-toggle="tab" data-target="#tabSistemas" type="button" role="tab" title="Sistemas" aria-label="Sistemas">
                                        <i class="fas fa-th-large"></i><span class="tab-label"> Sistemas</span>
                                        <span class="tab-badge"></span>
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabAgenda-tab" data-toggle="tab" data-target="#tabAgenda" type="button" role="tab" title="Sala de Juntas" aria-label="Sala de Juntas">
                                        <i class="fas fa-calendar-alt"></i><span class="tab-label"> Sala de Juntas</span>
                                        <span class="tab-badge"></span>
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabAvisos-tab" data-toggle="tab" data-target="#tabAvisos" type="button" role="tab" title="Avisos" aria-label="Avisos">
                                        <i class="fas fa-bullhorn"></i><span class="tab-label"> Avisos</span>
                                        <span class="tab-badge"></span>
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabTickets-tab" data-toggle="tab" data-target="#tabTickets" type="button" role="tab" title="Tickets" aria-label="Tickets">
                                        <i class="fas fa-ticket-alt"></i><span class="tab-label"> Tickets</span>
                                        <span class="tab-badge"></span>
                                    </button>
                                </li>
                                <!--
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabExpediente-tab" data-toggle="tab" data-target="#tabExpediente" type="button" role="tab">
                                        <i class="fas fa-folder-open mr-1"></i> Expediente
                                        <span id="badgeTabExpediente" class="tab-badge"></span>
                                        <span id="statusTabExpediente" class="tab-status" title="Estatus de expediente"></span>
                                    </button>
                                </li>
                                --->
                                <?php if ($tieneVehiculo): ?>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabVehiculo-tab" data-toggle="tab" data-target="#tabVehiculo" type="button" role="tab" title="Vehículo" aria-label="Vehículo">
                                        <i class="fas fa-car"></i><span class="tab-label"> Vehículo</span>
                                        <span class="tab-badge"></span>
                                        <span id="statusTabVehiculo" class="tab-status" title="Estatus de vehículo"></span>
                                    </button>
                                </li>
                                <?php endif; ?>
                                <?php if ($tieneKpis): ?>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabKpis-tab" data-toggle="tab" data-target="#tabKpis" type="button" role="tab" title="Dashboards" aria-label="Dashboards">
                                        <i class="fas fa-chart-line"></i><span class="tab-label"> Dashboards</span>
                                        <span class="tab-badge"></span>
                                    </button>
                                </li>
                                <?php endif; ?>
                                <?php if ($tieneAnalisisBI): ?>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabAnalisisBI-tab" data-toggle="tab" data-target="#tabAnalisisBI" type="button" role="tab" title="Análisis BI" aria-label="Análisis BI">
                                        <i class="fas fa-chart-pie"></i><span class="tab-label"> Análisis BI</span>
                                        <span class="tab-badge"></span>
                                    </button>
                                </li>
                                <?php endif; ?>
                                <?php if ($tieneNest): ?>
                                <li class="nav-item" role="presentation">
                                    <?php
                                      // El título depende de lo que tenga cada quien: a un jefe que sólo levanta
                                      // requisiciones la pestaña le sigue diciendo «Mis Vacantes», igual que antes.
                                      // El ícono NO cambia: el maletín identifica a NEST en la barra, sea cual sea
                                      // la vista que le toque a cada quien. La carpeta se queda para la
                                      // sub-pestaña «Documentos», que es donde sí distingue una vista de la otra.
                                      $nestTitulo = $tieneAmbasNest ? 'NEST' : ($tieneSivacSolicitante ? 'Mis Vacantes' : 'Documentos');
                                    ?>
                                    <button class="nav-link" id="tabSivacSol-tab" data-toggle="tab" data-target="#tabSivacSol" type="button" role="tab" title="<?= $nestTitulo ?>" aria-label="<?= $nestTitulo ?>">
                                        <i class="fas fa-briefcase"></i><span class="tab-label"> <?= $nestTitulo ?></span>
                                        <span class="tab-badge"></span>
                                    </button>
                                </li>
                                <?php endif; ?>
                                <?php if ($tieneAlbum): ?>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabAlbum-tab" data-toggle="tab" data-target="#tabAlbum" type="button" role="tab" title="Fotos" aria-label="Fotos">
                                        <i class="fas fa-camera"></i><span class="tab-label"> Fotos</span>
                                        <span class="tab-badge"></span>
                                    </button>
                                </li>
                                <?php endif; ?>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tabDirectorio-tab" data-toggle="tab" data-target="#tabDirectorio" type="button" role="tab" title="Directorio" aria-label="Directorio">
                                        <i class="fas fa-address-book"></i><span class="tab-label"> Directorio</span>
                                        <span class="tab-badge"></span>
                                    </button>
                                </li>
                            </ul>

                            <div class="tab-content" id="mainTabsContent">
                                <!-- ===== TAB 1: SISTEMAS ===== -->
                                <div class="tab-pane fade" id="tabSistemas" role="tabpanel">
                                    <div class="row">
                                        <!-- VACACIONES -->
                                        <div class="col-md-3 mb-3" id="divVacaciones" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formVacaciones" method="POST" action="../incidencias/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuario" id="id_usuario" value="">
                                                        <input type="hidden" name="nombredelusuario" id="nombredelusuario" value="">
                                                        <input type="hidden" name="noEmpleado" id="noEmpleado" value="">
                                                        <input type="hidden" name="correo" id="correo" value="">
                                                        <input type="hidden" name="sistema" id="sistema" value="vacaciones">
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divVacaciones'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- CONTROL VEHICULAR -->
                                        <div class="col-md-3 mb-3" id="divControlVehicular" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formControlVehicular" method="POST" action="../ControlVehicular/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuarioCV" id="id_usuarioCV" value="">
                                                        <input type="hidden" name="nombredelusuarioCV" id="nombredelusuarioCV" value="">
                                                        <input type="hidden" name="noEmpleadoCV" id="noEmpleadoCV" value="">
                                                        <input type="hidden" name="correoCV" id="correoCV" value="">
                                                        <!-- QRide es el branding de Control Vehicular; el logo
                                                             vive en su propio repo (MB_TEMA_DEFECTO en
                                                             includes/tema.php). 48px de alto, como todas las
                                                             tarjetas con logo; el max-width evita que se
                                                             desborde en la rejilla de 2 columnas de movil. -->
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divControlVehicular'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- HORAS EXTRA -->
                                        <div class="col-md-3 mb-3" id="divHorasExtra" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formHorasExtra" method="POST" action="../horasextra/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuarioHR" id="id_usuarioHR" value="">
                                                        <input type="hidden" name="nombredelusuarioHR" id="nombredelusuarioHR" value="">
                                                        <input type="hidden" name="noEmpleadoHR" id="noEmpleadoHR" value="">
                                                        <input type="hidden" name="correoHR" id="correoHR" value="">
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divHorasExtra'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- INCIDENCIAS -->
                                        <div class="col-md-3 mb-3" id="divIncidencias" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formIncidencias" method="POST" action="../incidencias/incidencias/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuarioI" id="id_usuarioI" value="">
                                                        <input type="hidden" name="nombredelusuarioI" id="nombredelusuarioI" value="">
                                                        <input type="hidden" name="noEmpleadoI" id="noEmpleadoI" value="">
                                                        <input type="hidden" name="correoI" id="correoI" value="">
                                                        <input type="hidden" name="sistema" id="sistema" value="incidencias">
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divIncidencias'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- PLANEACION -->
                                        <div class="col-md-3 mb-3" id="divPlaneacion" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formPlaneacion" method="POST" action="../planeacion/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuarioPla" id="id_usuarioPla" value="">
                                                        <input type="hidden" name="nombredelusuarioPla" id="nombredelusuarioPla" value="">
                                                        <input type="hidden" name="noEmpleadoPla" id="noEmpleadoPla" value="">
                                                        <input type="hidden" name="correoPla" id="correoPla" value="">
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divPlaneacion'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- CAPACITACION -->
                                        <div class="col-md-3 mb-3" id="divCapacitacion" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <div class="btn-group w-100" role="group">
                                                        <a href="https://messbook.com.mx/capacitacion" class="btn btn-outline-primary">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divCapacitacion'); ?>
                                                        </a>
                                                        <a href="Manual de Usuario Capacitacion.pdf" target="_blank" class="btn btn-outline-primary" style="flex:0 0 auto;">
                                                            <i class="fas fa-file-pdf fa-lg d-block mb-2"></i> Manual
                                                        </a>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- ACTIVOS -->
                                        <div class="col-md-3 mb-3" id="divActivos" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formActivos" method="POST" action="../activos/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuarioAC" id="id_usuarioAC" value="">
                                                        <input type="hidden" name="nombredelusuarioAC" id="nombredelusuarioAC" value="">
                                                        <input type="hidden" name="noEmpleadoAC" id="noEmpleadoAC" value="">
                                                        <input type="hidden" name="correoAC" id="correoAC" value="">
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divActivos'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- ENTRADAS EQ -->
                                        <div class="col-md-3 mb-3" id="divEntradasEq" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formEntradasEq" method="POST" action="../planeacion/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuarioPlaEnt" id="id_usuarioPlaEnt" value="">
                                                        <input type="hidden" name="nombredelusuarioPlaEnt" id="nombredelusuarioPlaEnt" value="">
                                                        <input type="hidden" name="noEmpleadoPlaEnt" id="noEmpleadoPlaEnt" value="">
                                                        <input type="hidden" name="correoPlaEnt" id="correoPlaEnt" value="">
                                                        <input type="hidden" name="rutaredireccion" id="campoNuevoValor">
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divEntradasEq'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- PRACTICANTES -->
                                        <div class="col-md-3 mb-3" id="divPracticantes" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formPracticantes" method="POST" action="../Practicantes/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuarioPRACT" id="id_usuarioPRACT" value="">
                                                        <input type="hidden" name="nombredelusuarioPRACT" id="nombredelusuarioPRACT" value="">
                                                        <input type="hidden" name="noEmpleadoPRACT" id="noEmpleadoPRACT" value="">
                                                        <input type="hidden" name="correoPRACT" id="correoPRACT" value="">
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divPracticantes'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- TICKETS BI
                                             "messbook Support Center" es el branding de Tickets; el
                                             logo vive en su propio repo (el mismo de sus correos).
                                             48px de alto, como QRide y NEST. -->
                                        <div class="col-md-3 mb-3" id="divTicketsBI" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <a href="../Tickets/" class="btn btn-outline-primary btn-block">
                                                        <?php echo mbTemaSistemaHtml($logosTema, 'divTicketsBI'); ?>
                                                    </a>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- GESTION PERSONAL -->
                                        <div class="col-md-3 mb-3" id="divGestionPersonal" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formGestionPersonal" method="POST" action="../gestionPersonal/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuarioGP" id="id_usuarioGP" value="">
                                                        <input type="hidden" name="nombredelusuarioGP" id="nombredelusuarioGP" value="">
                                                        <input type="hidden" name="noEmpleadoGP" id="noEmpleadoGP" value="">
                                                        <input type="hidden" name="correoGP" id="correoGP" value="">
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divGestionPersonal'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- CONTROL SGC -->
                                        <div class="col-md-3 mb-3" id="divControlSGC" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formControlSGC" method="POST" action="../ControlSGC/validaLoginMaster.php">
                                                        <input type="hidden" name="id_usuarioSGC" id="id_usuarioSGC" value="">
                                                        <input type="hidden" name="nombredelusuarioSGC" id="nombredelusuarioSGC" value="">
                                                        <input type="hidden" name="noEmpleadoSGC" id="noEmpleadoSGC" value="">
                                                        <input type="hidden" name="correoSGC" id="correoSGC" value="">
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divControlSGC'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- COTIZADOR IA
                                             messIAs es el branding del cotizador. Su repo vive en otro
                                             servidor (192.168.2.235), así que los logos se copiaron a
                                             img/messias/: el claro (texto azul) y el oscuro (texto
                                             blanco), que se alternan según el tema. -->
                                        <?php if ($tieneCotizador): ?>
                                        <div class="col-md-3 mb-3" id="divCotizadorIA">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <a href="http://192.168.2.235/messIAs/" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary btn-block" title="Cotizador IA">
                                                        <?php echo mbTemaSistemaHtml($logosTema, 'divCotizadorIA'); ?>
                                                    </a>
                                                </div>
                                            </div>
                                        </div>
                                        <?php endif; ?>

                                        <!-- NEST — Núcleo de Evaluación y Selección de Talento.
                                            La carpeta sigue llamándose SIVAC (la URL no cambió);
                                            lo que cambió es la marca.
                                            El id 'divNest' es la fila de mess_rrhh.accesos que la
                                            revela: se da de alta desde el modal «Acceso a sistemas». -->
                                        <div class="col-md-3 mb-3" id="divNest" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <a href="../SIVAC/" class="btn btn-outline-primary btn-block">
                                                        <?php echo mbTemaSistemaHtml($logosTema, 'divNest'); ?>
                                                    </a>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- TRACE -->
                                        <div class="col-md-3 mb-3" id="divTrace" style="display:none">
                                            <div class="card card-action shadow-sm">
                                                <div class="card-body text-center">
                                                    <form id="formTrace" method="POST" action="../trace/index.php">                                                        
                                                        <button type="submit" class="btn btn-outline-primary btn-block">
                                                            <?php echo mbTemaSistemaHtml($logosTema, 'divTrace'); ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- ===== TAB: NEST (vistas embebidas: Mis Vacantes / Documentos) ===== -->
                                <?php if ($tieneNest): ?>
                                <div class="tab-pane fade" id="tabSivacSol" role="tabpanel">
                                    <?php if ($tieneAmbasNest): ?>
                                    <!-- La barra sólo con los dos accesos: con uno solo sería una fila con un
                                         único botón, y quien ya usaba «Mis Vacantes» vería un cambio que nadie pidió. -->
                                    <ul class="nav nav-tabs" id="subTabsNest" role="tablist">
                                        <li class="nav-item" role="presentation">
                                            <button class="nav-link active" id="subTabVacantes-tab" data-toggle="tab" data-target="#subTabVacantes" type="button" role="tab">
                                                <i class="fas fa-briefcase mr-1"></i> Mis Vacantes
                                            </button>
                                        </li>
                                        <li class="nav-item" role="presentation">
                                            <button class="nav-link" id="subTabDocs-tab" data-toggle="tab" data-target="#subTabDocs" type="button" role="tab">
                                                <i class="fas fa-folder-open mr-1"></i> Documentos
                                            </button>
                                        </li>
                                    </ul>
                                    <?php endif; ?>
                                    <div class="tab-content<?= $tieneAmbasNest ? ' pt-2' : '' ?>" id="subTabsNestContent">
                                        <?php if ($tieneSivacSolicitante): ?>
                                        <div class="tab-pane fade show active" id="subTabVacantes" role="tabpanel">
                                            <iframe id="iframeSivacSol"
                                                    data-src="../SIVAC/embed_solicitante.php"
                                                    scrolling="auto"
                                                    style="width:100%; height:78vh; border:0; background:transparent; border-radius:.5rem;"></iframe>
                                        </div>
                                        <?php endif; ?>
                                        <?php if ($tieneNestDocs): ?>
                                        <div class="tab-pane fade<?= $tieneSivacSolicitante ? '' : ' show active' ?>" id="subTabDocs" role="tabpanel">
                                            <iframe id="iframeNestDocs"
                                                    data-src="../SIVAC/embed_documentos.php"
                                                    scrolling="auto"
                                                    style="width:100%; height:78vh; border:0; background:transparent; border-radius:.5rem;"></iframe>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php endif; ?>

                                <!-- ===== TAB 2: SALA DE JUNTAS ===== -->
                                <div class="tab-pane fade" id="tabAgenda" role="tabpanel">
                                    <div class="card shadow-sm">
                                        <div class="card-header d-flex justify-content-between align-items-center" style="background: var(--card-soft); border-color: var(--border);">
                                            <span class="font-weight-bold"><i class="fas fa-calendar-alt mr-2"></i>Agenda Sala de Juntas</span>
                                            <button type="button" class="btn btn-success btn-sm" data-toggle="modal" data-target="#modalRegistrarLugarSJ">
                                                <i class="fas fa-plus-circle mr-1"></i> Registrar Lugar
                                            </button>
                                        </div>
                                        <div class="card-body">
                                            <div id="calendar"></div>
                                            <!-- Inputs ocultos que necesitan otras partes del sistema -->
                                            <input type="hidden" id="id_usuarioSJ" value="">
                                            <input type="hidden" id="nombredelusuarioSJ" value="">
                                            <input type="hidden" id="noEmpleadoSJ" value="">
                                            <input type="hidden" id="correoSJ" value="">
                                            <input type="hidden" id="sistemaSJ" value="saladeJuntas">
                                        </div>
                                    </div>
                                </div>

                                <!-- ===== TAB 3: AVISOS =====
                                     Comunicados de las áreas (Administración, Calidad, RRHH, BI).
                                     Todos los ven; "Crear Aviso" sólo con permiso ($puedeCrearAviso).
                                     La lista la pide js/avisos.js a acciones_avisos.php al abrir
                                     la pestaña; los modales están en modalAvisos.php. El mural,
                                     las encuestas y la talla se movieron a Mi Espacio. -->
                                <div class="tab-pane fade" id="tabAvisos" role="tabpanel">
                                    <div class="avisos-cabecera">
                                        <div class="avisos-logo-caja"><?php echo avLogosHtml('avisos-logo'); ?></div>
                                        <div class="avisos-herramientas">
                                            <?php if ($puedeCrearAviso): ?>
                                            <button type="button" class="btn btn-primary avisos-crear" id="avisosCrear">
                                                <i class="fas fa-bullhorn mr-2"></i>Crear Aviso
                                            </button>
                                            <?php endif; ?>
                                            <label class="avisos-buscar mb-0">
                                                <i class="fas fa-search" aria-hidden="true"></i>
                                                <input type="search" id="avisosBuscar" placeholder="Buscar" autocomplete="off" aria-label="Buscar avisos">
                                            </label>
                                        </div>
                                    </div>
                                    <div class="empty-state text-center text-muted py-5" id="avisosCargando">
                                        <i class="fas fa-spinner fa-spin fa-2x mb-2"></i>
                                        <p class="mb-0">Cargando avisos...</p>
                                    </div>
                                    <div class="avisos-grid" id="avisosLista"></div>
                                    <div class="empty-state text-center text-muted py-5" id="avisosVacio" hidden>
                                        <i class="fas fa-bullhorn fa-2x mb-2" style="opacity:.4;"></i>
                                        <p class="mb-0" id="avisosVacioTexto">Todavía no hay avisos.</p>
                                    </div>
                                </div>

                                <!-- ===== TAB: EXPEDIENTE (vista personal o jefe, según rol) ===== -->
                                <div class="tab-pane fade" id="tabExpediente" role="tabpanel">
                                    <!-- Loading inicial mientras se decide qué vista mostrar -->
                                    <div id="expedienteLoading" class="text-center text-muted py-5">
                                        <i class="fas fa-spinner fa-spin fa-2x mb-2 d-block"></i>
                                        Preparando expediente...
                                    </div>

                                    <!-- VISTA EMPLEADO: Matriz de su propio expediente -->
                                    <div id="vistaExpedientePersonal" style="display:none;">
                                        <div class="expediente-header">
                                            <div class="d-flex align-items-center">
                                                <i class="fas fa-clipboard-list mr-2" style="color: var(--accent);"></i>
                                                <h6 class="m-0 font-weight-bold" style="color: var(--accent);">Matriz de Cumplimiento y Requisitos de mi Expediente</h6>
                                            </div>
                                            <small class="text-muted"><span id="expedienteOk">0</span> / <span id="expedienteTotal">0</span> aprobados</small>
                                        </div>
                                        <div class="card shadow-sm">
                                            <div class="card-body p-0">
                                                <div class="table-responsive">
                                                    <table class="table table-hover align-middle mb-0 expediente-matriz">
                                                        <thead>
                                                            <tr>
                                                                <th class="py-3">Requisito / Documento</th>
                                                                <th class="py-3 text-center" style="width:170px;">Estatus</th>
                                                                <th class="py-3 text-center" style="width:200px;">Acción / Archivo</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody id="bodyExpediente">
                                                            <tr>
                                                                <td colspan="3" class="text-center text-muted py-4">
                                                                    <i class="fas fa-spinner fa-spin fa-2x mb-2 d-block"></i>
                                                                    Cargando expediente...
                                                                </td>
                                                            </tr>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- VISTA JEFE: Equipo a su cargo -->
                                    <div id="vistaExpedienteJefe" style="display:none;">
                                        <div class="expediente-header">
                                            <div class="d-flex align-items-center">
                                                <i class="fas fa-user-check mr-2" style="color: var(--accent);"></i>
                                                <h6 class="m-0 font-weight-bold" style="color: var(--accent);">Equipo a mi cargo · Validación de Expedientes</h6>
                                            </div>
                                            <small class="text-muted"><span id="equipoTotal">0</span> colaboradores</small>
                                        </div>
                                        <div class="card shadow-sm">
                                            <div class="card-body p-0">
                                                <div class="table-responsive">
                                                    <table class="table table-hover align-middle mb-0 equipo-tabla" id="tablaEquipoExpediente" style="width:100%;">
                                                        <thead>
                                                            <tr>
                                                                <th class="py-3 text-center">No. Empleado</th>
                                                                <th class="py-3">Colaborador</th>
                                                                <th class="py-3">Área Base</th>
                                                                <th class="py-3">Puesto</th>
                                                                <th class="py-3 text-center" style="width:120px;">Acción</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody id="bodyEquipoExpediente"></tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- ===== TAB 5: PERSONAL ===== -->
                                <div class="tab-pane fade show active" id="tabPersonal" role="tabpanel">
                                    <!-- Cumpleaños del día. La tarjeta solo se dibuja si hay
                                         alguien que cumpla hoy; si no, este contenedor queda vacío. -->
                                    <div id="cumpleanosHoy"></div>
                                    <div class="row">
                                        <!-- Columna izquierda: Notificaciones · Mural · Encuestas · En Resguardo · Talla -->
                                        <div class="col-lg-5 mb-4 d-flex flex-column">
                                            <!-- Notificaciones -->
                                            <div class="card shadow-sm mb-3">
                                                <div class="card-header" style="background: var(--card-soft); border-color: var(--border);">
                                                    <h6 class="m-0 font-weight-bold"><i class="fas fa-bell mr-2"></i>Notificaciones</h6>
                                                </div>
                                                <div class="card-body p-0">
                                                    <div id="panelNotificaciones" class="notif-panel">
                                                        <div class="notif-empty"><i class="fas fa-bell-slash fa-2x mb-2 d-block"></i>Sin notificaciones</div>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Mural del mes: abre el PDF en una pestaña nueva ($muralSrc).
                                                 Los admins lo cambian con el botón de al lado (subirMural). -->
                                            <div class="mural-boton mb-3">
                                                <a class="btn btn-block mv-btn-accent shadow-sm" id="btnMural" href="<?php echo htmlspecialchars($muralSrc); ?>" target="_blank" rel="noopener">
                                                    <i class="fas fa-image mr-2"></i>Mural del mes
                                                </a>
                                                <?php if ($esAdmin): ?>
                                                <button type="button" class="btn mv-btn-ghost shadow-sm" onclick="document.getElementById('inputMural').click()" title="Actualizar mural (subir un PDF nuevo)" aria-label="Actualizar mural">
                                                    <i class="fas fa-upload"></i>
                                                </button>
                                                <input type="file" id="inputMural" accept="application/pdf" style="display:none" onchange="subirMural(this)">
                                                <?php endif; ?>
                                            </div>

                                            <!-- Encuestas / Votaciones: sólo se ve si hay alguna activa
                                                 (cargarMisEncuestas la muestra u oculta). -->
                                            <div class="card shadow-sm mb-3" id="cardEncuestas" hidden>
                                                <div class="card-header" style="background: var(--card-soft); border-color: var(--border);">
                                                    <h6 class="m-0 font-weight-bold"><i class="fas fa-poll mr-2"></i>Encuestas / Votaciones</h6>
                                                </div>
                                                <div class="card-body">
                                                    <div id="encuestasAsigandas"></div>
                                                </div>
                                            </div>

                                            <!-- Mis Activos (plegable) -->
                                            <div class="card shadow-sm mb-3">
                                                <div id="headerResguardo" class="card-header mi-plegable d-flex justify-content-between align-items-center collapsed" data-toggle="collapse" data-target="#collapseResguardo" role="button" aria-expanded="false" aria-controls="collapseResguardo">
                                                    <h6 class="m-0 font-weight-bold"><i class="fas fa-box mr-2"></i>En Resguardo</h6>
                                                    <span class="d-flex align-items-center" style="gap:.5rem;">
                                                        <small class="text-muted"><span id="activosTotal">0</span> registrados</small>
                                                        <i class="fas fa-chevron-down"></i>
                                                    </span>
                                                </div>
                                                <div class="collapse" id="collapseResguardo">
                                                    <div class="card-body p-0 d-flex flex-column">
                                                        <div id="contenedorActivos" class="activos-lista">
                                                            <div class="activos-empty text-center text-muted py-4">
                                                                <i class="fas fa-spinner fa-spin fa-2x mb-2 d-block"></i>
                                                                <small>Cargando activos...</small>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Talla de uniforme (plegable). Si no la ha registrado, el
                                                 encabezado lo dice aunque esté cerrado (cargarTalla). -->
                                            <div class="card shadow-sm">
                                                <div id="headerTalla" class="card-header mi-plegable d-flex justify-content-between align-items-center collapsed" data-toggle="collapse" data-target="#collapseTalla" role="button" aria-expanded="false" aria-controls="collapseTalla">
                                                    <h6 class="m-0 font-weight-bold"><i class="fas fa-tshirt mr-2"></i>Talla de uniforme</h6>
                                                    <span class="d-flex align-items-center" style="gap:.5rem;">
                                                        <span class="badge badge-danger" id="badgeTalla" hidden>Pendiente</span>
                                                        <small class="text-muted" id="tallaActual"></small>
                                                        <i class="fas fa-chevron-down"></i>
                                                    </span>
                                                </div>
                                                <div class="collapse" id="collapseTalla">
                                                    <div class="card-body">
                                                        <form method="post">
                                                            <div class="form-group">
                                                                <div id="alertTalla" class="alert alert-danger py-2" role="alert" style="font-size:.85rem;">
                                                                    <strong>Importante:</strong> Por favor, registra tu talla.
                                                                </div>
                                                                <label for="talla" class="mb-1">Talla:</label>
                                                                <select class="form-control form-control-sm" id="talla" name="talla" required>
                                                                    <option value="">Seleccione una talla</option>
                                                                    <option value="XS">XS</option>
                                                                    <option value="S">S</option>
                                                                    <option value="M">M</option>
                                                                    <option value="L">L</option>
                                                                    <option value="XL">XL</option>
                                                                </select>
                                                                <input type="hidden" name="noEmpleadoT" id="noEmpleadoT" value="">
                                                            </div>
                                                            <div class="text-center">
                                                                <div class="btn-group btn-group-sm" role="group">
                                                                    <button type="button" class="btn btn-success" onclick="registraTallas()">Actualizar</button>
                                                                    <?php
                                                                    $usuariosRegistran = array(183, 276, 523, 403, 569);
                                                                    if (in_array($_COOKIE['noEmpleadoL'], $usuariosRegistran)) {
                                                                        echo '<button onclick="VerTallas()" type="button" class="btn btn-info" data-toggle="modal" data-target="#modalResultadosTallas">Ver Tallas</button>';
                                                                    }
                                                                    ?>
                                                                </div>
                                                            </div>
                                                        </form>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <!-- Columna derecha: Calendario de Vacaciones (más grande) -->
                                        <div class="col-lg-7 mb-4">
                                            <div class="card shadow-sm h-100">
                                                <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="background: var(--card-soft); border-color: var(--border); gap:.5rem;">
                                                    <h6 class="m-0 font-weight-bold"><i class="fas fa-umbrella-beach mr-2"></i>Mis Vacaciones</h6>
                                                    <div class="d-flex align-items-center flex-wrap" style="gap:.5rem;">
                                                        <button type="button" class="btn btn-sm mv-btn-accent shadow-sm" data-toggle="modal" data-target="#modalSolicitarVac">
                                                            <i class="fas fa-plus-circle mr-1"></i>Solicitar
                                                        </button>
                                                        <button type="button" class="btn btn-sm mv-btn-ghost shadow-sm" data-toggle="modal" data-target="#modalEstatusVac">
                                                            <i class="fas fa-list-ul mr-1"></i>Estatus
                                                        </button>
                                                        <small class="text-muted"><strong class="text-dark"><span id="diasDispPanel">0</span> días disp.</strong> · <strong class="text-dark"><span id="diasSolPanel">0</span> solicitados</strong></small>
                                                    </div>
                                                </div>
                                                <div class="card-body d-flex flex-column">
                                                    <div class="d-flex align-items-center mb-2" style="gap: 0.75rem; font-size:.8rem;">
                                                        <span><span class="d-inline-block mr-1" style="width:.75rem; height:.75rem; background:#050D9E; border-radius:.15rem; vertical-align:middle;"></span>Yo</span>
                                                        <span id="leyendaVacacionesEquipo" class="d-none"><span class="d-inline-block mr-1" style="width:.75rem; height:.75rem; background:#F5A623; border-radius:.15rem; vertical-align:middle;"></span>Equipo</span>
                                                        <span id="leyendaVacacionesDepartamento"><span class="d-inline-block mr-1" style="width:.75rem; height:.75rem; background:#F5A623; border-radius:.15rem; vertical-align:middle;"></span>Equipo</span>
                                                    </div>
                                                    <div id="calendarVacaciones"></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <!-- ===== TAB: VEHÍCULO ===== -->
                                <?php if ($tieneVehiculo): ?>
                                <div class="tab-pane fade" id="tabVehiculo" role="tabpanel">
                                    <div id="contenedorVehiculos">
                                        <div class="text-center text-muted py-5">
                                            <i class="fas fa-spinner fa-spin fa-2x mb-2"></i>
                                            <p class="mb-0">Cargando información de vehículo...</p>
                                        </div>
                                    </div>
                                    <!-- Resumen mensual (Análisis BI) de todos los vehículos: lo llena
                                         cargarResumenMensual(); oculto sin el acceso verResumenMensual. -->
                                    <div id="resumenMensualVeh" class="d-none mb-3"></div>
                                </div>
                                <?php endif; ?>

                                <!-- ===== TAB 6: KPI'S (frame con los KPI's segun permisos) ===== -->
                                <?php if ($tieneKpis): ?>
                                <div class="tab-pane fade" id="tabKpis" role="tabpanel">
                                    <?php if (empty($kpisTableros)): ?>
                                        <div class="text-center text-muted py-5">
                                            <i class="fas fa-chart-line fa-2x mb-2 d-block"></i>
                                            <small>No hay tableros asignados a tu acceso.</small>
                                        </div>
                                    <?php else: ?>
                                        <?php if (count($kpisTableros) > 1): ?>
                                            <!-- El selector solo aparece si hay mas de un tablero: 57 de los 83
                                                 accesos tienen uno solo, y ahi cualquier selector es ruido.
                                                 Desplegable en movil (compacto, un toque) y botones en
                                                 escritorio (se ven todos de un vistazo); ambos llaman a la
                                                 misma funcion, se alternan por CSS. -->
                                            <div class="kpis-selector">
                                                <select id="kpisSelect" class="form-control" aria-label="Elegir tablero">
                                                    <?php foreach ($kpisTableros as $i => $t): ?>
                                                        <option value="<?php echo htmlspecialchars($t['Enlace'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo $i === 0 ? ' selected' : ''; ?>>
                                                            <?php echo htmlspecialchars($t['Nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>

                                                <div class="kpis-botones">
                                                    <?php foreach ($kpisTableros as $i => $t): ?>
                                                        <button type="button"
                                                                class="btn btn-sm kpis-boton<?php echo $i === 0 ? ' activo' : ''; ?>"
                                                                data-enlace="<?php echo htmlspecialchars($t['Enlace'], ENT_QUOTES, 'UTF-8'); ?>">
                                                            <?php echo htmlspecialchars($t['Nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                                        </button>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>

                                        <!-- data-src y no src: un embed de Power BI es una aplicación
                                             completa y pesada. Cargándolo de entrada, el teléfono
                                             levantaba este tablero MAS el de Análisis BI en cada visita
                                             a inicio.php, aunque no se abriera ninguna de las dos
                                             pestañas; eso agotaba la memoria y Safari mataba la pestaña
                                             ("Ocurrió un problema varias veces"). Se carga al abrir la
                                             pestaña, igual que SIVAC y Tickets. -->
                                        <div id="frameKPIs">
                                            <iframe id="iframeKpis"
                                                    data-src="<?php echo htmlspecialchars($kpisTableros[0]['Enlace'], ENT_QUOTES, 'UTF-8'); ?>"
                                                    title="KPIs" allowfullscreen></iframe>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                                <!-- ===== TAB: ANÁLISIS BI (tablero Power BI embebido, solo con acceso) ===== -->
                                <?php if ($tieneAnalisisBI): ?>
                                <div class="tab-pane fade" id="tabAnalisisBI" role="tabpanel">
                                    <div id="frameAnalisisBI">
                                        <!-- pageView=fitToWidth: sin esto Power BI usa "fit to page",
                                             encoge el reporte hasta que quepa completo (se veía al 21%)
                                             y rellena el sobrante con su propio fondo blanco. Con
                                             fitToWidth el reporte ocupa todo el ancho del iframe. -->
                                        <!-- Diferido por lo mismo que el de Dashboards: ver el comentario
                                             de #frameKPIs. -->
                                        <iframe id="iframeAnalisisBI"
                                                data-src="https://app.powerbi.com/view?r=eyJrIjoiNDhiOWRmY2QtNzg2Mi00ZGQ2LTk1Y2UtMDI4OGFhODZkNjgzIiwidCI6ImZlMGNmZmU4LTkxMjYtNGRmYS1iNjE2LTU3MGM2YWViYTdiNiJ9&amp;pageView=fitToWidth"
                                                title="Análisis BI" allowfullscreen></iframe>
                                    </div>
                                </div>
                                <?php endif; ?>

                                <!-- ===== TAB: FOTOS (álbum del evento) =====
                                     Mismo muro que el de oktoberMESS. Todo por AJAX contra
                                     acciones_album.php; esta vista no abre la BD.
                                     La ve todo el que tenga cuenta ($tieneAlbum). -->
                                <?php if ($tieneAlbum): ?>
                                <div class="tab-pane fade" id="tabAlbum" role="tabpanel">
                                    <div class="album-caja">
                                        <div id="albumAviso" class="alert small" role="status" hidden></div>

                                        <!-- Pantalla 1: las portadas, una por evento. Tocar una abre su muro. -->
                                        <div id="albumLista">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <h4 class="mb-1" style="color: var(--accent);">Fotos de los eventos</h4>
                                                <?php if ($adminAlbum): ?>
                                                <!-- Crear / editar / ocultar álbumes: modalAlbumes.php (acceso especial, $adminAlbum) -->
                                                <button type="button" class="btn btn-link album-admin" data-toggle="modal" data-target="#modalAlbumes"
                                                        title="Administrar álbumes" aria-label="Administrar álbumes">
                                                    <i class="fas fa-cog"></i>
                                                </button>
                                                <?php endif; ?>
                                            </div>
                                            <p class="text-muted small mb-3">Elige un álbum para ver sus fotos.</p>
                                            <div class="empty-state text-center py-4" id="albumListaCargando">
                                                <i class="fas fa-spinner fa-spin fa-2x mb-2"></i>
                                                <p class="mb-0">Cargando álbumes...</p>
                                            </div>
                                            <div class="album-portadas" id="albumPortadas"></div>
                                        </div>

                                        <!-- Pantalla 2: el muro de un álbum. "Álbumes" regresa a la lista
                                             con su propio botón (en el modo app web de Safari no hay "atrás"). -->
                                        <div id="albumDetalle" hidden>
                                            <button class="btn btn-link album-volver" type="button" id="albumVolver">
                                                <i class="fas fa-chevron-left"></i> Álbumes
                                            </button>
                                            <div class="album-cabecera mb-3">
                                                <div>
                                                    <h4 class="mb-1" style="color: var(--accent);" id="albumTitulo"></h4>
                                                    <p class="text-muted small mb-0" id="albumSubtitulo"></p>
                                                </div>
                                                <!-- Logo de la sede (logoAlbumHtml) -->
                                                <span id="albumLogo"></span>
                                            </div>

                                            <!-- Horario de subida: cuándo abre, hasta cuándo sigue abierta o
                                                 cuándo se reabre. Lo llena pintarSubida(). -->
                                            <div class="album-horario" id="albumHorario" role="status" hidden></div>

                                            <!-- Concurso: la votación y los likes que le quedan a cada quien.
                                                 Lo llena pintarConcurso(). El ranking, sólo BI y RRHH. -->
                                            <div class="album-concurso" id="albumConcurso" hidden>
                                                <div class="album-concurso__texto" id="albumConcursoTexto" role="status"></div>
                                                <?php if ($verRanking): ?>
                                                <button class="btn btn-sm btn-outline-warning album-concurso__ranking" type="button" id="albumRanking">
                                                    <i class="fas fa-trophy"></i> Ranking
                                                </button>
                                                <?php endif; ?>
                                            </div>

                                            <!-- Subir: toda la caja es el label, para que el dedo tenga dónde caer.
                                                 Quien administra los álbumes elige varias a la vez (lote, abajo). -->
                                            <label class="album-subir" id="albumZona" hidden>
                                                <input type="file" accept="image/*" id="albumArchivo"<?php echo $adminAlbum ? ' multiple' : ''; ?>>
                                                <i class="fas fa-cloud-upload-alt"></i>
                                                <strong id="albumZonaTitulo">Toma o elige una foto</strong>
                                                <span class="small" id="albumZonaAyuda">Se publica al instante y la ven todos los empleados</span>
                                            </label>

                                            <?php if ($adminAlbum): ?>
                                            <!-- A nombre de quién (sólo quien administra los álbumes; pintarAutor).
                                                 Uno para la foto o el lote. El servidor lo vuelve a revisar
                                                 (foto_subir, `a_nombre_de`). No sale en el concurso que sube
                                                 RRHH: ahí el participante va en el texto. -->
                                            <div class="album-autor" id="albumAutor" hidden>
                                                <label class="small font-weight-bold mb-1" for="albumAutorBuscar"><i class="fas fa-user-edit mr-1"></i>Subir a nombre de</label>
                                                <input type="text" class="form-control form-control-sm" id="albumAutorBuscar" list="albumAutorLista"
                                                       placeholder="Tú. Escribe un nombre o número de empleado para cambiarlo" autocomplete="off">
                                                <datalist id="albumAutorLista"></datalist>
                                                <small class="album-autor__nota" id="albumAutorNota">Se publican a tu nombre.</small>
                                            </div>

                                            <!-- Varias fotos a la vez (sólo quien administra los álbumes). Se suben
                                                 de una en una; las que fallan se quedan con su motivo. -->
                                            <div class="album-lote" id="albumLote" hidden>
                                                <div class="album-lote__cabecera">
                                                    <strong id="albumLoteTitulo"></strong>
                                                    <span>
                                                        <button type="button" class="btn btn-link btn-sm" id="albumLoteAgregar"><i class="fas fa-plus mr-1"></i>Agregar más</button>
                                                        <button type="button" class="btn btn-link btn-sm text-danger" id="albumLoteVaciar"><i class="fas fa-trash-alt mr-1"></i>Descartar todas</button>
                                                    </span>
                                                </div>
                                                <div class="album-lote__grid" id="albumLoteGrid"></div>
                                                <div class="album-lote__avance" id="albumLoteAvance" hidden>
                                                    <div class="progress mb-1"><div class="progress-bar" id="albumLoteBarra" role="progressbar" style="width: 0%"></div></div>
                                                    <small id="albumLoteTexto"></small>
                                                </div>
                                                <button class="btn btn-primary btn-block" type="button" id="albumLotePublicar">
                                                    <i class="fas fa-paper-plane"></i> <span>Publicar fotos</span>
                                                </button>
                                                <button class="btn btn-outline-danger btn-block" type="button" id="albumLoteDetener" hidden>
                                                    <i class="fas fa-stop"></i> <span>Detener</span>
                                                </button>
                                            </div>
                                            <?php endif; ?>

                                            <!-- Vista previa antes de publicar -->
                                            <div class="album-previa-caja" id="albumPrevia" hidden>
                                                <div class="album-previa">
                                                    <img id="albumPreviaImg" alt="Vista previa de tu foto">
                                                    <button class="album-btn-icono" type="button" id="albumCancelar" aria-label="Descartar foto"><i class="fas fa-times"></i></button>
                                                </div>
                                                <!-- Texto del post, opcional. El tope real lo pone el servidor (MB_TEXTO_MAX). -->
                                                <div class="album-texto">
                                                    <input type="text" class="form-control" id="albumTexto" maxlength="140"
                                                           placeholder="Escribe algo sobre tu foto (opcional)" aria-label="Texto de tu foto" autocomplete="off">
                                                    <small class="album-texto__cuenta" id="albumTextoCuenta">0/140</small>
                                                </div>
                                                <button class="btn btn-primary btn-block" type="button" id="albumPublicar">
                                                    <i class="fas fa-paper-plane"></i> <span>Publicar foto</span>
                                                </button>
                                            </div>

                                            <div class="empty-state text-center py-4" id="albumCargando" hidden>
                                                <i class="fas fa-spinner fa-spin fa-2x mb-2"></i>
                                                <p class="mb-0">Cargando fotos...</p>
                                            </div>
                                            <div class="album-muro" id="albumMuro"></div>
                                            <div class="empty-state text-center py-4" id="albumVacio" hidden>
                                                <i class="far fa-images fa-2x mb-2"></i>
                                                <p class="mb-0">Todavía no hay fotos. ¡Sube la primera!</p>
                                            </div>
                                            <button class="btn btn-outline-primary btn-block mt-3" type="button" id="albumMas" hidden>Ver fotos anteriores</button>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>

                                <!-- ===== TAB 7: DIRECTORIO =====
                                     Dos sub-pestañas con la misma lista de getInfoLoginMaster.php
                                     (listarEmpleados): "Empleados" y "Agentes". Las cuentas con
                                     tipo_usr = 'AGENTE' (es_agente) van sólo en "Agentes". -->
                                <div class="tab-pane fade" id="tabDirectorio" role="tabpanel">
                                    <ul class="nav nav-tabs" id="subTabsDirectorio" role="tablist">
                                        <li class="nav-item" role="presentation">
                                            <button class="nav-link active" id="subTabDirEmpleados-tab" data-toggle="tab" data-target="#subTabDirEmpleados" type="button" role="tab">
                                                <i class="fas fa-users mr-1"></i> Empleados
                                            </button>
                                        </li>
                                        <li class="nav-item" role="presentation">
                                            <button class="nav-link" id="subTabDirAgentes-tab" data-toggle="tab" data-target="#subTabDirAgentes" type="button" role="tab">
                                                <i class="fas fa-robot mr-1"></i> Agentes
                                            </button>
                                        </li>
                                    </ul>
                                    <div class="tab-content pt-3" id="subTabsDirectorioContent">
                                    <div class="tab-pane fade show active" id="subTabDirEmpleados" role="tabpanel">
                                    <div class="directorio-header">
                                        <div>
                                            <h4 class="mb-1" style="color: var(--accent);">Directorio</h4>
                                            <p class="text-muted mb-0 small">Busca a cualquier compañero por nombre, área, puesto o correo.</p>
                                        </div>
                                        <div class="directorio-filtros">
                                            <div class="form-group mb-0">
                                                <button type="button" class="btn btn-link btn-sm text-secondary text-decoration-none px-2" onclick="verAccesosPlanta()">
                                                    <i class="fas fa-building mr-1 text-gray-500"></i> Ver Accesos a plantas
                                                </button>
                                            </div>
                                        </div>
                                        <div class="directorio-search">
                                            <i class="fas fa-search"></i>
                                            <input type="text" id="directorioBuscar" class="form-control form-control-sm" placeholder="Buscar empleado..." autocomplete="off">
                                        </div>
                                    </div>
                                    <div id="directorioGrid" class="row">
                                        <div class="col-12 empty-state">
                                            <i class="fas fa-spinner fa-spin fa-2x mb-2"></i>
                                            <p class="mb-0">Cargando directorio...</p>
                                        </div>
                                    </div>
                                    <div id="directorioPaginacion" class="dir-paginacion"></div>
                                    </div>

                                    <!-- Agentes de IA: pocas cuentas, sin paginación ni botones de plantas -->
                                    <div class="tab-pane fade" id="subTabDirAgentes" role="tabpanel">
                                        <div class="directorio-header">
                                            <div>
                                                <h4 class="mb-1" style="color: var(--accent);">Directorio de agentes</h4>
                                                <p class="text-muted mb-0 small">Los agentes de IA que ya trabajan en messbook.</p>
                                            </div>
                                            <div class="directorio-search">
                                                <i class="fas fa-search"></i>
                                                <input type="text" id="agentesBuscar" class="form-control form-control-sm" placeholder="Buscar agente..." autocomplete="off">
                                            </div>
                                        </div>
                                        <div id="agentesGrid" class="row">
                                            <div class="col-12 empty-state">
                                                <i class="fas fa-spinner fa-spin fa-2x mb-2"></i>
                                                <p class="mb-0">Cargando agentes...</p>
                                            </div>
                                        </div>
                                    </div>
                                    </div>
                                </div>

                                <!-- ===== TAB 8: TICKETS (embebido vía iframe a /Tickets/) ===== -->
                                <div class="tab-pane fade" id="tabTickets" role="tabpanel">
                                    <ul class="nav nav-tabs" id="subTabsTickets" role="tablist">
                                        <li class="nav-item" role="presentation">
                                            <button class="nav-link active" id="subTabNuevo-tab" data-toggle="tab" data-target="#subTabNuevo" type="button" role="tab">
                                                <i class="fas fa-plus-circle mr-1"></i> Nuevo Ticket
                                            </button>
                                        </li>
                                        <li class="nav-item" role="presentation">
                                            <button class="nav-link" id="subTabMis-tab" data-toggle="tab" data-target="#subTabMis" type="button" role="tab">
                                                <i class="fas fa-list mr-1"></i> Mis Tickets
                                            </button>
                                        </li>
                                    </ul>
                                    <div class="tab-content pt-2" id="subTabsTicketsContent">
                                        <div class="tab-pane fade show active" id="subTabNuevo" role="tabpanel">
                                            <!-- scrolling="auto" a propósito: con scrolling="no" Safari reporta un
                                                 scrollHeight recortado al alto visible, así que autoAjustarIframe medía
                                                 78vh, nunca crecía y "Enviar Ticket" quedaba fuera sin forma de bajar.
                                                 Además deja scroll propio como red de seguridad si la medición falla. -->
                                            <iframe id="iframeTicketsNuevo"
                                                    data-src="../Tickets/embed_nuevo.php"
                                                    scrolling="auto"
                                                    style="width:100%; height: 78vh; border:0; background: var(--card-bg); border-radius: .5rem;"></iframe>
                                        </div>
                                        <div class="tab-pane fade" id="subTabMis" role="tabpanel">
                                            <iframe id="iframeTicketsMis"
                                                    data-src="../Tickets/embed_mis.php"
                                                    scrolling="auto"
                                                    style="width:100%; height: 78vh; border:0; background: var(--card-bg); border-radius: .5rem;"></iframe>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ============== MODALES (sin cambios) ============== -->
    <!-- Modal Detalle Directorio (compartido; se rellena por JS al click en una card) -->
    <div class="modal fade" id="modalDirectorio" tabindex="-1" role="dialog" aria-labelledby="modalDirectorioLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header" style="background: var(--accent); color: #fff;">
                    <h5 class="modal-title" id="modalDirectorioLabel">Detalle del empleado</h5>
                    <button type="button" class="close text-white" data-dismiss="modal" aria-label="Cerrar" style="text-shadow:none; opacity:.85;">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="text-center mb-3">
                        <div id="modalDirAvatar" class="dir-avatar-lg mb-2"></div>
                        <h5 id="modalDirNombre" class="mb-1" style="color: var(--accent);"></h5>
                        <p id="modalDirPuesto" class="text-muted mb-0"></p>
                    </div>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item d-flex justify-content-between">
                            <span class="text-muted">No. Empleado</span>
                            <span id="modalDirNoEmp" class="fw-semibold">—</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between">
                            <span class="text-muted">Área</span>
                            <span id="modalDirArea" class="fw-semibold">—</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between">
                            <span class="text-muted">Nave</span>
                            <span id="modalDirNave" class="fw-semibold">—</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between" id="modalDirTelFila">
                            <span class="text-muted">Teléfono</span>
                            <span id="modalDirTel" class="fw-semibold">—</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center" id="modalDirCorreoFila">
                            <span class="text-muted">Correo</span>
                            <a id="modalDirCorreo" href="#" class="text-truncate" style="max-width:60%;">—</a>
                        </li>
                    </ul>
                </div>
                <div class="modal-footer">
                    <?php if ($puedeVerComo): ?>
                    <!-- Sólo BI ($puedeVerComo). Lo muestra abrirModalDirectorio, salvo en
                         tu tarjeta, en la de quien ya estás viendo y en la de los agentes. -->
                    <button type="button" id="modalDirVerComo" class="btn btn-warning mr-auto" hidden>
                        <i class="fas fa-user-secret mr-1" aria-hidden="true"></i>Ver messbook como esta persona
                    </button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Cambiar Contraseña -->
    <div class="modal fade" id="modalCambiarContrasena" tabindex="-1" role="dialog" aria-labelledby="modalCambiarContrasenaLabel" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalCambiarContrasenaLabel">Cambiar Contraseña</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <!-- Solo se descubre cuando el modal lo abre el aviso automático,
                         no cuando el usuario entra por el botón "Password". -->
                    <div id="avisoPwdDefault" class="alert alert-warning d-none">
                        <i class="fas fa-exclamation-triangle mr-1"></i>
                        <strong>Sigues usando la contraseña que te asignamos al darte de alta.</strong>
                        Es la parte de tu correo anterior a la <strong>@</strong>, así que
                        cualquiera que conozca tu correo puede entrar a tu cuenta.
                        Por seguridad, elige una nueva; toma menos de un minuto.
                    </div>
                    <div class="form-group">
                        <label for="contrasena_actual">Contraseña actual</label>
                        <input type="password" class="form-control" id="contrasena_actual" name="contrasena_actual" required>
                    </div>
                    <div class="form-group">
                        <label for="nueva_contrasena">Nueva contraseña</label>
                        <input type="password" class="form-control" id="nueva_contrasena" name="nueva_contrasena" required>
                    </div>
                    <div class="form-group">
                        <label for="confirmar_contrasena">Confirmar nueva contraseña</label>
                        <input type="password" class="form-control" id="confirmar_contrasena" name="confirmar_contrasena" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
                    <button type="button" class="btn btn-primary" onclick="cambiarCont()">Guardar</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Felicitación de cumpleaños: se le muestra al propio cumpleañero, una vez al día. -->
    <div class="modal fade" id="modalCumple" tabindex="-1" role="dialog" aria-labelledby="modalCumpleLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content text-center">
                <div class="modal-body py-4">
                    <i class="fas fa-birthday-cake fa-3x mb-3" style="color: var(--accent);"></i>
                    <h4 class="mb-2" id="modalCumpleLabel">¡Feliz cumpleaños, <span id="cumpleNombre"></span>!</h4>
                    <p class="text-muted mb-0">De parte de todo Grupo MESS, te deseamos un excelente día.</p>
                </div>
                <div class="modal-footer justify-content-center">
                    <button type="button" class="btn btn-primary" data-dismiss="modal">¡Gracias!</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Lienzo del confeti del minijuego de cumpleaños. Vive fuera del contenedor
         para que ninguna columna con overflow:hidden lo recorte. -->
    <div id="confetiCumple" aria-hidden="true"></div>

    <!-- Modal Buzon de Sugerencias -->
    <div class="modal fade" id="modalbuzon" tabindex="-1" role="dialog" aria-labelledby="modalbuzonLabel" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <form id="formbuzon" method="POST">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="modalbuzonLabel">Buzón de Sugerencias RRHH</h5>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div id="alertBuzon" class="alert alert-primary m-3" role="alert">
                        <strong>Importante:</strong> Aquí puedes dejar tus sugerencias o comentarios sobre cualquier ambito de la empresa.<br>Ser&aacute;n consultados por RRHH
                    </div>
                    <div class="modal-body">
                        <div class="form-group">
                            <label for="tipo">Tipo</label>
                            <select class="form-control" id="tipo" name="tipo" required>
                                <option value="">Seleccione un tipo</option>
                                <option value="Sugerencia">Sugerencia</option>
                                <option value="Comentario">Comentario</option>
                                <option value="Queja">Queja</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="comentario">Comentario</label>
                            <textarea class="form-control" id="comentario" name="comentario" minlength="4" rows="4" required></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
                        <button type="button" class="btn btn-primary" onclick="BuzonSugerencias()">Enviar</button>
                    
                        <?php
                        if (in_array($_COOKIE['noEmpleadoL'], $usuariosRegistran)) {
                            echo '<button onclick="verBuzon()" type="button" class="btn btn-info">Ver Sugerencias</button>';
                        }
                        ?>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL TABLA RESULTADOS TALLAS -->
    <div class="modal fade" id="modalResultadosTallas" tabindex="-1" role="dialog" aria-labelledby="modalResultadosTallasLabel" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalResultadosTallasLabel">Resultados de Tallas</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <ul class="nav nav-tabs" id="myTab" role="tablist">
                        <li class="nav-item">
                            <a class="nav-link active" id="home-tab" data-toggle="tab" href="#home" role="tab">Tallas Registradas</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" id="TotalTallasR-tab" data-toggle="tab" href="#TotalTallasR" role="tab" onclick="TotalTallas()">Total Tallas</a>
                        </li>
                    </ul>
                    <div class="tab-content" id="myTabContent">
                        <div class="tab-pane fade show active in" id="home" role="tabpanel">
                            <table id="TotalTallas" class="table table-striped">
                                <button id="descargarExcelT" class="btn btn-success" onClick="descargarExcel('TotalTallas')">Descargar Excel</button>
                                <thead>
                                    <tr>
                                        <th>No. Empleado</th>
                                        <th>Talla</th>
                                        <th>Sexo</th>
                                        <th>Fecha Actualización</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                        <div class="tab-pane fade" id="TotalTallasR" role="tabpanel">
                            <button id="descargarExcelR" class="btn btn-success" onClick="descargarExcel('TotalTallasRegistradas')">Descargar Excel</button>
                            <table id="TotalTallasRegistradas" class="table table-striped">
                                <thead>
                                    <tr>
                                        <th>Talla</th>
                                        <th>Sexo</th>
                                        <th>Cantidad</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL VER SUGERENCIAS -->
    <div class="modal fade" id="modalVerSugerencias" tabindex="-1" role="dialog" aria-labelledby="modalVerSugerenciasLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalVerSugerenciasLabel">Sugerencias Recibidas</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <table id="TablaSugerencias" class="table table-striped">
                        <button id="descargarExcelS" class="btn btn-success" onClick="descargarExcel('TablaSugerencias')">Descargar Excel</button>
                        <thead>
                            <tr>
                                <th>Empleado</th>
                                <th>Tipo</th>
                                <th>Comentario</th>
                                <th>Fecha</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal de encuestas -->
    <?php include 'modal.php'; ?>

    <!-- Modal Accesos Especiales -->
    <?php include 'modalAccesosEspeciales.php'; ?>

    <!-- Modal Acceso a Sistemas -->
    <?php include 'modalAccesoSistemas.php'; ?>

    <!-- Modal Administrar Dashboards (alta/baja de mess_rrhh.enlaces_kpis) -->
    <?php include 'modalDashboards.php'; ?>

    <!-- Modal Administrar álbumes de fotos (engrane de la pestaña Fotos; sólo $adminAlbum) -->
    <?php include 'modalAlbumes.php'; ?>

    <!-- Avisos: pop-up "NUEVO AVISO", ver aviso y crear/editar (js/avisos.js) -->
    <?php include 'modalAvisos.php'; ?>

    <!-- Logos de messbook: versiones de evento, sólo BI ($puedeTema; js/temas.js) -->
    <?php include 'modalTemas.php'; ?>

    <!-- Modal MessbookID (oculto hasta liberar: ver $mostrarMessbookID) -->
    <?php if ($mostrarMessbookID): ?>
    <div class="modal fade" id="modalMessbookID" tabindex="-1" role="dialog" aria-labelledby="modalMessbookIDLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalMessbookIDLabel">Mi MessbookID</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted">
                        Es tu identidad corta dentro de Messbook. Solo se ve en tu tarjeta de
                        perfil: no aparece en el directorio ni en los demás sistemas.
                    </p>
                    <div class="form-group mb-2">
                        <label for="inputMessbookID" class="small mb-1">MessbookID</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text">@</span>
                            </div>
                            <input type="text" class="form-control" id="inputMessbookID"
                                   maxlength="20" autocomplete="off" spellcheck="false">
                        </div>
                        <small class="form-text text-muted">
                            De 3 a 20 caracteres. Letras, números, punto, guion y guion bajo.
                        </small>
                    </div>
                    <div id="msgMessbookID" class="small"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
                    <button type="button" class="btn btn-primary" onclick="guardarMessbookID()">Guardar</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Modales Mis Vacaciones: Solicitar + Estatus -->
    <?php include 'modalVacaciones.php'; ?>

    <!-- Modal: Detalle / Validación del Expediente del Subordinado (Vista Jefe) -->
    <div class="modal fade" id="modalDetalleExpedienteJefe" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered" role="document">
            <div class="modal-content border-0">
                <div class="modal-header" style="background: var(--accent-soft); border-color: var(--border);">
                    <h5 class="modal-title font-weight-bold" style="color: var(--accent); font-size: 1rem;">
                        <i class="fas fa-folder-open mr-2"></i>Matriz de Requisitos: <span id="tituloDetalleColaborador"></span>
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 expediente-matriz">
                            <thead>
                                <tr>
                                    <th class="py-3">Documento / Requisito</th>
                                    <th class="py-3">Área Aplicable</th>
                                    <th class="py-3 text-center" style="width:140px;">Estatus</th>
                                    <th class="py-3 text-center" style="width:170px;">Firmas (A / T / C / R)</th>
                                    <th class="py-3 text-center" style="width:220px;">Acción / Dictamen</th>
                                </tr>
                            </thead>
                            <tbody id="bodyDetalleExpedienteJefe">
                                <tr><td colspan="5" class="text-center text-muted py-4">
                                    <i class="fas fa-spinner fa-spin mr-2"></i>Cargando matriz...
                                </td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-light px-3" data-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal: Subir Requisito de Expediente (Mi Expediente) -->
    <div class="modal fade" id="modalSubirExpediente" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content border-0">
                <div class="modal-header border-bottom-0 pt-4 px-4 pb-2">
                    <h5 class="modal-title font-weight-bold text-uppercase" style="color: var(--accent); font-size: 1rem;">
                        <i class="fas fa-cloud-upload-alt mr-2"></i>Subir Documento
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar"><span aria-hidden="true">&times;</span></button>
                </div>
                <form id="formSubirExpediente" enctype="multipart/form-data">
                    <div class="modal-body px-4">
                        <input type="hidden" name="id_tipo_documento" id="expUpId_tipo">
                        <input type="hidden" name="id_departamento_alcance" id="expUpId_depto">
                        <div class="form-group">
                            <label class="small text-muted mb-1">Documento a cargar</label>
                            <input type="text" id="expUpNombreDoc" class="form-control bg-light border-0 font-weight-bold" readonly>
                        </div>
                        <div class="form-group">
                            <label class="small text-muted mb-1">Área aplicable</label>
                            <input type="text" id="expUpNombreDepto" class="form-control bg-light border-0" readonly>
                        </div>
                        <div class="form-group mb-0">
                            <label class="small text-muted mb-1">Seleccionar PDF</label>
                            <input type="file" class="form-control" name="archivo_doc" accept=".pdf" required>
                        </div>
                    </div>
                    <div class="modal-footer border-top-0 p-4">
                        <button type="button" class="btn btn-sm btn-light px-3" data-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-sm btn-primary px-4">Iniciar Validación</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

<!-- Modal accesos a plantas y documentos -->
    <div class="modal fade" id="modalAccesosPlantas" tabindex="-1" role="dialog" aria-labelledby="modalAccesosPlantasLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered" role="document">
            <div class="modal-content border-0 shadow-lg">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title font-weight-bold" id="modalAccesosPlantasLabel">
                        <i class="fas fa-id-card mr-2"></i>Control de Accesos y Documentación
                    </h5>
                    <button type="button" class="close text-white" data-dismiss="modal" aria-label="Cerrar">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body bg-light">
                    <!-- Filtros Dinámicos con Select2 (Aplica para ambas pestañas) -->
                    <div class="card shadow-sm mb-3">
                        <div class="card-body py-3 px-3">
                            <div class="form-row align-items-end">
                                <div class="form-group col-md-3 mb-2 mb-md-0">
                                    <label class="small font-weight-bold text-dark mb-1"><i class="fas fa-sitemap mr-1"></i>Área:</label>
                                    <select id="filtroArea" class="form-control form-control-sm select2-filtro" style="width: 100%;">
                                        <option value="">-- Todas las Áreas --</option>
                                    </select>
                                </div>
                                <div class="form-group col-md-4 mb-2 mb-md-0">
                                    <label class="small font-weight-bold text-dark mb-1"><i class="fas fa-folder-open mr-1"></i>Cliente / Documento:</label>
                                    <select id="filtroCliente" class="form-control form-control-sm select2-filtro" style="width: 100%;">
                                        <option value="">-- Todos --</option>
                                    </select>
                                </div>
                                <div class="form-group col-md-3 mb-2 mb-md-0">
                                    <label class="small font-weight-bold text-dark mb-1"><i class="fas fa-user-tag mr-1"></i>Estatus:</label>
                                    <select id="filtroEstatus" class="form-control form-control-sm select2-filtro" style="width: 100%;">
                                        <option value="">-- Todos los Estatus --</option>
                                        <option value="Vigente">Vigente</option>
                                        <option value="Por vencer">Por vencer</option>
                                        <option value="Vencido">Vencido</option>
                                    </select>
                                </div>
                                <div class="form-group col-md-2 mb-0 text-right">
                                    <button type="button" id="btnLimpiarFiltros" class="btn btn-sm btn-outline-secondary btn-block">
                                        <i class="fas fa-undo mr-1"></i>Limpiar
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Pestañas de Navegación -->
                    <ul class="nav nav-tabs mb-3" id="tabsGeneral" role="tablist">
                        <li class="nav-item" role="presentation">
                            <a class="nav-link active font-weight-bold text-secondary" id="tab-plantas-btn" data-toggle="tab" href="#tab-plantas" role="tab" aria-controls="tab-plantas" aria-selected="true">
                                <i class="fas fa-industry mr-1"></i> Accesos a Plantas
                            </a>
                        </li>
                        <li class="nav-item" role="presentation">
                            <a class="nav-link font-weight-bold text-secondary" id="tab-docs-btn" data-toggle="tab" href="#tab-docs" role="tab" aria-controls="tab-docs" aria-selected="false">
                                <i class="fas fa-file-alt mr-1"></i> Documentación
                            </a>
                        </li>
                    </ul>

                    <!-- Contenedor de las Tablas -->
                    <div class="tab-content bg-white p-3 rounded shadow-sm" id="tabsGeneralContent">
                        
                        <!-- Pestaña 1: Accesos a Plantas -->
                        <div class="tab-pane fade show active" id="tab-plantas" role="tabpanel" aria-labelledby="tab-plantas-btn">
                            <div class="table-responsive">
                                <table id="TablaAccesosPlantas" class="table table-bordered table-hover table-striped w-100">
                                    <thead class="thead-light">
                                        <tr>
                                            <th>Empleado</th>
                                            <th>Planta / Cliente</th>
                                            <th>Vigencia</th>
                                            <th>Área</th>
                                            <th>Estatus</th>
                                        </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                        
                        <!-- Pestaña 2: Documentación -->
                        <div class="tab-pane fade" id="tab-docs" role="tabpanel" aria-labelledby="tab-docs-btn">
                            <div class="table-responsive">
                                <table id="TablaDocumentosGeneral" class="table table-bordered table-hover table-striped w-100">
                                    <thead class="thead-light">
                                        <tr>
                                            <th>Empleado</th>
                                            <th>Documento</th>
                                            <th>Vigencia</th>
                                            <th>Área</th>
                                            <th>Estatus</th>
                                        </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>
    

    <!-- ============== SCRIPTS ============== -->
    <!-- Visor de foto del álbum a pantalla completa. Se cierra con su propia X
         (en el modo app web de Safari no hay botón "atrás"), tocando fuera de
         la foto o con Esc. -->
    <?php if ($tieneAlbum): ?>
    <div class="album-visor" id="albumVisor" role="dialog" aria-modal="true" aria-label="Foto del evento" hidden>
        <button class="album-btn-icono album-visor__cerrar" type="button" id="albumVisorCerrar" aria-label="Cerrar"><i class="fas fa-times"></i></button>
        <!-- Anterior / siguiente: también se desliza con el dedo o con las flechas -->
        <button class="album-btn-icono album-visor__nav album-visor__nav--ant" type="button" id="albumVisorAnt" aria-label="Foto anterior"><i class="fas fa-chevron-left"></i></button>
        <button class="album-btn-icono album-visor__nav album-visor__nav--sig" type="button" id="albumVisorSig" aria-label="Foto siguiente"><i class="fas fa-chevron-right"></i></button>
        <img class="album-visor__img" id="albumVisorImg" alt="">
        <div class="album-visor__rota" id="albumVisorRota" hidden>
            <i class="far fa-image" aria-hidden="true"></i>
            <p class="mb-0">Esta foto ya no está disponible.</p>
        </div>
        <p class="album-visor__texto" id="albumVisorTexto" hidden></p>
        <div class="album-visor__pie">
            <span class="album-visor__contador" id="albumVisorContador"></span>
            <span id="albumVisorAutor"></span>
            <!-- Concurso: dar o quitar el like (pintarLikeVisor) -->
            <button class="btn btn-sm album-visor__like" type="button" id="albumVisorLike" aria-pressed="false" hidden>
                <i class="far fa-heart"></i> <span>Dar like</span>
            </button>
            <button class="btn btn-danger btn-sm" type="button" id="albumVisorBorrar" hidden>
                <i class="fas fa-trash"></i> Borrar mi foto
            </button>
        </div>
        <!-- Lo que responde el servidor a un like, dentro del visor: el aviso del
             muro queda tapado mientras está abierto. -->
        <p class="album-visor__nota" id="albumVisorNota" role="status" hidden></p>
    </div>
    <?php endif; ?>

    <!-- Ranking de un concurso: sólo BI y RRHH ($verRanking). Lo abren el botón
         del muro del concurso y el 🏆 del modal de álbumes (evento mb:ranking);
         lo llena abrirRanking() con la acción `ranking` de acciones_album.php. -->
    <?php if ($tieneAlbum && $verRanking): ?>
    <div class="modal fade" id="modalRanking" tabindex="-1" role="dialog" aria-labelledby="rankingTitulo" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
            <div class="modal-content border-left-warning shadow">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="rankingTitulo"><i class="fas fa-trophy mr-2"></i>Ranking</h5>
                    <button type="button" class="close text-white" data-dismiss="modal" aria-label="Cerrar">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted mb-2" id="rankingResumen"></p>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0 album-ranking">
                            <thead class="thead-light small text-uppercase">
                                <tr>
                                    <th class="text-center">Lugar</th>
                                    <th>Foto</th>
                                    <th>Empleado</th>
                                    <th class="text-center">Likes</th>
                                </tr>
                            </thead>
                            <tbody id="rankingTabla"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script src="https://code.jquery.com/jquery-3.7.1.js" integrity="sha256-eKhayi8LEQwp4NKxN+CfCh+3qOVUtJn3QNZ0TciWLP4=" crossorigin="anonymous"></script>
    <script src="vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
    <script src="vendor/datatables/jquery.dataTables.min.js"></script>
    <script src="vendor/datatables/dataTables.bootstrap4.min.js"></script>
    <script src="vendor/jquery-easing/jquery.easing.min.js"></script>
    <script src="js/sb-admin-2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdn.jsdelivr.net/npm/fullcalendar@5.10.2/main.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>

    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@x.x.x/dist/select2-bootstrap4.min.css">
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

    <!-- Funciones Globales -->
    <script src="funcionesGlobales.js?v=<?php echo filemtime(__DIR__ . '/funcionesGlobales.js'); ?>"></script>

    <!-- Avisos (acciones_avisos.php). El editor del contenido (Summernote) sólo
         se carga para quien puede publicar. -->
    <?php if ($puedeCrearAviso): ?>
    <link href="https://cdn.jsdelivr.net/npm/summernote@0.8.20/dist/summernote-bs4.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/summernote@0.8.20/dist/summernote-bs4.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/summernote@0.8.20/dist/lang/summernote-es-ES.min.js"></script>
    <?php endif; ?>
    <script src="js/avisos.js?v=<?php echo filemtime(__DIR__ . '/js/avisos.js'); ?>"></script>
    <!-- "Ver messbook como otra persona" (BI): vcEntrar / vcSalir. El servidor revisa el permiso. -->
    <script src="js/vista_como.js?v=<?php echo filemtime(__DIR__ . '/js/vista_como.js'); ?>"></script>
    <?php if ($puedeTema): ?>
    <!-- Rueda de color de "Colores" (modalTemas.php). Versión fija con su hash: si
         el CDN no responde, js/temas.js usa el selector de color del navegador. -->
    <script src="https://cdn.jsdelivr.net/npm/@jaames/iro@5.5.2/dist/iro.min.js"
            integrity="sha384-oZxUObEswsFY+jlvIkPj4iWF3WW1I6vMNyzoakb3v99l1DtAoF/VyBTrNKtSCVoa"
            crossorigin="anonymous"></script>
    <script src="js/temas.js?v=<?php echo filemtime(__DIR__ . '/js/temas.js'); ?>"></script>
    <?php endif; ?>

    <script>
        // Viendo como otra persona (includes/vista_como.php): sin pop-ups ni registros automáticos.
        var VISTA_COMO = <?php echo $vistaComo ? 'true' : 'false'; ?>;
        // Quién está viendo de verdad (BI): para no ofrecer "ver como" en su propia tarjeta.
        var VC_REAL = '<?php echo $vcReal; ?>';

        // Variables globales para calendarios (lazy-init en tabs)
        var calendarSalaJuntas = null;
        var calendarVacaciones = null;
        var esJefeActual = false;
        var vehiculosDocsCargados = false;
        var misActivosCargados = false;
        var misActivosData = [];
        var expedienteCargado = false;
        // Acumulador del estatus de cada vehículo para alimentar el semáforo del tab.
        // Estructura: { idVeh: { docs: {ok, total}, vals: {ok, total}, analisis: {ok, total} } }
        // (analisis solo existe si b4 ya publicó el del mes pasado; ver cargarResumenMensual).
        var vehiculosEstado = {};

        $(document).ready(function() {
            // Filtro por Área (Columna 3)
    $('#filtroArea').on('change', function() {
        if (dtAccesosPlantas) {
            dtAccesosPlantas.column(3).search(this.value ? '^' + this.value + '$' : '', true, false).draw();
        }
    });

    // Filtro por Planta / Cliente (Columna 1)
    $('#filtroCliente').on('change', function() {
        if (dtAccesosPlantas) {
            dtAccesosPlantas.column(1).search(this.value ? '^' + this.value + '$' : '', true, false).draw();
        }
    });

    // Filtro por Estatus (Columna 4)
    $('#filtroEstatus').on('change', function() {
        if (dtAccesosPlantas) {
            dtAccesosPlantas.column(4).search(this.value ? '^' + this.value + '$' : '', true, false).draw();
        }
    });

    // Botón Limpiar Filtros
    $('#btnLimpiarFiltros').on('click', function() {
        $('#filtroArea').val('').trigger('change.select2');
        $('#filtroCliente').val('').trigger('change.select2');
        $('#filtroEstatus').val('').trigger('change.select2');

        if (dtAccesosPlantas) {
            dtAccesosPlantas.search('').columns().search('').draw();
        }
    });

            // ===== Tema claro/oscuro =====
            const guardado = localStorage.getItem('mess_theme');
            if (guardado === 'dark') document.body.classList.replace('theme-light', 'theme-dark');
            document.getElementById('themeToggle').addEventListener('click', function() {
                if (document.body.classList.contains('theme-dark')) {
                    document.body.classList.replace('theme-dark', 'theme-light');
                    localStorage.setItem('mess_theme', 'light');
                } else {
                    document.body.classList.replace('theme-light', 'theme-dark');
                    localStorage.setItem('mess_theme', 'dark');
                }
                // Re-renderizar calendarios si están activos para refrescar colores
                if (calendarSalaJuntas) calendarSalaJuntas.render();
                if (calendarVacaciones) calendarVacaciones.render();
            });

            <?php if ($mostrarAvisoPwd): ?>
            // Sigue con la contraseña de fábrica: se sugiere cambiarla. Es cerrable;
            // el control de "una vez por login" ya se resolvió en PHP, aquí solo se
            // muestra. Sin marcas en el navegador, para que no sobrevivan al logout.
            $('#avisoPwdDefault').removeClass('d-none');
            $('#modalCambiarContrasena').modal('show');
            <?php endif; ?>

            // Si el usuario abre el modal por su cuenta desde el botón "Password",
            // el aviso no viene al caso: se oculta para no repetir la advertencia.
            $('[data-target="#modalCambiarContrasena"]').on('click', function() {
                $('#avisoPwdDefault').addClass('d-none');
            });

            // ===== Inicialización original =====
            validaOpciones();
            infoEmpleado();
            verificarEsJefe();
            <?php if ($mostrarMessbookID): ?>
            cargarMessbookID();
            <?php endif; ?>
            cargarCumpleanos();
            cargarTalla(getCookie('noEmpleadoL'));
            cargarCursosSeleccionados(getCookie('noEmpleadoL'));
            // Genera notificaciones a nombre de quien entra: viendo como otra persona, no.
            if (!VISTA_COMO) registrarNotificacionPlaneacion();
            <?php if ($tieneVehiculo): ?>
            cargarVehiculosDocs();
            <?php endif; ?>

            // Asignar cookies a campos hidden
            const idU = getCookie('id_usuarioL');
            const nomU = getCookie('nombredelusuarioL');
            const noEmp = getCookie('noEmpleadoL');
            const corU = getCookie('correoL');

            const sets = [
                ['id_usuario', 'nombredelusuario', 'noEmpleado', 'correo'],
                ['id_usuarioCV', 'nombredelusuarioCV', 'noEmpleadoCV', 'correoCV'],
                ['id_usuarioHR', 'nombredelusuarioHR', 'noEmpleadoHR', 'correoHR'],
                ['id_usuarioI', 'nombredelusuarioI', 'noEmpleadoI', 'correoI'],
                ['id_usuarioPla', 'nombredelusuarioPla', 'noEmpleadoPla', 'correoPla'],
                ['id_usuarioPlaEnt', 'nombredelusuarioPlaEnt', 'noEmpleadoPlaEnt', 'correoPlaEnt'],
                ['id_usuarioSJ', 'nombredelusuarioSJ', 'noEmpleadoSJ', 'correoSJ'],
                ['id_usuarioAC', 'nombredelusuarioAC', 'noEmpleadoAC', 'correoAC'],
                ['id_usuarioPRACT', 'nombredelusuarioPRACT', 'noEmpleadoPRACT', 'correoPRACT'],
                ['id_usuarioSGC', 'nombredelusuarioSGC', 'noEmpleadoSGC', 'correoSGC'],
                ['id_usuarioGP', 'nombredelusuarioGP', 'noEmpleadoGP', 'correoGP']
            ];
            sets.forEach(function(s) {
                const [a, b, c, d] = s;
                if (document.getElementById(a)) document.getElementById(a).value = idU;
                if (document.getElementById(b)) document.getElementById(b).value = nomU;
                if (document.getElementById(c)) document.getElementById(c).value = noEmp;
                if (document.getElementById(d)) document.getElementById(d).value = corU;
            });
            if (document.getElementById('noEmpleadoT')) document.getElementById('noEmpleadoT').value = noEmp;

            $('.select2').select2({
                theme: 'bootstrap4',
                placeholder: "Escribe el nombre del empleado...",
                allowClear: true,
                width: '100%',
                dropdownParent: $('#modalAsignacion')
            });

            cargarMisEncuestas();

            // Notificaciones
            cargarNotificaciones(false);
            setInterval(function() {
                cargarNotificaciones(false);
            }, 1800000); // cada 30 minutos

            // Sincronizar el conteo de notificaciones con el badge del tab Personal.
            // Observa cambios en #badgeNotificaciones (que actualiza funcionesGlobales.js)
            // y replica el valor en #badgeTabPersonal sin tocar la función global.
            (function() {
                var $src = $('#badgeNotificaciones');
                var $dst = $('#badgeTabPersonal');
                var $tab = $('#tabPersonal-tab');
                if (!$src.length || !$dst.length) return;

                function sync() {
                    var txt = ($src.text() || '').trim();
                    var n = parseInt(txt, 10);
                    if (isNaN(n) || n <= 0) {
                        $dst.text('');
                        $tab.removeClass('has-alert');
                    } else {
                        $dst.text(n > 99 ? '99+' : n);
                        $tab.addClass('has-alert');
                    }
                }

                sync(); // Estado inicial
                var obs = new MutationObserver(sync);
                obs.observe($src[0], {
                    childList: true,
                    characterData: true,
                    subtree: true
                });
            })();

            // Calendario de Sala de Juntas: lazy-init al mostrar el tab
            // (FullCalendar mide 0px si se crea con el contenedor en display:none)
            $('#tabAgenda-tab').on('shown.bs.tab', function() {
                if (!calendarSalaJuntas) {
                    initCalendarSalaJuntas();
                } else {
                    setTimeout(function() {
                        calendarSalaJuntas.updateSize();
                        calendarSalaJuntas.refetchEvents();
                    }, 50);
                }
            });
            $('#tabPersonal-tab').on('shown.bs.tab', function() {
                if (!calendarVacaciones) initCalendarVacaciones();
                setTimeout(function() {
                    if (calendarVacaciones) calendarVacaciones.updateSize();
                }, 50);
                cargarPanelNotificaciones();
            });
            <?php if ($tieneVehiculo): ?>
            $('#tabVehiculo-tab').on('shown.bs.tab', function() {
                if (!vehiculosDocsCargados) cargarVehiculosDocs();
            });
            <?php endif; ?>
            $('#tabExpediente-tab').on('shown.bs.tab', function() {
                if (!expedienteCargado) cargarMiExpediente();
            });

            // Ajusta el alto del iframe (mismo origen) al de su contenido, para
            // que no necesite scroll propio. Reintenta tras la carga por fuentes/
            // imágenes y observa cambios de tamaño del contenido si es posible.
            function autoAjustarIframe($f) {
                var ifr = $f[0];
                function fit() {
                    try {
                        var doc = ifr.contentWindow.document;
                        var h = Math.max(
                            doc.body ? doc.body.scrollHeight : 0,
                            doc.documentElement ? doc.documentElement.scrollHeight : 0
                        );
                        if (h > 0) $f.css('height', h + 'px');
                    } catch (e) { /* distinto origen: no se puede medir */ }
                }
                $f.on('load', function() {
                    fit();
                    setTimeout(fit, 300);
                    setTimeout(fit, 800);
                    try {
                        var doc = ifr.contentWindow.document;
                        if (window.ResizeObserver && doc.body) {
                            new ResizeObserver(fit).observe(doc.body);
                        }
                    } catch (e) {}
                });
            }

            // KPIs: cambiar de tablero. El iframe apunta directo al reporte de
            // Power BI (los enlaces salen de mess_rrhh.enlaces_kpis, ver el
            // bloque PHP del inicio del archivo), asi que basta con cambiarle el
            // src. El desplegable y los botones son la misma lista: se muestran
            // segun el ancho de pantalla y se mantienen sincronizados.
            function kpisMostrarTablero(enlace) {
                if (!enlace) return;
                $('#iframeKpis').attr('src', enlace);
                $('#kpisSelect').val(enlace);
                $('.kpis-boton').each(function() {
                    $(this).toggleClass('activo', $(this).data('enlace') === enlace);
                });
            }

            $('#kpisSelect').on('change', function() {
                kpisMostrarTablero($(this).val());
            });

            $('.kpis-boton').on('click', function() {
                kpisMostrarTablero($(this).data('enlace'));
            });

            // Carga diferida de los dos tableros de Power BI. No usa
            // autoAjustarIframe porque son de otro origen y no se pueden medir;
            // su alto ya lo resuelve la proporcion del lienzo en el CSS.
            function cargarIframePowerBI(selector) {
                var $f = $(selector);
                if (!$f.length) return;
                var src = $f.data('src');
                if (src && !$f.attr('src')) $f.attr('src', src);
            }

            $('#tabKpis-tab').on('shown.bs.tab', function() {
                cargarIframePowerBI('#iframeKpis');
            });

            $('#tabAnalisisBI-tab').on('shown.bs.tab', function() {
                cargarIframePowerBI('#iframeAnalisisBI');
            });

            // Tickets: lazy-load del iframe activo (evita cargar ambos al inicio)
            function cargarIframeTickets(target) {
                var $f = $(target);
                if (!$f.length) return;
                var src = $f.data('src');
                if (src && !$f.attr('src')) {
                    autoAjustarIframe($f);
                    $f.attr('src', src);
                }
            }
            $('#tabTickets-tab').on('shown.bs.tab', function() {
                // Por defecto la sub-tab activa es "Nuevo Ticket"
                cargarIframeTickets('#iframeTicketsNuevo');
            });
            $('#subTabNuevo-tab').on('shown.bs.tab', function() { cargarIframeTickets('#iframeTicketsNuevo'); });
            $('#subTabMis-tab').on('shown.bs.tab', function() {
                cargarIframeTickets('#iframeTicketsMis');
                // Si ya estaba cargado, refresca la tabla recargando el iframe
                var $f = $('#iframeTicketsMis');
                if ($f.attr('src')) $f.attr('src', $f.attr('src'));
            });

            // NEST: lazy-load del iframe al mostrar la pestaña y al cambiar de sub-pestaña
            $('#tabSivacSol-tab').on('shown.bs.tab', function() {
                // Cuál es la sub-pestaña activa depende de los accesos, así que se busca.
                cargarIframeTickets($('#subTabsNestContent .tab-pane.active iframe'));
            });
            $('#subTabVacantes-tab').on('shown.bs.tab', function() { cargarIframeTickets('#iframeSivacSol'); });
            $('#subTabDocs-tab').on('shown.bs.tab', function() { cargarIframeTickets('#iframeNestDocs'); });

            // El tab "Mi Espacio" (#tabPersonal) arranca activo, por lo que
            // `shown.bs.tab` no se dispara al cargar la página. Inicializamos
            // su contenido (calendario, notificaciones, activos) explícitamente.
            if (!calendarVacaciones) initCalendarVacaciones();
            setTimeout(function() {
                if (calendarVacaciones) calendarVacaciones.updateSize();
            }, 50);
            cargarPanelNotificaciones();
            if (!misActivosCargados) cargarMisActivos();

            $('#btnExportarActivosCSV').on('click', exportarActivosCSV);

            // ===== Confirmación de resguardo de activos =====
            // Check verde: solo marca visualmente el ítem como confirmado.
            // Cross rojo: llama al endpoint para liberar el activo
            // (id_usuario = 0) y lo quita de la lista.
            $('#contenedorActivos').on('click', '.btn-activo-ok', function() {
                $(this).closest('.activo-item')
                    .removeClass('is-confirmado').addClass('is-confirmado');
                $(this).addClass('is-active');
                Swal.fire({
                    toast: true, position: 'top-end', icon: 'success',
                    title: 'Resguardo confirmado',
                    showConfirmButton: false, timer: 1400, timerProgressBar: true
                });
            });

            $('#contenedorActivos').on('click', '.btn-activo-ko', function() {
                var $item = $(this).closest('.activo-item');
                var id    = parseInt($item.data('id'), 10) || 0;
                if (!id) return;

                Swal.fire({
                    title: '¿Confirmar?',
                    text: 'Indicarás que ya no tienes este activo en resguardo. Quedará sin asignar.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Sí, ya no lo tengo',
                    cancelButtonText: 'Cancelar',
                    confirmButtonColor: '#dc3545'
                }).then(function(r) {
                    if (!r.isConfirmed) return;

                    $.ajax({
                        url: '../activos/apiActivos.php',
                        type: 'POST',
                        dataType: 'json',
                        data: { opcion: 'desasignarActivo', id: id }
                    }).done(function(resp) {
                        if (resp && resp.status === 'success') {
                            $item.slideUp(180, function() {
                                $(this).remove();
                                misActivosData = misActivosData.filter(function(a) {
                                    return (parseInt(a.id, 10) || 0) !== id;
                                });
                                $('#activosTotal').text(misActivosData.length);
                                $('#btnExportarActivosCSV').prop('disabled', misActivosData.length === 0);
                                if (!misActivosData.length) {
                                    $('#contenedorActivos').html(
                                        '<div class="activos-empty text-center text-muted py-4">' +
                                          '<i class="fas fa-box-open fa-2x mb-2 d-block" style="opacity:.4;"></i>' +
                                          '<small>Sin activos asignados</small>' +
                                        '</div>'
                                    );
                                }
                            });
                            Swal.fire({
                                toast: true, position: 'top-end', icon: 'success',
                                title: 'Activo liberado',
                                showConfirmButton: false, timer: 1500, timerProgressBar: true
                            });
                        } else {
                            Swal.fire('Error', (resp && resp.message) || 'No se pudo actualizar.', 'error');
                        }
                    }).fail(function() {
                        Swal.fire('Error', 'No se pudo conectar al servidor.', 'error');
                    });
                });
            });
        });

        // ===== Sala de Juntas =====
        // El endpoint acciones_agendarSala.php (en /incidencias/) lee $_COOKIE['noEmpleado'],
        // pero loginMaster setea 'noEmpleadoL'. Replicamos la cookie sin sufijo antes de cada llamada.
        function syncCookieNoEmpleado() {
            var v = getCookie('noEmpleadoL');
            if (v) document.cookie = 'noEmpleado=' + encodeURIComponent(v) + '; path=/; SameSite=Lax';
        }

        // Paso 1: verifica que no haya conflicto y que finicio < ffin
        function registrarLugarSJ() {
            var finicio = document.getElementById('lugarSJ_inicio').value;
            var ffin = document.getElementById('lugarSJ_fin').value;
            var descripcion = document.getElementById('lugarSJ_descripcion').value;

            if (!finicio || !ffin || !descripcion) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Faltan datos',
                    text: 'Completa fecha inicio, fin y motivo.'
                });
                return;
            }
            syncCookieNoEmpleado();

            $.ajax({
                url: '../incidencias/SalaDeJuntas/acciones_agendarSala.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    finicio: finicio,
                    ffin: ffin,
                    descripcion: descripcion,
                    accion: 'verificaReserva'
                },
                success: function(resp) {
                    if (resp && resp.success === false && finicio >= ffin) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Revisa las fechas',
                            text: 'La hora de inicio debe ser anterior a la de fin.'
                        });
                    } else if (resp && resp.success === false) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Conflicto de horario',
                            text: 'Ya existe una reserva en este horario.'
                        });
                    } else {
                        generarSolicitudSJ(finicio, ffin, descripcion);
                    }
                },
                error: function() {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'No se pudo verificar la reserva.'
                    });
                }
            });
        }

        // Paso 2: inserta la reserva
        function generarSolicitudSJ(finicio, ffin, descripcion) {
            $.ajax({
                url: '../incidencias/SalaDeJuntas/acciones_agendarSala.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    finicio: finicio,
                    ffin: ffin,
                    descripcion: descripcion,
                    accion: 'agregaSolicitud'
                },
                success: function() {
                    Swal.fire({
                        icon: 'success',
                        title: 'Reserva registrada'
                    });
                    $('#modalRegistrarLugarSJ').modal('hide');
                    $('#formRegistrarLugarSJ')[0].reset();
                    if (calendarSalaJuntas) calendarSalaJuntas.refetchEvents();
                },
                error: function() {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'No se pudo registrar la reserva.'
                    });
                }
            });
        }

        // ===== Inicialización del calendario de Sala de Juntas =====
        function initCalendarSalaJuntas() {
            var calendarEl = document.getElementById('calendar');
            if (!calendarEl) return;
            var miNoEmp = parseInt(getCookie('noEmpleadoL'), 10) || 0;
            // En móvil la pestaña no tiene alto fijo (crece con su contenido),
            // así que '100%' no medía nada y la lista quedaba en 0px. Ahí va
            // 'auto'; si cambia el ancho (girar el teléfono) se reajusta.
            var sjMovil = window.matchMedia('(max-width: 768px)');
            function sjAltura() { return sjMovil.matches ? 'auto' : '100%'; }
            calendarSalaJuntas = new FullCalendar.Calendar(calendarEl, {
                initialView: 'listWeek',
                events: '../incidencias/SalaDeJuntas/acciones_calendarioGral.php?opcion=login',
                editable: false,
                locale: 'es',
                // El paquete de idiomas de FullCalendar no se carga: estos
                // textos salían en inglés ("today", "No events to display").
                buttonText: { today: 'Hoy' },
                noEventsText: 'No hay reservas esta semana',
                // Antes: height 450 con contentHeight 4550. Metia 4550px de
                // contenido en una caja de 450, asi que la agenda quedaba
                // encerrada en su propio scroll y debajo sobraba la mitad de la
                // tarjeta. Ahora llena la altura de su columna, igual que las
                // demas pestañas (ver #tabAgenda en loginMaster.css).
                height: sjAltura(),
                eventContent: function(info) {
                    var nombreEmpleado = info.event.title;
                    var descripcion = info.event.extendedProps.descripcion || 'Sin descripción';
                    var idUsuario = parseInt(info.event.extendedProps.id_usuario, 10) || 0;
                    var idReserva = parseInt(info.event.id, 10) || 0;

                    var html = '<div>' + nombreEmpleado + '<br>' + descripcion + '</div>';
                    if (miNoEmp > 0 && idUsuario === miNoEmp && idReserva > 0) {
                        html += '<button type="button" class="btn btn-sm btn-outline-danger mt-1 py-0 px-2" ' +
                            'style="font-size:.7rem;" ' +
                            'onclick="cancelarReservaSJ(' + idReserva + ', event)">' +
                            '<i class="fas fa-times mr-1"></i>Cancelar</button>';
                    }
                    return {
                        html: html
                    };
                }
            });
            calendarSalaJuntas.render();

            var sjCambio = function () { calendarSalaJuntas.setOption('height', sjAltura()); };
            if (sjMovil.addEventListener) sjMovil.addEventListener('change', sjCambio);
            else if (sjMovil.addListener) sjMovil.addListener(sjCambio);   // Safari < 14
        }

        // Cancela una reserva propia de Sala de Juntas (estatus -> 'Cancelada').
        function cancelarReservaSJ(idReserva, evt) {
            if (evt && evt.stopPropagation) evt.stopPropagation();
            if (!idReserva) return;

            Swal.fire({
                icon: 'warning',
                title: '¿Cancelar reserva?',
                text: 'Esta acción liberará el horario en la sala.',
                showCancelButton: true,
                confirmButtonText: 'Sí, cancelar',
                cancelButtonText: 'No',
                confirmButtonColor: '#d33'
            }).then(function(res) {
                if (!res.isConfirmed) return;
                syncCookieNoEmpleado();
                $.ajax({
                    url: '../incidencias/SalaDeJuntas/acciones_agendarSala.php',
                    type: 'POST',
                    dataType: 'json',
                    data: {
                        accion: 'eliminaSolicitud',
                        id: idReserva
                    }
                }).done(function() {
                    Swal.fire({
                        icon: 'success',
                        title: 'Reserva cancelada',
                        timer: 1600,
                        showConfirmButton: false
                    });
                    if (calendarSalaJuntas) calendarSalaJuntas.refetchEvents();
                }).fail(function() {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'No se pudo cancelar la reserva.'
                    });
                });
            });
        }

        // ===== Calendario de Vacaciones (Personal) =====
        function initCalendarVacaciones() {
            var el = document.getElementById('calendarVacaciones');
            if (!el) return;
            var noEmp = getCookie('noEmpleadoL') || '';
            var esMovil = window.matchMedia('(max-width: 768px)').matches;
            calendarVacaciones = new FullCalendar.Calendar(el, {
                // Lista (agrupada por fecha) en móvil; en desktop se queda
                // como antes, en vista de mes.
                initialView: esMovil ? 'listMonth' : 'dayGridMonth',
                locale: 'es',
                // En móvil el contenedor ya no fuerza height:100% (no hay
                // barra lateral con la que alinear), así que el calendario
                // usa 'auto' y crece con su contenido en vez de pelear por
                // un 100% indefinido — eso era lo que le hacía agregar su
                // propio scroll interno.
                height: esMovil ? 'auto' : '100%',
                expandRows: true,
                headerToolbar: {
                    left: 'prev,next today',
                    center: 'title',
                    right: 'dayGridMonth,listMonth'
                },
                eventSources: [{
                        id: 'propias',
                        color: '#050D9E',
                        borderColor: '#050D9E',
                        textColor: '#ffffff',
                        events: function(info, successCallback) {
                            $.ajax({
                                url: '../incidencias/acciones_calendario.php',
                                type: 'GET',
                                dataType: 'json',
                                data: {
                                    opcion: 'rrhh',
                                    ing: noEmp
                                }
                            }).done(function(resp) {
                                successCallback(Array.isArray(resp) ? resp : []);
                            }).fail(function() {
                                successCallback([]);
                            });
                        }
                    },
                    {
                        // Jefes: ven a los miembros de su equipo (u.jefe = yo).
                        id: 'equipo',
                        color: '#F5A623',
                        borderColor: '#F5A623',
                        textColor: '#ffffff',
                        events: function(info, successCallback) {
                            if (!esJefeActual) {
                                successCallback([]);
                                return;
                            }
                            syncCookieNoEmpleado();
                            $.ajax({
                                url: '../incidencias/acciones_calendario.php',
                                type: 'GET',
                                dataType: 'json',
                                data: {
                                    opcion: 'jefes'
                                }
                            }).done(function(resp) {
                                successCallback(Array.isArray(resp) ? resp : []);
                            }).fail(function() {
                                successCallback([]);
                            });
                        }
                    },
                    {
                        // No-jefes: ven al resto de su departamento (mismo u.departamento).
                        id: 'departamento',
                        color: '#F5A623',
                        borderColor: '#F5A623',
                        textColor: '#ffffff',
                        events: function(info, successCallback) {
                            if (esJefeActual) {
                                successCallback([]);
                                return;
                            }
                            syncCookieNoEmpleado();
                            $.ajax({
                                url: '../incidencias/acciones_calendario.php',
                                type: 'GET',
                                dataType: 'json',
                                data: {
                                    opcion: 'departamento'
                                }
                            }).done(function(resp) {
                                successCallback(Array.isArray(resp) ? resp : []);
                            }).fail(function() {
                                successCallback([]);
                            });
                        }
                    }
                ]
            });
            calendarVacaciones.render();
        }

        // Concursos de la pestaña Fotos con algo por hacer (includes/album.php,
        // mbPendienteConcurso): subir la foto o votar. Van arriba de las
        // encuestas y, al tocarlos, abren ese álbum (evento mb:abrir-album).
        var CONCURSOS_PENDIENTES = <?php echo json_encode($concursosPendientes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); ?>;

        function concursosPendientesHtml() {
            return CONCURSOS_PENDIENTES.map(function (c) {
                var completo = c.fase === 'votacion' && c.restantes === 0;
                var uno = c.votos_max === 1;
                var titulo = c.fase === 'votacion'
                    ? (completo ? (uno ? 'Ya diste tu like' : 'Ya diste tus ' + c.votos_max + ' likes') + ' en «' + c.titulo + '»' : 'Vota en «' + c.titulo + '»')
                    : 'Sube tu foto a «' + c.titulo + '»';
                var detalle = c.fase === 'votacion'
                    ? (completo ? (uno ? 'Puedes cambiarlo' : 'Puedes cambiarlos') + ' hasta que cierre '
                                : (uno ? 'Tienes 1 like' : (c.restantes === 1 ? 'Te queda 1' : 'Te quedan ' + c.restantes) + ' de ' + c.votos_max + ' likes') + ' · cierra ') + c.cierra
                    : 'Una foto por persona · se reciben hasta ' + c.cierra;
                return '<div class="mb-2">'
                    + '<a type="button" onClick="abrirConcursoPendiente(' + Number(c.id) + ')" class="btn btn-white btn-block text-left shadow-sm py-2 '
                    + (completo ? 'border-left-success' : 'border-left-primary') + ' card-btn-pendiente">'
                    + '<div class="d-flex justify-content-between align-items-center">'
                    + '<span class="' + (completo ? 'text-success' : 'text-primary') + ' font-weight-bold small">'
                    + '<i class="fas ' + (c.fase === 'votacion' ? (completo ? 'fa-check-circle' : 'fa-heart') : 'fa-camera') + ' mr-2"></i> ' + escapeHtml(titulo)
                    + '</span><i class="fas fa-arrow-right fa-sm text-gray-400"></i></div>'
                    + '<small class="d-block text-muted ml-4">' + escapeHtml(detalle) + '</small>'
                    + '</a></div>';
            }).join('');
        }

        function abrirConcursoPendiente(id) {
            document.dispatchEvent(new CustomEvent('mb:abrir-album', { detail: { id: id } }));
        }

        function cargarMisEncuestas() {
            // Usamos el ID del empleado (debería venir de tu sesión de PHP)
            const id_empleado = <?php echo $_COOKIE['noEmpleadoL']; ?>;

            // Los concursos se pintan de una vez: no dependen de acciones_eventos.php.
            const concursos = concursosPendientesHtml();
            $('#encuestasAsigandas').html(concursos);
            $('#cardEncuestas').prop('hidden', !concursos);

            $.post('acciones_eventos.php', {
                accion: 'listar_mis_actividades_completas',
                id_empleado: id_empleado
            }, function(data) {
                let html = '';

                if (data.length > 0) {
                    data.forEach(ev => {
                        // Lógica para saber si ya completó
                        // Si es asistencia, checamos 'asignado_confirmado'. Si es voto/encuesta, checamos 'respondido'.
                        let completado = (ev.tipo === 'asistencia') ? (ev.asignado_confirmado == 1) : (ev.respondido > 0);

                        let icono = 'fa-poll';
                        if (ev.tipo === 'asistencia') icono = 'fa-check-square';
                        if (ev.tipo === 'votacion') icono = 'fa-heart';

                        if (completado) {
                            // DISEÑO PARA COMPLETADAS (Deshabilitado y Verde)
                            html += `
                            <div class="mb-2">
                                <div class="card border-left-success bg-light shadow-sm py-1">
                                    <div class="card-body py-2 d-flex justify-content-between align-items-center">
                                        <span class="text-success font-weight-bold small">
                                            <i class="fas fa-check-circle mr-2"></i> ${ev.nombre}
                                            Fecha del curso: ${ev.fecha_opcion}
                                        </span>
                                        <span class="badge badge-success px-2">Completado</span>
                                    </div>
                                </div>
                            </div>`;
                        } else {
                            // DISEÑO PARA PENDIENTES (Botón azul clickable)
                            html += `
                            <div class="mb-2">
                                <a type="button" onClick="abrirModalEncuestaUsuuario(${ev.id_evento})" class="btn btn-white btn-block text-left shadow-sm py-2 border-left-primary card-btn-pendiente">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="text-primary font-weight-bold small">
                                            <i class="fas ${icono} mr-2"></i> ${ev.nombre}
                                        </span>
                                        <i class="fas fa-arrow-right fa-sm text-gray-400"></i>
                                    </div>
                                    <small class="d-block text-muted ml-4">Pendiente - Cierra: ${ev.fecha_fin}</small>
                                </a>
                            </div>`;
                        }
                    });
                }

                // La tarjeta de Mi Espacio sólo se ve si hay alguna activa (el
                // servidor ya manda sólo las que están dentro de sus fechas).
                $('#encuestasAsigandas').html(concursos + html);
                $('#cardEncuestas').prop('hidden', !(data.length || concursos));
            }, 'json');
        }

        // ===== Panel de notificaciones (Tab Personal) =====
        function cargarPanelNotificaciones() {
            var $panel = $('#panelNotificaciones');

            $.ajax({
                url: 'acciones_globales.php',
                method: 'POST',
                data: {
                    accion: 'cargarNotificaciones'
                },
                dataType: 'json'
            }).done(function(resp) {
                if (!resp || !resp.success) {
                    $panel.html('<div class="notif-empty"><i class="fas fa-exclamation-circle fa-2x mb-2 d-block"></i>No se pudieron cargar las notificaciones</div>');
                    return;
                }

                var lista = resp.notificaciones || [];

                if (!lista.length) {
                    $panel.html('<div class="notif-empty"><i class="fas fa-bell-slash fa-2x mb-2 d-block"></i>Sin notificaciones</div>');
                    return;
                }

                var noEmpleadoL = getCookie('noEmpleadoL') || '';
                var html = '';
                lista.forEach(function(n) {
                    var id = parseInt(n.id, 10) || 0;
                    var idRegistro = parseInt(n.id_registro_referencia, 10) || 0;
                    var sistema = escapeHtml(n.sistema || 'General');
                    var archivo = escapeHtml(n.archivo || '');
                    var fecha = escapeHtml(n.fecha_actualizacion || n.fecha || '');
                    var titulo = escapeHtml(n.recordar || n.accion || 'Notificación');
                    var creadoPor = escapeHtml(n.usuario_actualiza_nombre || '');
                    var nota = escapeHtml(n.nota || '');
                    var iconoClase = obtenerIconoNotificacion(String(sistema).toLowerCase());

                    html += '<div class="notif-item" data-notificacion-id="' + id + '">';
                    html += '  <i class="' + iconoClase + ' notif-icon mt-1"></i>';
                    html += '  <div class="flex-grow-1 min-width-0">';
                    html += '      <div class="d-flex justify-content-between align-items-start">';
                    html += '          <div>';
                    html += '              <div class="font-weight-bold" style="font-size:.9rem;">' + titulo + '</div>';
                    html += (creadoPor ? '              <div class="text-muted" style="font-size:.8rem;">' + creadoPor + '</div>' : '');
                    html += (nota && nota !== titulo ? '              <div class="text-muted" style="font-size:.8rem;">' + nota + '</div>' : '');
                    html += '              <div class="text-muted" style="font-size:.75rem;"><i class="far fa-calendar-alt mr-1"></i>' + fecha + ' · <span class="text-uppercase">' + sistema + '</span></div>';
                    html += '          </div>';
                    html += '          <div class="d-flex align-items-center ml-2">';
                    html += '              <button type="button" class="btn btn-sm btn-light border border-success text-success px-2 py-1 mr-1" title="Marcar como leída" aria-label="Marcar como leída" onclick="marcarNotificacionLeida(' + id + ', ' + idRegistro + ', \'' + sistema + '\', \'' + archivo + '\', \'' + noEmpleadoL + '\')">';
                    html += '                  <i class="fas fa-check fa-sm"></i>';
                    html += '              </button>';
                    html += '              <button type="button" class="btn btn-sm btn-light border border-secondary text-secondary px-2 py-1" title="Descartar" aria-label="Descartar notificación" onclick="descartarNotificacion(' + id + ')">';
                    html += '                  <i class="fas fa-times fa-sm"></i>';
                    html += '              </button>';
                    html += '          </div>';
                    html += '      </div>';
                    html += '  </div>';
                    html += '</div>';
                });
                $panel.html(html);
            }).fail(function() {
                $panel.html('<div class="notif-empty"><i class="fas fa-exclamation-circle fa-2x mb-2 d-block"></i>Error de conexión</div>');
            });
        }

        // ===== INFO EMPLEADO =====
        function infoEmpleado() {
            $.ajax({
                url: '../incidencias/getInfoLoginMaster.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    noEmpleado: getCookie('noEmpleadoL'),
                    correo: getCookie('correoL'),
                    accion: 'getInfo'
                },
                success: function(response) {
                    if (response.status === 'success') {
                        $.each(response.info, function (index, infoUsr) {
                        // 1. Convertimos los valores a números enteros (usando 0 si vienen vacíos o nulos)
                            let diasLey = parseInt(infoUsr.dias_ley_actual || 0, 10);
                            let diasSol = parseInt(infoUsr.diasSol || 0, 10);
                            let diasSolPend = parseInt(infoUsr.diasSolPend || 0, 10);

                            // 2. Hacemos la operación matemática de forma segura
                            let diasDisponibles = infoUsr.diasdisponibles;

                            // 3. Asignamos el resultado a los elementos
                            $('#diasDisp').text(diasDisponibles);
                            $('#diasDispPanel').text(diasDisponibles);
                            $('#diasSolPanel').text(infoUsr.diasSol || 0);
                            $('#lblArea').text(infoUsr.departamento || '—');
                            $('#lblJefe').text(infoUsr.jefe || '—');
                            $('#lblPuesto').text(infoUsr.puesto || '—');
                            $('#fechaIngreso').text(infoUsr.fechaIngreso || '—');

                            // Foto en el sidebar (cae al ícono por defecto si no hay foto).
                            var $avatar = $('.profile-avatar').first();
                            if (infoUsr.foto) {
                                $avatar.addClass('has-photo')
                                       .css('background-image', "url('" + infoUsr.foto + "')");
                            } else {
                                $avatar.removeClass('has-photo')
                                       .css('background-image', 'none');
                            }
                            // La info del jefe se resuelve con una acción dedicada en acciones_globales.php
                            // (getInfo no devuelve esJefe). Ver verificarEsJefe().
                        });
                    }
                }
            });
        }

        // ===== MessbookID =====
        // Se pinta en la tarjeta de perfil. Si el usuario no ha elegido uno, el
        // backend devuelve el derivado de su correo, asi que aqui siempre llega
        // un valor con que llenar.
        function cargarMessbookID() {
            $.post('acciones_inicio.php', {
                accion: 'messbookid_leer',
                noEmpleado: getCookie('noEmpleadoL') || ''
            }, function(resp) {
                if (!resp || !resp.success) return;
                $('#lblMessbookID').text('@' + resp.messbookID);
                $('#inputMessbookID').val(resp.messbookID);
            }, 'json');
        }

        function guardarMessbookID() {
            var $msg = $('#msgMessbookID').removeClass('text-danger text-success').text('');
            $.post('acciones_inicio.php', {
                accion: 'messbookid_guardar',
                noEmpleado: getCookie('noEmpleadoL') || '',
                messbookID: $('#inputMessbookID').val()
            }, function(resp) {
                if (!resp) return;
                if (!resp.success) {
                    // El error se muestra dentro del modal, junto al campo, en vez
                    // de en una alerta que taparia lo que se esta escribiendo.
                    $msg.addClass('text-danger').text(resp.message || 'No se pudo guardar.');
                    return;
                }
                $('#lblMessbookID').text('@' + resp.messbookID);
                $('#inputMessbookID').val(resp.messbookID);
                $('#modalMessbookID').modal('hide');
            }, 'json');
        }

        // ===== Preferencia: compartir mi cumpleaños con los demás =====
        // No es un "ocultar" local: al apagarlo, dejas de aparecer en la tarjeta
        // de cumpleaños del resto. Tu propia felicitación no cambia.
        var cumplePrefMostrar = true;

        function cumplePintarBotonPref(mostrar) {
            cumplePrefMostrar = !!mostrar;
            var $b = $('#btnCumplePref');
            if (!$b.length) return;
            $('#btnCumplePrefTexto').text(cumplePrefMostrar ? 'Mi cumpleaños: visible' : 'Mi cumpleaños: oculto');
            $b.attr('title', cumplePrefMostrar
                ? 'Los demás ven tu cumpleaños. Clic para ocultarlo.'
                : 'Tu cumpleaños no se le muestra a nadie. Clic para compartirlo.');
            $b.find('i').attr('class', cumplePrefMostrar ? 'fas fa-birthday-cake' : 'fas fa-eye-slash');
        }

        function cumpleAlternarPref() {
            var nuevo = cumplePrefMostrar ? 0 : 1;
            $.post('acciones_inicio.php', {
                accion: 'cumple_pref_guardar',
                noEmpleado: getCookie('noEmpleadoL') || '',
                mostrar: nuevo
            }, function(resp) {
                if (!resp || !resp.success) return;
                // El propio botón ya dice en qué estado quedó, así que no hace
                // falta avisarlo aparte.
                cumplePintarBotonPref(resp.mostrar);
                // Se recarga la tarjeta para que el cambio se note de inmediato.
                cargarCumpleanos();
            }, 'json');
        }

        // ===== Cumpleaños del día =====
        // Dos cosas distintas con una sola consulta: al cumpleañero se le felicita
        // con un modal (una vez al día, aunque recargue), y al resto se le avisa
        // con una tarjeta en Mi Espacio para que puedan felicitar.
        function cargarCumpleanos() {
            var noEmp = getCookie('noEmpleadoL') || '';
            $.post('acciones_inicio.php', {
                accion: 'cumpleanos_hoy',
                noEmpleado: noEmp
            }, function(resp) {
                if (!resp || !resp.success) return;

                var hoy = new Date().toISOString().slice(0, 10);
                cumplePintarBotonPref(resp.mi_pref_mostrar !== false);

                if (resp.es_mi_cumple) {
                    // Adorno festivo del portal: dura todo el día, a diferencia del
                    // modal, que se ve una vez. El CSS cuelga de esta clase.
                    $('body').addClass('es-mi-cumple');

                    // Viendo como otra persona: el adorno sí (es lo que ella ve),
                    // el modal no, ni se toca el "visto" de hoy de este navegador.
                    if (!VISTA_COMO && localStorage.getItem('mess_cumple_visto') !== hoy) {
                        localStorage.setItem('mess_cumple_visto', hoy);
                        $('#cumpleNombre').text(resp.mi_nombre || '');
                        $('#modalCumple').modal('show');
                    }
                }

                var $cont = $('#cumpleanosHoy').empty();

                // Tarjeta propia del festejado. Antes, si era el único que cumplía,
                // no veía absolutamente nada tras cerrar el modal.
                if (resp.es_mi_cumple) {
                    var $mia = $('<div></div>').append(
                        $('<strong></strong>').text('🎂 ¡Hoy es tu cumpleaños!')
                    );
                    if (resp.me_felicitaron && resp.me_felicitaron.length) {
                        $mia.append('<br>').append(
                            $('<span></span>').text('Te felicitaron: ' + resp.me_felicitaron.join(', '))
                        );
                    } else {
                        $mia.append('<br>').append(
                            $('<span class="small text-muted"></span>')
                                .text('Cuando alguien te felicite desde el portal, aparecerá aquí.')
                        );
                    }

                    $cont.append(
                        $('<div class="alert alert-warning d-flex align-items-center mb-3"></div>')
                            .append('<i class="fas fa-birthday-cake fa-lg mr-3"></i>')
                            .append($mia)
                    );
                }

                if (!resp.otros || !resp.otros.length) return;

                // Se arma con .text() en vez de concatenar HTML: los nombres vienen
                // de la BD y no tienen por qué inyectarse crudos en el DOM.
                var plural = resp.otros.length > 1;
                var $texto = $('<div></div>').append(
                    $('<strong></strong>').text('Hoy cumple' + (plural ? 'n' : '') + ' años:')
                ).append('<br>');
                resp.otros.forEach(function(u) {
                    $texto.append(botonFelicitar(u));
                });
                $texto.append(
                    $('<div class="small text-muted mt-1"></div>')
                        .text('Da clic en su nombre para felicitarlo. Cada 3, fiesta.')
                );
                $cont.append(
                    $('<div class="alert alert-info d-flex align-items-center mb-3"></div>')
                        .append('<i class="fas fa-birthday-cake fa-lg mr-3"></i>')
                        .append($texto)
                );
            }, 'json');
        }

        // ===== Minijuego: felicitar a clics =====
        // Cada clic en el nombre suma un aplauso y cada 3 dispara la celebración.
        // El contador vive en localStorage por día y por empleado: recargar no borra
        // el avance, y mañana la cuenta arranca de cero sola porque cambia la clave.
        function cumpleClave(noEmpleado) {
            return 'mess_cumple_clicks_' + new Date().toISOString().slice(0, 10) + '_' + noEmpleado;
        }

        function cumpleClicks(noEmpleado) {
            return parseInt(localStorage.getItem(cumpleClave(noEmpleado)) || '0', 10);
        }

        function botonFelicitar(u) {
            var $btn = $('<button type="button" class="cumple-btn mr-1"></button>')
                .attr('title', 'Felicita a ' + u.nombre);
            $btn.append($('<span></span>').text(u.nombre));

            // La cuenta NO se muestra a propósito: verla convierte la felicitación
            // en competencia y expone a quien reciba menos aplausos. Solo vive en
            // localStorage para saber cuándo toca celebrar.
            $btn.on('click', function() {
                var n = cumpleClicks(u.noEmpleado) + 1;
                localStorage.setItem(cumpleClave(u.noEmpleado), n);
                registrarFelicitacion(u.noEmpleado);
                brotarAplauso($btn);
                sonarAplauso();
                // Rebote en cada clic para que el botón se sienta vivo.
                $btn.addClass('cumple-pulso');
                setTimeout(function() { $btn.removeClass('cumple-pulso'); }, 180);
                if (n % 3 === 0) celebrarCumple($btn, u.nombre);
            });
            return $btn;
        }

        // A la base solo le interesa QUE felicitaste, no cuántas veces, así que se
        // manda una sola petición por festejado al día: el primer clic. Los demás
        // son puro confeti local y no tocan la red. La marca es por día y persona.
        function registrarFelicitacion(noEmpleadoDestino) {
            var clave = 'mess_cumple_enviado_' + new Date().toISOString().slice(0, 10)
                      + '_' + noEmpleadoDestino;
            if (localStorage.getItem(clave)) return;
            localStorage.setItem(clave, '1');
            $.post('acciones_inicio.php', {
                accion: 'cumple_aplaudir',
                destino: noEmpleadoDestino
            }).fail(function() {
                // Si no llegó, se permite reintentar en el próximo clic.
                localStorage.removeItem(clave);
            });
        }

        // Emoji que brota del botón y sube desvaneciéndose, como las reacciones de
        // las redes sociales: acusa recibo de cada clic sin llevar la cuenta a la vista.
        function brotarAplauso($btn) {
            var r = $btn[0].getBoundingClientRect();
            var $ap = $('<span class="cumple-aplauso">👏</span>').css({
                left: (r.left + r.width / 2 + (Math.random() * 26 - 13)) + 'px',
                top: r.top + 'px'
            });
            $('body').append($ap);
            setTimeout(function() { $ap.remove(); }, 1000);
        }

        // Sonido sintetizado con Web Audio: un toque corto por aplauso y una
        // fanfarria de tres notas en la celebración. Sin archivos que cargar ni
        // dependencias nuevas.
        var audioCumple = null;
        function ctxAudioCumple() {
            var AC = window.AudioContext || window.webkitAudioContext;
            if (!AC) return null;
            if (!audioCumple) audioCumple = new AC();
            // Safari mantiene el contexto suspendido hasta que hay gesto del usuario.
            if (audioCumple.state === 'suspended') audioCumple.resume();
            return audioCumple;
        }

        function notaCumple(frecuencia, inicio, duracion, volumen) {
            var ctx = ctxAudioCumple();
            if (!ctx) return;
            var osc = ctx.createOscillator();
            var gan = ctx.createGain();
            osc.type = 'triangle';
            osc.frequency.value = frecuencia;
            var t = ctx.currentTime + inicio;
            gan.gain.setValueAtTime(0.0001, t);
            gan.gain.linearRampToValueAtTime(volumen, t + 0.01);
            gan.gain.exponentialRampToValueAtTime(0.0001, t + duracion);
            osc.connect(gan);
            gan.connect(ctx.destination);
            osc.start(t);
            osc.stop(t + duracion + 0.02);
        }

        function sonarAplauso() {
            notaCumple(660, 0, 0.12, 0.07);
        }

        function sonarFanfarria() {
            notaCumple(523.25, 0.00, 0.16, 0.10); // do
            notaCumple(659.25, 0.11, 0.16, 0.10); // mi
            notaCumple(783.99, 0.22, 0.32, 0.11); // sol
        }

        // Confeti hecho a mano con divs y animación CSS; se limpian solos. Así no
        // hay que sumarle otra librería al portal.
        function lanzarConfeti(cantidad) {
            var cont = document.getElementById('confetiCumple');
            if (!cont) return;
            var colores = ['#1c83f1', '#f5a623', '#059669', '#dc2626', '#8e44ad', '#ffd700'];
            for (var i = 0; i < cantidad; i++) {
                var p = document.createElement('span');
                p.className = 'confeti-pieza';
                p.style.left = (Math.random() * 100) + '%';
                p.style.background = colores[Math.floor(Math.random() * colores.length)];
                p.style.animationDelay = (Math.random() * 0.4) + 's';
                p.style.animationDuration = (1.8 + Math.random() * 1.2) + 's';
                cont.appendChild(p);
                (function(el) {
                    setTimeout(function() { el.remove(); }, 3400);
                })(p);
            }
        }

        function celebrarCumple($btn, nombre) {
            lanzarConfeti(70);
            sonarFanfarria();
            $btn.addClass('cumple-festejo');
            setTimeout(function() { $btn.removeClass('cumple-festejo'); }, 700);

            // Mensaje efímero en vez de modal: celebra sin interrumpir lo que se
            // esté haciendo, que es justo lo contrario del aviso de contraseña.
            // Sin cifras: el mensaje festeja, no lleva marcador.
            var $aviso = $('<div class="cumple-toast"></div>')
                .text('🎉 ¡Fiesta para ' + nombre + '!');
            $('body').append($aviso);
            setTimeout(function() { $aviso.addClass('visible'); }, 10);
            setTimeout(function() {
                $aviso.removeClass('visible');
                setTimeout(function() { $aviso.remove(); }, 400);
            }, 2600);
        }

        // ===== ¿El usuario tiene gente a su cargo? =====
        // Consulta acciones_globales.php?accion=esJefe (cuenta filas en usuarios.jefe = noEmp).
        // Si es jefe, activa la fuente "equipo" del calendario de vacaciones y muestra la leyenda.
        function verificarEsJefe() {
            var noEmp = getCookie('noEmpleadoL') || '';
            if (!noEmp) return;
            $.ajax({
                url: 'acciones_globales.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'esJefe',
                    noEmpleado: noEmp
                }
            }).done(function(resp) {
                if (resp && resp.success && resp.esJefe === true) {
                    // Es jefe: mostrar "Equipo", ocultar "Departamento" y traer su equipo.
                    esJefeActual = true;
                    $('#leyendaVacacionesEquipo').removeClass('d-none');
                    $('#leyendaVacacionesDepartamento').addClass('d-none');
                    if (calendarVacaciones) {
                        var srcEquipo = calendarVacaciones.getEventSourceById('equipo');
                        var srcDept = calendarVacaciones.getEventSourceById('departamento');
                        if (srcEquipo) srcEquipo.refetch();
                        if (srcDept) srcDept.refetch(); // queda vacía por la guarda en eventSources
                    }
                }
                // Si NO es jefe, se queda el estado por defecto:
                // leyenda "Departamento" visible, "Equipo" oculta. La fuente
                // 'departamento' ya carga sola en la primera renderización del calendario.
            });
        }

        // ===== VALIDA OPCIONES (qué sistemas se ven) =====
        function validaOpciones() {
            $.ajax({
                url: '../incidencias/getInfoLoginMaster.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    noEmpleado: getCookie('noEmpleadoL'),
                    correo: getCookie('correoL'),
                    accion: 'ValidarOpciones'
                },
                success: function(info) {
                    $.each(info, function (index, infoAccesos) {
                        if (infoAccesos.estatus == '1') {
                            $('#' + infoAccesos.sistema).show();
                        } else {
                            $('#' + infoAccesos.sistema).hide();
                        }
                    });
                }
            });
        }

        // ===== Tab Vehículo: semáforo de documentación =====
        // 1) Obtiene los vehículos del usuario (getPlaca → ../incidencias/validaLoginMaster.php).
        // 2) Para cada vehículo consulta su documentación (obtenerDatosVehiculo → ../ControlVehicular/acciones_qr.php).
        // 3) Renderiza una card por vehículo con check verde / cruz roja por documento.
        // 4) Pide el resumen mensual del mes pasado de todos los vehículos (cargarResumenMensual).
        function cargarVehiculosDocs() {
            var $cont = $('#contenedorVehiculos');
            var noEmp = getCookie('noEmpleadoL') || '';
            if (!noEmp) {
                $cont.html('<div class="alert alert-info">No hay sesión válida.</div>');
                return;
            }

            $.ajax({
                url: '../incidencias/validaLoginMaster.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'getPlaca',
                    noEmpleado: noEmp
                }
            }).done(function(resp) {
                if (!resp || !resp.success || !resp.vehiculos || resp.vehiculos.length === 0) {
                    $cont.html(
                        '<div class="card shadow-sm">' +
                        '<div class="card-body text-center text-muted py-5">' +
                        '<i class="fas fa-car-side fa-3x mb-3" style="opacity:.4;"></i>' +
                        '<h6 class="mb-1">Sin vehículo asignado</h6>' +
                        '<small>No tienes vehículos registrados a tu nombre.</small>' +
                        '</div>' +
                        '</div>'
                    );
                    vehiculosDocsCargados = true;
                    return;
                }

                // Renderizar un placeholder por cada vehículo y luego rellenar.
                // El primer vehículo se abre por defecto, los demás colapsados.
                var html = '<div class="accordion" id="accordionVehiculos">';
                resp.vehiculos.forEach(function(v, idx){
                    var idv = parseInt(v.id_vehiculo, 10) || 0;
                    html += renderCardVehiculo(idv, v.placa, v.modelo, idx === 0);
                });
                html += '</div>';
                $cont.html(html);

                // Pedir documentación + validaciones de cada vehículo.
                resp.vehiculos.forEach(function(v){
                    var idv = parseInt(v.id_vehiculo, 10) || 0;
                    if (!idv) return;
                    syncCookieNoEmpleado();

                    // Documentos
                    $.ajax({
                        url: '../ControlVehicular/acciones_qr.php',
                        type: 'POST',
                        dataType: 'json',
                        data: {
                            accion: 'obtenerDatosVehiculo',
                            id_vehiculo: idv
                        }
                    }).done(function(data) {
                        if (!data || data.error) {
                            $('#docsVeh-' + idv).html('<p class="text-muted small mb-0 p-3">No se pudo cargar la documentación</p>');
                            return;
                        }
                        $('#docsVeh-' + idv).html(renderListaDocs(data));
                        vehiculosEstado[idv] = vehiculosEstado[idv] || {};
                        vehiculosEstado[idv].docs = evaluarDocs(data);
                        actualizarSemaforoVehiculo();
                    }).fail(function(){
                        $('#docsVeh-' + idv).html('<p class="text-danger small mb-0 p-3">Error al obtener documentación</p>');
                    });

                    // Validaciones (checklist + mantenimiento)
                    $.ajax({
                        url: '../ControlVehicular/acciones_qr.php',
                        type: 'POST', dataType: 'json',
                        data: { accion: 'obtenerValidacionesVehiculo', id_vehiculo: idv }
                    }).done(function(data){
                        if (!data || data.error) {
                            $('#chkVeh-' + idv).html('<p class="text-muted small mb-0 p-3">No se pudo cargar el checklist</p>');
                            $('#mntVeh-' + idv).html('<p class="text-muted small mb-0 p-3">No se pudo cargar el mantenimiento</p>');
                            return;
                        }
                        $('#chkVeh-' + idv).html(renderListaChecklist(data));
                        $('#mntVeh-' + idv).html(renderListaMantenimiento(data));
                        vehiculosEstado[idv] = vehiculosEstado[idv] || {};
                        vehiculosEstado[idv].vals = evaluarValidaciones(data);
                        actualizarSemaforoVehiculo();
                    }).fail(function(){
                        $('#chkVeh-' + idv).html('<p class="text-danger small mb-0 p-3">Error</p>');
                        $('#mntVeh-' + idv).html('<p class="text-danger small mb-0 p-3">Error</p>');
                    });
                });

                // Resumen mensual de todos los vehículos, en un solo bloque debajo de las tarjetas
                // (sin mes = el mes pasado). Es la carga inicial: alimenta el semáforo.
                cargarResumenMensual(resp.vehiculos.map(function(v){ return parseInt(v.id_vehiculo, 10) || 0; }), '', true);
                vehiculosDocsCargados = true;
            }).fail(function() {
                $cont.html('<div class="alert alert-danger">No se pudo obtener la información de vehículos.</div>');
            });
        }

        function renderCardVehiculo(idVeh, placa, modelo, abierto) {
            var titulo = (placa || '') + (modelo ? ' - ' + modelo : '');
            var shown   = abierto ? ' show'    : '';
            var btnCls  = abierto ? ''          : ' collapsed';
            var spinner = '<div class="text-center text-muted p-3"><i class="fas fa-spinner fa-spin"></i></div>';

            // Enlace a la Tenencia 2026 (PDF en TENENCIAS_2026/<placa>.pdf). Va fuera del botón
            // del accordion para que no dispare el colapso al hacer clic.
            var placaT = (placa || '').trim();
            var tenenciaBtn = placaT
                ? '<a href="TENENCIAS_2026/' + encodeURIComponent(placaT) + '.pdf" target="_blank" rel="noopener noreferrer" '
                +     'class="btn btn-info btn-sm text-white mr-2 flex-shrink-0" title="Tenencia 2026 de ' + placaT + '" '
                +     'onclick="event.stopPropagation();">'
                +   '<i class="fas fa-file-pdf mr-1"></i>Tenencia 2026'
                + '</a>'
                : '';
            // Enlace a la Póliza 2026: el PDF (POLIZAS_2026/POLIZA <num> <placa>.pdf) se localiza
            // por placa vía poliza.php, porque el nombre lleva un prefijo variable.
            var polizaBtn = placaT
                ? '<a href="poliza.php?placa=' + encodeURIComponent(placaT) + '" target="_blank" rel="noopener noreferrer" '
                +     'class="btn btn-success btn-sm text-white mr-2 flex-shrink-0" title="Póliza 2026 de ' + placaT + '" '
                +     'onclick="event.stopPropagation();">'
                +   '<i class="fas fa-file-contract mr-1"></i>Póliza 2026'
                + '</a>'
                : '';

            return ''
                + '<div class="card shadow-sm mb-3" data-vehiculo="' + idVeh + '">'
                +   '<div class="card-header p-0 d-flex align-items-center" id="headingV-' + idVeh + '" style="background: var(--card-soft); border-color: var(--border);">'
                +     '<button class="btn btn-link flex-grow-1 text-left py-2 px-3 d-flex align-items-center justify-content-between font-weight-bold' + btnCls + '" '
                +             'style="color: var(--text); text-decoration:none;" '
                +             'type="button" data-toggle="collapse" data-target="#collapseV-' + idVeh + '" aria-expanded="' + (abierto ? 'true' : 'false') + '" aria-controls="collapseV-' + idVeh + '">'
                +       '<span><i class="fas fa-car mr-2"></i>' + titulo + '</span>'
                +       '<i class="fas fa-chevron-down"></i>'
                +     '</button>'
                +     tenenciaBtn
                +     polizaBtn
                +   '</div>'
                +   '<div id="collapseV-' + idVeh + '" class="collapse' + shown + '" aria-labelledby="headingV-' + idVeh + '" data-parent="#accordionVehiculos">'
                +     '<div class="card-body p-2">'
                +       '<div class="row no-gutters">'
                +         '<div class="col-md-4 px-1 mb-2">'
                +           '<div class="card h-100">'
                +             '<div class="card-header py-2 d-flex align-items-center justify-content-between" style="background: var(--card-soft); border-color: var(--border);">'
                +               '<h6 class="m-0 font-weight-bold small">Documentación</h6>'
                +               '<a href="../ControlVehicular/documentacion?v=' + idVeh + '" target="_blank" class="btn btn-warning btn-sm" title="Actualizar Docs">'
                +                 '<i class="fas fa-folder-open"></i>'
                +               '</a>'
                +             '</div>'
                +             '<div class="card-body p-0" id="docsVeh-' + idVeh + '">' + spinner + '</div>'
                +           '</div>'
                +         '</div>'
                +         '<div class="col-md-4 px-1 mb-2">'
                +           '<div class="card h-100">'
                +             '<div class="card-header py-2 d-flex align-items-center justify-content-between" style="background: var(--card-soft); border-color: var(--border);">'
                +               '<h6 class="m-0 font-weight-bold small">Checklist</h6>'
                +               '<a href="../ControlVehicular/checkVehiculo?v=' + idVeh + '" target="_blank" class="btn btn-warning btn-sm" title="Realizar Checklist">'
                +                 '<i class="fas fa-clipboard-check"></i>'
                +               '</a>'
                +             '</div>'
                +             '<div class="card-body p-0" id="chkVeh-' + idVeh + '">' + spinner + '</div>'
                +           '</div>'
                +         '</div>'
                +         '<div class="col-md-4 px-1 mb-2">'
                +           '<div class="card h-100">'
                +             '<div class="card-header py-2 d-flex align-items-center justify-content-between" style="background: var(--card-soft); border-color: var(--border);">'
                +               '<h6 class="m-0 font-weight-bold small">Mantenimiento</h6>'
                +               '<a href="../ControlVehicular/seguimiento_mantenimiento.php" target="_blank" class="btn btn-warning btn-sm" title="Ver Mantenimientos">'
                +                 '<i class="fas fa-wrench"></i>'
                +               '</a>'
                +             '</div>'
                +             '<div class="card-body p-0" id="mntVeh-' + idVeh + '">' + spinner + '</div>'
                +           '</div>'
                +         '</div>'
                +       '</div>'
                +     '</div>'
                +   '</div>'
                + '</div>';
        }

        // ===== Tab Vehículo: Resumen mensual (Análisis BI) =====
        // Un solo bloque al final de la pestaña, debajo de las tarjetas (#resumenMensualVeh), con el
        // diseño del mockup de b4 (25/11/2026): un botón por vehículo con su semáforo y, abajo, el
        // detalle del vehículo elegido. Estilos: .rmv-* en css/loginMaster.css.
        // ../ControlVehicular/acciones_resumen_mensual.php (obtenerResumenMensual, ids = los vehículos de
        // la pestaña) devuelve por vehículo:
        //   datos    → los números del mes, guardados una sola vez al inicio del mes siguiente.
        //   analisis → alertas (título + detalle) y resumen que publica el agente b4; null si no ha publicado.
        // Solo meses cerrados. Los textos de b4 y de los usuarios llegan sin escapar: todo pasa por escapeHtml().
        var rmv = { ids: [], peticion: 0, mes: null, actualizado: null, vehiculos: [], sel: 0 };
        var MESES_VEH = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto',
                         'septiembre', 'octubre', 'noviembre', 'diciembre'];
        var DIAS_VEH  = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];

        // ids: los vehículos de la pestaña, en su orden (null = los mismos, al navegar entre meses).
        // mes: 'YYYY-MM', o '' para el mes pasado. inicial: solo la carga de la pestaña alimenta el
        // semáforo; navegar con las flechas no lo toca.
        function cargarResumenMensual(ids, mes, inicial) {
            if (Array.isArray(ids)) rmv.ids = ids.filter(function(i) { return i > 0; });
            var $cont = $('#resumenMensualVeh');
            if (!rmv.ids.length || !$cont.length) return;
            var pet = ++rmv.peticion;
            $cont.find('.rmv-navbtn').prop('disabled', true);
            $('#rmvCuerpo').html('<div class="text-center text-muted p-4"><i class="fas fa-spinner fa-spin"></i></div>');
            syncCookieNoEmpleado();

            var datos = { accion: 'obtenerResumenMensual', ids: rmv.ids.join(',') };
            if (mes) datos.mes = mes;

            $.ajax({
                url: '../ControlVehicular/acciones_resumen_mensual.php',
                type: 'POST', dataType: 'json', data: datos
            }).done(function(resp) {
                if (pet !== rmv.peticion) return;
                // Sin el acceso especial verResumenMensual el endpoint responde 'no_disponible' y el
                // bloque no se muestra. Cualquier otra respuesta lo hace visible.
                if (resp && resp.status === 'no_disponible') { $cont.remove(); return; }
                $cont.removeClass('d-none');
                if (!resp || resp.status !== 'success' || !resp.mes || !Array.isArray(resp.vehiculos)) {
                    errorResumenMensual(escapeHtml((resp && resp.message) || 'No se pudo cargar el resumen mensual'));
                    return;
                }
                rmv.mes = resp.mes;
                rmv.actualizado = resp.actualizado;
                rmv.vehiculos = resp.vehiculos;
                // Al cambiar de mes se conserva el vehículo elegido. La primera vez se abre el primero
                // con alertas rojas; si no hay, el primero con ámbar; si no, el primero.
                if (!rmv.vehiculos.some(function(v) { return v.id_vehiculo === rmv.sel; })) {
                    var conNivel = function(n) {
                        return rmv.vehiculos.filter(function(v) { return v.analisis && v.analisis.nivel === n; })[0];
                    };
                    var elegido = conNivel('rojo') || conNivel('ambar') || rmv.vehiculos[0];
                    rmv.sel = elegido ? elegido.id_vehiculo : 0;
                }
                $cont.html(renderResumenMensual());
                if (inicial) {
                    rmv.vehiculos.forEach(function(v) {
                        if (!v.analisis) return;
                        vehiculosEstado[v.id_vehiculo] = vehiculosEstado[v.id_vehiculo] || {};
                        vehiculosEstado[v.id_vehiculo].analisis = { ok: v.analisis.nivel === 'rojo' ? 0 : 1, total: 1 };
                    });
                    actualizarSemaforoVehiculo();
                }
            }).fail(function() {
                if (pet !== rmv.peticion) return;
                // Si nunca se mostró, no se sabe si la persona tiene acceso: se queda oculto.
                if ($cont.hasClass('d-none')) return;
                errorResumenMensual('Error al obtener el resumen mensual');
            });
        }

        // Muestra el error sin perder el encabezado del último mes cargado (para poder navegar).
        function errorResumenMensual(mensajeHtml) {
            $('#resumenMensualVeh').html(rmv.mes ? renderResumenMensual() : marcoResumenMensual('', '', ''));
            $('#rmvCuerpo').html('<p class="text-danger small mb-0 p-3">' + mensajeHtml + '</p>');
        }

        function seleccionarVehiculoResumen(idv) {
            rmv.sel = parseInt(idv, 10) || 0;
            $('#resumenMensualVeh').html(renderResumenMensual());
        }

        function marcoResumenMensual(navHtml, selectorHtml, cuerpoHtml) {
            return '<div class="rmv">'
                +   '<div class="rmv-head">'
                +     '<h6 class="m-0 font-weight-bold"><i class="fas fa-chart-line mr-2"></i>Resumen mensual — Análisis BI</h6>'
                +     '<div class="rmv-nav">' + navHtml + '</div>'
                +   '</div>'
                +   selectorHtml
                +   '<div id="rmvCuerpo">' + cuerpoHtml + '</div>'
                + '</div>';
        }

        function renderResumenMensual() {
            var m = rmv.mes;
            var boton = function(mes, icono, titulo) {
                var ok = /^\d{4}-\d{2}$/.test(mes || '');
                return '<button type="button" class="rmv-navbtn" title="' + titulo + '" aria-label="' + titulo + '"'
                    + (ok ? ' onclick="cargarResumenMensual(null, \'' + mes + '\', false)"' : ' disabled')
                    + '><i class="fas ' + icono + '"></i></button>';
            };
            // La fecha de actualización va antes del mes que se consulta. › se deshabilita en el mes
            // pasado (siguiente = null: el mes en curso no se muestra).
            var nav = '<span class="rmv-act"><i class="fas fa-sync-alt mr-1"></i>Actualizado el '
                +     fechaVeh(rmv.actualizado, { anio: true }) + '</span>'
                + '<span class="rmv-navmes">'
                +   boton(m.anterior, 'fa-chevron-left', 'Mes anterior')
                +   '<span class="rmv-mes">' + nombreMesVeh(m.mes) + '</span>'
                +   boton(m.siguiente, 'fa-chevron-right', 'Mes siguiente')
                + '</span>';

            // Un botón por vehículo con su semáforo: rojo / ámbar / verde según el análisis de b4;
            // gris sin análisis publicado o sin movimientos.
            var selector = '';
            if (rmv.vehiculos.length) {
                selector = '<div class="rmv-switch" role="group" aria-label="Vehículos">';
                rmv.vehiculos.forEach(function(v) {
                    var e = estadoVehiculoResumen(v);
                    var d = v.datos || {};
                    selector += '<button type="button" class="rmv-vbtn" aria-pressed="' + (v.id_vehiculo === rmv.sel ? 'true' : 'false') + '"'
                        +       ' onclick="seleccionarVehiculoResumen(' + (parseInt(v.id_vehiculo, 10) || 0) + ')">'
                        +   '<span class="rmv-vbtn-p"><span class="rmv-dot ' + e.clase + '"></span>'
                        +     escapeHtml(d.placa || '') + (d.modelo ? ' · ' + escapeHtml(d.modelo) : '') + '</span>'
                        +   '<span class="rmv-vbtn-m">' + e.texto + '</span>'
                        + '</button>';
                });
                selector += '</div>';
            }

            var v = rmv.vehiculos.filter(function(x) { return x.id_vehiculo === rmv.sel; })[0];
            var cuerpo = v ? renderVehiculoResumen(v) : '<p class="rmv-nota p-3 mb-0">Sin vehículos para mostrar.</p>';
            return marcoResumenMensual(nav, selector, cuerpo);
        }

        function estadoVehiculoResumen(v) {
            var a = v.analisis;
            var c = (v.datos && v.datos.conteo) || {};
            if (a) {
                var alertas = Array.isArray(a.alertas) ? a.alertas : [];
                var rojas = alertas.filter(function(x) { return x && x.nivel === 'rojo'; }).length;
                var ambar = alertas.filter(function(x) { return x && x.nivel === 'ambar'; }).length;
                var partes = [];
                if (rojas) partes.push(rojas + (rojas === 1 ? ' roja' : ' rojas'));
                if (ambar) partes.push(ambar + ' ámbar');
                var clase = a.nivel === 'rojo' ? 'rmv-rojo' : (a.nivel === 'ambar' ? 'rmv-ambar' : 'rmv-verde');
                return { clase: clase, texto: partes.length ? partes.join(' · ') : 'Sin incongruencias' };
            }
            if (!c.checkins && !c.cargas) return { clase: '', texto: 'Sin movimientos' };
            return { clase: '', texto: 'Análisis pendiente' };
        }

        function renderVehiculoResumen(v) {
            var d        = v.datos || {};
            var km       = d.km || {};
            var conteo   = d.conteo || {};
            var checkins = Array.isArray(d.checkins) ? d.checkins : [];
            var cargas   = Array.isArray(d.cargas) ? d.cargas : [];

            // Sin movimientos b4 no tiene nada que revisar: no se anuncia "Análisis pendiente".
            if (!checkins.length && !cargas.length) {
                return '<div class="rmv-sec pb-3"><p class="rmv-nota mb-0"><i class="fas fa-car-side mr-2"></i>Sin movimientos en el mes.</p></div>'
                    + (v.analisis ? seccionAlertasResumen(v.analisis) : '');
            }

            var conKm = checkins.filter(function(c) { return c && c.km > 0; });
            var ultimo = conKm.length ? conKm[conKm.length - 1] : null;
            var personas = {};
            checkins.forEach(function(c) { personas[(c.usuario && c.usuario.id_usuario) || 0] = true; });
            var nPersonas = Object.keys(personas).length;
            var gasto = Number(conteo.monto_cargado) || 0;
            var sinDato = function(n) { return n === null || n === undefined; };

            // 1) Indicadores. El km recorrido es km.odometro (suma de tramos válidos), no final − inicial.
            var kpis = [
                { lab: 'Km inicial', val: numVeh(km.inicial),
                  det: sinDato(km.inicial) ? 'Sin check-ins antes del mes'
                     : 'Último check-in antes del mes' + (km.inicial_fecha ? ' · ' + fechaVeh(km.inicial_fecha, { dia: true, hora: true }) : '') },
                { lab: 'Km final', val: numVeh(km.final),
                  det: ultimo ? 'Último check-in del mes · ' + fechaVeh(ultimo.fecha, { dia: true, hora: true }) : 'Sin check-ins con km en el mes' },
                { lab: 'Km recorridos', val: numVeh(km.odometro) + ' <small>km</small>', det: 'Suma de tramos = Mess + personal' },
                { lab: '% uso Mess', val: sinDato(km.pct_mess) ? '—' : numVeh(km.pct_mess) + '%', det: 'Km Mess ÷ km recorridos' },
                { lab: 'Km Mess', val: numVeh(km.mess) + ' <small>km</small>', det: 'Tramos sin un día completo sin check-ins' },
                { lab: 'Km personales', val: numVeh(km.personales) + ' <small>km</small>', det: 'Tramos con al menos un día completo sin check-ins' },
                { lab: 'Check-ins', val: numVeh(conteo.checkins),
                  det: checkins.length
                     ? 'De ' + nPersonas + (nPersonas === 1 ? ' persona' : ' personas') + ' · '
                       + fechaVeh(checkins[0].fecha) + ' – ' + fechaVeh(checkins[checkins.length - 1].fecha)
                     : 'Sin check-ins en el mes' },
                { lab: 'Cargas', val: numVeh(conteo.cargas) + ' · ' + montoVeh(gasto),
                  det: (km.mess > 0 && gasto > 0) ? montoVeh(gasto / km.mess) + ' por km Mess'
                     : (cargas.length ? 'Sin km Mess para calcular $ por km' : 'Sin cargas en el mes') }
            ];
            var html = '<div class="rmv-kpis">';
            kpis.forEach(function(k) {
                html += '<div class="rmv-kpi"><div class="rmv-kpi-lab">' + k.lab + '</div>'
                     +    '<div class="rmv-kpi-val">' + k.val + '</div>'
                     +    '<div class="rmv-kpi-det">' + k.det + '</div></div>';
            });
            html += '</div>';

            // 2) Barra Mess / personal (Mess + personal = km recorridos, siempre).
            if (km.odometro > 0) {
                var pm = Math.round(km.mess / km.odometro * 100);
                html += '<div class="rmv-split"><div class="rmv-bar" aria-hidden="true"><i style="width: ' + pm + '%;"></i></div>'
                     +  '<div class="rmv-barleg"><span><b>' + numVeh(km.mess) + ' km</b> Mess (' + pm + '%)</span>'
                     +  '<span><b>' + numVeh(km.personales) + ' km</b> personal (' + (100 - pm) + '%)</span></div></div>';
            }

            // 3) Incongruencias que publicó b4.
            html += seccionAlertasResumen(v.analisis);

            // 4) Cargas del mes.
            html += '<div class="rmv-sec"><h6><i class="fas fa-gas-pump mr-2"></i>Cargas del mes</h6>';
            if (!cargas.length) {
                html += '<p class="rmv-nota">Sin cargas en el mes.</p>';
            } else {
                html += '<div class="rmv-scroll"><table class="rmv-tabla"><thead><tr>'
                     +    '<th>Fecha</th><th class="rmv-num">Km</th><th class="rmv-num">Monto</th><th class="rmv-num">Saldo antes → después</th>'
                     +  '</tr></thead><tbody>';
                cargas.forEach(function(c) {
                    html += '<tr><td data-l="Fecha">' + fechaVeh(c.fecha, { dia: true, hora: !c.sin_hora }) + '</td>'
                         +  '<td data-l="Km" class="rmv-num">' + numVeh(c.km) + '</td>'
                         +  '<td data-l="Monto" class="rmv-num">' + montoVeh(c.monto_cargado) + '</td>'
                         +  '<td data-l="Saldo" class="rmv-num">' + montoVeh(c.saldo_antes) + ' → ' + montoVeh(c.saldo_despues) + '</td></tr>';
                });
                html += '</tbody></table></div>';
            }
            html += '</div>';

            // 5) Check-ins del mes, plegados: en un mes son decenas.
            if (checkins.length) {
                html += '<div class="rmv-sec pb-3"><details><summary><i class="fas fa-map-marker-alt"></i>Check-ins del mes (' + checkins.length + ')</summary>'
                     +  '<div class="rmv-scroll mt-2"><table class="rmv-tabla"><thead><tr>'
                     +    '<th>Fecha</th><th class="rmv-num">Km</th><th class="rmv-num">Tramo</th><th>Uso</th><th>Visita</th><th>Foto</th>'
                     +  '</tr></thead><tbody>';
                checkins.forEach(function(c) {
                    var uso = c.km_personal > 0 ? '<span class="rmv-personal">Personal</span>' : (c.km_mess > 0 ? 'Mess' : '—');
                    var visita = (c.regreso_sede ? 'Regreso a la sede' + (c.visita ? ' · ' : '') : '') + escapeHtml(c.visita || '');
                    html += '<tr><td data-l="Fecha">' + fechaVeh(c.fecha, { dia: true, hora: true }) + '</td>'
                         +  '<td data-l="Km" class="rmv-num">' + numVeh(c.km) + '</td>'
                         +  '<td data-l="Tramo" class="rmv-num">' + (sinDato(c.km_tramo) ? '—' : numVeh(c.km_tramo)) + '</td>'
                         +  '<td data-l="Uso">' + uso + '</td>'
                         +  '<td data-l="Visita">' + (visita || '—') + '</td>'
                         +  '<td data-l="Foto">' + (c.tiene_foto ? '<i class="fas fa-camera" title="Con foto del odómetro"></i>' : '—') + '</td></tr>';
                });
                html += '</tbody></table></div></details></div>';
            }
            return html;
        }

        // Alertas de b4: primero las rojas, luego las ámbar; cada una con su título (texto) y, si lo
        // trae, su detalle. Sin análisis publicado: "Análisis pendiente".
        function seccionAlertasResumen(a) {
            var html = '<div class="rmv-sec"><h6><i class="fas fa-robot mr-2"></i>Incongruencias del mes</h6>';
            if (!a) {
                return html + '<p class="rmv-nota"><i class="fas fa-hourglass-half mr-2"></i>Análisis pendiente: b4 todavía no publica el análisis de este mes.</p></div>';
            }
            var alertas = Array.isArray(a.alertas) ? a.alertas.filter(function(x) { return x && typeof x === 'object'; }) : [];
            var orden = alertas.filter(function(x) { return x.nivel === 'rojo'; })
                .concat(alertas.filter(function(x) { return x.nivel !== 'rojo'; }));
            var tarjeta = function(clase, icono, tituloHtml, detalleHtml, etiqueta) {
                return '<div class="rmv-alerta ' + clase + '"><i class="fas ' + icono + ' rmv-alerta-ic"></i>'
                    +   '<div class="rmv-alerta-txt"><div class="rmv-alerta-t">' + tituloHtml + '</div>'
                    +     (detalleHtml ? '<div class="rmv-alerta-d">' + detalleHtml + '</div>' : '') + '</div>'
                    +   '<span class="rmv-pill ' + clase + '">' + etiqueta + '</span>'
                    + '</div>';
            };
            if (!orden.length) html += tarjeta('rmv-verde', 'fa-check-circle', 'Sin incongruencias', '', 'Sin alerta');
            orden.forEach(function(al) {
                var rojo = al.nivel === 'rojo';
                html += tarjeta(rojo ? 'rmv-rojo' : 'rmv-ambar', rojo ? 'fa-times-circle' : 'fa-exclamation-triangle',
                                escapeHtml(al.texto), escapeHtml(al.detalle || ''), rojo ? 'Rojo' : 'Ámbar');
            });
            if (a.resumen) {
                html += '<p class="rmv-nota" style="white-space: pre-line;">' + escapeHtml(a.resumen) + '</p>';
            }
            html += '<p class="rmv-nota small">Publicado por ' + escapeHtml(a.autor || '—')
                 +  ' el ' + fechaVeh(a.publicado, { anio: true, hora: true }) + '</p>';
            return html + '</div>';
        }

        // 'YYYY-MM' → 'Octubre 2026'.
        function nombreMesVeh(mes) {
            var m = /^(\d{4})-(\d{2})$/.exec(mes || '');
            var nombre = m ? MESES_VEH[parseInt(m[2], 10) - 1] : '';
            if (!nombre) return '—';
            return nombre.charAt(0).toUpperCase() + nombre.slice(1) + ' ' + m[1];
        }

        // 'YYYY-MM-DD[ HH:MM:SS]' → 'dd/mm'. Opciones: dia ('vie 31/10'), anio ('31/10/2026'),
        // hora ('31/10 16:35'). Se parte el texto en vez de pasarlo a Date() para no correr la fecha
        // por zona horaria; el día de la semana sale de una fecha local armada con sus partes.
        function fechaVeh(f, op) {
            op = op || {};
            var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(f || '');
            if (!m) return '—';
            var txt = m[3] + '/' + m[2] + (op.anio ? '/' + m[1] : '');
            if (op.dia) txt = DIAS_VEH[new Date(+m[1], +m[2] - 1, +m[3]).getDay()] + ' ' + txt;
            if (op.hora && m[4]) txt += ' ' + m[4] + ':' + m[5];
            return txt;
        }

        function numVeh(n) {
            if (n === null || n === undefined || n === '' || isNaN(n)) return '—';
            return Number(n).toLocaleString('es-MX');
        }

        function montoVeh(n) {
            return '$' + (Number(n) || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        // Renderiza solo la lista (sin envoltorio card) — la card y header se crean en renderCardVehiculo.
        function renderListaChecklist(data) {
            var subareasOrden = [
                { campo: 'asientos',          label: 'Asientos' },
                { campo: 'espejos_ventanas',  label: 'Espejos y ventanas' },
                { campo: 'estereos_aire',     label: 'Estéreos y aire' },
                { campo: 'faros',             label: 'Faros' },
                { campo: 'golpes_exterior',   label: 'Golpes exterior' },
                // 'graficas' sustituye a 'limpieza': el checklist de Control Vehicular ya no
                // captura limpieza y acciones_qr.php dejó de devolverla, así que salía gris
                // siempre y el semáforo nunca llegaba a verde. Mismo orden que
                // ControlVehicular/js/global/vehiculos.js.
                { campo: 'graficas',          label: 'Gráficas' },
                { campo: 'limpiaparabrisas',  label: 'Limpiaparabrisas' },
                { campo: 'llantas',           label: 'Llantas' },
                { campo: 'placas',            label: 'Placas' },
                { campo: 'puertas_llave',     label: 'Puertas y llave' }
            ];
            var subareas = (data.checklist && data.checklist.subareas) ? data.checklist.subareas : {};
            var html = '<ul class="list-group list-group-flush">';
            subareasOrden.forEach(function(s){
                var estado = subareas[s.campo] || 'no_revisado';
                var icono;
                if (estado === 'ok')        icono = '<i class="fas fa-check-circle text-success fa-fw mr-2"></i>';
                else if (estado === 'mal')  icono = '<i class="fas fa-times-circle text-danger fa-fw mr-2"></i>';
                else                        icono = '<i class="fas fa-minus-circle text-muted fa-fw mr-2"></i>';
                html += '<li class="list-group-item d-flex align-items-center py-2">' + icono + '<span class="small">' + s.label + '</span></li>';
            });
            html += '</ul>';
            return html;
        }

        function renderListaMantenimiento(data) {
            var mt = data.mantenimiento || null;
            if (!mt) return '<p class="text-muted small mb-0 p-3">Sin mantenimiento registrado</p>';

            // REALIZADO implica que ya pasó por autorización Y se ejecutó, por eso cuenta como autorizado.
            var vobo          = (mt.VoBo_jefe || '').toUpperCase();
            var realizado     = (vobo === 'REALIZADO');
            var autorizado    = (vobo === 'AUTORIZADO' || realizado);
            var sinPendientes = (vobo && vobo !== 'PENDIENTE');

            var labelEstado;
            if (realizado)                  labelEstado = 'Último mantenimiento realizado';
            else if (vobo === 'AUTORIZADO') labelEstado = 'Mantenimiento autorizado';
            else if (vobo === 'PENDIENTE')  labelEstado = 'Mantenimiento esperando autorización';
            else                            labelEstado = 'Mantenimiento sin estatus' + (vobo ? ' (' + vobo + ')' : '');

            var alDia = false;
            var labelProx;
            if (mt.fecha_proxi) {
                var prox = new Date(mt.fecha_proxi);
                if (!isNaN(prox.getTime())) {
                    alDia = (prox >= new Date());
                    labelProx = 'Próximo mantenimiento (' + mt.fecha_proxi + ')';
                } else {
                    labelProx = 'Próximo mantenimiento (sin fecha)';
                }
            } else if (realizado) {
                // Sin próxima fecha capturada pero el último ya se realizó → al día.
                alDia = true;
                labelProx = 'Sin próximo mantenimiento programado';
            } else {
                labelProx = 'Próximo mantenimiento (sin fecha)';
            }

            var items = [
                { ok: autorizado,    label: labelEstado },
                { ok: sinPendientes, label: 'Sin solicitudes pendientes' },
                { ok: alDia,         label: labelProx }
            ];
            var html = '<ul class="list-group list-group-flush">';
            items.forEach(function(it){
                var icono = it.ok
                    ? '<i class="fas fa-check-circle text-success fa-fw mr-2"></i>'
                    : '<i class="fas fa-times-circle text-danger fa-fw mr-2"></i>';
                html += '<li class="list-group-item d-flex align-items-center py-2">' + icono + '<span class="small">' + it.label + '</span></li>';
            });
            html += '</ul>';
            return html;
        }

        function renderListaDocs(v) {
            var docs = [{
                    campo: 'licencia',
                    label: 'Licencia'
                },
                {
                    campo: 'tarjeta_circulacion',
                    label: 'T. Circulación'
                },
                {
                    campo: 'refrendo_actual',
                    label: 'Refrendo'
                },
                {
                    campo: 'seguro_vehiculo',
                    label: 'Seguro'
                },
                {
                    campo: 'verificacion_vigente',
                    label: 'Verificación'
                }
            ];
            if (!v.fecha_reg_doc) {
                return '<p class="text-muted small mb-0 p-3">Sin documentación registrada</p>';
            }
            var html = '<ul class="list-group list-group-flush">';
            docs.forEach(function(d) {
                var tiene = v[d.campo] && v[d.campo] !== 'S/R';
                var icono = tiene ?
                    '<i class="fas fa-check-circle text-success fa-fw mr-2"></i>' :
                    '<i class="fas fa-times-circle text-danger fa-fw mr-2"></i>';
                html += '<li class="list-group-item d-flex align-items-center py-2">' + icono + '<span>' + d.label + '</span></li>';
            });
            html += '</ul>';
            return html;
        }

        // ===== Semáforo del tab Vehículo =====
        // Cuenta cuántos "items" de validación están OK vs total, por vehículo.
        // El semáforo agregado determina:
        //   verde = todo OK
        //   amarillo = algo registrado pero falta o está vencido
        //   rojo = nada registrado
        //   gris (default) = sin vehículos asignados / sin datos aún
        function evaluarDocs(v) {
            var docs = ['licencia', 'tarjeta_circulacion', 'refrendo_actual', 'seguro_vehiculo', 'verificacion_vigente'];
            var total = docs.length;
            var ok = 0;
            if (v.fecha_reg_doc) {
                docs.forEach(function(c){
                    if (v[c] && v[c] !== 'S/R') ok++;
                });
            }
            return { ok: ok, total: total };
        }

        function evaluarValidaciones(data) {
            var total = 0, ok = 0;

            // Checklist (10 subáreas). Tiene que ser la misma lista que renderListaChecklist
            // y que $subareas en ControlVehicular/acciones_qr.php (obtenerValidacionesVehiculo).
            var subareas = (data.checklist && data.checklist.subareas) ? data.checklist.subareas : {};
            ['asientos','espejos_ventanas','estereos_aire','faros','golpes_exterior',
             'graficas','limpiaparabrisas','llantas','placas','puertas_llave'].forEach(function(k){
                total++;
                if (subareas[k] === 'ok') ok++;
            });

            // Mantenimiento excluido del semáforo por decisión de negocio.

            return { ok: ok, total: total };
        }

        function actualizarSemaforoVehiculo() {
            var $dot = $('#statusTabVehiculo');
            $dot.removeClass('is-green is-yellow is-red');

            var totalAll = 0, okAll = 0, n = 0;
            Object.keys(vehiculosEstado).forEach(function(idv){
                n++;
                var est = vehiculosEstado[idv];
                if (est.docs) { totalAll += est.docs.total; okAll += est.docs.ok; }
                if (est.vals) { totalAll += est.vals.total; okAll += est.vals.ok; }
                // Análisis de b4 del mes pasado (solo si ya lo publicó): alertas rojas = no OK.
                if (est.analisis) { totalAll += est.analisis.total; okAll += est.analisis.ok; }
            });

            if (n === 0 || totalAll === 0) return; // dejar gris por defecto

            if (okAll === totalAll)      $dot.addClass('is-green');
            else if (okAll === 0)        $dot.addClass('is-red');
            else                         $dot.addClass('is-yellow');
        }

        // ===== Activos (vista rápida solo consulta) =====
        // Lista compacta de los activos asignados al usuario, dentro del tab
        // "Mi Espacio". Para detalle/edición se entra al módulo Activos.
        function cargarMisActivos() {
            var $cont = $('#contenedorActivos');
            var noEmp = getCookie('noEmpleadoL') || '';
            if (!noEmp) {
                $cont.html('<div class="activos-empty text-center text-muted py-4"><small>No hay sesión válida.</small></div>');
                return;
            }

            $.ajax({
                url: '../activos/apiActivos.php',
                type: 'POST',
                dataType: 'json',
                data: { opcion: 'activosPorEmpleado', noEmpleado: noEmp }
            }).done(function(resp) {
                var lista = (resp && resp.data) ? resp.data : [];
                misActivosData = lista;
                $('#activosTotal').text(lista.length);
                $('#btnExportarActivosCSV').prop('disabled', lista.length === 0);

                if (!lista.length) {
                    $cont.html(
                        '<div class="activos-empty text-center text-muted py-4">' +
                          '<i class="fas fa-box-open fa-2x mb-2 d-block" style="opacity:.4;"></i>' +
                          '<small>Sin activos asignados</small>' +
                        '</div>'
                    );
                    misActivosCargados = true;
                    return;
                }

                var html = '';
                lista.forEach(function(a) {
                    html += renderActivoItem(a);
                });
                $cont.html(html);
                misActivosCargados = true;
            }).fail(function() {
                $cont.html('<div class="activos-empty text-center text-danger py-4"><small>No se pudo obtener la información de activos.</small></div>');
            });
        }

        // Exporta el listado de Mis Activos a CSV (UTF-8 con BOM para que Excel
        // reconozca acentos). Incluye todos los campos que devuelve el endpoint.
        function exportarActivosCSV() {
            if (!misActivosData || !misActivosData.length) return;

            var columnas = [
                { key: 'tipo_activo',       label: 'Tipo' },
                { key: 'descripcion',       label: 'Descripción' },
                { key: 'marca',             label: 'Marca' },
                { key: 'modelo',            label: 'Modelo' },
                { key: 'no_serie',          label: 'No. Serie' },
                { key: 'id_interno',        label: 'ID Interno' },
                { key: 'cpu_info',          label: 'CPU' },
                { key: 'monitor_info',      label: 'Monitor' },
                { key: 'ubicacion',         label: 'Ubicación' },
                { key: 'nave',              label: 'Nave' },
                { key: 'fecha_adquisicion', label: 'Fecha de adquisición' },
                { key: 'observaciones',     label: 'Observaciones' },
                { key: 'es_accesorio',      label: 'Accesorio' }
            ];

            function escaparCsv(v) {
                if (v === null || typeof v === 'undefined') return '';
                var s = String(v).replace(/\r?\n|\r/g, ' ').trim();
                if (s.indexOf('"') !== -1 || s.indexOf(',') !== -1 || s.indexOf(';') !== -1) {
                    s = '"' + s.replace(/"/g, '""') + '"';
                }
                return s;
            }

            var filas = [columnas.map(function(c) { return escaparCsv(c.label); }).join(',')];
            misActivosData.forEach(function(a) {
                filas.push(columnas.map(function(c) {
                    var v = a[c.key];
                    if (c.key === 'es_accesorio') v = (parseInt(v, 10) === 1) ? 'Sí' : 'No';
                    return escaparCsv(v);
                }).join(','));
            });

            var csv = '﻿' + filas.join('\r\n');
            var noEmp = getCookie('noEmpleadoL') || 'usuario';
            var fecha = new Date().toISOString().slice(0, 10);
            var nombre = 'mis_activos_' + noEmp + '_' + fecha + '.csv';

            var blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            var url = URL.createObjectURL(blob);
            var link = document.createElement('a');
            link.href = url;
            link.download = nombre;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            setTimeout(function() { URL.revokeObjectURL(url); }, 100);
        }

        function renderActivoItem(a) {
            var icono = iconoTipoActivo(a);
            var tipo  = escapeHtml(a.tipo_activo || 'Activo');
            var desc  = escapeHtml(a.descripcion || '—');
            var marcaModelo = [a.marca, a.modelo].filter(Boolean).map(escapeHtml).join(' / ');
            var ubic  = escapeHtml(a.ubicacion || a.nave || '—');
            var idActivo = parseInt(a.id, 10) || 0;
            var badgeAcc = (parseInt(a.es_accesorio, 10) === 1)
                ? '<span class="badge badge-pill badge-secondary ml-2">Accesorio</span>' : '';

            var metaMarca = marcaModelo
                ? '<span><i class="fas fa-tag"></i> ' + marcaModelo + '</span>'
                : '';

            return ''
                + '<div class="activo-item" data-id="' + idActivo + '">'
                +   '<div class="activo-item-icon"><i class="fas ' + icono + '"></i></div>'
                +   '<div class="activo-item-body">'
                +     '<div class="activo-item-tipo">' + tipo + badgeAcc + '</div>'
                +     '<div class="activo-item-desc">' + desc + '</div>'
                +     '<div class="activo-item-meta">' + metaMarca + '<span><i class="fas fa-map-marker-alt"></i> ' + ubic + '</span></div>'
                +   '</div>'
                +   '<div class="activo-item-acciones">'
                +     '<button type="button" class="btn-activo-accion btn-activo-ok" title="Sí, lo tengo en resguardo"><i class="fas fa-check"></i></button>'
                +     '<button type="button" class="btn-activo-accion btn-activo-ko" title="Ya no lo tengo"><i class="fas fa-times"></i></button>'
                +   '</div>'
                + '</div>';
        }

        // Los tipos en BD son genéricos (EQ COMPUTO, MOBILIARIO Y EQ DE OFICINA,
        // MAQUINAS Y EQUIPOS, HERRAMIENTAS GRALES, ACCESORIO). Cuando el tipo es
        // "EQ COMPUTO" se mira la descripción/marca/modelo para distinguir
        // laptop, monitor, mouse, etc.
        function iconoTipoActivo(a) {
            var tipo = (a && a.tipo_activo ? a.tipo_activo : '').toLowerCase();
            var det  = [a && a.descripcion, a && a.marca, a && a.modelo, a && a.cpu_info, a && a.monitor_info]
                       .filter(Boolean).join(' ').toLowerCase();

            // 1) Si la descripción tiene una palabra clara, gana sobre el tipo.
            if (/laptop|notebook|portatil|portátil/.test(det))                 return 'fa-laptop';
            if (/monitor|pantalla/.test(det))                                  return 'fa-tv';
            if (/impres/.test(det))                                            return 'fa-print';
            if (/tel[eé]fono|celular|smartphone/.test(det))                    return 'fa-mobile-alt';
            if (/mouse|rat[oó]n/.test(det))                                    return 'fa-mouse';
            if (/teclado|keyboard/.test(det))                                  return 'fa-keyboard';
            if (/audifono|aud[ií]fono|headset|diadema/.test(det))              return 'fa-headphones';
            if (/cpu|desktop|escritorio|torre|all\s*in\s*one|aio/.test(det))   return 'fa-desktop';
            if (/tablet|ipad/.test(det))                                       return 'fa-tablet-alt';
            if (/proyector/.test(det))                                         return 'fa-video';
            if (/c[aá]mara|webcam/.test(det))                                  return 'fa-camera';
            if (/router|switch|access\s*point|red\s/.test(det))                return 'fa-network-wired';
            if (/silla/.test(det))                                             return 'fa-chair';
            if (/escritorio|mesa|archivero|gabinete|mueble/.test(det))         return 'fa-couch';

            // 2) Cae al tipo genérico.
            if (tipo.indexOf('eq computo') >= 0 || tipo.indexOf('cómputo') >= 0 || tipo.indexOf('computo') >= 0) return 'fa-desktop';
            if (tipo.indexOf('mobiliario') >= 0 || tipo.indexOf('oficina') >= 0) return 'fa-chair';
            if (tipo.indexOf('herramienta') >= 0)                              return 'fa-tools';
            if (tipo.indexOf('maquina') >= 0 || tipo.indexOf('máquina') >= 0)  return 'fa-industry';
            if (tipo.indexOf('accesorio') >= 0)                                return 'fa-plug';
            if (tipo.indexOf('vehic') >= 0)                                    return 'fa-car';

            // Default distinto al ícono de la pestaña (fa-box) para que no se confundan.
            return 'fa-box-open';
        }

        function formatFechaActivo(f) {
            if (!f) return '—';
            // Formato esperado: YYYY-MM-DD o YYYY-MM-DD HH:MM:SS
            var partes = (f + '').split(' ')[0].split('-');
            if (partes.length !== 3) return escapeHtml(f);
            return partes[2] + '/' + partes[1] + '/' + partes[0];
        }

        function escapeHtml(s) {
            return (s == null ? '' : (s + ''))
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // ===== Expediente (Matriz de Cumplimiento) =====
        // Reusa el endpoint del módulo gestionPersonal. La acción `obtener_expediente`
        // recibe el noEmpleado y devuelve la matriz armada con catálogo + alcance
        // (por puesto / por área). Aquí mostramos solo Requisito / Estatus / Acción
        // (las columnas Tipo, Laboratorio y Validaciones del módulo original se omiten).
        var EXPEDIENTE_URL          = '../gestionPersonal/action_controller.php';
        var EXPEDIENTE_FIRMA_URL    = '../gestionPersonal/validation_controller.php';
        var EXPEDIENTE_BASE_ARCHIVOS = '../gestionPersonal/';
        // Super-users con permiso global para firmar columnas dedicadas.
        var NOEMP_CALIDAD = 5;
        var NOEMP_RRHH    = 403;
        var dtTablaEquipo = null;
        // Cache de la respuesta de listar_administracion_empleados. Se llena al cargar
        // el tab y se reutiliza al abrir el modal de detalle de cada subordinado.
        var personalCache = null;

        // Punto de entrada: decide si mostrar vista personal o vista de jefe.
        // - Si la sesión es super-user (5/403) → vista jefe con todo el personal.
        // - Si la sesión aparece como jefe admin / técnico de algún empleado → vista jefe.
        // - En cualquier otro caso → vista personal (mi propia matriz).
        function cargarMiExpediente() {
            var noEmp = parseInt(getCookie('noEmpleadoL')) || 0;
            if (!noEmp) {
                mostrarSeccionExpediente('personal');
                $('#bodyExpediente').html('<tr><td colspan="3" class="text-center text-muted py-4">No hay sesión válida.</td></tr>');
                return;
            }

            var esSuper = (noEmp === NOEMP_CALIDAD || noEmp === NOEMP_RRHH);

            // Pedimos la lista de personal del módulo para detectar relaciones jefe-empleado.
            $.ajax({
                url: EXPEDIENTE_URL,
                type: 'POST',
                dataType: 'json',
                data: { action: 'listar_administracion_empleados' }
            }).done(function(resp) {
                personalCache = (resp && resp.data) ? resp.data : [];
                var equipo = filtrarEquipoDelJefe(personalCache, noEmp, esSuper);
                if (equipo.length > 0) {
                    renderVistaEquipo(equipo, noEmp, esSuper);
                } else {
                    cargarVistaPersonal(noEmp);
                }
                expedienteCargado = true;
            }).fail(function() {
                // Si falla la consulta de personal, intentamos al menos la vista personal.
                cargarVistaPersonal(noEmp);
            });
        }

        function mostrarSeccionExpediente(seccion) {
            $('#expedienteLoading').hide();
            $('#vistaExpedientePersonal').toggle(seccion === 'personal');
            $('#vistaExpedienteJefe').toggle(seccion === 'jefe');
        }

        // Filtro idéntico al de validacion.php: super-users ven a todos; en caso contrario
        // se conserva al empleado si la sesión es su jefe directo (admin) o si la sesión
        // aparece dentro de los jefes técnicos del empleado.
        function filtrarEquipoDelJefe(empleados, noEmpSesion, esSuper) {
            if (esSuper) return empleados;
            return empleados.filter(function(emp) {
                var esAdmin = emp.id_jefe_directo && parseInt(emp.id_jefe_directo) === noEmpSesion;
                var listaTec = (emp.id_jefes_tecnicos || '').toString().split(',')
                                 .map(function(s){ return parseInt(s, 10); })
                                 .filter(function(n){ return !isNaN(n); });
                var esTec = listaTec.indexOf(noEmpSesion) >= 0;
                return esAdmin || esTec;
            });
        }

        // Carga la matriz del propio empleado (vista personal).
        function cargarVistaPersonal(noEmp) {
            mostrarSeccionExpediente('personal');
            var $body = $('#bodyExpediente');
            $.ajax({
                url: EXPEDIENTE_URL,
                type: 'POST',
                dataType: 'json',
                data: { action: 'obtener_expediente', id_usuario: noEmp }
            }).done(function(resp) {
                if (!resp || resp.status !== 'success') {
                    $body.html('<tr><td colspan="3" class="text-center text-danger py-4">No se pudo cargar el expediente.</td></tr>');
                    return;
                }
                renderExpediente(resp.data || []);
            }).fail(function() {
                $body.html('<tr><td colspan="3" class="text-center text-danger py-4">Error de red al consultar el expediente.</td></tr>');
            });
        }

        // Renderiza la tabla del equipo y monta DataTable.
        function renderVistaEquipo(equipo, noEmpSesion, esSuper) {
            mostrarSeccionExpediente('jefe');
            $('#equipoTotal').text(equipo.length);

            // Si ya había DataTable previo, lo destruimos antes de recargar tbody.
            if (dtTablaEquipo) {
                dtTablaEquipo.destroy();
                dtTablaEquipo = null;
            }

            var html = '';
            equipo.forEach(function(emp) {
                var noEmpE = parseInt(emp.noEmpleado, 10) || 0;
                html += '<tr data-no-emp="' + noEmpE + '" data-nombre="' + escapeHtml(emp.nombreCompleto || '') + '">'
                     +   '<td class="text-center font-weight-bold">' + escapeHtml(emp.noEmpleado || '') + '</td>'
                     +   '<td class="font-weight-bold">' + escapeHtml(emp.nombreCompleto || '') + '</td>'
                     +   '<td class="text-uppercase small text-muted">' + escapeHtml(emp.depto_base || 'General') + '</td>'
                     +   '<td><span class="badge badge-light border">' + escapeHtml(emp.puesto || '—') + '</span></td>'
                     +   '<td class="text-center">'
                     +     '<button type="button" class="btn btn-sm btn-outline-primary btn-equipo-revisar" data-no-emp="' + noEmpE + '" data-nombre="' + escapeHtml(emp.nombreCompleto || '') + '">'
                     +       '<i class="fas fa-search-plus mr-1"></i>Revisar'
                     +     '</button>'
                     +   '</td>'
                     + '</tr>';
            });
            $('#bodyEquipoExpediente').html(html);

            dtTablaEquipo = $('#tablaEquipoExpediente').DataTable({
                pageLength: 10,
                lengthMenu: [10, 25, 50],
                order: [[1, 'asc']],
                language: { url: 'https://cdn.datatables.net/plug-ins/1.13.6/i18n/es-ES.json' }
            });
        }

        // Delegación: click en "Revisar" abre el modal de detalle del subordinado.
        $(document).on('click', '.btn-equipo-revisar', function() {
            var $b = $(this);
            abrirModalDetalleSubordinado(parseInt($b.data('no-emp'), 10), $b.data('nombre'));
        });

        // Modal de detalle por subordinado: carga matriz + arma firmas según rol.
        function abrirModalDetalleSubordinado(noEmpE, nombreCompleto) {
            $('#tituloDetalleColaborador').text(noEmpE + ' · ' + nombreCompleto);
            var $body = $('#bodyDetalleExpedienteJefe');
            $body.html('<tr><td colspan="5" class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Cargando matriz...</td></tr>');
            $('#modalDetalleExpedienteJefe').modal('show');

            // Necesitamos saber el rol de la sesión respecto a ESTE empleado para
            // decidir qué columna de firma activar. Reusamos el cache de personal.
            var noEmpSesion = parseInt(getCookie('noEmpleadoL'), 10) || 0;
            var emp = (personalCache || []).find(function(e){ return parseInt(e.noEmpleado, 10) === noEmpE; }) || null;
            var columnaFirma = detectarColumnaFirma(emp, noEmpSesion);

            $.ajax({
                url: EXPEDIENTE_URL, type: 'POST', dataType: 'json',
                data: { action: 'obtener_expediente', id_usuario: noEmpE }
            }).done(function(matriz) {
                if (!matriz || matriz.status !== 'success') {
                    $body.html('<tr><td colspan="5" class="text-center text-danger py-4">No se pudo cargar la matriz.</td></tr>');
                    return;
                }
                renderDetalleSubordinado(matriz.data || [], columnaFirma, noEmpE, nombreCompleto);
            }).fail(function(){
                $body.html('<tr><td colspan="5" class="text-center text-danger py-4">Error de red.</td></tr>');
            });
        }

        // Determina qué columna de firma puede asentar la sesión para ESTE empleado:
        // - noEmp 403 → val_rrhh   (super)
        // - noEmp 5   → val_calidad (super)
        // - sesión == jefe admin del empleado     → val_jefe_admin
        // - sesión en jefes técnicos del empleado → val_jefe_tecnico
        // - otro caso → null (solo lectura)
        function detectarColumnaFirma(emp, noEmpSesion) {
            if (noEmpSesion === NOEMP_RRHH)    return 'val_rrhh';
            if (noEmpSesion === NOEMP_CALIDAD) return 'val_calidad';
            if (!emp) return null;
            if (emp.id_jefe_directo && parseInt(emp.id_jefe_directo, 10) === noEmpSesion) return 'val_jefe_admin';
            var listaTec = (emp.id_jefes_tecnicos || '').toString().split(',')
                             .map(function(s){ return parseInt(s, 10); })
                             .filter(function(n){ return !isNaN(n); });
            if (listaTec.indexOf(noEmpSesion) >= 0) return 'val_jefe_tecnico';
            return null;
        }

        function renderDetalleSubordinado(lista, columnaFirma, noEmpE, nombreCompleto) {
            var $body = $('#bodyDetalleExpedienteJefe');
            if (!lista.length) {
                $body.html('<tr><td colspan="5" class="text-center text-muted py-4">Sin requisitos configurados.</td></tr>');
                return;
            }
            var html = '';
            lista.forEach(function(req) {
                var badge = renderBadgeEstatusExp(req.estatus_general);
                var firmas = renderBadgesFirmas(req);
                var accion = renderAccionDictamen(req, columnaFirma, noEmpE, nombreCompleto);
                html += '<tr' + (req.subido ? '' : ' class="exp-row-pending"') + '>'
                     +   '<td><div class="exp-req-nombre">' + escapeHtml(req.nombre_tipo || '') + '</div></td>'
                     +   '<td class="small text-uppercase text-muted">' + escapeHtml(req.nombre_depto || 'Universal') + '</td>'
                     +   '<td class="text-center">' + badge + '</td>'
                     +   '<td class="text-center">' + firmas + '</td>'
                     +   '<td class="text-center">' + accion + '</td>'
                     + '</tr>';
            });
            $body.html(html);
        }

        function renderBadgesFirmas(req) {
            function cls(v) {
                v = parseInt(v, 10);
                if (v === 1 || v === 3) return 'badge-success';
                if (v === 2)            return 'badge-danger';
                return 'badge-light border';
            }
            return '<span class="badge ' + cls(req.val_jefe_admin)    + ' px-2 py-1 mr-1" title="Jefe Admin">A</span>'
                 + '<span class="badge ' + cls(req.val_jefe_tecnico)  + ' px-2 py-1 mr-1" title="Jefe Técnico">T</span>'
                 + '<span class="badge ' + cls(req.val_calidad)       + ' px-2 py-1 mr-1" title="Calidad">C</span>'
                 + '<span class="badge ' + cls(req.val_rrhh)          + ' px-2 py-1" title="RRHH">R</span>';
        }

        function renderAccionDictamen(req, columnaFirma, noEmpE, nombreCompleto) {
            var hayArchivo = req.subido || req.archivo_url;
            if (!hayArchivo) {
                return '<span class="text-muted small"><i class="fas fa-exclamation-triangle mr-1"></i>Faltante</span>';
            }
            var url = (req.archivo_url || '');
            if (url && url.indexOf('http') !== 0 && url.indexOf('../') !== 0) {
                url = EXPEDIENTE_BASE_ARCHIVOS + url;
            }
            var idDoc = req.id_documento_real || req.id || 0;
            var pdf = '<a href="' + escapeHtml(url) + '" target="_blank" class="btn btn-sm btn-outline-info"><i class="fas fa-file-pdf"></i></a>';

            if (!columnaFirma || !idDoc) return pdf; // sin permiso de firma → solo PDF

            var attrs = ' data-id-doc="' + idDoc + '"'
                      + ' data-columna="' + escapeHtml(columnaFirma) + '"'
                      + ' data-no-emp="' + noEmpE + '"'
                      + ' data-nombre="' + escapeHtml(nombreCompleto) + '"';

            var aprobar  = '<button type="button" class="btn btn-sm btn-outline-success btn-firmar"' + attrs + ' data-voto="1" title="Aprobar"><i class="fas fa-check"></i></button>';
            var rechazar = '<button type="button" class="btn btn-sm btn-outline-danger btn-firmar"'  + attrs + ' data-voto="2" title="Rechazar"><i class="fas fa-times"></i></button>';
            return '<div class="d-inline-flex" style="gap:.25rem;">' + pdf + aprobar + rechazar + '</div>';
        }

        // Delegación: click en aprobar/rechazar dispara la firma.
        $(document).on('click', '.btn-firmar', function() {
            var $b = $(this);
            var idDoc = parseInt($b.data('id-doc'), 10);
            var columna = $b.data('columna');
            var voto = parseInt($b.data('voto'), 10); // 1 aprobar · 2 rechazar
            var noEmpE = parseInt($b.data('no-emp'), 10);
            var nombre = $b.data('nombre');
            var pregunta = voto === 1 ? '¿Aprobar este documento?' : '¿Rechazar este documento?';

            Swal.fire({
                title: pregunta,
                icon: voto === 1 ? 'question' : 'warning',
                showCancelButton: true,
                confirmButtonText: voto === 1 ? 'Sí, aprobar' : 'Sí, rechazar',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: voto === 1 ? '#1cc88a' : '#e74a3b'
            }).then(function(r) {
                if (!r.isConfirmed) return;
                $.ajax({
                    url: EXPEDIENTE_FIRMA_URL,
                    type: 'POST',
                    dataType: 'json',
                    data: {
                        action: 'procesar_firma_documento',
                        id_documento: idDoc,
                        columna_firma: columna,
                        estado_firma: voto
                    }
                }).done(function(res) {
                    if (res && res.status === 'success') {
                        Swal.fire('Dictamen guardado', '', 'success');
                        abrirModalDetalleSubordinado(noEmpE, nombre); // refresca modal
                    } else {
                        Swal.fire('Error', (res && res.message) || 'No se pudo asentar la firma.', 'error');
                    }
                }).fail(function() {
                    Swal.fire('Error', 'No se pudo contactar al servidor.', 'error');
                });
            });
        });

        function renderExpediente(lista) {
            var $body = $('#bodyExpediente');
            if (!lista.length) {
                $body.html('<tr><td colspan="3" class="text-center text-muted py-4">No hay requisitos configurados para tu puesto/área.</td></tr>');
                $('#expedienteOk').text(0);
                $('#expedienteTotal').text(0);
                actualizarSemaforoExpediente(0, 0);
                return;
            }

            var ok = 0;
            var html = '';
            lista.forEach(function(req) {
                if (req.estatus_general === 'Aprobado') ok++;

                var nombre = escapeHtml(req.nombre_tipo || '');
                // Cuando es "Por Alcance" mostramos el área como subtítulo (compensa la
                // columna omitida "Laboratorio / Área").
                var sub = (req.tipo_alcance === 'Por Alcance' && req.nombre_depto)
                    ? '<div class="exp-subarea"><i class="fas fa-microscope mr-1"></i>' + escapeHtml(req.nombre_depto) + '</div>'
                    : '';

                var badge = renderBadgeEstatusExp(req.estatus_general);
                var accion = renderAccionExp(req);

                html += '<tr' + (req.subido ? '' : ' class="exp-row-pending"') + '>'
                     +   '<td><div class="exp-req-nombre">' + nombre + '</div>' + sub + '</td>'
                     +   '<td class="text-center">' + badge + '</td>'
                     +   '<td class="text-center">' + accion + '</td>'
                     + '</tr>';
            });

            $body.html(html);
            $('#expedienteOk').text(ok);
            $('#expedienteTotal').text(lista.length);
            actualizarSemaforoExpediente(ok, lista.length);
        }

        function renderBadgeEstatusExp(estatus) {
            switch (estatus) {
                case 'Aprobado':    return '<span class="badge badge-success px-2 py-1">Aprobado</span>';
                case 'Rechazado':   return '<span class="badge badge-danger px-2 py-1">Rechazado</span>';
                case 'En Revisión': return '<span class="badge badge-warning px-2 py-1">En Revisión</span>';
                default:            return '<span class="badge badge-secondary px-2 py-1">Pendiente</span>';
            }
        }

        function renderAccionExp(req) {
            var attrs = ''
                + ' data-id-tipo="'   + escapeHtml(req.id_tipo) + '"'
                + ' data-nombre="'    + escapeHtml(req.nombre_tipo || '') + '"'
                + ' data-area="'      + escapeHtml(req.nombre_depto || 'Universal') + '"'
                + ' data-id-depto="'  + escapeHtml(req.id_depto == null ? '' : req.id_depto) + '"';

            // Si ya hay archivo subido: link "Ver PDF" (+ Reintentar si fue rechazado y le toca al empleado)
            if (req.subido) {
                var url = (req.archivo_url || '');
                if (url && url.indexOf('http') !== 0 && url.indexOf('../') !== 0) {
                    url = EXPEDIENTE_BASE_ARCHIVOS + url;
                }
                var btn = '<a href="' + escapeHtml(url) + '" target="_blank" class="btn btn-sm btn-outline-info"><i class="fas fa-file-pdf mr-1"></i>Ver PDF</a>';
                if (req.estatus_general === 'Rechazado' && req.subido_por === 'Empleado') {
                    btn += ' <button type="button" class="btn btn-sm btn-outline-warning btn-exp-subir"' + attrs + '><i class="fas fa-sync-alt"></i></button>';
                }
                return btn;
            }
            // Pendiente: si le toca al empleado, botón Subir; si no, "Carga por X"
            if (req.subido_por === 'Empleado') {
                return '<button type="button" class="btn btn-sm btn-outline-primary btn-exp-subir"' + attrs + '><i class="fas fa-upload mr-1"></i>Subir</button>';
            }
            return '<span class="text-muted small"><i class="fas fa-lock mr-1"></i>Carga por ' + escapeHtml(req.subido_por || 'Jefe') + '</span>';
        }

        // Delegación: cualquier botón .btn-exp-subir abre el modal con los datos del row.
        $(document).on('click', '.btn-exp-subir', function() {
            var $b = $(this);
            $('#expUpId_tipo').val($b.data('id-tipo'));
            var idDepto = $b.data('id-depto');
            $('#expUpId_depto').val((idDepto === '' || idDepto == null) ? '' : idDepto);
            $('#expUpNombreDoc').val($b.data('nombre') || '');
            $('#expUpNombreDepto').val($b.data('area') || 'Universal');
            $('#formSubirExpediente input[name="archivo_doc"]').val('');
            $('#modalSubirExpediente').modal('show');
        });

        // Submit del modal: envía al mismo endpoint que gestionPersonal
        $(document).on('submit', '#formSubirExpediente', function(e) {
            e.preventDefault();
            var noEmp = getCookie('noEmpleadoL') || '';
            if (!noEmp) {
                Swal.fire('Sesión', 'No hay sesión válida.', 'warning');
                return;
            }
            var fd = new FormData(this);
            fd.append('action', 'subir_documento_expediente');
            fd.append('id_usuario_destino', noEmp);
            fd.append('id_usuario_sesion', noEmp);

            $.ajax({
                url: EXPEDIENTE_URL,
                type: 'POST',
                data: fd,
                processData: false,
                contentType: false,
                dataType: 'json'
            }).done(function(res) {
                if (res && res.status === 'success') {
                    $('#modalSubirExpediente').modal('hide');
                    Swal.fire('¡Cargado!', 'El documento entró a revisión.', 'success');
                    expedienteCargado = false;
                    cargarMiExpediente();
                } else {
                    Swal.fire('Error', (res && res.message) || 'No se pudo cargar el documento.', 'error');
                }
            }).fail(function() {
                Swal.fire('Error', 'No se pudo contactar al servidor.', 'error');
            });
        });

        // Semáforo del tab Expediente: verde si todo aprobado, rojo si nada, amarillo si parcial.
        function actualizarSemaforoExpediente(ok, total) {
            var $dot = $('#statusTabExpediente').removeClass('is-green is-yellow is-red');
            if (total === 0) return;
            if (ok === total)      $dot.addClass('is-green');
            else if (ok === 0)     $dot.addClass('is-red');
            else                   $dot.addClass('is-yellow');
        }

        // ===== Cookies =====
        function getCookie(name) {
            const cookies = new URLSearchParams(document.cookie.replace(/; /g, '&'));
            return cookies.get(name) || undefined;
        }

        // ===== Mural / Tablero de avisos =====
        function subirMural(input) {
            if (!input.files || !input.files.length) return;
            var file = input.files[0];

            if (file.type !== 'application/pdf' || !/\.pdf$/i.test(file.name)) {
                Swal.fire('Archivo inválido', 'Solo se permiten archivos PDF.', 'warning');
                input.value = '';
                return;
            }
            if (file.size > 20 * 1024 * 1024) {
                Swal.fire('Archivo muy grande', 'El PDF no debe superar los 20 MB.', 'warning');
                input.value = '';
                return;
            }

            var fd = new FormData();
            fd.append('accion', 'subir_mural');
            fd.append('noEmpleado', getCookie('noEmpleadoL') || '');
            fd.append('mural', file);

            Swal.fire({
                title: 'Subiendo mural...',
                allowOutsideClick: false,
                didOpen: function() { Swal.showLoading(); }
            });

            $.ajax({
                url: 'acciones_inicio.php',
                type: 'POST',
                data: fd,
                processData: false,
                contentType: false,
                dataType: 'json'
            }).done(function(res) {
                if (res && res.success) {
                    // El botón "Mural del mes" de Mi Espacio apunta al PDF nuevo.
                    if (res.src) $('#btnMural').attr('href', res.src);
                    Swal.fire('¡Mural actualizado!', 'El nuevo PDF ya está visible para todos.', 'success');
                } else {
                    Swal.fire('Error', (res && res.message) || 'No se pudo actualizar el mural.', 'error');
                }
            }).fail(function() {
                Swal.fire('Error', 'No se pudo contactar al servidor.', 'error');
            }).always(function() {
                input.value = '';
            });
        }

        // ===== Tallas =====
        function registraTallas() {
            $.ajax({
                url: 'login.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'registraTallas',
                    talla: document.getElementById('talla').value,
                    noEmpleado: getCookie('noEmpleadoL')
                },
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: 'Éxito',
                            text: 'Talla actualizada correctamente.'
                        });
                        cargarTalla(getCookie('noEmpleadoL'));
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: 'No se pudo registrar la talla.'
                        });
                    }
                },
                error: function() {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'Ocurrió un error en la solicitud.'
                    });
                }
            });
        }

        function cargarTalla(noEmpleadoL) {
            $.ajax({
                url: 'login.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'validaTalla',
                    noEmpleado: noEmpleadoL
                },
                success: function(response) {
                    // La tarjeta está plegada: el encabezado dice la talla o "Pendiente".
                    var tiene = !!(response.success && response.exists && response.talla);
                    if (tiene) {
                        $('#alertTalla').hide();
                        $('#talla').val(response.talla);
                    } else {
                        $('#alertTalla').show();
                    }
                    $('#badgeTalla').prop('hidden', tiene);
                    $('#tallaActual').text(tiene ? response.talla : '');
                }
            });
        }

        // ===== Buzón de Sugerencias =====
        function BuzonSugerencias() {

            const form = document.getElementById('formbuzon');

            if(form.checkValidity()){
            $.ajax({
                url: 'login.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'buzon',
                    tipo: document.getElementById('tipo').value,
                    comentario: document.getElementById('comentario').value,
                    noEmpleado: getCookie('noEmpleadoL')
                },
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: 'Éxito',
                            text: 'Comentario enviado correctamente.'
                        });
                        $('#formbuzon')[0].reset();
                        $('#modalbuzon').modal('hide');
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: 'No se pudo enviar el comentario.'
                        });
                    }
                },
                error: function() {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'Ocurrió un error en la solicitud.'
                    });
                }
            });
            } else {
                form.reportValidity();
            }
        }

        // ===== Cursos =====
        function cargarCursosSeleccionados() {
            $.ajax({
                url: 'acciones_inicio.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'cargar_cursos',
                    noEmpleado: getCookie('noEmpleadoL')
                },
                success: function(response) {
                    if (response.success && response.cursos) {
                        response.cursos.forEach(function(cursoId) {
                            $('input[name="cursos[]"][value="' + cursoId.id_voto + '"]').prop('checked', true);
                            $('#formCursos').hide();
                            $('#cursosSeleccionados').append('<li>' + cursoId.id_voto + '</li>');
                        });
                    }
                }
            });
        }

        function guardarAsistenciaCurso() {
            var cursosSeleccionados = [];
            $('input[name="cursos[]"]:checked').each(function() {
                cursosSeleccionados.push($(this).val());
            });
            if (cursosSeleccionados.length === 0) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Atención',
                    text: 'Debes seleccionar al menos un curso.'
                });
                return;
            }
            $.ajax({
                url: 'acciones_inicio.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'guardar_asistencia',
                    cursos: cursosSeleccionados,
                    noEmpleado: getCookie('noEmpleadoL')
                },
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: 'Asistencia Guardada',
                            text: 'Tu asistencia a los cursos ha sido registrada correctamente.'
                        });
                        cargarCursosSeleccionados();
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: response.message || 'No se pudo registrar la asistencia.'
                        });
                    }
                }
            });
        }

        // ===== Ver tallas =====
        function VerTallas() {
            $.ajax({
                url: 'acciones_inicio.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'ver_tallas'
                },
                success: function(response) {
                    if (response.success && response.tallas) {
                        var tablaBody = $('#TotalTallas tbody');
                        tablaBody.empty();
                        response.tallas.forEach(function(t) {
                            tablaBody.append('<tr><td>' + t.noEmpleado + '-' + t.nombre + '</td><td>' + t.talla + '</td><td>' + t.sexo + '</td><td>' + t.fecha_captura + '</td></tr>');
                        });
                        $('#modalResultadosTallas').modal('show');
                    } else {
                        Swal.fire({
                            icon: 'info',
                            title: 'Sin tallas',
                            text: 'No se encontraron tallas en el sistema.'
                        });
                    }
                }
            });
        }

        function TotalTallas() {
            $.ajax({
                url: 'acciones_inicio.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'conteo_tallas'
                },
                success: function(response) {
                    if (response.success && response.tallas) {
                        var tablaBody = $('#TotalTallasRegistradas tbody');
                        tablaBody.empty();
                        response.tallas.forEach(function(t) {
                            tablaBody.append('<tr><td>' + t.talla + '</td><td>' + t.sexo + '</td><td>' + t.cantidad + '</td></tr>');
                        });
                        $('#modalResultadosTallas').modal('show');
                    }
                }
            });
        }

        // ===== Excel =====
        function descargarExcel(tablaId) {
            var tabla = document.getElementById(tablaId);
            var wb = XLSX.utils.book_new();
            var ws_data = [];
            for (var i = 0; i < tabla.rows.length; i++) {
                var row = [];
                for (var j = 0; j < tabla.rows[i].cells.length; j++) row.push(tabla.rows[i].cells[j].innerText);
                ws_data.push(row);
            }
            var ws = XLSX.utils.aoa_to_sheet(ws_data);
            XLSX.utils.book_append_sheet(wb, ws, tablaId);
            XLSX.writeFile(wb, tablaId + '.xlsx');
        }

        function verBuzon() {
            $.ajax({
                url: 'acciones_inicio.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'ver_buzon'
                },
                success: function(response) {
                    if (response.success && response.buzon) {
                        var tablaBody = $('#TablaSugerencias tbody');
                        tablaBody.empty();
                        response.buzon.forEach(function(b) {
                            tablaBody.append('<tr><td>' + b.noEmpleado + '-' + b.nombre + '</td><td>' + b.tipo + '</td><td>' + b.comentario + '</td><td>' + b.fecha_registro + '</td></tr>');
                        });
                        $('#modalbuzon').modal('hide');
                        $('#modalVerSugerencias').modal('show');
                    }
                }
            });
        }

        // ===== Cambiar contraseña =====
        function cambiarCont() {
            // Los required del HTML no aplican: el botón es type="button" con
            // onclick, no un submit, así que nunca corre la validación nativa.
            var actual = $('#contrasena_actual').val();
            var nueva = $('#nueva_contrasena').val();
            var confirmar = $('#confirmar_contrasena').val();

            if (!actual || !nueva || !confirmar) {
                Swal.fire({ title: 'Llena los tres campos para cambiar tu contraseña.', icon: 'warning' });
                return;
            }
            if (nueva !== confirmar) {
                Swal.fire({ title: 'Las contraseñas nuevas no coinciden.', icon: 'warning' });
                return;
            }
            if (nueva.length < 8) {
                Swal.fire({ title: 'La nueva contraseña debe tener al menos 8 caracteres.', icon: 'warning' });
                return;
            }

            $.ajax({
                url: 'cambiar_contrasena.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'CambiarPass',
                    contrasena_actual: actual,
                    nueva_contrasena: nueva,
                    confirmar_contrasena: confirmar
                },
                success: function(response) {
                    // Solo se cierra si de verdad se guardó; si hubo error, el
                    // modal se queda abierto para corregir sin reescribir todo.
                    if (response.status === 'success') {
                        $('#modalCambiarContrasena').modal('hide');
                        $('#contrasena_actual, #nueva_contrasena, #confirmar_contrasena').val('');
                    }
                    Swal.fire({
                        title: response.message,
                        icon: response.status,
                        draggable: true
                    });
                },
                error: function() {
                    Swal.fire({
                        title: "Vuelve a intentar, hubo un problema al actualizar la contraseña!",
                        icon: "warning"
                    });
                }
            });
        }

        // ===== Directorio =====
        var directorioCache = null;       // empleados (sin agentes) devueltos por el backend
        var agentesCache = [];            // cuentas con es_agente = 1 (sub-pestaña "Agentes")
        var directorioVista = [];         // subset visible (filtrado por buscador o no)
        var directorioPagina = 1;
        var DIR_PAGE_SIZE = 10;

        function dirIniciales(nombre) {
            if (!nombre) return '?';
            var partes = String(nombre).trim().split(/\s+/);
            var ini = (partes[0] || '').charAt(0);
            if (partes.length > 1) ini += partes[1].charAt(0);
            return ini.toUpperCase();
        }

        function dirColor(nombre) {
            var paleta = ['#050D9E', '#1A6FB3', '#1F8A70', '#C97B0F', '#7E4FB3', '#2E8DA8', '#B23A48'];
            var s = String(nombre || '?');
            var h = 0;
            for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) >>> 0;
            return paleta[h % paleta.length];
        }

        function dirEscape(str) {
            return String(str == null ? '' : str)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function cargarDirectorio() {
            if (directorioCache !== null) return;
            $.post('../incidencias/getInfoLoginMaster.php', {
                accion: 'listarEmpleados',
                noEmpleado: 0,
                correo: ''
            }).done(function (resp) {
                try {
                    var data = typeof resp === 'string' ? JSON.parse(resp) : resp;
                    if (data && data.status === 'success' && Array.isArray(data.info)) {
                        // Los agentes (tipo_usr = 'AGENTE') no salen entre los empleados.
                        directorioCache = data.info.filter(function (e) { return String(e.es_agente) !== '1'; });
                        agentesCache    = data.info.filter(function (e) { return String(e.es_agente) === '1'; });
                        renderDirectorio(directorioCache);
                        pintarAgentes(agentesCache);
                    } else {
                        directorioCache = [];
                        $('#directorioGrid').html('<div class="col-12 empty-state">No hay empleados activos para mostrar.</div>');
                        pintarAgentes([]);
                    }
                } catch (e) {
                    $('#directorioGrid, #agentesGrid').html('<div class="col-12 empty-state text-danger">Error al procesar el directorio.</div>');
                }
            }).fail(function () {
                $('#directorioGrid, #agentesGrid').html('<div class="col-12 empty-state text-danger">No se pudo conectar al servidor.</div>');
            });
        }

        // Los agentes ya no tienen puesto en el catálogo: donde iría el puesto
        // (tarjeta y modal de detalle) se pone esta etiqueta.
        var DIR_AGENTE_ETIQUETA = '<span class="dir-agente-badge"><i class="fas fa-robot"></i> Agente IA</span>';

        // Agentes: la misma tarjeta que un empleado, sin paginación (son pocos)
        // ni botones de accesos a plantas. El clic abre el mismo modal de detalle.
        // Su correo y su teléfono no se muestran (ni en la tarjeta ni en el modal)
        // ni se buscan.
        function pintarAgentes(lista) {
            if (!lista.length) {
                $('#agentesGrid').html('<div class="col-12 empty-state">'
                    + (agentesCache.length ? 'No se encontraron resultados.' : 'Todavía no hay agentes registrados.')
                    + '</div>');
                return;
            }
            $('#agentesGrid').html(lista.map(function (e) {
                var ini    = dirIniciales(e.nombre);
                var col    = dirColor(e.nombre);
                var area   = e.area ? dirEscape(e.area) + ' ' : '';
                var avatar = e.foto
                    ? '<div class="dir-avatar has-photo" style="background-image:url(\'' + dirEscape(e.foto) + '\'); background-color:' + col + '">' + ini + '</div>'
                    : '<div class="dir-avatar" style="background:' + col + '"><i class="fas fa-robot"></i></div>';
                return '<div class="col-md-6 mb-3">'
                    +   '<div class="directorio-card" data-noemp="' + dirEscape(e.noEmpleado) + '">'
                    +     avatar
                    +     '<div class="dir-info">'
                    +       '<div class="dir-name">' + dirEscape(e.nombre || 'Sin nombre') + '</div>'
                    +       '<div class="dir-meta">' + area + DIR_AGENTE_ETIQUETA + '</div>'
                    +     '</div>'
                    +   '</div>'
                    + '</div>';
            }).join(''));
        }

        $(document).on('input', '#agentesBuscar', function () {
            var q = $(this).val().toLowerCase().trim();
            pintarAgentes(!q ? agentesCache : agentesCache.filter(function (e) {
                return (e.nombre || '').toLowerCase().indexOf(q) !== -1
                    || (e.area   || '').toLowerCase().indexOf(q) !== -1
                    || (e.puesto || '').toLowerCase().indexOf(q) !== -1;
            }));
        });

        function renderDirectorio(lista) {
            directorioVista = lista || [];
            directorioPagina = 1;
            pintarPaginaDirectorio();
        }

        function pintarPaginaDirectorio() {

            var noEmpleadoLog = <?php echo isset($_COOKIE['noEmpleadoL']) ? htmlspecialchars($_COOKIE['noEmpleadoL']) : '0000'; ?>; // refresca cookie de sesión
            var total = directorioVista.length;
            if (!total) {
                $('#directorioGrid').html('<div class="col-12 empty-state">No se encontraron resultados.</div>');
                $('#directorioPaginacion').empty();
                return;
            }
            var totalPaginas = Math.max(1, Math.ceil(total / DIR_PAGE_SIZE));
            if (directorioPagina > totalPaginas) directorioPagina = totalPaginas;
            if (directorioPagina < 1) directorioPagina = 1;
            var start = (directorioPagina - 1) * DIR_PAGE_SIZE;
            var end   = Math.min(start + DIR_PAGE_SIZE, total);
            
            var html = '';
            for (var i = start; i < end; i++) {
                var e = directorioVista[i];
                var ini = dirIniciales(e.nombre);
                var col = dirColor(e.nombre);
                var nombre = dirEscape(e.nombre || 'Sin nombre');
                var noEmp  = dirEscape(e.noEmpleado || '');
                var area   = dirEscape(e.area   || '—');
                var puesto = dirEscape(e.puesto || '—');
                var correo = dirEscape(e.correo || '');
                // Nombre de la nave (getInfoLoginMaster.php ya lo resuelve del catálogo)
                var nave   = dirEscape(e.nave || '');
                var avatar = e.foto
                    ? '<div class="dir-avatar has-photo" style="background-image:url(\'' + dirEscape(e.foto) + '\'); background-color:' + col + '">' + ini + '</div>'
                    : '<div class="dir-avatar" style="background:' + col + '">' + ini + '</div>';

                // Botón "Accesos Plantas" siempre visible; botón "+ Accesos Plantas" solo para ciertos noEmpleadoLog
                var botonVerPlantas = `<br><button type="button" class="btn btn-sm btn-outline-dark mt-2" onclick="event.stopPropagation(); verAccesosPlantas('${noEmp}', '${nombre}')"><i class="fas fa-building"></i> Accesos Plantas</button>`;

                var botonAccessoPlanta = '';
                if (noEmpleadoLog == 521 || noEmpleadoLog == 276 || noEmpleadoLog == 183 || noEmpleadoLog == 523 || noEmpleadoLog == 177 || noEmpleadoLog == 360 || noEmpleadoLog == 161 || noEmpleadoLog == 435) {
                    botonAccessoPlanta = `<br><button type="button" class="btn btn-sm btn-outline-primary mt-2" onclick="event.stopPropagation(); gestionarAccesosYDocumentos('${noEmp}', '${nombre}')">+ Accesos Plantas</button>`;
                }


                html += `
                    <div class="col-md-6 mb-3">
                        <div class="directorio-card" data-noemp="${dirEscape(e.noEmpleado)}">
                            ${avatar}
                            <div class="dir-info">
                                <div class="dir-name">${nombre} ${noEmp ? `<span class="dir-noemp">- noEmpleado: ${noEmp}</span>` : ''}</div>
                                <div class="dir-meta">${area} - ${puesto}</div>
                                ${nave ? `<div class="dir-meta"><i class="fas fa-map-marker-alt mr-1"></i>${nave}</div>` : ''}
                                ${correo ? `<span class="dir-mail">${correo}</span>` : ''}
                                ${botonVerPlantas}
                                ${botonAccessoPlanta}
                            </div>
                        </div>
                    </div>
                `;
            }
            $('#directorioGrid').html(html);

            var prevDisabled = directorioPagina === 1 ? 'disabled' : '';
            var nextDisabled = directorioPagina === totalPaginas ? 'disabled' : '';
            var ctrl = ''
                + '<div class="dir-pag-info">Mostrando ' + (start + 1) + '–' + end + ' de ' + total + '</div>'
                + '<div class="dir-pag-nav">'
                +   '<button type="button" class="btn btn-sm btn-outline-secondary" id="dirPagPrev" ' + prevDisabled + '>'
                +     '<i class="fas fa-chevron-left"></i>'
                +   '</button>'
                +   '<span class="dir-pag-actual">Página ' + directorioPagina + ' de ' + totalPaginas + '</span>'
                +   '<button type="button" class="btn btn-sm btn-outline-secondary" id="dirPagNext" ' + nextDisabled + '>'
                +     '<i class="fas fa-chevron-right"></i>'
                +   '</button>'
                + '</div>';
            $('#directorioPaginacion').html(ctrl);
        }

        function agregarAccesosPlantas(noEmpleado, nombre) {
            // 1. Consultar accesos actuales del empleado antes de abrir el modal
            $.ajax({
                url: 'acciones_inicio.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'obtener_accesos_plantas',
                    noEmpleado: noEmpleado
                },
                success: function(response) {
                    let listadoHtml = '';

                    if (response.success && response.accesos.length > 0) {
                        listadoHtml = `
                            <div class="mb-3 text-start">
                                <label class="form-label fw-bold small text-primary">Plantas ya asignadas:</label>
                                <div class="table-responsive" style="max-height: 150px; overflow-y: auto;">
                                    <table class="table table-sm table-bordered mb-0 align-middle">
                                        <thead class="table-light">
                                            <tr class="small">
                                                <th>Cliente</th>
                                                <th>Vigencia</th>
                                                <th class="text-center">Acción</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                        `;
                        response.accesos.forEach(acc => {
                            listadoHtml += `
                                <tr id="fila-existente-${acc.id}">
                                    <td class="small">${acc.cliente}</td>
                                    <td class="small">${acc.vigencia}</td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-outline-danger btn-sm py-0 px-1" onclick="eliminarAccesoExistente(${acc.id})">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                            `;
                        });
                        listadoHtml += `
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <hr class="my-3">
                        `;
                    } else {
                        listadoHtml = `
                            <div class="alert alert-light text-start py-2 small text-muted mb-3">
                                Este empleado no tiene plantas asignadas actualmente.
                            </div>
                            <hr class="my-3">
                        `;
                    }

                    // 2. Mostrar el SweetAlert con el listado + el formulario para agregar nuevos
                    Swal.fire({
                        title: 'Gestionar Accesos a Plantas',
                        html: `
                            <div class="text-start">
                                <p class="text-muted small mb-3">Empleado: <strong>${nombre} (${noEmpleado})</strong></p>
                                ${listadoHtml}
                                <label class="form-label fw-bold small text-success">Agregar nuevos accesos:</label>
                                <div id="contenedor-accesos">
                                    <div class="fila-acceso row g-2 mb-2">
                                        <div class="col-6">
                                            <input type="text" class="form-control form-control-sm cliente-input" placeholder="Ej. Planta Norte">
                                        </div>
                                        <div class="col-5">
                                            <input type="date" class="form-control form-control-sm vigencia-input">
                                        </div>
                                        <div class="col-1 d-flex align-items-end">
                                            <button type="button" class="btn btn-outline-danger btn-sm" disabled>
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-outline-success btn-sm mt-2 w-100" id="btn-agregar-fila">
                                    <i class="fas fa-plus"></i> Agregar otro cliente
                                </button>
                            </div>
                        `,
                        width: '650px',
                        showCancelButton: true,
                        confirmButtonText: 'Guardar',
                        cancelButtonText: 'Cerrar',
                        didOpen: () => {
                            const contenedor = document.getElementById('contenedor-accesos');
                            document.getElementById('btn-agregar-fila').addEventListener('click', () => {
                                const nuevaFila = document.createElement('div');
                                nuevaFila.className = 'fila-acceso row g-2 mb-2';
                                nuevaFila.innerHTML = `
                                    <div class="col-6">
                                        <input type="text" class="form-control form-control-sm cliente-input" placeholder="Ej. Planta Sur">
                                    </div>
                                    <div class="col-5">
                                        <input type="date" class="form-control form-control-sm vigencia-input">
                                    </div>
                                    <div class="col-1 d-flex align-items-center">
                                        <button type="button" class="btn btn-outline-danger btn-sm" onclick="this.closest('.fila-acceso').remove()">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </div>
                                `;
                                contenedor.appendChild(nuevaFila);
                            });
                        },
                        preConfirm: () => {
                            const filas = document.querySelectorAll('.fila-acceso');
                            const accesos = [];
                            let valido = true;

                            filas.forEach(fila => {
                                const cliente = fila.querySelector('.cliente-input').value.trim();
                                const vigencia = fila.querySelector('.vigencia-input').value;

                                // Si dejaron una fila vacía por completo, la ignoramos, pero si llenaron uno, exigimos ambos
                                if (cliente || vigencia) {
                                    if (!cliente || !vigencia) {
                                        valido = false;
                                    } else {
                                        accesos.push({ cliente: cliente, vigencia: vigencia });
                                    }
                                }
                            });

                            if (!valido) {
                                Swal.showValidationMessage('Asegúrate de completar tanto el cliente como la vigencia en las filas agregadas.');
                                return false;
                            }

                            return accesos;
                        }
                    }).then((result) => {
                        if (result.isConfirmed && result.value && result.value.length > 0) {
                            $.ajax({
                                url: 'acciones_inicio.php',
                                type: 'POST',
                                dataType: 'json',
                                data: {
                                    accion: 'agregar_accesos_plantas',
                                    noEmpleado: noEmpleado,
                                    accesos: result.value
                                },
                                success: function(response) {
                                    if (response.success) {
                                        Swal.fire('¡Éxito!', 'Los accesos se han guardado correctamente.', 'success');
                                    } else {
                                        Swal.fire('Error', response.message || 'No se pudieron guardar los accesos.', 'error');
                                    }
                                }
                            });
                        }
                    });
                }
            });
        }

function gestionarAccesosYDocumentos(noEmpleado, nombre) {
    
    // =====================================================================
    // VARIABLES DEL SEMÁFORO (DÍAS DE VIGENCIA)
    // Modifica estos números según las reglas de negocio que te soliciten.
    // =====================================================================
    const DIAS_ALERTA_AMARILLA = 30; // 30 días o menos para vencer -> Amarillo
    const DIAS_ALERTA_ROJA = 15;     // 15 días o menos (o ya vencido) -> Rojo
    // (Cualquier valor mayor a DIAS_ALERTA_AMARILLA se pintará Verde)

    // Sub-función para evaluar el color del semáforo según la fecha
    function evaluarSemaforo(fechaString) {
        if (!fechaString) return 'vacio';

        // Fecha de hoy limpia (sin horas)
        const hoy = new Date();
        hoy.setHours(0, 0, 0, 0);

        // Fecha del documento (se divide para evitar problemas de zona horaria de JS)
        const partes = fechaString.split('-');
        const fechaDoc = new Date(partes[0], partes[1] - 1, partes[2]);
        fechaDoc.setHours(0, 0, 0, 0);

        // Calcular la diferencia en días
        const diferenciaTiempo = fechaDoc.getTime() - hoy.getTime();
        const diferenciaDias = Math.ceil(diferenciaTiempo / (1000 * 3600 * 24));

        if (diferenciaDias <= DIAS_ALERTA_ROJA) {
            return 'rojo';
        } else if (diferenciaDias <= DIAS_ALERTA_AMARILLA) {
            return 'amarillo';
        } else {
            return 'verde';
        }
    }

    // 1. Consultar accesos y documentos actuales del empleado
    $.ajax({
        url: 'acciones_inicio.php',
        type: 'POST',
        dataType: 'json',
        data: {
            accion: 'obtener_accesos_y_documentos',
            noEmpleado: noEmpleado
        },
        success: function(response) {
            // --- CONSTRUIR HTML DE PLANTAS ---
            let listadoPlantasHtml = '';
            if (response.success && response.accesos && response.accesos.length > 0) {
                listadoPlantasHtml = `
                    <div class="mb-3 text-start">
                        <label class="form-label fw-bold small text-primary">Plantas ya asignadas:</label>
                        <div class="table-responsive" style="max-height: 150px; overflow-y: auto;">
                            <table class="table table-sm table-bordered mb-0 align-middle">
                                <thead class="table-light">
                                    <tr class="small">
                                        <th>Cliente</th>
                                        <th>Vigencia</th>
                                        <th class="text-center">Acción</th>
                                    </tr>
                                </thead>
                                <tbody>
                `;
                response.accesos.forEach(acc => {
                    listadoPlantasHtml += `
                        <tr id="fila-existente-${acc.id}">
                            <td class="small">${acc.cliente}</td>
                            <td class="small">${acc.vigencia}</td>
                            <td class="text-center">
                                <button type="button" class="btn btn-outline-danger btn-sm py-0 px-1" onclick="eliminarAccesoExistente(${acc.id})">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </td>
                        </tr>
                    `;
                });
                listadoPlantasHtml += `</tbody></table></div></div><hr class="my-3">`;
            } else {
                listadoPlantasHtml = `
                    <div class="alert alert-light text-start py-2 small text-muted mb-3">
                        Este empleado no tiene plantas asignadas actualmente.
                    </div><hr class="my-3">
                `;
            }

            // --- CONSTRUIR HTML DE DOCUMENTOS (CON SEMÁFORO) ---
            let listadoDocsHtml = '<div class="text-start" style="max-height: 300px; overflow-y: auto; overflow-x: hidden; padding-right: 5px;">';
            if (response.success && response.documentos && response.documentos.length > 0) {
                response.documentos.forEach(doc => {
                    let valorVigencia = doc.fecha_vigencia ? doc.fecha_vigencia : '';
                    let estadoSemaforo = evaluarSemaforo(valorVigencia);
                    
                    // Variables para aplicar estilos
                    let rowStyle = 'border-bottom: 1px solid #dee2e6;';
                    let iconClass = '<i class="far fa-circle text-secondary me-2"></i>';
                    let textClass = 'text-secondary';
                    let inputClass = '';

                    // Pintar de acuerdo al semáforo
                    if (estadoSemaforo === 'verde') {
                        rowStyle = 'background-color: #d4edda; border-left: 4px solid #198754; border-bottom: none;';
                        iconClass = '<i class="fas fa-check-circle text-success me-2"></i>';
                        textClass = 'text-success fw-bold';
                        inputClass = 'border-success text-success fw-bold';
                    } else if (estadoSemaforo === 'amarillo') {
                        rowStyle = 'background-color: #fff3cd; border-left: 4px solid #ffc107; border-bottom: none;';
                        iconClass = '<i class="fas fa-exclamation-triangle text-warning me-2"></i>';
                        textClass = 'text-warning fw-bold';
                        inputClass = 'border-warning text-warning fw-bold';
                    } else if (estadoSemaforo === 'rojo') {
                        rowStyle = 'background-color: #f8d7da; border-left: 4px solid #dc3545; border-bottom: none;';
                        iconClass = '<i class="fas fa-times-circle text-danger me-2"></i>';
                        textClass = 'text-danger fw-bold';
                        inputClass = 'border-danger text-danger fw-bold';
                    }

                    listadoDocsHtml += `
                        <div class="row g-2 mb-2 align-items-center fila-documento pb-2 pt-2 px-2 rounded" style="transition: all 0.3s ease; ${rowStyle}">
                            <div class="col-7 text-start small ${textClass} doc-texto">
                                <input type="hidden" class="doc-id" value="${doc.id_documento}">
                                ${iconClass}<span>${doc.nombre_documento}</span>
                            </div>
                            <div class="col-5">
                                <input type="date" class="form-control form-control-sm doc-vigencia ${inputClass}" value="${valorVigencia}">
                            </div>
                        </div>
                    `;
                });
            } else {
                listadoDocsHtml += '<p class="small text-muted">No hay documentos en el catálogo.</p>';
            }
            listadoDocsHtml += '</div>';

            // 2. Mostrar el SweetAlert con Pestañas
            Swal.fire({
                title: 'Gestión del Ingeniero',
                html: `
                    <p class="text-muted small mb-3">Empleado: <strong>${nombre} (${noEmpleado})</strong></p>
                    
                    <!-- PESTAÑAS (NAVEGACIÓN) -->
                    <ul class="nav nav-tabs mb-3" style="cursor: pointer;">
                        <li class="nav-item">
                            <a class="nav-link active" id="tab-btn-plantas">Accesos a Plantas</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" id="tab-btn-docs">Documentación</a>
                        </li>
                    </ul>

                    <!-- CONTENIDO DE LAS PESTAÑAS -->
                    <div id="tab-content-plantas">
                        ${listadoPlantasHtml}
                        <label class="form-label fw-bold small text-success text-start d-block">Agregar nuevos accesos:</label>
                        <div id="contenedor-accesos">
                            <div class="fila-acceso row g-2 mb-2">
                                <div class="col-6">
                                    <input type="text" class="form-control form-control-sm cliente-input" placeholder="Ej. Planta Norte">
                                </div>
                                <div class="col-5">
                                    <input type="date" class="form-control form-control-sm vigencia-input">
                                </div>
                                <div class="col-1 d-flex align-items-end">
                                    <button type="button" class="btn btn-outline-danger btn-sm" disabled>
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                        <button type="button" class="btn btn-outline-success btn-sm mt-2 w-100" id="btn-agregar-fila">
                            <i class="fas fa-plus"></i> Agregar otro cliente
                        </button>
                    </div>

                    <div id="tab-content-docs" style="display: none;">
                        <label class="form-label fw-bold small text-primary text-start d-block mb-3">Actualizar Vigencia de Documentos:</label>
                        ${listadoDocsHtml}
                    </div>
                `,
                width: '650px',
                showCancelButton: true,
                confirmButtonText: 'Guardar Cambios',
                cancelButtonText: 'Cerrar',
                didOpen: () => {
                    // Lógica para agregar filas de plantas
                    const contenedor = document.getElementById('contenedor-accesos');
                    document.getElementById('btn-agregar-fila').addEventListener('click', () => {
                        const nuevaFila = document.createElement('div');
                        nuevaFila.className = 'fila-acceso row g-2 mb-2';
                        nuevaFila.innerHTML = `
                            <div class="col-6">
                                <input type="text" class="form-control form-control-sm cliente-input" placeholder="Ej. Planta Sur">
                            </div>
                            <div class="col-5">
                                <input type="date" class="form-control form-control-sm vigencia-input">
                            </div>
                            <div class="col-1 d-flex align-items-center">
                                <button type="button" class="btn btn-outline-danger btn-sm" onclick="this.closest('.fila-acceso').remove()">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                        `;
                        contenedor.appendChild(nuevaFila);
                    });

                    // Cambio de pestañas
                    const btnPlantas = document.getElementById('tab-btn-plantas');
                    const btnDocs = document.getElementById('tab-btn-docs');
                    const contentPlantas = document.getElementById('tab-content-plantas');
                    const contentDocs = document.getElementById('tab-content-docs');

                    btnPlantas.addEventListener('click', () => {
                        btnPlantas.classList.add('active');
                        btnDocs.classList.remove('active');
                        contentPlantas.style.display = 'block';
                        contentDocs.style.display = 'none';
                    });

                    btnDocs.addEventListener('click', () => {
                        btnDocs.classList.add('active');
                        btnPlantas.classList.remove('active');
                        contentDocs.style.display = 'block';
                        contentPlantas.style.display = 'none';
                    });

                    // EVENTO: Pintar el semáforo en vivo cuando se cambia la fecha
                    const inputsDocs = document.querySelectorAll('.doc-vigencia');
                    inputsDocs.forEach(input => {
                        input.addEventListener('change', function() {
                            const fila = this.closest('.fila-documento');
                            const icono = fila.querySelector('i');
                            const textoContainer = fila.querySelector('.doc-texto');
                            const estadoSem = evaluarSemaforo(this.value);

                            // Limpiar estilos anteriores
                            fila.style.backgroundColor = 'transparent';
                            fila.style.borderLeft = 'none';
                            fila.style.borderBottom = '1px solid #dee2e6';
                            icono.className = 'far fa-circle text-secondary me-2';
                            textoContainer.className = 'col-7 text-start small text-secondary doc-texto';
                            this.className = 'form-control form-control-sm doc-vigencia';

                            // Aplicar nuevos estilos según el color
                            if (estadoSem === 'verde') {
                                fila.style.borderBottom = 'none';
                                fila.style.backgroundColor = '#d4edda';
                                fila.style.borderLeft = '4px solid #198754';
                                icono.className = 'fas fa-check-circle text-success me-2';
                                textoContainer.classList.add('text-success', 'fw-bold');
                                textoContainer.classList.remove('text-secondary');
                                this.classList.add('border-success', 'text-success', 'fw-bold');
                            } else if (estadoSem === 'amarillo') {
                                fila.style.borderBottom = 'none';
                                fila.style.backgroundColor = '#fff3cd';
                                fila.style.borderLeft = '4px solid #ffc107';
                                icono.className = 'fas fa-exclamation-triangle text-warning me-2';
                                textoContainer.classList.add('text-warning', 'fw-bold');
                                textoContainer.classList.remove('text-secondary');
                                this.classList.add('border-warning', 'text-warning', 'fw-bold');
                            } else if (estadoSem === 'rojo') {
                                fila.style.borderBottom = 'none';
                                fila.style.backgroundColor = '#f8d7da';
                                fila.style.borderLeft = '4px solid #dc3545';
                                icono.className = 'fas fa-times-circle text-danger me-2';
                                textoContainer.classList.add('text-danger', 'fw-bold');
                                textoContainer.classList.remove('text-secondary');
                                this.classList.add('border-danger', 'text-danger', 'fw-bold');
                            }
                        });
                    });
                },
                preConfirm: () => {
                    const filasPlantas = document.querySelectorAll('.fila-acceso');
                    const accesosNuevos = [];
                    let valido = true;

                    filasPlantas.forEach(fila => {
                        const cliente = fila.querySelector('.cliente-input').value.trim();
                        const vigencia = fila.querySelector('.vigencia-input').value;

                        if (cliente || vigencia) {
                            if (!cliente || !vigencia) {
                                valido = false;
                            } else {
                                accesosNuevos.push({ cliente: cliente, vigencia: vigencia });
                            }
                        }
                    });

                    if (!valido) {
                        Swal.showValidationMessage('Asegúrate de completar el cliente y la vigencia en las plantas agregadas.');
                        document.getElementById('tab-btn-plantas').click();
                        return false;
                    }

                    const filasDocs = document.querySelectorAll('.fila-documento');
                    const documentosActualizados = [];

                    filasDocs.forEach(fila => {
                        const idDoc = fila.querySelector('.doc-id').value;
                        const vigenciaDoc = fila.querySelector('.doc-vigencia').value;
                        
                        if (vigenciaDoc !== "") {
                            documentosActualizados.push({ id_documento: idDoc, fecha_vigencia: vigenciaDoc });
                        }
                    });

                    return {
                        accesos: accesosNuevos,
                        documentos: documentosActualizados
                    };
                }
            }).then((result) => {
                // Al guardar exitosamente
                if (result.isConfirmed && result.value) {
                    $.ajax({
                        url: 'acciones_inicio.php',
                        type: 'POST',
                        dataType: 'json',
                        data: {
                            accion: 'guardar_accesos_y_documentos',
                            noEmpleado: noEmpleado,
                            accesos: result.value.accesos,
                            documentos: result.value.documentos
                        },
                        success: function(response) {
                            if (response.success) {
                                // Alerta de éxito breve y reapertura del modal
                                Swal.fire({
                                    title: '¡Éxito!',
                                    text: 'La información se ha guardado correctamente.',
                                    icon: 'success',
                                    timer: 1500,
                                    showConfirmButton: false
                                }).then(() => {
                                    // REABRE EL MODAL AUTOMÁTICAMENTE
                                    gestionarAccesosYDocumentos(noEmpleado, nombre);
                                });
                            } else {
                                Swal.fire('Error', response.message || 'Hubo un problema al guardar.', 'error');
                            }
                        }
                    });
                }
            });
        }
    });
}

        function verAccesosPlantas(noEmpleado, nombre) {            
            $.ajax({
                url: 'acciones_inicio.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    accion: 'obtener_accesos_plantas',
                    noEmpleado: noEmpleado
                },
                success: function(response) {
                    let listadoHtml = '';

                    if (response.success && response.accesos.length > 0) {                         
                        listadoHtml = `
                            <div class="mb-1 text-start">                                
                                <div class="table-responsive" style="max-height: 150px; overflow-y: auto;">
                                    <table class="table table-sm table-bordered mb-0 align-middle">
                                        <thead class="table-light">
                                            <tr class="small">
                                                <th>Cliente</th>
                                                <th>Vigencia</th>                                                
                                            </tr>
                                        </thead>
                                        <tbody>
                        `;
                            response.accesos.forEach(acc => {
                                listadoHtml += `
                                    <tr id="fila-existente-${acc.id}">
                                        <td class="small">${acc.cliente}</td>
                                        <td class="small">${acc.vigencia}</td>                                    
                                    </tr>
                                `;
                            });
                        listadoHtml += `
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <hr class="my-2">
                        `;
                    } else {
                        listadoHtml = `
                            <div class="alert alert-light text-start py-2 small text-muted mb-1">
                                Este empleado no tiene plantas asignadas actualmente.
                            </div>
                            <hr class="my-3">
                        `;
                    }

                    Swal.fire({
                            title: 'Accesos a Plantas',
                            html: `
                                <div class="text-start">
                                    <p class="text-muted small mb-2"><strong>${nombre} (${noEmpleado})</strong></p>
                                    ${listadoHtml}
                                </div>
                            `,
                            width: '650px',
                            showCancelButton: true,
                            confirmButtonText: 'Cerrar',                            
                        });
                }
            });
        }


        // Función auxiliar para eliminar un acceso existente directamente desde la tabla del modal
        function eliminarAccesoExistente(idAcceso) {
            Swal.fire({
                title: '¿Eliminar este acceso?',
                text: 'Esta acción no se puede deshacer.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sí, eliminar',
                cancelButtonText: 'Cancelar'
            }).then((res) => {
                if (res.isConfirmed) {
                    $.ajax({
                        url: 'acciones_inicio.php',
                        type: 'POST',
                        dataType: 'json',
                        data: {
                            accion: 'eliminar_acceso_planta',
                            id: idAcceso
                        },
                        success: function(response) {
                            if (response.success) {
                                document.getElementById(`fila-existente-${idAcceso}`).remove();
                                Swal.mixin({toast: true, position: 'top-end', showConfirmButton: false, timer: 3000}).fire({
                                    icon: 'success',
                                    title: 'Acceso eliminado'
                                });
                            } else {
                                Swal.fire('Error', response.message, 'error');
                            }
                        }
                    });
                }
            });
        }

        let dtAccesosPlantas = null;

        function verAccesosPlanta() {
    $('#modalAccesosPlantas').modal('show');

    // Inicializar Select2
    $('.select2-filtro').select2({
        dropdownParent: $('#modalAccesosPlantas'),
        placeholder: 'Seleccionar...',
        allowClear: true,
        language: {
            noResults: function() { return "No se encontraron resultados"; }
        }
    });

    $.ajax({
        url: 'acciones_inicio.php',
        type: 'POST',
        dataType: 'json',
        data: {
            accion: 'obtener_todos_accesos_ingenieros'
        },
        success: function(response) {
            // Destruir instancias previas
            if ($.fn.DataTable.isDataTable('#TablaAccesosPlantas')) {
                $('#TablaAccesosPlantas').DataTable().destroy();
            }
            if ($.fn.DataTable.isDataTable('#TablaDocumentosGeneral')) {
                $('#TablaDocumentosGeneral').DataTable().destroy();
            }

            var bodyPlantas = $('#TablaAccesosPlantas tbody').empty();
            var bodyDocs = $('#TablaDocumentosGeneral tbody').empty();
            
            var selectArea = $('#filtroArea').empty().append('<option value="">-- Todas las Áreas --</option>');
            var selectCliente = $('#filtroCliente').empty().append('<option value="">-- Todos --</option>');
            
            let areasSet = new Set();
            let elementosSet = new Set();

            if (response.success && response.accesos.length > 0) {
                let hoy = new Date();
                hoy.setHours(0, 0, 0, 0);

                const DIAS_AMARILLO = 30; // De 30 a 16 días -> Amarillo
                const DIAS_ROJO = 15;     // 15 días o menos -> Rojo

                response.accesos.forEach(function(acc) {
                    let fechaParts = acc.vigencia.split('-');
                    let fechaVigencia = new Date(fechaParts[0], fechaParts[1] - 1, fechaParts[2]);
                    fechaVigencia.setHours(0, 0, 0, 0);
                    
                    let diferenciaMs = fechaVigencia - hoy;
                    let diasRestantes = Math.ceil(diferenciaMs / (1000 * 60 * 60 * 24));

                    let estatus = 'Vigente';
                    let badgeClass = 'bg-success text-white';
                    let filtroEstatus = 'Vigente'; // Variable oculta para que el filtro funcione perfecto

                    // Lógica del semáforo
                    if (diasRestantes < 0) {
                        estatus = 'Vencido';
                        filtroEstatus = 'Vencido';
                        badgeClass = 'bg-danger text-white';
                    } else if (diasRestantes <= DIAS_ROJO) {
                        estatus = 'Vence en ' + diasRestantes + ' días';
                        filtroEstatus = 'Por vencer'; // Para que el filtro "Por vencer" atrape estos también
                        badgeClass = 'bg-danger text-white';
                    } else if (diasRestantes <= DIAS_AMARILLO) {
                        estatus = 'Por vencer';
                        filtroEstatus = 'Por vencer';
                        badgeClass = 'bg-warning text-dark';
                    }

                    // Guardar para filtros Select2
                    if (acc.area) areasSet.add(acc.area);
                    if (acc.elemento) elementosSet.add(acc.elemento);

                    // Agregamos data-search para que los filtros ocultos de DataTables funcionen de forma exacta
                    let filaHTML = '<tr>' +
                        '<td class="font-weight-bold text-dark">' + acc.noEmpleado + '<br>' + acc.nombre + '</td>' +
                        '<td>' + acc.elemento + '</td>' +
                        '<td>' + acc.vigencia + '</td>' +
                        '<td>' + acc.area + '</td>' +
                        '<td class="text-center" data-search="' + filtroEstatus + '"><span class="badge ' + badgeClass + ' px-2 py-1">' + estatus + '</span></td>' +
                    '</tr>';

                    // Separar en la pestaña correspondiente
                    if (acc.tipo === 'Planta') {
                        bodyPlantas.append(filaHTML);
                    } else {
                        bodyDocs.append(filaHTML);
                    }
                });

                // Llenar selects
                areasSet.forEach(area => selectArea.append('<option value="' + area + '">' + area + '</option>'));
                elementosSet.forEach(elemento => selectCliente.append('<option value="' + elemento + '">' + elemento + '</option>'));
                
                // Disparamos el Select2 pero sin disparar el evento de búsqueda aún
                $('#filtroArea, #filtroCliente, #filtroEstatus').val('');
                $('.select2-filtro').trigger('change.select2');

                // Configuracion común para ambas tablas
                let dtConfig = {
                    language: { url: 'vendor/datatables/es-ES.json' },
                    pageLength: 10,
                    responsive: true,
                    order: [[2, 'asc']] // Ordenar por vigencia
                };

                // Inicializar ambas tablas
                let tablaPlantas = $('#TablaAccesosPlantas').DataTable(dtConfig);
                let tablaDocs = $('#TablaDocumentosGeneral').DataTable(dtConfig);

                // =========================================================
                // LÓGICA DE FILTROS: AQUÍ SE CONECTAN SELECT2 Y DATATABLES
                // =========================================================
                
                // Evento al cambiar cualquier Select2
                $('#filtroArea, #filtroCliente, #filtroEstatus').off('change').on('change', function() {
                    let valArea = $('#filtroArea').val();
                    let valCliente = $('#filtroCliente').val();
                    let valEstatus = $('#filtroEstatus').val();

                    // Aplicamos a ambas tablas. (Usamos regex para búsquedas exactas)
                    tablaPlantas.column(3).search(valArea ? '^' + $.fn.dataTable.util.escapeRegex(valArea) + '$' : '', true, false);
                    tablaDocs.column(3).search(valArea ? '^' + $.fn.dataTable.util.escapeRegex(valArea) + '$' : '', true, false);

                    tablaPlantas.column(1).search(valCliente ? '^' + $.fn.dataTable.util.escapeRegex(valCliente) + '$' : '', true, false);
                    tablaDocs.column(1).search(valCliente ? '^' + $.fn.dataTable.util.escapeRegex(valCliente) + '$' : '', true, false);

                    tablaPlantas.column(4).search(valEstatus ? '^' + $.fn.dataTable.util.escapeRegex(valEstatus) + '$' : '', true, false);
                    tablaDocs.column(4).search(valEstatus ? '^' + $.fn.dataTable.util.escapeRegex(valEstatus) + '$' : '', true, false);

                    // Redibujar tablas con los datos filtrados
                    tablaPlantas.draw();
                    tablaDocs.draw();
                });

                // Evento Botón Limpiar
                $('#btnLimpiarFiltros').off('click').on('click', function() {
                    $('#filtroArea, #filtroCliente, #filtroEstatus').val('').trigger('change.select2');
                    
                    tablaPlantas.search('').columns().search('').draw();
                    tablaDocs.search('').columns().search('').draw();
                });

                // FIX DATATABLES EN TABS: Ajustar el ancho de las columnas cuando cambias de pestaña
                $('a[data-toggle="tab"]').on('shown.bs.tab', function (e) {
                    $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust().responsive.recalc();
                });

            } else {
                bodyPlantas.html('<tr><td colspan="5" class="text-center text-muted">No hay accesos a plantas registrados.</td></tr>');
                bodyDocs.html('<tr><td colspan="5" class="text-center text-muted">No hay documentos registrados.</td></tr>');
            }
        }
    });
}

        $(document).on('click', '#dirPagPrev', function () {
            if (directorioPagina > 1) { directorioPagina--; pintarPaginaDirectorio(); }
        });
        $(document).on('click', '#dirPagNext', function () {
            directorioPagina++; pintarPaginaDirectorio();
        });

        function abrirModalDirectorio(noEmp) {
            if (!directorioCache) return;
            var emp = null;
            var todos = directorioCache.concat(agentesCache);    // la tarjeta puede ser de un agente
            for (var i = 0; i < todos.length; i++) {
                if (String(todos[i].noEmpleado) === String(noEmp)) { emp = todos[i]; break; }
            }
            if (!emp) return;
            var ini = dirIniciales(emp.nombre);
            var col = dirColor(emp.nombre);
            var $avatar = $('#modalDirAvatar').text(ini);
            if (emp.foto) {
                $avatar.addClass('has-photo')
                       .css({ 'background-color': col, 'background-image': "url('" + emp.foto + "')" });
            } else {
                $avatar.removeClass('has-photo')
                       .css({ 'background-color': col, 'background-image': 'none' });
            }
            $('#modalDirNombre').text(emp.nombre || '—');
            if (String(emp.es_agente) === '1') {
                $('#modalDirPuesto').html(DIR_AGENTE_ETIQUETA);
            } else {
                $('#modalDirPuesto').text(emp.puesto || '—');
            }
            $('#modalDirNoEmp').text(emp.noEmpleado || '—');
            $('#modalDirArea').text(emp.area || '—');
            $('#modalDirNave').text(emp.nave || '—');

            // Teléfono(s): viene ya formateado del backend ("4422908635 ext. 817 / 4423942739").
            $('#modalDirTel').text(emp.telefono || '—');

            // A los agentes no se les muestra ni el teléfono ni el correo (sólo a
            // los empleados). Inline con !important: las filas son .d-flex, que
            // le gana a .d-none.
            var esAgente = String(emp.es_agente) === '1';
            ['modalDirTelFila', 'modalDirCorreoFila'].forEach(function (id) {
                var fila = document.getElementById(id);
                if (esAgente) fila.style.setProperty('display', 'none', 'important');
                else fila.style.removeProperty('display');
            });
            if (emp.correo) {
                $('#modalDirCorreo').text(emp.correo).attr('href', 'mailto:' + emp.correo);
            } else {
                $('#modalDirCorreo').text('—').attr('href', '#');
            }

            // "Ver messbook como esta persona" (sólo existe para BI). No en tu
            // tarjeta, ni en la de quien ya estás viendo, ni en la de un agente.
            var noEmpTxt = String(emp.noEmpleado || '');
            $('#modalDirVerComo')
                .prop('hidden', esAgente || !noEmpTxt || noEmpTxt === VC_REAL || noEmpTxt === String(getCookie('noEmpleadoL') || ''))
                .prop('disabled', false)
                .data({ noemp: noEmpTxt, nombre: emp.nombre || '' });

            $('#modalDirectorio').modal('show');
        }

        $(document).on('click', '.directorio-card', function () {
            abrirModalDirectorio($(this).data('noemp'));
        });

        // "Ver messbook como esta persona" (js/vista_como.js). Se confirma antes:
        // la sesión cambia y lo que se haga queda a su nombre.
        $(document).on('click', '#modalDirVerComo', function () {
            var $boton = $(this);
            var noEmp  = $boton.data('noemp');
            Swal.fire({
                icon: 'warning',
                titleText: '¿Ver messbook como ' + ($boton.data('nombre') || 'esta persona') + '?',
                text: 'El portal se recarga con su sesión. Lo que hagas, aquí y en los sistemas a los que entres, '
                    + 'queda a su nombre. Para regresar usa «Volver a mi usuario» en el letrero de arriba.',
                showCancelButton: true,
                confirmButtonText: 'Sí, ver como esta persona',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#d39e00'
            }).then(function (r) {
                if (!r.isConfirmed) return;
                $boton.prop('disabled', true);
                vcEntrar(noEmp).then(function (ok) { if (!ok) $boton.prop('disabled', false); });
            });
        });

        $(document).on('input', '#directorioBuscar', function () {
            if (!directorioCache) return;
            var q = $(this).val().toLowerCase().trim();
            if (!q) { renderDirectorio(directorioCache); return; }
            var filtrado = directorioCache.filter(function (e) {
                return (e.nombre  || '').toLowerCase().indexOf(q) !== -1
                    || (e.area    || '').toLowerCase().indexOf(q) !== -1
                    || (e.nave    || '').toLowerCase().indexOf(q) !== -1
                    || (e.puesto  || '').toLowerCase().indexOf(q) !== -1
                    || (e.correo  || '').toLowerCase().indexOf(q) !== -1
                    || String(e.noEmpleado || '').indexOf(q) !== -1;
            });
            renderDirectorio(filtrado);
        });

        // Soltar el foco antes del cierre para evitar el warning de aria-hidden en Chrome.
        $('#modalDirectorio').on('hide.bs.modal', function () {
            if (document.activeElement) document.activeElement.blur();
        });

        // Carga lazy: la primera vez que se abre el tab.
        $(document).on('shown.bs.tab', '#tabDirectorio-tab', cargarDirectorio);
    </script>
    <?php if ($tieneAlbum): ?>
    <script>
    /* ═══════════════════════════ ÁLBUM DE FOTOS ═══════════════════════════
       Mismo muro que el de oktoberMESS (cliente.php). Sin librerías: sólo
       fetch/XHR contra acciones_album.php, que decide quién es quién. */
    (function () {
        'use strict';

        var ENDPOINT = 'acciones_album.php';
        var SIN_RED  = 'No se pudo contactar al servidor. Revisa tu conexión.';

        function $id(id) { return document.getElementById(id); }
        function esc(s) {
            return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }

        function pedir(accion, datos) {
            var fd = new FormData();
            fd.append('accion', accion);
            Object.keys(datos || {}).forEach(function (k) { fd.append(k, datos[k]); });
            return fetch(ENDPOINT, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); });
        }

        /** tipo: 'peligro' | 'exito' | 'info' | '' (limpia). */
        function aviso(tipo, texto) {
            var el = $id('albumAviso');
            el.className = 'alert small ' + ({ peligro: 'alert-danger', exito: 'alert-success', info: 'alert-info' }[tipo] || '');
            el.textContent = texto || '';
            el.hidden = !texto;
        }

        // `album`: el id_evento abierto, o null mientras se ven las portadas.
        // `albumes`: lo último que mandó el servidor para las portadas, por id.
        // `actual`: el álbum abierto como lo mandó el servidor (con sus `ventanas`).
        // `pidiendo`: hay una carga del muro en camino; evita pedirlo dos veces
        // cuando el botón de la tarjeta abre el álbum y luego la pestaña.
        // `concurso`: lo del concurso abierto que depende de quien mira (likes
        // que le quedan, si ya subió su foto) y sus periodos; null en los demás.
        // `fase`: la de su votación la última vez que se pintó (pintarConcurso).
        // `pendiente`: álbum que pidió abrir Mi Espacio antes de tener portadas.
        // `lote`: las fotos elegidas de una vez por quien administra los álbumes
        // (subirLote), cada una { k, archivo, mini, texto, estado, motivo, el }.
        // `loteSubiendo` / `loteDetener`: la subida en curso y si se pidió parar.
        // `loteMinis`: hay una miniatura haciéndose (se hacen de una en una).
        var fotos = { album: null, actual: null, albumes: {}, ids: {}, masNueva: null, masVieja: null, blob: null, previaUrl: null, sondeo: null, visor: null, cargadas: false, pidiendo: false, abierto: false, concurso: null, fase: null, pendiente: null, votando: false,
                      lote: [], loteSec: 0, loteSubiendo: false, loteDetener: false, loteMinis: false };

        // Los álbumes que todavía reciben fotos, con sus ventanas. En cada
        // momento a lo más uno está abierto (albumActivo): a ése sube el botón
        // de la tarjeta. Lo arma inicio.php con includes/album.php.
        var ALBUMES_SUBIDA = <?php echo json_encode($albumesSubida, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); ?>;

        // Ranking de los concursos: BI y RRHH (mbPuedeVerRanking). El servidor
        // lo vuelve a revisar en la acción `ranking`.
        var VER_RANKING = <?php echo $verRanking ? 'true' : 'false'; ?>;

        // Quien administra los álbumes (mbPuedeAdministrar) sube a cualquier
        // álbum, a cualquier hora, sin tope, varias a la vez y a nombre de otra
        // persona (decisión del 2026-12-02). El servidor lo vuelve a revisar en
        // foto_subir; aquí sólo se enseña la caja.
        var ADMIN_SUBE = <?php echo $adminAlbum ? 'true' : 'false'; ?>;
        var MI_NO      = <?php echo json_encode(isset($noEmpAlb) ? (string)$noEmpAlb : '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS); ?>;
        // "Subir a nombre de": etiqueta del datalist → { no, nombre }. null hasta
        // que se pide la lista (cargarPersonas), la del Directorio.
        var personas = null;

        /* ── Horario de subida ──────────────────────────────────────────────
           Las ventanas llegan del servidor como pares [inicio, fin) en segundos
           Unix (includes/album.php). Aquí sólo se decide qué enseñar; quien
           hace cumplir el horario es foto_subir. El reloj se corrige con la
           hora del servidor al cargar la página: un celular con la hora mal
           no debe ver la caja abierta cuando el servidor la va a rechazar. */
        var ZONA    = 'America/Mexico_City';
        var DESFASE = <?php echo time(); ?> * 1000 - Date.now();

        function ahoraSeg() { return Math.floor((Date.now() + DESFASE) / 1000); }
        function diaMx(ts)  { return new Date(ts * 1000).toLocaleDateString('en-CA', { timeZone: ZONA }); }   // AAAA-MM-DD
        function horaMx(ts) { return new Date(ts * 1000).toLocaleTimeString('es-MX', { timeZone: ZONA, hour: '2-digit', minute: '2-digit', hour12: false }); }

        /** "hoy a las 18:00", "mañana a las 12:00", "el viernes 9 de octubre a las 12:00". */
        function cuando(ts, ahora) {
            var hora = 'a las ' + horaMx(ts);
            if (diaMx(ts) === diaMx(ahora))         return 'hoy ' + hora;
            if (diaMx(ts) === diaMx(ahora + 86400)) return 'mañana ' + hora;
            return 'el ' + new Date(ts * 1000).toLocaleDateString('es-MX', { timeZone: ZONA, weekday: 'long', day: 'numeric', month: 'long' }).replace(',', '') + ' ' + hora;
        }

        /** { abierta, texto } del álbum `a` en este momento. El concurso tiene
            una sola ventana (su subida) y sus propias palabras; si las fotos
            las sube RRHH, quien no puede subir sólo ve las de los participantes. */
        function estadoSubida(a) {
            var v = (a && a.ventanas) || [], t = ahoraSeg(), i;
            var concurso = !!(a && a.concurso);
            var deRrhh = concurso && !!a.concurso.rrhh;
            var queSube = deRrhh ? 'las fotos de los participantes' : 'tu foto al concurso';
            if (!v.length) return { abierta: false, texto: concurso ? 'El concurso no recibe fotos.' : 'Este álbum no recibe fotos.' };
            if (deRrhh && !a.concurso.puede_subir) {
                return { abierta: false, texto: t < v[v.length - 1][1]
                    ? 'Recursos Humanos sube las fotos de los participantes. Tú sólo votas.'
                    : 'El concurso ya no recibe fotos.' };
            }
            for (i = 0; i < v.length; i++) {
                if (t >= v[i][0] && t < v[i][1]) {
                    // El día del evento la ventana dura más de un día: "hasta
                    // mañana a las 15:00" o "hasta el sábado 10 de octubre…".
                    var hasta = diaMx(v[i][1]) === diaMx(t) ? 'las ' + horaMx(v[i][1]) : cuando(v[i][1], t);
                    return { abierta: true, texto: (concurso ? 'Puedes subir ' + queSube + ' hasta ' : 'Puedes subir fotos hasta ') + hasta + '.' };
                }
            }
            for (i = 0; i < v.length; i++) {
                if (v[i][0] > t) {
                    return { abierta: false, texto: concurso
                        ? '¡Prepárate! Podrás subir ' + queSube + ' ' + cuando(v[i][0], t) + '.'
                        : (t < v[0][0]
                            ? '¡Prepara tu cámara! Podrás subir fotos a este álbum ' + cuando(v[i][0], t) + '.'
                            : 'La subida de fotos está en pausa. Se vuelve a abrir ' + cuando(v[i][0], t) + '.') };
                }
            }
            return { abierta: false, texto: concurso ? 'El concurso ya no recibe fotos.' : 'Este álbum ya no recibe fotos. Las fotos se siguen viendo.' };
        }

        /** El álbum que recibe fotos en este momento, o null. El concurso
            recibe aparte: nunca es éste (includes/album.php, mbAlbumActivo). */
        function albumActivo() {
            for (var i = 0; i < ALBUMES_SUBIDA.length; i++) {
                if (ALBUMES_SUBIDA[i].concurso) continue;
                if (estadoSubida(ALBUMES_SUBIDA[i]).abierta) return ALBUMES_SUBIDA[i];
            }
            return null;
        }

        /** Fase de la votación de un concurso: 'antes' | 'votando' | 'cerrada';
            null si no tiene votación. `c`: el estado del concurso (fotos.concurso). */
        function faseVotacion(c) {
            var v = c && c.votacion, t = ahoraSeg();
            if (!v) return null;
            return t < v[0] ? 'antes' : (t < v[1] ? 'votando' : 'cerrada');
        }
        /** Ya abrió la votación: la foto del concurso ya no se borra. */
        function votacionEmpezo(c) {
            var f = faseVotacion(c);
            return f === 'votando' || f === 'cerrada';
        }
        /** El estado del concurso si el álbum abierto es uno; null si no. */
        function concursoAbierto() {
            return fotos.actual && fotos.actual.concurso ? fotos.concurso : null;
        }

        /** Caja de subir, aviso de horario, marca en las portadas y botón de la
            tarjeta, según la hora. Se llama al cargar el muro, al cambiar la
            vista previa y cada 15 s, así todo cambia solo al abrir o cerrar una
            ventana (o al pasar de "Pruebas" al álbum del evento). */
        function pintarSubida() {
            var activo = albumActivo();
            var e = fotos.actual ? estadoSubida(fotos.actual) : null;
            var listo = !!e && fotos.cargadas;
            var concurso = concursoAbierto();
            // Quien administra sube siempre: foto_subir no le revisa horario ni topes.
            var abierta = !!e && (e.abierta || ADMIN_SUBE);
            // Concurso: 1 foto por persona. Si ya subió la suya, no hay caja
            // (a quien administra no le aplica a su nombre).
            var participa = !ADMIN_SUBE && !!(concurso && concurso.mi_foto);
            // Si éste no recibe pero otro sí, se manda para allá (y se dice
            // cuándo abre éste, p. ej. el álbum del evento antes de su día).
            // El concurso no: recibe aparte.
            var texto = e && !e.abierta && activo && activo.id !== fotos.album && !concurso
                ? 'Ahora las fotos se suben al álbum «' + activo.titulo + '». ' + e.texto
                : (e ? e.texto : '');
            if (participa && e && e.abierta) {
                texto = 'Ya participas con tu foto.' + (votacionEmpezo(concurso) ? '' : ' Si quieres cambiarla, ábrela y bórrala antes de que abra la votación.');
            }
            if (ADMIN_SUBE && texto) texto += ' Tú puedes subir a cualquier hora porque administras los álbumes.';
            $id('albumZona').hidden = !(listo && abierta && !fotos.blob && !fotos.lote.length && !participa);
            $id('albumHorario').hidden = !listo;
            $id('albumHorario').textContent = listo ? texto : '';
            $id('albumHorario').classList.toggle('es-abierta', listo && abierta && !participa);
            pintarAutor();

            Array.prototype.forEach.call($id('albumPortadas').querySelectorAll('[data-album]'), function (b) {
                b.classList.toggle('es-activa', !!activo && String(activo.id) === b.dataset.album);
            });

            // El de la tarjeta, sólo mientras algún álbum recibe fotos.
            if ($id('btnSubirFotos')) $id('btnSubirFotos').hidden = !activo;

            pintarConcurso();
        }

        /**
         * Barra del concurso: cuándo abre o cierra la votación y cuántos likes
         * le quedan a quien mira. También prende los corazones del muro
         * (.es-votando). Si la fase cambia con la página abierta (abre o cierra
         * la votación), recarga el muro: los conteos llegan del servidor sólo
         * cuando ya cerró.
         */
        function pintarConcurso() {
            var c = concursoAbierto();
            var fase = c && fotos.cargadas ? faseVotacion(c) : null;
            $id('albumConcurso').hidden = !fase;
            $id('albumMuro').classList.toggle('es-votando', fase === 'votando');
            $id('albumMuro').classList.toggle('sin-likes', fase === 'votando' && c.restantes === 0);
            if (!fase) { fotos.fase = null; return; }

            var t = ahoraSeg(), v = c.votacion, html;
            var uno = c.votos_max === 1;
            if (fase === 'antes') {
                html = '<i class="fas fa-heart"></i> La votación abre ' + esc(cuando(v[0], t)) + '. Cada quien tendrá <strong>'
                     + c.votos_max + (uno ? ' like' : ' likes') + '</strong>' + (c.rrhh ? '.' : ' para las fotos de los demás.');
            } else if (fase === 'votando') {
                var quedan = c.restantes === 0
                    ? (uno ? 'Ya diste tu like' : 'Ya diste tus <strong>' + c.votos_max + ' likes</strong>')
                    : (uno ? 'Tienes <strong>1 like</strong>' : (c.restantes === 1 ? 'Te queda' : 'Te quedan') + ' <strong>' + c.restantes + ' de ' + c.votos_max + ' likes</strong>');
                html = '<i class="fas fa-heart"></i> ' + quedan + '. La votación cierra ' + esc(cuando(v[1], t)) + '.'
                     + '<span class="album-concurso__ayuda">Toca el corazón de una foto para darle like y vuelve a tocarlo para quitárselo.'
                     + (c.rrhh ? '' : ' A la tuya no se le puede dar.') + '</span>';
            } else {
                html = '<i class="fas fa-trophy"></i> La votación cerró. Así quedaron los likes.';
            }
            $id('albumConcursoTexto').innerHTML = html;

            var cambio = fotos.fase !== null && fotos.fase !== fase;
            fotos.fase = fase;
            if (cambio) recargarMuro();
        }

        /** El mismo álbum, desde cero (p. ej. al cerrar la votación). */
        function recargarMuro() {
            var a = fotos.actual;
            if (!a) return;
            reiniciarMuro();
            fotos.album = a.id;
            fotos.actual = a;
            cargarFotos();
        }
        setInterval(function () { if (!document.hidden) pintarSubida(); }, 15000);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) pintarSubida(); });
        pintarSubida();   // el botón de la tarjeta, desde que carga la página

        function subtituloAlbum(a) {
            var total = a.total == null ? '' : a.total + (a.total === 1 ? ' foto' : ' fotos');
            return [a.fecha, total].filter(Boolean).join(' · ');
        }

        /** Portada: la foto más reciente del álbum, o un ícono si todavía no hay. */
        function portadaHtml(a) {
            return '<button class="album-portada" type="button" data-album="' + a.id + '">'
                + '<span class="album-portada__img">'
                + (a.portada ? '<img src="' + esc(a.portada) + '" alt="" loading="lazy">' : '<i class="far fa-images"></i>')
                + '</span>'
                + '<span class="album-portada__pie">'
                + '<span class="album-portada__info"><strong>' + esc(a.titulo) + '</strong>'
                + '<span>' + esc(subtituloAlbum(a)) + '</span></span>'
                + logoAlbumHtml(a)
                + '</span>'
                + '</button>';
        }

        /** Logo de oktoberMESS de la sede del álbum (includes/album.php,
            mbLogoAlbum). '' si el álbum no es de una sede. */
        function logoAlbumHtml(a) {
            return a.logo ? '<img class="album-logo" src="' + esc(a.logo) + '" alt="oktoberMESS 2026">' : '';
        }

        /** Pantalla 1. Se vuelve a pedir cada vez que se muestra: así el número
            de fotos y la portada están al día al regresar de un álbum. */
        function cargarAlbumes() {
            $id('albumListaCargando').hidden = false;
            pedir('albumes').then(function (d) {
                $id('albumListaCargando').hidden = true;
                if (fotos.album !== null) return;          // ya se abrió uno mientras cargaba
                if (!d.success) { aviso(d.sin_album ? 'info' : 'peligro', d.message); return; }
                fotos.albumes = {};
                d.albumes.forEach(function (a) { fotos.albumes[a.id] = a; });
                // Lo más fresco para el álbum activo y el botón de la tarjeta
                // (p. ej. tras cambiar un álbum en el modal de administración).
                ALBUMES_SUBIDA = d.albumes;
                $id('albumPortadas').innerHTML = d.albumes.map(portadaHtml).join('');
                pintarSubida();
                if (!d.albumes.length) aviso('info', 'Todavía no hay álbumes abiertos.');
                // Lo pidió Mi Espacio antes de que hubiera portadas (mb:abrir-album).
                var pendiente = fotos.pendiente && fotos.albumes[fotos.pendiente];
                fotos.pendiente = null;
                if (pendiente) abrirAlbum(pendiente);
            }).catch(function () { $id('albumListaCargando').hidden = true; aviso('peligro', SIN_RED); });
        }

        /** Deja el muro en blanco: al cambiar de álbum no puede quedar nada del anterior. */
        function reiniciarMuro() {
            detenerSondeo();
            limpiarPrevia();
            fotos.ids = {}; fotos.masNueva = null; fotos.masVieja = null; fotos.cargadas = false; fotos.pidiendo = false;
            $id('albumMuro').innerHTML = '';
            $id('albumMas').hidden = true;
            $id('albumVacio').hidden = true;
            $id('albumCargando').hidden = true;
            pintarSubida();
        }

        /** `a`: el álbum como viene en las portadas (o de ALBUMES_SUBIDA desde la tarjeta). */
        function abrirAlbum(a) {
            if (!a) return;
            aviso('', '');
            // El lote y el "a nombre de" son del álbum anterior.
            limpiarLote();
            if ($id('albumAutorBuscar')) $id('albumAutorBuscar').value = '';
            reiniciarMuro();
            fotos.album = a.id;
            fotos.actual = a;
            // Lo del concurso, hasta que llegue el del muro (cargarFotos).
            fotos.concurso = a.concurso || null;
            fotos.fase = null;
            $id('albumTitulo').textContent = a.titulo;
            $id('albumSubtitulo').textContent = subtituloAlbum(a);
            $id('albumLogo').innerHTML = logoAlbumHtml(a);
            // Concurso que sube RRHH: una foto por participante, con su nombre
            // en el texto (el servidor no la acepta sin él).
            var deRrhh = !!(a.concurso && a.concurso.rrhh);
            // Quien administra elige varias a la vez (ADMIN_SUBE, lote).
            var varias = ADMIN_SUBE;
            $id('albumZonaTitulo').textContent = deRrhh
                ? (varias ? 'Sube las fotos de los participantes' : 'Sube la foto de un participante')
                : (a.concurso
                    ? (varias ? 'Sube fotos al concurso' : 'Sube tu foto para el concurso')
                    : (varias ? 'Toma o elige fotos' : 'Toma o elige una foto'));
            $id('albumZonaAyuda').textContent  = varias
                ? (deRrhh
                    ? 'Puedes elegir varias: cada una lleva el nombre de su participante o equipo'
                    : (a.concurso
                        ? 'Puedes elegir varias. A tu nombre no tienen límite; a nombre de otra persona, una por persona'
                        : 'Puedes elegir varias a la vez. Se publican al instante y las ven todos los empleados'))
                : (deRrhh
                    ? 'Una foto por participante o equipo. Se publica al instante y la ven todos los empleados'
                    : (a.concurso
                        ? 'Una foto por persona. Se publica al instante y la ven todos los empleados'
                        : 'Se publica al instante y la ven todos los empleados'));
            $id('albumTexto').placeholder = deRrhh ? 'Nombre del participante o del equipo (obligatorio)' : 'Escribe algo sobre tu foto (opcional)';
            $id('albumLista').hidden = true;
            $id('albumDetalle').hidden = false;
            cargarFotos();
        }

        function volverALista() {
            limpiarLote();
            reiniciarMuro();
            fotos.album = null;
            fotos.actual = null;
            fotos.concurso = null;
            fotos.fase = null;
            pintarSubida();
            aviso('', '');
            $id('albumDetalle').hidden = true;
            $id('albumLista').hidden = false;
            cargarAlbumes();
        }

        // Foto que no carga (se borró el archivo del disco, se cayó la red…):
        // en vez del ícono roto del navegador, sólo un ícono: en la portada el
        // mismo que un álbum sin fotos. El evento `error` no burbujea: se
        // escucha en la fase de captura.
        function fotoRota(e) {
            var img = e.target;
            if (img.tagName !== 'IMG') return;
            var sin = document.createElement('span');
            sin.className = 'album-sin-foto';
            sin.innerHTML = '<i class="far ' + (this.id === 'albumPortadas' ? 'fa-images' : 'fa-image') + '" aria-hidden="true"></i>';
            img.replaceWith(sin);
        }
        $id('albumPortadas').addEventListener('error', fotoRota, true);
        $id('albumMuro').addEventListener('error', fotoRota, true);

        $id('albumPortadas').addEventListener('click', function (e) {
            var b = e.target.closest('[data-album]');
            if (b) abrirAlbum(fotos.albumes[b.dataset.album]);
        });
        $id('albumVolver').addEventListener('click', function () { if (dejarLote()) volverALista(); });

        // Botón de la tarjeta de usuario (sólo se ve si algún álbum recibe
        // fotos): abre el álbum activo y el selector de foto en el MISMO toque.
        // iOS no deja abrirlo después de una espera, así que nada de pedir al
        // servidor antes. Si justo cerró la ventana, no hace nada: el próximo
        // pintarSubida lo esconde.
        if ($id('btnSubirFotos')) {
            $id('btnSubirFotos').addEventListener('click', function () {
                var a = albumActivo();
                if (!a) { pintarSubida(); return; }
                // Si ese álbum ya está abierto no se reinicia: se perdería la
                // vista previa o la página de fotos ya cargadas.
                if (fotos.album !== a.id) {
                    if (!dejarLote()) return;
                    abrirAlbum(fotos.albumes[a.id] || a);
                }
                $('#tabAlbum-tab').tab('show');
                // En móvil el perfil va encima de las pestañas: bajar a ellas.
                $id('mainTabs').scrollIntoView({ behavior: 'smooth', block: 'start' });
                if (!fotos.blob) $id('albumArchivo').click();
            });
        }

        function fotoHtml(f) {
            // Las propias llevan marca: en un muro de cientos de fotos, "Tú"
            // en letra chica al pie no basta para encontrarlas. Las de los
            // invitados (oktoberMESS) también, y ésas aquí sólo se ven.
            var foto = '<button class="album-foto' + (f.mia ? ' es-mia' : '') + (f.invitado ? ' es-invitado' : '') + '" type="button" data-foto="' + esc(f.clave) + '">'
                + '<img src="' + esc(f.url) + '" alt="Foto de ' + esc(f.autor) + '" loading="lazy">'
                + (f.mia ? '<span class="album-foto__mia"><i class="fas fa-user"></i> Tuya</span>' : '')
                + (f.invitado ? '<span class="album-foto__invitado"><i class="fas fa-glass-cheers"></i> Invitado</span>' : '')
                // Concurso con la votación cerrada: los likes que juntó.
                + (f.votos != null ? '<span class="album-foto__votos"><i class="fas fa-heart"></i> ' + f.votos + '</span>' : '')
                // El texto del post, en una línea; completo se lee en el visor.
                + '<span class="album-foto__autor">'
                + (f.texto ? '<span class="album-foto__texto">' + esc(f.texto) + '</span>' : '')
                + (f.mia ? 'Tú' : esc(f.autor)) + ' · ' + esc(f.hora) + '</span>'
                + '</button>';
            if (!concursoAbierto()) return foto;
            // Concurso: el corazón va JUNTO a la foto, no adentro (un botón no
            // puede llevar otro). Se ve sólo con la votación abierta (CSS,
            // .album-muro.es-votando) y nunca en la propia.
            return '<div class="album-foto-caja">' + foto + (f.mia || f.origen !== 'MB' ? '' : likeHtml(f)) + '</div>';
        }

        /** Corazón del concurso sobre una foto del muro. */
        function likeHtml(f) {
            return '<button class="album-like' + (f.votado ? ' es-votado' : '') + '" type="button" data-like="' + esc(f.clave) + '"'
                + ' aria-pressed="' + (f.votado ? 'true' : 'false') + '" aria-label="' + (f.votado ? 'Quitar el like a la foto de ' : 'Dar like a la foto de ') + esc(f.autor) + '">'
                + '<i class="' + (f.votado ? 'fas' : 'far') + ' fa-heart"></i></button>';
        }

        /** Vuelve a pintar el like de `f` en el muro y, si está abierta, en el visor. */
        function pintarLike(f) {
            var b = $id('albumMuro').querySelector('[data-like="' + f.clave + '"]');
            if (b) b.outerHTML = likeHtml(f);
            if (fotos.visor === f) pintarLikeVisor(f);
        }

        /** Lo que responde el servidor a un like: dentro del visor si está
            abierto (lo tapa todo, también el aviso del muro); si no, en un
            SweetAlert, porque el aviso del muro puede quedar fuera de la vista. */
        function avisoLike(texto) {
            if (!$id('albumVisor').hidden) {
                $id('albumVisorNota').textContent = texto;
                $id('albumVisorNota').hidden = false;
            } else if (window.Swal) {
                Swal.fire({ icon: 'info', title: texto });
            } else {
                aviso('peligro', texto);
            }
        }

        /**
         * Da o quita el like de `f`, lo contrario de lo que tiene. Las reglas
         * (cuántos por persona, no a la propia, sólo con la votación abierta) las hace
         * cumplir el servidor (acción voto); aquí sólo se pinta lo que responde.
         * Uno a la vez: mientras va uno, los demás toques no hacen nada.
         */
        function votar(f) {
            if (!f || fotos.votando) return;
            var album = fotos.album, dar = !f.votado;
            fotos.votando = true;
            $id('albumMuro').classList.add('es-pidiendo');
            pedir('voto', { album: album, id: f.id, origen: f.origen, dar: dar ? 1 : 0 }).then(function (d) {
                fotos.votando = false;
                $id('albumMuro').classList.remove('es-pidiendo');
                if (album !== fotos.album) return;
                if (fotos.concurso && typeof d.restantes === 'number') fotos.concurso.restantes = d.restantes;
                if (d.success) {
                    f.votado = !!d.votado;
                    pintarLike(f);
                } else {
                    avisoLike(d.message);
                    if (fotos.visor === f) pintarLikeVisor(f);
                }
                pintarSubida();
            }).catch(function () {
                fotos.votando = false;
                $id('albumMuro').classList.remove('es-pidiendo');
                avisoLike(SIN_RED);
            });
        }

        /*
         * Posición en el muro: la tupla [fecha, origen, id] que manda el
         * servidor, en el mismo orden que su ORDER BY. Los ids solos no sirven:
         * las fotos vienen de dos tablas (empleados 'MB', invitados 'OKT').
         * La fecha llega como 'AAAA-MM-DD hh:mm:ss', que se compara bien como texto.
         */
        function compararCursor(a, b) {
            for (var i = 0; i < 3; i++) {
                if (a[i] < b[i]) return -1;
                if (a[i] > b[i]) return 1;
            }
            return 0;
        }
        function cursorDatos(prefijo, c) {
            var datos = {};
            if (c) { datos[prefijo + '_fecha'] = c[0]; datos[prefijo + '_origen'] = c[1]; datos[prefijo + '_id'] = c[2]; }
            return datos;
        }
        /** Mueve las orillas con lo que dijo el servidor, nunca con la foto que
            acaba de subir uno mismo: si no, las que otros publicaron justo antes
            quedarían atrás del cursor y ningún sondeo las traería. */
        function moverOrillas(d) {
            if (d.mas_nueva && (!fotos.masNueva || compararCursor(d.mas_nueva, fotos.masNueva) > 0)) fotos.masNueva = d.mas_nueva;
            if (d.mas_vieja && (!fotos.masVieja || compararCursor(d.mas_vieja, fotos.masVieja) < 0)) fotos.masVieja = d.mas_vieja;
        }

        /** Agrega fotos al muro sin repetir. `arriba`: las nuevas van al principio. */
        function agregarFotos(lista, arriba) {
            var nuevas = lista.filter(function (f) { return !fotos.ids[f.clave]; });
            nuevas.forEach(function (f) { fotos.ids[f.clave] = f; });
            $id('albumMuro').insertAdjacentHTML(arriba ? 'afterbegin' : 'beforeend', nuevas.map(fotoHtml).join(''));
            $id('albumVacio').hidden = Object.keys(fotos.ids).length > 0;
        }

        /** Datos de una petición del muro: siempre llevan el álbum abierto. */
        function datosMuro(extra) {
            var datos = extra || {};
            datos.album = fotos.album;
            return datos;
        }

        // Cada respuesta se compara contra el álbum con que se pidió: si en el
        // camino se cambió de álbum, se descarta en vez de mezclar fotos.
        function cargarFotos() {
            var album = fotos.album;
            fotos.pidiendo = true;
            $id('albumCargando').hidden = false;
            pedir('fotos', datosMuro()).then(function (d) {
                if (album !== fotos.album) return;
                fotos.pidiendo = false;
                $id('albumCargando').hidden = true;
                if (!d.success) { aviso(d.sin_album ? 'info' : 'peligro', d.message); return; }
                if (d.concurso) fotos.concurso = d.concurso;
                fotos.cargadas = true;
                pintarSubida();
                moverOrillas(d);
                agregarFotos(d.fotos, false);
                $id('albumMas').hidden = !d.hay_mas;
                iniciarSondeo();
            }).catch(function () {
                if (album !== fotos.album) return;
                fotos.pidiendo = false;
                $id('albumCargando').hidden = true;
                aviso('peligro', SIN_RED);
            });
        }

        /** Trae la siguiente página de fotos viejas. La usan el botón del muro y
            el "siguiente" del visor cuando llega a la última foto cargada. */
        function cargarAnteriores() {
            var boton = $id('albumMas'), album = fotos.album;
            boton.disabled = true;
            return pedir('fotos', datosMuro(cursorDatos('antes', fotos.masVieja))).then(function (d) {
                boton.disabled = false;
                if (album !== fotos.album) return;
                if (!d.success) { aviso('peligro', d.message); return; }
                moverOrillas(d);
                agregarFotos(d.fotos, false);
                boton.hidden = !d.hay_mas;
            }).catch(function () { boton.disabled = false; aviso('peligro', SIN_RED); });
        }

        $id('albumMas').addEventListener('click', cargarAnteriores);

        // "Tiempo real": mientras la pestaña está abierta y la pantalla encendida,
        // cada 5 min se piden SOLO las fotos más nuevas que la más nueva que ya se ve.
        function iniciarSondeo() {
            if (fotos.sondeo || !fotos.abierto || !fotos.cargadas || fotos.album === null) return;
            fotos.sondeo = setInterval(function () {
                if (document.hidden) return;
                var album = fotos.album;
                pedir('fotos', datosMuro(cursorDatos('despues', fotos.masNueva))).then(function (d) {
                    if (album !== fotos.album || !d.success) return;
                    // Los likes que le quedan pudieron cambiar en otra pestaña.
                    if (d.concurso) { fotos.concurso = d.concurso; pintarSubida(); }
                    moverOrillas(d);
                    if (d.fotos.length) agregarFotos(d.fotos, true);
                }).catch(function () {});
            }, 5 * 60 * 1000);
        }
        function detenerSondeo() { clearInterval(fotos.sondeo); fotos.sondeo = null; }

        // El modal de administración (modalAlbumes.php) cambió algún álbum: de
        // vuelta a las portadas, que se piden de nuevo con fechas y horarios al
        // día. Si había uno abierto, su configuración ya pudo cambiar.
        document.addEventListener('mb:albumes', function () {
            if (fotos.album !== null) volverALista();
            else if (fotos.abierto) cargarAlbumes();
        });

        // "Encuestas / Votaciones" de Mi Espacio (cargarMisEncuestas) pide abrir
        // un álbum, p. ej. el concurso para votar: se va a la pestaña Fotos y se
        // abre ese álbum, ahora o en cuanto lleguen las portadas.
        document.addEventListener('mb:abrir-album', function (e) {
            var id = e.detail && e.detail.id;
            if (!id) return;
            if (fotos.albumes[id]) {
                if (fotos.album !== fotos.albumes[id].id) abrirAlbum(fotos.albumes[id]);
            } else {
                fotos.pendiente = id;
                // Con la pestaña ya abierta nadie volvería a pedir las portadas.
                if (fotos.abierto) { if (fotos.album !== null) volverALista(); else cargarAlbumes(); }
            }
            $('#tabAlbum-tab').tab('show');
            $id('mainTabs').scrollIntoView({ behavior: 'smooth', block: 'start' });
        });

        /* ── Ranking del concurso (sólo BI y RRHH) ──────────────────────────
           Lo piden el botón de la barra del concurso y el 🏆 del modal de
           álbumes (mb:ranking). La acción `ranking` revisa el permiso. */
        function filaRanking(r) {
            // Medalla para los tres primeros lugares, si ya tienen likes.
            var medalla = r.lugar <= 3 && r.votos > 0
                ? '<i class="fas fa-medal album-ranking__medalla album-ranking__medalla--' + r.lugar + '" aria-hidden="true"></i> ' : '';
            return '<tr>'
                + '<td class="text-center align-middle font-weight-bold text-nowrap">' + medalla + r.lugar + '</td>'
                + '<td class="align-middle">' + (r.url
                    ? '<a href="' + esc(r.url) + '" target="_blank" rel="noopener"><img class="album-ranking__mini" src="' + esc(r.url) + '" alt="Foto de ' + esc(r.nombre) + '" loading="lazy"></a>'
                    : '') + '</td>'
                + '<td class="align-middle"><strong>' + esc(r.nombre) + '</strong>'
                // Concurso que sube RRHH: el nombre es el del participante; aquí, quién la subió.
                + '<span class="d-block small text-muted">' + (r.subio
                    ? 'Subió ' + esc(r.subio)
                    : 'No. ' + esc(r.noEmpleado) + (r.area ? ' · ' + esc(r.area) : '')) + ' · ' + esc(r.hora) + '</span>'
                + (r.texto ? '<span class="d-block small">' + esc(r.texto) + '</span>' : '') + '</td>'
                + '<td class="text-center align-middle font-weight-bold">' + r.votos + '</td>'
                + '</tr>';
        }

        function abrirRanking(id) {
            if (!VER_RANKING || !$id('modalRanking') || !id) return;
            $id('rankingTitulo').innerHTML = '<i class="fas fa-trophy mr-2"></i>Ranking';
            $id('rankingResumen').textContent = 'Cargando…';
            $id('rankingTabla').innerHTML = '';
            $('#modalRanking').modal('show');
            pedir('ranking', { album: id }).then(function (d) {
                if (!d.success) { $id('rankingResumen').textContent = d.message; return; }
                $id('rankingTitulo').innerHTML = '<i class="fas fa-trophy mr-2"></i>' + esc(d.titulo);
                var fase = { antes: 'La votación todavía no abre.', votando: 'Votación abierta: el ranking todavía puede cambiar.', cerrada: 'Votación cerrada: resultado final.' }[faseVotacion({ votacion: d.votacion })] || '';
                $id('rankingResumen').textContent = d.participantes + (d.participantes === 1 ? ' participante' : ' participantes') + ' · '
                    + d.votantes + (d.votantes === 1 ? ' persona votó' : ' personas votaron') + ' · '
                    + d.likes + (d.likes === 1 ? ' like' : ' likes') + ' en total. ' + fase;
                $id('rankingTabla').innerHTML = d.ranking.length
                    ? d.ranking.map(filaRanking).join('')
                    : '<tr><td colspan="4" class="text-center text-muted small py-3">Todavía no hay fotos en el concurso.</td></tr>';
            }).catch(function () { $id('rankingResumen').textContent = SIN_RED; });
        }

        document.addEventListener('mb:ranking', function (e) { abrirRanking(e.detail && e.detail.id); });
        if ($id('albumRanking')) $id('albumRanking').addEventListener('click', function () { abrirRanking(fotos.album); });

        // Bootstrap 4 avisa de las pestañas con eventos de jQuery.
        // Al volver a la pestaña se queda en la pantalla en que estaba.
        $('#tabAlbum-tab').on('shown.bs.tab', function () {
            fotos.abierto = true;
            if (fotos.album === null) cargarAlbumes();
            else if (!fotos.cargadas && !fotos.pidiendo) cargarFotos();
            else iniciarSondeo();
        }).on('hidden.bs.tab', function () {
            fotos.abierto = false;
            detenerSondeo();
        });

        /**
         * Reduce la foto EN EL NAVEGADOR antes de subirla: a 1600 px y JPEG. Una
         * foto de celular pesa 3–8 MB y con mala señal así sube ~300 KB. De paso
         * el canvas tira los metadatos (el GPS). createImageBitmap y <img> ya
         * aplican la rotación EXIF. El servidor re-codifica de todos modos.
         * `lado` y `calidad` sólo cambian para las miniaturas del lote.
         */
        function reducirFoto(archivo, lado, calidad) {
            lado = lado || 1600;
            return new Promise(function (resolver, fallar) {
                function dibujar(fuente, w, h) {
                    var escala = Math.min(1, lado / Math.max(w, h));
                    var c = document.createElement('canvas');
                    c.width = Math.round(w * escala);
                    c.height = Math.round(h * escala);
                    c.getContext('2d').drawImage(fuente, 0, 0, c.width, c.height);
                    // El bitmap de una foto de celular ocupa decenas de MB: se
                    // suelta ya, sin esperar al recolector (importa en un lote).
                    if (fuente.close) fuente.close();
                    c.toBlob(function (b) { b ? resolver(b) : fallar(); }, 'image/jpeg', calidad || 0.85);
                }
                function porImg() {
                    var url = URL.createObjectURL(archivo);
                    var img = new Image();
                    img.onload  = function () { dibujar(img, img.naturalWidth, img.naturalHeight); URL.revokeObjectURL(url); };
                    img.onerror = function () { URL.revokeObjectURL(url); fallar(); };
                    img.src = url;
                }
                if (window.createImageBitmap) {
                    createImageBitmap(archivo).then(function (bmp) { dibujar(bmp, bmp.width, bmp.height); }, porImg);
                } else {
                    porImg();
                }
            });
        }

        function limpiarPrevia() {
            if (fotos.previaUrl) URL.revokeObjectURL(fotos.previaUrl);
            fotos.previaUrl = null; fotos.blob = null;
            $id('albumPrevia').hidden = true;
            $id('albumArchivo').value = '';
            $id('albumTexto').value = '';
            $id('albumTextoCuenta').textContent = '0/140';
            pintarSubida();
        }

        $id('albumTexto').addEventListener('input', function () {
            $id('albumTextoCuenta').textContent = this.value.length + '/140';
        });
        // Enter en el texto publica, como en cualquier red social.
        $id('albumTexto').addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); $id('albumPublicar').click(); }
        });

        $id('albumArchivo').addEventListener('change', function () {
            var lista = Array.prototype.slice.call(this.files || []);
            if (!lista.length) return;
            aviso('', '');
            // Varias a la vez, o más para un lote que ya está: al lote. Sólo
            // quien administra (el input sólo lleva `multiple` para ellos).
            if (ADMIN_SUBE && (lista.length > 1 || fotos.lote.length)) {
                this.value = '';   // así se puede volver a elegir la misma
                agregarAlLote(lista);
                return;
            }
            var archivo = lista[0];
            if (!/^image\//.test(archivo.type)) { aviso('peligro', 'Ese archivo no es una foto.'); this.value = ''; return; }

            $id('albumZona').classList.add('es-activa');
            reducirFoto(archivo).then(function (blob) {
                $id('albumZona').classList.remove('es-activa');
                fotos.blob = blob;
                fotos.previaUrl = URL.createObjectURL(blob);
                $id('albumPreviaImg').src = fotos.previaUrl;
                $id('albumZona').hidden = true;
                $id('albumPrevia').hidden = false;
            }, function () {
                $id('albumZona').classList.remove('es-activa');
                limpiarPrevia();
                aviso('peligro', 'No pudimos leer esa foto. Prueba con otra.');
            });
        });

        $id('albumCancelar').addEventListener('click', limpiarPrevia);

        // XMLHttpRequest y no fetch: fetch no informa el avance de la subida, y
        // con mala señal hay que ver que sí está avanzando.
        $id('albumPublicar').addEventListener('click', function () {
            if (!fotos.blob) return;
            var autor = autorElegido();
            if (!autor.ok) { avisoAutor(); return; }
            var boton = this, rotulo = boton.querySelector('span');
            var datos = new FormData();
            datos.append('accion', 'foto_subir');
            datos.append('album', fotos.album);
            datos.append('foto', fotos.blob, 'foto.jpg');
            datos.append('texto', $id('albumTexto').value.trim());
            if (autor.no) datos.append('a_nombre_de', autor.no);
            var album = fotos.album;

            boton.disabled = true;
            rotulo.textContent = 'Subiendo… 0 %';

            var xhr = new XMLHttpRequest();
            xhr.open('POST', ENDPOINT);
            xhr.upload.onprogress = function (e) {
                if (e.lengthComputable) rotulo.textContent = 'Subiendo… ' + Math.round(e.loaded / e.total * 100) + ' %';
            };
            xhr.onload = function () {
                boton.disabled = false;
                rotulo.textContent = 'Publicar foto';
                var d;
                // Si no llegó JSON (error del servidor), el código HTTP va en el
                // mensaje: es la única pista que tiene quien reporte el problema.
                try { d = JSON.parse(xhr.responseText); } catch (err) { d = { success: false, message: 'No pudimos publicar tu foto (error ' + xhr.status + '). Inténtalo de nuevo.' }; }
                // Si se salió del álbum mientras subía, la foto ya quedó en él;
                // sólo no se pinta aquí, que ahora es otra pantalla.
                if (album !== fotos.album) return;
                // Fuera de horario (la ventana cerró con la vista previa lista):
                // se descarta la foto y la caja da paso al aviso de cuándo reabre.
                if (!d.success) {
                    // Concurso: ya tenía su foto (p. ej. la subió desde otra pestaña).
                    // A quien administra no: le pasa sólo a nombre de otra
                    // persona, y puede cambiarla sin volver a elegir la foto.
                    if (d.ya_participa && fotos.concurso && !ADMIN_SUBE) fotos.concurso.mi_foto = true;
                    if (d.fuera_de_horario || (d.ya_participa && !ADMIN_SUBE)) limpiarPrevia();
                    aviso('peligro', d.message);
                    return;
                }
                if (d.concurso) fotos.concurso = d.concurso;
                limpiarPrevia();
                agregarFotos([d.foto], true);
                aviso('exito', d.message);
            };
            xhr.onerror = function () {
                boton.disabled = false;
                rotulo.textContent = 'Publicar foto';
                aviso('peligro', SIN_RED);
            };
            xhr.send(datos);
        });

        /* ── Subir a nombre de otra persona (sólo quien administra) ─────────
           Uno para la foto o para todo el lote; vacío = a tu nombre. La lista
           es la del Directorio (empleados activos, sin agentes). La foto queda
           como si la hubiera subido esa persona: sólo ella la borra y no se
           guarda quién la subió (decisión del 2026-12-02). */

        /** ¿El concurso abierto lo sube RRHH? Ahí el participante va en el texto. */
        function subeRrhh() {
            return !!(fotos.actual && fotos.actual.concurso && fotos.actual.concurso.rrhh);
        }

        function pintarAutor() {
            if (!ADMIN_SUBE) return;
            var ver = !!fotos.actual && !subeRrhh() && (!!fotos.blob || fotos.lote.length > 0);
            $id('albumAutor').hidden = !ver;
            if (ver) cargarPersonas();
        }

        function cargarPersonas() {
            if (personas !== null) return;
            personas = {};
            var fd = new FormData();
            fd.append('accion', 'listarEmpleados');
            fd.append('noEmpleado', '0');
            fd.append('correo', '');
            fetch('../incidencias/getInfoLoginMaster.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (!d || d.status !== 'success' || !Array.isArray(d.info)) throw new Error('sin lista');
                    var html = '';
                    d.info.forEach(function (p) {
                        if (String(p.es_agente) === '1') return;
                        // Espacios normalizados: hay nombres con dobles y áreas con uno al final.
                        var etiqueta = sinEspacios(p.nombre + ' · No. ' + p.noEmpleado + (p.area ? ' · ' + p.area : ''));
                        personas[etiqueta] = { no: String(p.noEmpleado), nombre: sinEspacios(p.nombre) };
                        html += '<option value="' + esc(etiqueta) + '"></option>';
                    });
                    $id('albumAutorLista').innerHTML = html;
                    pintarAutorNota();
                })
                .catch(function () {
                    personas = null;   // se vuelve a pedir la próxima vez que se enseñe
                    $id('albumAutorNota').textContent = 'No pudimos cargar la lista de empleados. Por ahora se publican a tu nombre.';
                });
        }

        /** { ok, no, nombre }. no = '' es a tu nombre; ok = false si se escribió
            algo que no es de la lista. */
        function sinEspacios(s) { return String(s == null ? '' : s).replace(/\s+/g, ' ').trim(); }

        function autorElegido() {
            var v = ADMIN_SUBE && !subeRrhh() ? sinEspacios($id('albumAutorBuscar').value) : '';
            if (!v) return { ok: true, no: '', nombre: '' };
            var p = personas && personas[v];
            if (!p) return { ok: false, no: '', nombre: '' };
            return p.no === MI_NO ? { ok: true, no: '', nombre: '' } : { ok: true, no: p.no, nombre: p.nombre };
        }

        function pintarAutorNota() {
            if (!ADMIN_SUBE) return;
            var a = autorElegido();
            $id('albumAutorBuscar').classList.toggle('is-invalid', !a.ok);
            $id('albumAutorNota').textContent = !a.ok
                ? 'Elige a alguien de la lista: escribe parte de su nombre o su número de empleado.'
                : (a.no
                    ? 'Se publican a nombre de ' + a.nombre + ', como si las hubiera subido esa persona: solo ella podrá borrarlas.'
                    : 'Se publican a tu nombre.');
        }

        function avisoAutor() {
            aviso('peligro', 'Elige de la lista a nombre de quién se suben las fotos, o deja el campo vacío para subirlas a tu nombre.');
            $id('albumAutorBuscar').focus();
        }

        /* ── Lote: varias fotos a la vez (sólo quien administra) ─────────────
           Se eligen todas juntas, se ven en miniatura (cada una se puede
           quitar) y se suben DE UNA EN UNA, cada una reducida justo antes de
           mandarla, con la misma acción foto_subir que la subida de siempre.
           Así una foto que falla no tumba a las demás y la memoria no crece con
           el tamaño del lote. Sin texto, salvo en el concurso que sube RRHH:
           ahí cada una lleva el nombre de su participante (obligatorio). */

        function itemLote(k) {
            for (var i = 0; i < fotos.lote.length; i++) if (fotos.lote[i].k === k) return fotos.lote[i];
            return null;
        }

        function loteItemHtml(it, deRrhh) {
            return '<div class="album-lote__item" data-lote="' + it.k + '">'
                + '<div class="album-lote__img">'
                + '<i class="fas fa-spinner fa-spin album-lote__leyendo" aria-hidden="true"></i>'
                + '<span class="album-lote__estado" aria-live="polite"></span>'
                + '</div>'
                + '<button type="button" class="album-btn-icono album-lote__quitar" data-quitar="' + it.k + '" aria-label="Quitar esta foto"><i class="fas fa-times"></i></button>'
                + (deRrhh ? '<input type="text" class="form-control form-control-sm album-lote__nombre" data-nombre="' + it.k + '" maxlength="140"'
                    + ' placeholder="Nombre del participante" aria-label="Nombre del participante o del equipo" autocomplete="off">' : '')
                + '<small class="album-lote__motivo" hidden></small>'
                + '</div>';
        }

        function agregarAlLote(lista) {
            var fuera = 0, deRrhh = subeRrhh(), grid = $id('albumLoteGrid');
            lista.forEach(function (archivo) {
                if (!/^image\//.test(archivo.type)) { fuera++; return; }
                var it = { k: ++fotos.loteSec, archivo: archivo, mini: null, texto: '', estado: 'listo', motivo: '' };
                fotos.lote.push(it);
                grid.insertAdjacentHTML('beforeend', loteItemHtml(it, deRrhh));
                it.el = grid.lastElementChild;
            });
            if (fuera) aviso('peligro', fuera === 1 ? 'Un archivo no es foto y se dejó fuera.' : fuera + ' archivos no son fotos y se dejaron fuera.');
            pintarLote();
            pintarSubida();
            miniaturas();
        }

        // Las miniaturas se hacen de una en una y chicas: cuarenta fotos de
        // celular decodificadas a la vez se comen la memoria del navegador.
        function miniaturas() {
            if (fotos.loteMinis) return;
            var it = fotos.lote.filter(function (x) { return !x.mini && !x.sinMini; })[0];
            if (!it) return;
            var lote = fotos.lote;
            fotos.loteMinis = true;
            reducirFoto(it.archivo, 320, 0.7).then(function (blob) {
                fotos.loteMinis = false;
                // Se quitó, o se cambió de álbum mientras se hacía.
                if (lote === fotos.lote && lote.indexOf(it) >= 0) {
                    it.mini = URL.createObjectURL(blob);
                    var caja = it.el.querySelector('.album-lote__img');
                    caja.removeChild(caja.querySelector('.album-lote__leyendo'));
                    caja.insertAdjacentHTML('afterbegin', '<img src="' + it.mini + '" alt="">');
                }
                miniaturas();
            }, function () {
                fotos.loteMinis = false;
                it.sinMini = true;
                if (lote === fotos.lote && lote.indexOf(it) >= 0) {
                    var caja = it.el.querySelector('.album-lote__img');
                    caja.querySelector('.album-lote__leyendo').className = 'far fa-image album-lote__leyendo';
                    estadoItem(it, 'error', 'No pudimos leer esta foto.');
                }
                miniaturas();
            });
        }

        /** estado: 'listo' | 'subiendo' | 'ok' | 'error'. `avance`: % de la subida. */
        function estadoItem(it, estado, motivo, avance) {
            it.estado = estado;
            it.motivo = motivo || '';
            it.el.classList.toggle('es-subiendo', estado === 'subiendo');
            it.el.classList.toggle('es-ok', estado === 'ok');
            it.el.classList.toggle('es-error', estado === 'error');
            it.el.querySelector('.album-lote__estado').innerHTML =
                  estado === 'subiendo' ? '<i class="fas fa-spinner fa-spin"></i> ' + (avance || 0) + ' %'
                : estado === 'ok'       ? '<i class="fas fa-check"></i>'
                : estado === 'error'    ? '<i class="fas fa-exclamation"></i>'
                : '';
            var m = it.el.querySelector('.album-lote__motivo');
            m.textContent = it.motivo;
            m.hidden = !it.motivo;
        }

        function pintarLote() {
            if (!ADMIN_SUBE) return;
            var n = fotos.lote.length;
            var pendientes = fotos.lote.filter(function (x) { return x.estado !== 'ok'; }).length;
            $id('albumLote').hidden = !n;
            $id('albumLote').classList.toggle('es-subiendo', fotos.loteSubiendo);
            $id('albumLoteTitulo').textContent = n === 1 ? '1 foto' : n + ' fotos';
            $id('albumLotePublicar').hidden = fotos.loteSubiendo;
            $id('albumLotePublicar').disabled = !pendientes;
            $id('albumLotePublicar').querySelector('span').textContent = 'Publicar ' + (pendientes === 1 ? '1 foto' : pendientes + ' fotos');
            $id('albumLoteDetener').hidden = !fotos.loteSubiendo;
            $id('albumLoteDetener').disabled = fotos.loteDetener;
            $id('albumLoteDetener').querySelector('span').textContent = fotos.loteDetener ? 'Deteniendo…' : 'Detener';
            $id('albumLoteAgregar').disabled = fotos.loteSubiendo;
            $id('albumLoteVaciar').disabled = fotos.loteSubiendo;
            $id('albumAutorBuscar').disabled = fotos.loteSubiendo;
            Array.prototype.forEach.call($id('albumLoteGrid').querySelectorAll('input'), function (i) { i.disabled = fotos.loteSubiendo; });
        }

        function quitarDelLote(k) {
            var it = itemLote(k);
            if (!it) return;
            if (it.mini) URL.revokeObjectURL(it.mini);
            it.el.parentNode.removeChild(it.el);
            fotos.lote.splice(fotos.lote.indexOf(it), 1);
            pintarLote();
            pintarSubida();   // sin fotos en el lote vuelve la caja de subir
        }

        /** Tira el lote. Si se estaba subiendo, la subida se para sola: cada
            paso revisa que su lote siga siendo fotos.lote. */
        function limpiarLote() {
            if (!ADMIN_SUBE) return;
            fotos.lote.forEach(function (it) { if (it.mini) URL.revokeObjectURL(it.mini); });
            fotos.lote = [];
            fotos.loteSubiendo = false;
            fotos.loteDetener = false;
            $id('albumLoteGrid').innerHTML = '';
            $id('albumLoteAvance').hidden = true;
            pintarLote();
        }

        /** ¿Se puede salir del álbum? Si hay una subida en curso, se pregunta. */
        function dejarLote() {
            return !fotos.loteSubiendo
                || window.confirm('Todavía se están subiendo fotos. Si sales se detiene la subida; las que ya se publicaron se quedan. ¿Salir?');
        }

        function subirLote() {
            if (fotos.loteSubiendo || !fotos.lote.length) return;
            var autor = autorElegido();
            if (!autor.ok) { avisoAutor(); return; }
            var deRrhh = subeRrhh();
            var cola = fotos.lote.filter(function (x) { return x.estado !== 'ok'; });
            if (deRrhh) {
                var sinNombre = cola.filter(function (x) { return !x.texto.trim(); });
                if (sinNombre.length) {
                    sinNombre.forEach(function (x) { x.el.querySelector('[data-nombre]').classList.add('is-invalid'); });
                    sinNombre[0].el.querySelector('[data-nombre]').focus();
                    aviso('peligro', sinNombre.length === 1
                        ? 'Falta el nombre del participante en una foto.'
                        : 'Falta el nombre del participante en ' + sinNombre.length + ' fotos.');
                    return;
                }
            }

            var lote = fotos.lote, album = fotos.album, total = cola.length, hechas = 0, bien = 0;
            aviso('', '');
            fotos.loteSubiendo = true;
            fotos.loteDetener = false;
            $id('albumLoteAvance').hidden = false;
            pintarLote();

            function siguiente() {
                if (lote !== fotos.lote) return;      // se salió del álbum o se tiró el lote
                $id('albumLoteBarra').style.width = Math.round(hechas / total * 100) + '%';
                if (fotos.loteDetener || !cola.length) { terminar(); return; }
                var it = cola.shift();
                $id('albumLoteTexto').textContent = 'Subiendo ' + (hechas + 1) + ' de ' + total + '…';
                estadoItem(it, 'subiendo', '', 0);
                reducirFoto(it.archivo).then(function (blob) {
                    if (lote === fotos.lote) enviar(it, blob);
                }, function () {
                    hechas++;
                    if (lote !== fotos.lote) return;
                    estadoItem(it, 'error', 'No pudimos leer esta foto.');
                    siguiente();
                });
            }

            function enviar(it, blob) {
                var datos = new FormData();
                datos.append('accion', 'foto_subir');
                datos.append('album', album);
                datos.append('foto', blob, 'foto.jpg');
                datos.append('texto', deRrhh ? it.texto.trim() : '');
                if (autor.no) datos.append('a_nombre_de', autor.no);

                var xhr = new XMLHttpRequest();
                xhr.open('POST', ENDPOINT);
                xhr.upload.onprogress = function (e) {
                    if (e.lengthComputable && lote === fotos.lote) estadoItem(it, 'subiendo', '', Math.round(e.loaded / e.total * 100));
                };
                xhr.onload = function () {
                    var d;
                    try { d = JSON.parse(xhr.responseText); } catch (err) { d = { success: false, message: 'Error del servidor (' + xhr.status + '). Inténtalo de nuevo.' }; }
                    hechas++;
                    // Si se salió del álbum, la foto ya quedó en él; sólo no se pinta.
                    if (lote !== fotos.lote) return;
                    if (d.success) {
                        bien++;
                        estadoItem(it, 'ok');
                        if (d.concurso) fotos.concurso = d.concurso;
                        agregarFotos([d.foto], true);
                    } else {
                        estadoItem(it, 'error', d.message);
                        // Sin sesión o sin álbum, las que siguen fallarían igual.
                        if (d.expirada || d.sin_album || d.fuera_de_horario) fotos.loteDetener = true;
                    }
                    siguiente();
                };
                xhr.onerror = function () {
                    hechas++;
                    if (lote !== fotos.lote) return;
                    estadoItem(it, 'error', SIN_RED);
                    siguiente();
                };
                xhr.send(datos);
            }

            function terminar() {
                var detenida = fotos.loteDetener;
                fotos.loteSubiendo = false;
                fotos.loteDetener = false;
                $id('albumLoteAvance').hidden = true;
                // Las publicadas ya están en el muro: salen del lote. Las que
                // fallaron (y las que no alcanzaron a subir) se quedan.
                lote.filter(function (x) { return x.estado === 'ok'; }).forEach(function (x) { quitarDelLote(x.k); });
                var quedan = fotos.lote.length;
                var hubo = bien === 1 ? 'Se publicó 1 foto.' : 'Se publicaron ' + bien + ' fotos.';
                if (!quedan) {
                    aviso('exito', hubo);
                } else {
                    var conError = fotos.lote.some(function (x) { return x.estado === 'error'; });
                    aviso(conError ? 'peligro' : 'info', hubo + ' ' + (quedan === 1 ? 'Queda 1 abajo' : 'Quedan ' + quedan + ' abajo')
                        + (conError ? ': en cada una dice por qué no se pudo. ' : (detenida ? ' porque se detuvo la subida. ' : '. '))
                        + 'Puedes volver a publicarlas o quitarlas.');
                }
                pintarLote();
                pintarSubida();
            }

            siguiente();
        }

        if (ADMIN_SUBE) {
            $id('albumAutorBuscar').addEventListener('input', pintarAutorNota);
            $id('albumLotePublicar').addEventListener('click', subirLote);
            $id('albumLoteDetener').addEventListener('click', function () { fotos.loteDetener = true; pintarLote(); });
            $id('albumLoteAgregar').addEventListener('click', function () { $id('albumArchivo').click(); });
            $id('albumLoteVaciar').addEventListener('click', function () {
                if (fotos.lote.length > 1 && !window.confirm('¿Descartar las ' + fotos.lote.length + ' fotos sin publicarlas?')) return;
                aviso('', '');
                limpiarLote();
                pintarSubida();
            });
            $id('albumLoteGrid').addEventListener('click', function (e) {
                var b = e.target.closest('[data-quitar]');
                if (b && !fotos.loteSubiendo) quitarDelLote(+b.dataset.quitar);
            });
            $id('albumLoteGrid').addEventListener('input', function (e) {
                var it = e.target.dataset.nombre ? itemLote(+e.target.dataset.nombre) : null;
                if (!it) return;
                it.texto = e.target.value;
                e.target.classList.remove('is-invalid');
            });
            // Cerrar o recargar la página a media subida la corta: se avisa.
            window.addEventListener('beforeunload', function (e) {
                if (!fotos.loteSubiendo) return;
                e.preventDefault();
                e.returnValue = '';
            });
        }

        // Visor: tocar una foto la abre grande; con anterior/siguiente se recorre
        // el muro en su mismo orden (nuevas primero). Si es tuya, se puede borrar.

        /** Ids de las fotos en el orden en que se ven en el muro. */
        function ordenMuro() {
            return Array.prototype.map.call($id('albumMuro').querySelectorAll('[data-foto]'), function (b) { return b.dataset.foto; });
        }

        function abrirVisor(idFoto) {
            var f = fotos.ids[idFoto];
            if (!f) return;
            fotos.visor = f;
            $id('albumVisorImg').hidden = false;
            $id('albumVisorRota').hidden = true;
            $id('albumVisorImg').src = f.url;
            $id('albumVisorImg').alt = 'Foto de ' + (f.mia ? 'ti' : f.autor);
            $id('albumVisorAutor').textContent = (f.mia ? 'Tu foto' : 'Foto de ' + f.autor + (f.invitado ? ' (invitado)' : '')) + ' · ' + f.hora
                + (f.votos != null ? ' · ' + f.votos + (f.votos === 1 ? ' like' : ' likes') : '');
            $id('albumVisorTexto').textContent = f.texto || '';
            $id('albumVisorTexto').hidden = !f.texto;
            // La que subió cada quien se borra; la del concurso, sólo antes de que abra la votación.
            $id('albumVisorBorrar').hidden = !f.borrable || (!!concursoAbierto() && votacionEmpezo(concursoAbierto()));
            $id('albumVisorNota').hidden = true;
            pintarLikeVisor(f);

            // El contador se recalcula cada vez: el sondeo puede meter fotos
            // nuevas arriba mientras el visor está abierto.
            var orden = ordenMuro(), i = orden.indexOf(f.clave);
            $id('albumVisorContador').textContent = (i + 1) + ' / ' + orden.length + ($id('albumMas').hidden ? '' : '+');
            $id('albumVisorAnt').hidden = i <= 0;
            $id('albumVisorSig').hidden = i >= orden.length - 1 && $id('albumMas').hidden;

            $id('albumVisor').hidden = false;
            document.body.classList.add('album-sin-scroll');
        }

        /** Botón de like del visor: sólo en el concurso, con la votación
            abierta, en fotos ajenas. Sin likes disponibles igual se enseña:
            al tocarlo, el servidor dice que hay que quitar uno primero. */
        function pintarLikeVisor(f) {
            var boton = $id('albumVisorLike'), c = concursoAbierto();
            var puede = !!c && faseVotacion(c) === 'votando' && !f.mia && f.origen === 'MB';
            boton.hidden = !puede;
            if (!puede) return;
            boton.classList.toggle('es-votado', !!f.votado);
            boton.setAttribute('aria-pressed', f.votado ? 'true' : 'false');
            boton.innerHTML = '<i class="' + (f.votado ? 'fas' : 'far') + ' fa-heart"></i> <span>' + (f.votado ? 'Quitar like' : 'Dar like') + '</span>'
                + (f.votado ? '' : ' <small>(' + (c.restantes === 0 ? 'ya no te quedan' : c.restantes === 1 ? 'te queda 1' : 'te quedan ' + c.restantes) + ')</small>');
        }
        $id('albumVisorLike').addEventListener('click', function () { votar(fotos.visor); });

        function moverVisor(paso) {
            if (!fotos.visor) return;
            var destino = ordenMuro().indexOf(fotos.visor.clave) + paso;
            if (destino < 0) return;
            if (destino < ordenMuro().length) { abrirVisor(ordenMuro()[destino]); return; }
            // Pasó la última cargada: si hay más en el servidor, se traen y sigue.
            if ($id('albumMas').hidden || $id('albumMas').disabled) return;
            cargarAnteriores().then(function () {
                var orden = ordenMuro();
                if (fotos.visor && destino < orden.length) abrirVisor(orden[destino]);
            });
        }

        $id('albumMuro').addEventListener('click', function (e) {
            // El corazón del concurso va junto a la foto: no abre el visor.
            var l = e.target.closest('[data-like]');
            if (l) { votar(fotos.ids[l.dataset.like]); return; }
            var b = e.target.closest('[data-foto]');
            if (b) abrirVisor(b.dataset.foto);
        });
        $id('albumVisorAnt').addEventListener('click', function () { moverVisor(-1); });
        $id('albumVisorSig').addEventListener('click', function () { moverVisor(1); });

        // Deslizar con el dedo: horizontal y de más de 50 px, para no confundirlo
        // con un toque o con el scroll.
        var toqueX = null, toqueY = null;
        $id('albumVisor').addEventListener('touchstart', function (e) {
            toqueX = e.changedTouches[0].clientX; toqueY = e.changedTouches[0].clientY;
        }, { passive: true });
        $id('albumVisor').addEventListener('touchend', function (e) {
            if (toqueX === null) return;
            var dx = e.changedTouches[0].clientX - toqueX, dy = e.changedTouches[0].clientY - toqueY;
            toqueX = toqueY = null;
            if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) moverVisor(dx < 0 ? 1 : -1);
        }, { passive: true });

        // En el visor, lo mismo que en el muro: si la foto no carga, un aviso.
        // (Al cerrar se le quita el src: eso no cuenta, no hay foto abierta.)
        $id('albumVisorImg').addEventListener('error', function () {
            if (!fotos.visor || !this.getAttribute('src')) return;
            this.hidden = true;
            $id('albumVisorRota').hidden = false;
        });

        function cerrarVisor() {
            $id('albumVisor').hidden = true;
            $id('albumVisorImg').removeAttribute('src');
            $id('albumVisorNota').hidden = true;
            fotos.visor = null;
            document.body.classList.remove('album-sin-scroll');
        }
        $id('albumVisorCerrar').addEventListener('click', cerrarVisor);
        $id('albumVisor').addEventListener('click', function (e) { if (e.target === this) cerrarVisor(); });
        document.addEventListener('keydown', function (e) {
            if ($id('albumVisor').hidden) return;
            if (e.key === 'Escape') cerrarVisor();
            else if (e.key === 'ArrowLeft') moverVisor(-1);
            else if (e.key === 'ArrowRight') moverVisor(1);
        });

        $id('albumVisorBorrar').addEventListener('click', function () {
            var f = fotos.visor;
            var pregunta = concursoAbierto() && concursoAbierto().rrhh
                ? '¿Borrar la foto de ' + (f ? f.autor : '') + ' del concurso? Sus likes se pierden.'
                : concursoAbierto()
                ? '¿Borrar tu foto del concurso? Podrás subir otra mientras la subida siga abierta.'
                : '¿Borrar tu foto? Dejará de verse para todos.';
            if (!f || !confirm(pregunta)) return;
            var boton = this;
            boton.disabled = true;
            pedir('foto_borrar', { origen: f.origen, id: f.id }).then(function (d) {
                boton.disabled = false;
                if (!d.success) { cerrarVisor(); aviso('peligro', d.message); return; }
                var el = $id('albumMuro').querySelector('[data-foto="' + f.clave + '"]');
                // En el concurso la foto va dentro de su caja, junto al corazón.
                if (el) (el.closest('.album-foto-caja') || el).remove();
                delete fotos.ids[f.clave];
                $id('albumVacio').hidden = Object.keys(fotos.ids).length > 0;
                // Concurso: ya no participa, la caja de subir vuelve.
                if (d.concurso) { fotos.concurso = d.concurso; pintarSubida(); }
                cerrarVisor();
                aviso('exito', d.message);
            }).catch(function () { boton.disabled = false; aviso('peligro', SIN_RED); });
        });
    })();
    </script>
    <?php endif; ?>
<script>
// Toggle Sidebar - ARREGLADO
document.addEventListener('DOMContentLoaded', function() {
    const toggleBtn = document.getElementById('toggleSidebarBtn');
    
    // Buscar la columna del sidebar - más flexible
    const sidebarCol = document.querySelector('.row > div:first-child');
    const contentCol = document.querySelector('.row > div:last-child');
    
    if (toggleBtn && sidebarCol && contentCol) {
        toggleBtn.addEventListener('click', function() {
            sidebarCol.classList.toggle('sidebar-hidden');
            contentCol.classList.toggle('sidebar-expanded');
            // Sincroniza la clase al <body> para que el fondo cubra el hueco
            // a la derecha del header (regla body.sidebar-hidden en loginMaster.css).
            document.body.classList.toggle('sidebar-hidden',
                sidebarCol.classList.contains('sidebar-hidden'));

            // Cambiar icono
            const icon = toggleBtn.querySelector('i');
            if (sidebarCol.classList.contains('sidebar-hidden')) {
                icon.classList.remove('fa-bars');
                icon.classList.add('fa-arrow-right');
            } else {
                icon.classList.remove('fa-arrow-right');
                icon.classList.add('fa-bars');
            }
        });
    }
    
   
});

</script>

</body>

</html>