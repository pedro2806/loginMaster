/**
 * vista_como.js — "Ver messbook como otra persona", para BI (includes/vista_como.php).
 *
 *   vcEntrar(noEmpleado) — pasa la sesión a esa persona y recarga el inicio.
 *   vcSalir()            — regresa la sesión propia y recarga el inicio.
 *
 * Los datos los da acciones_vista_como.php, que revisa el permiso, deja la
 * huella en accesos_historial y pasa la sesión PHP a la misma persona (auth.php
 * pide que la sesión y noEmpleadoL coincidan). Aquí sólo se escriben las
 * cookies, con los mismos nombres, path, codificación y duración que index.php
 * al iniciar sesión. Si cambia allá, hay que cambiarlo aquí.
 *
 * Las tarjetas de Sistemas entran con los datos que salen de estas cookies
 * (inicio.php, "Asignar cookies a campos hidden"), así que también llevan a
 * cada sistema como la otra persona. Cada sistema guarda además su PROPIA
 * sesión al entrar (validaLoginMaster.php: noEmpleado, rol... casi siempre en
 * su carpeta). Esa se borra al entrar y al salir (limpiarSistemas):
 *   - al entrar, porque la de una carpeta le gana a la de "/". El navegador
 *     manda primero la de path más largo y PHP se queda con la primera, así que
 *     la pestaña Vehículo (../ControlVehicular/*.php) seguiría viendo a quien
 *     entró a CV antes;
 *   - al salir, para que ningún sistema se quede con la sesión de la otra
 *     persona. La siguiente vez que entres por la tarjeta se escribe la tuya.
 */
(function () {
    'use strict';

    var URL_VC   = 'acciones_vista_como.php';
    var COOKIE   = 'vcOrigenL';                        // VC_COOKIE de includes/vista_como.php
    var DURACION = 108000000;                          // ms = 30 h, igual que index.php

    // Sesión del portal (index.php). Las *BI viven en path=/Tickets.
    var SESION_L  = ['id_usuarioL', 'nombredelusuarioL', 'noEmpleadoL', 'rolL', 'correoL', 'fotoL', 'UsrKpis'];

    // Sesiones propias de los sistemas: lo que escribe cada validaLoginMaster.php
    // (y el index.php de CV), en la carpeta de cada uno o en "/".
    var SISTEMAS_COOKIES = [
        'noEmpleado', 'id_usuario', 'nombredelusuario', 'rol', 'antiguedad', 'diasD',
        'departamento', 'region', 'area', 'nombre', 'gps', 'SesionLogin', 'navSesion',
        'id_usuarioGP', 'noEmpleadoGP', 'nombredelusuarioGP', 'correoGP', 'rolGP', 'departamentoGP', 'fotoGP',
        'noEmpleadoSVC'
    ];
    var SISTEMAS_PATHS = [
        '/', '/loginMaster', '/ControlVehicular', '/horasextra', '/incidencias', '/incidencias/incidencias',
        '/planeacion', '/activos', '/Practicantes', '/gestionPersonal', '/ControlSGC', '/SIVAC'
    ];

    function pedir(accion, datos) {
        var fd = new FormData();
        Object.keys(datos || {}).forEach(function (k) { fd.append(k, datos[k]); });
        fd.append('accion', accion);
        return fetch(URL_VC, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); });
    }

    // El navegador no tiene "borrar cookie": se reescribe con max-age=0 (dura 0
    // segundos) y la descarta. Tiene que ir con el MISMO path con el que se escribió.
    function borrar(nombre, path) {
        document.cookie = nombre + '=; max-age=0; path=' + path + ';';
    }

    // encodeURIComponent también de null ("null"), como index.php.
    function poner(nombre, valor, path, expira) {
        document.cookie = nombre + '=' + encodeURIComponent(valor) + '; expires=' + expira + '; SameSite=Lax; path=' + path + ';';
    }

    function limpiarSistemas() {
        SISTEMAS_COOKIES.forEach(function (c) {
            SISTEMAS_PATHS.forEach(function (p) { borrar(c, p); });
        });
    }

    /** Las mismas cookies que index.php al iniciar sesión (data = una fila de login.php). */
    function escribirSesion(data, expira) {
        // Una *L vieja en /loginMaster taparía a la nueva de "/" dentro del portal.
        SESION_L.forEach(function (c) { borrar(c, '/loginMaster'); });

        var nombreCompleto = (data.nombre_completo && String(data.nombre_completo).trim())
            ? String(data.nombre_completo).trim() : data.nombre;
        poner('id_usuarioL', data.id, '/', expira);
        poner('nombredelusuarioL', nombreCompleto, '/', expira);
        poner('noEmpleadoL', data.noEmpleado, '/', expira);
        poner('rolL', data.rol, '/', expira);
        poner('correoL', data.usuario, '/', expira);
        poner('fotoL', data.foto, '/', expira);
        poner('UsrKpis', data.kpis, '/', expira);

        // Tickets BI (mismo valor que las *L, sufijo BI, sólo en /Tickets).
        poner('id_usuarioBI', data.id, '/Tickets', expira);
        poner('nombredelusuarioBI', data.nombre, '/Tickets', expira);
        poner('noEmpleadoBI', data.noEmpleado, '/Tickets', expira);
        poner('rolBI', data.rol, '/Tickets', expira);
        poner('correoBI', data.usuario, '/Tickets', expira);
        poner('fotoBI', data.foto, '/Tickets', expira);

        // Lo que la pestaña Vehículo y la Sala de Juntas leen sin sufijo
        // (syncCookieNoEmpleado de inicio.php copia noEmpleado; id_usuario lo
        // usa ControlVehicular/acciones_resumen_mensual.php).
        poner('noEmpleado', data.noEmpleado, '/', expira);
        poner('id_usuario', data.id, '/', expira);
    }

    function avisar(mensaje) {
        mensaje = mensaje || 'No se pudo contactar al servidor.';
        if (window.Swal) Swal.fire({ icon: 'error', title: mensaje });
        else alert(mensaje);
    }

    /**
     * La sesión caducó, o la sesión ya no sabe a quién regresar (se perdió, o
     * vcOrigenL se puso a mano): al login, donde index.php avisa «Sesión
     * caducada». Antes se limpian las sesiones de los sistemas y la marca del
     * modo, para que nada se quede con los datos de la otra persona.
     */
    function alLogin(d) {
        limpiarSistemas();
        borrar(COOKIE, '/');
        location.assign(d.redirect || 'index.php?sesion=caducada');
    }

    // Respuesta fallida: al login si caducó; si no, el mensaje.
    function fallo(d) {
        if (d.expirada) alLogin(d);
        else avisar(d.message);
        return false;
    }

    window.vcEntrar = function (noEmpleado) {
        return pedir('entrar', { noEmpleado: noEmpleado }).then(function (d) {
            if (!d.success) return fallo(d);
            var expira = new Date(Date.now() + DURACION).toUTCString();
            limpiarSistemas();
            escribirSesion(d.sesion, expira);
            // Se reescribe en cada brinco: vence junto con la sesión que se está viendo.
            poner(COOKIE, d.origen, '/', expira);
            // La pestaña del letrero (inicio.php) sale abierta con cada persona nueva.
            try { localStorage.removeItem('vcBarraPlegada'); } catch (e) { /* sin almacenamiento */ }
            location.assign('inicio');
            return true;
        }).catch(function () { avisar(); return false; });
    };

    window.vcSalir = function () {
        return pedir('salir').then(function (d) {
            if (!d.success) return fallo(d);
            var expira = new Date(Date.now() + DURACION).toUTCString();
            limpiarSistemas();
            escribirSesion(d.sesion, expira);
            borrar(COOKIE, '/');
            location.assign('inicio');
            return true;
        }).catch(function () { avisar(); return false; });
    };
})();
