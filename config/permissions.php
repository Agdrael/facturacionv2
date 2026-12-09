<?php

$catalog = [];
foreach (['libreria' => 'Librería', 'contaduria' => 'Contaduría'] as $area => $label) {
    foreach (['ventas', 'recibos'] as $kind) {
        $catalog[$area.'.reportes.'.$kind] = 'Consultar y descargar reportes de '.$kind.' de '.$label;
    }
}
foreach (['ver' => 'Consultar ventas e historial', 'crear' => 'Crear ventas', 'reintentar' => 'Reintentar guardado de DTE propios', 'transmitir' => 'Transmitir DTE propios', 'descargar' => 'Descargar DTE propios', 'invalidar' => 'Invalidar DTE de cualquier operador'] as $action => $description) {
    $catalog['libreria.ventas.'.$action] = $description;
}
foreach (['cuentas' => 'cuentas', 'productos' => 'productos', 'recibos' => 'conceptos de recibo', 'clientes' => 'clientes', 'proveedores' => 'proveedores'] as $resource => $label) {
    foreach (['ver' => 'Consultar', 'crear' => 'Crear', 'editar' => 'Editar', 'eliminar' => 'Eliminar'] as $action => $verb) {
        $catalog['contaduria.'.$resource.'.'.$action] = $verb.' '.$label;
    }
}
foreach (['ver' => 'Consultar paquetes', 'crear' => 'Crear paquetes'] as $action => $description) {
    $catalog['contaduria.paquetes.'.$action] = $description;
}
foreach (['ver' => 'Consultar contadores DTE', 'editar' => 'Editar contadores DTE'] as $action => $description) {
    $catalog['contaduria.contadores.'.$action] = $description;
}
foreach (['ver' => 'Consultar roles y permisos', 'crear' => 'Crear roles', 'editar' => 'Editar roles y permisos', 'eliminar' => 'Eliminar roles sin usuarios'] as $action => $description) {
    $catalog['administracion.roles.'.$action] = $description;
}
$catalog['administracion.usuarios.ver'] = 'Consultar usuarios y permisos efectivos';
$catalog['administracion.usuarios.asignar_roles'] = 'Asignar o retirar roles de usuarios';

foreach (['ver' => 'Consultar estado de caja', 'abrir' => 'Abrir la caja asignada', 'cerrar' => 'Cerrar la caja asignada', 'reabrir' => 'Reabrir la caja con código', 'ver_todas' => 'Consultar todas las cajas', 'ver_codigos' => 'Consultar códigos de reapertura'] as $action => $description) {
    $catalog['libreria.cajas.'.$action] = $description;
}
foreach (['ver' => 'Consultar arqueos de la caja asignada', 'ver_todos' => 'Consultar arqueos de todas las cajas', 'cargar' => 'Entregar Excel de arqueo', 'descargar' => 'Descargar archivos de arqueo', 'revisar' => 'Revisar arqueos entregados', 'firmar' => 'Firmar arqueos revisados'] as $action => $description) {
    $catalog['libreria.arqueos.'.$action] = $description;
}

foreach (['ver' => 'Consultar recibos propios', 'ver_todos' => 'Consultar recibos de todos los operadores', 'crear' => 'Emitir recibos', 'descargar' => 'Descargar y reimprimir recibos', 'reintentar' => 'Reintentar aplicaciones de recibos', 'conciliar' => 'Vincular y conciliar obligaciones', 'anular' => 'Anular recibos de cualquier operador'] as $action => $description) {
    $catalog['libreria.recibos.'.$action] = $description;
}

foreach (['ver' => 'Consultar solicitudes propias', 'ver_todas' => 'Consultar todas las solicitudes de Registro', 'crear' => 'Crear solicitudes', 'editar' => 'Editar solicitudes pendientes', 'cancelar' => 'Cancelar solicitudes pendientes', 'descargar' => 'Descargar vales de Registro'] as $action => $description) {
    $catalog['registro.solicitudes.'.$action] = $description;
}
foreach (['ver' => 'Consultar solicitudes pendientes de Registro', 'facturar' => 'Facturar solicitudes de Registro'] as $action => $description) {
    $catalog['libreria.solicitudes_registro.'.$action] = $description;
}

foreach (['ver' => 'Consultar solicitudes propias de CFP', 'ver_todas' => 'Consultar todas las solicitudes de CFP', 'crear' => 'Crear solicitudes de CFP', 'editar' => 'Editar solicitudes pendientes de CFP', 'cancelar' => 'Cancelar solicitudes pendientes de CFP', 'descargar' => 'Descargar vales de CFP'] as $action => $description) {
    $catalog['cfp.solicitudes.'.$action] = $description;
}
foreach (['ver' => 'Consultar solicitudes pendientes de CFP', 'facturar' => 'Facturar solicitudes de CFP'] as $action => $description) {
    $catalog['libreria.solicitudes_cfp.'.$action] = $description;
}

foreach (['ver' => 'Consultar requisiciones de la caja', 'ver_todas' => 'Consultar requisiciones de todas las cajas', 'crear' => 'Emitir requisiciones', 'descargar' => 'Descargar copias internas de requisiciones'] as $action => $description) {
    $catalog['libreria.requisiciones.'.$action] = $description;
}

foreach (['ver' => 'Consultar el historial fiscal de DTE de la caja', 'ver_todos' => 'Consultar DTE de todas las cajas', 'imprimir' => 'Imprimir representaciones fiscales A4'] as $action => $description) {
    $catalog['libreria.dtes.'.$action] = $description;
}

return ['catalog' => $catalog];
