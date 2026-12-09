<?php
session_start();
header('Content-Type: application/json');
ini_set('display_errors', 0); 
ini_set('log_errors', 1);

include '../incidencias/conn.php';
$conn->select_db("mess_rrhh");

$email = $_POST['InputEmail'] ?? '';
$password = $_POST['InputPassword'] ?? '';
$accion = $_POST['btningresar'] ?? '';
$accionT = $_POST['accion'] ?? '';
$accionV = $_POST['accionV'] ?? '';

$emailValido = trim(strtolower($email));

// === HISTORIAL DE ACCESOS ===
// Registra cada intento de entrada (exitoso o fallido) en accesos_historial.
// Es no-bloqueante: si algo falla aquí, el login continúa sin interrupciones.
// $accion describe el tipo de evento: 'inicio_sesion' hoy; a futuro p.ej. 'acceso_sistema'.
function registrarAcceso($conn, $resultado, $motivo, $entrada, $idUsuario = null, $usuario = null, $noEmpleado = null, $accion = 'inicio_sesion') {
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    if (strpos($ip, ',') !== false) { $ip = trim(explode(',', $ip)[0]); } // primer IP si viene tras proxy
    $ip = substr($ip, 0, 45);
    $navegador = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512);

    $sql = "INSERT INTO accesos_historial
                (id_usuario, usuario, noEmpleado, entrada_login, resultado, motivo, ip, navegador, fecha_acceso, accion)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)";
    $stmt = $conn->prepare($sql);
    if (!$stmt) { return; }
    $stmt->bind_param('isissssss', $idUsuario, $usuario, $noEmpleado, $entrada, $resultado, $motivo, $ip, $navegador, $accion);
    $stmt->execute();
    $stmt->close();
}

// === LOGIN PRINCIPAL ===
if ($accion == 'Ingresar') {
    $datosUsr = [];        

    // Busca por usuario O por correo directo
    $sql = "SELECT u.id_usuario, u.usuario, u.nombre, u.noEmpleado, u.rol, u.correo, u.password, u.foto,
                   u.nombres, u.apellidos,
                   k.Password_KPI
            FROM usuarios u
            LEFT JOIN accesos_kpis k ON u.correo = k.Correo
            WHERE (u.usuario = ? OR u.correo = ?) AND u.estatus = '1'";                
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $emailValido, $emailValido);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        $row = $result->fetch_assoc();

        // Validar hash
        if (password_verify($password, $row['password'])) {
            $_SESSION['id_usuario'] = $row['id_usuario'];
            $_SESSION['usuario'] = $row['usuario'];
            $_SESSION['nombre'] = $row['nombre'];
            $_SESSION['rol'] = $row['rol'];
            $_SESSION['noEmpleado'] = (string)$row['noEmpleado'];
            // Un login nuevo termina cualquier "ver como" que se haya quedado en
            // esta sesión (VC_SESION de includes/vista_como.php): logout.php no
            // destruye la sesión, y la marca vieja no debe servirle a quien entra.
            unset($_SESSION['vistaComo']);

            registrarAcceso($conn, 'exito', null, $emailValido, $row['id_usuario'], $row['usuario'], $row['noEmpleado'], 'inicio_sesion');

            $nombreCompleto = trim(($row['nombres'] ?? '') . ' ' . ($row['apellidos'] ?? ''));
            if ($nombreCompleto === '') $nombreCompleto = $row['nombre'];
            $datosUsr[] = [
                'id' => $row['id_usuario'],
                'usuario' => $row['usuario'],
                'nombre' => $row['nombre'],
                'nombres' => $row['nombres'] ?? '',
                'apellidos' => $row['apellidos'] ?? '',
                'nombre_completo' => $nombreCompleto,
                'noEmpleado' => $row['noEmpleado'],
                'rol' => $row['rol'],
                'email' => $row['correo'],
                'foto' => $row['foto'],
                'kpis' => $row['Password_KPI']
            ];
            
        } else if ($password === $row['password']) {
            // Fallback para contraseñas viejas sin hash
            $nuevo_hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt_up = $conn->prepare("UPDATE usuarios SET password = ? WHERE noEmpleado = ?");
            $stmt_up->bind_param('si', $nuevo_hash, $row['noEmpleado']);
            $stmt_up->execute();
            $stmt_up->close();

            $_SESSION['id_usuario'] = $row['id_usuario'];
            $_SESSION['usuario'] = $row['usuario'];
            $_SESSION['nombre'] = $row['nombre'];
            $_SESSION['rol'] = $row['rol'];
            $_SESSION['noEmpleado'] = (string)$row['noEmpleado'];
            unset($_SESSION['vistaComo']); // ver la nota de arriba

            registrarAcceso($conn, 'exito', null, $emailValido, $row['id_usuario'], $row['usuario'], $row['noEmpleado'], 'inicio_sesion');

            $nombreCompleto = trim(($row['nombres'] ?? '') . ' ' . ($row['apellidos'] ?? ''));
            if ($nombreCompleto === '') $nombreCompleto = $row['nombre'];
            $datosUsr[] = [
                'id' => $row['id_usuario'],
                'usuario' => $row['usuario'],
                'nombre' => $row['nombre'],
                'nombres' => $row['nombres'] ?? '',
                'apellidos' => $row['apellidos'] ?? '',
                'nombre_completo' => $nombreCompleto,
                'noEmpleado' => $row['noEmpleado'],
                'rol' => $row['rol'],
                'email' => $row['correo'],
                'foto' => $row['foto'],
                'kpis' => $row['Password_KPI']
            ];
            
        } else {
            registrarAcceso($conn, 'fallido', 'password_incorrecto', $emailValido, $row['id_usuario'], $row['usuario'], $row['noEmpleado'], 'inicio_sesion');
            echo json_encode([]);
            $stmt->close();
            $conn->close();
            exit;
        }
    } else {
        // No existe usuario/correo activo con esa entrada.
        registrarAcceso($conn, 'fallido', 'usuario_no_encontrado', $emailValido, null, null, null, 'inicio_sesion');
    }

    echo json_encode($datosUsr);
    $stmt->close();
    $conn->close();
    exit;
}

// === FUNCIONALIDAD PARA REGISTRAR TALLAS ===
if ($accionT == 'registraTallas') {
    $noEmpleado = $_POST['noEmpleado'] ?? '';
    $talla = $_POST['talla'] ?? '';

    $sqlExiste = "SELECT COUNT(*) FROM tallas WHERE noEmpleado = ?";
    $stmtExiste = $conn->prepare($sqlExiste);
    $stmtExiste->bind_param("i", $noEmpleado);
    $stmtExiste->execute();
    $stmtExiste->bind_result($existe);
    $stmtExiste->fetch();
    $stmtExiste->close();

    if ($existe > 0) {
        $sqlUpdate = "UPDATE tallas SET talla = ?, fecha_captura = NOW() WHERE noEmpleado = ?";
        $stmtUpdate = $conn->prepare($sqlUpdate);
        $stmtUpdate->bind_param("si", $talla, $noEmpleado);
        $success = $stmtUpdate->execute();
        $stmtUpdate->close();
    } else {
        $sqlInsert = "INSERT INTO tallas (talla, prenda, fecha_captura, noEmpleado) VALUES (?, 'Playera', NOW(), ?)";
        $stmtInsert = $conn->prepare($sqlInsert);
        $stmtInsert->bind_param("si", $talla, $noEmpleado);
        $success = $stmtInsert->execute();
        $stmtInsert->close();
    }

    echo json_encode(['success' => $success]);
    $conn->close();
    exit;
}

// === VALIDAR TALLA ===
if ($accionT == 'validaTalla') {
    $noEmpleado = $_POST['noEmpleado'] ?? '';

    $sqlValidaTalla = "SELECT talla FROM tallas WHERE noEmpleado = ?";
    $stmt = $conn->prepare($sqlValidaTalla);
    $stmt->bind_param("i", $noEmpleado);
    $stmt->execute();
    $stmt->bind_result($talla);

    if ($stmt->fetch()) {
        echo json_encode(['success' => true, 'exists' => true, 'talla' => $talla]);
    } else {
        echo json_encode(['success' => false]);
    }

    $stmt->close();
    $conn->close();
    exit;
}

// === BUZON DE SUGERENCIAS ===
if ($accionT == 'buzon') {
    $tipo = $_POST['tipo'] ?? '';
    $comentario = $_POST['comentario'] ?? '';
    $noEmpleado = $_POST['noEmpleado'] ?? '';

    $sqlInsert = "INSERT INTO buzon (noEmpleado, tipo, comentario, fecha_registro) VALUES (?, ?, ?, NOW())";
    $stmtInsert = $conn->prepare($sqlInsert);
    $stmtInsert->bind_param("iss", $noEmpleado, $tipo, $comentario);
    $success = $stmtInsert->execute();
    $stmtInsert->close();

    echo json_encode(['success' => $success]);
    $conn->close();
    exit;
}
echo json_encode([]);
$conn->close();
exit;
?>