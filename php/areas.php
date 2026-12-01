<?php
// "Ver áreas" de la Coordinación de Planeación.
//   GET  areas.php                   → lista de áreas con PTA del año activo y su estado de revisión
//   GET  areas.php?id=5              → datos de un área y su plan anual completo (12 meses, programado y realizado)
//   GET  areas.php?accion=historial[&anio=2025] y areas.php?id=5&anio=2025 → historial de PTA finalizados
//   POST areas.php?accion=revisar    → Planeación acepta o rechaza un PTA en revisión.
//        Recibe JSON {id: 5, decision: "aceptar" | "rechazar", motivo: "..."} (motivo obligatorio al rechazar)
//
// Solo pueden entrar las cuentas de Planeación (o Admin). La lista incluye a todas las áreas con PTA,
// también a Planeación (su PTA lo captura en sus pantallas de siempre, aquí solo se consulta).

require "sesion.php";
requerirPlaneacion();
require "conexion.php";

$anio = anioActivo($conexion);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['accion'] ?? '') === 'revisar') {
        $datos = json_decode(file_get_contents("php://input"), true);
        $mensaje = revisarPlan($conexion, $datos, $anio);
        $respuesta = detalleArea($conexion, (int) ($datos['id'] ?? 0), $anio);
        $respuesta["mensaje"] = $mensaje;
        responderJson($respuesta);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['accion'] ?? '') === 'permitir_avance') {
        $datos = json_decode(file_get_contents("php://input"), true);
        $mensaje = permitirModificarAvance($conexion, (int) ($datos['id'] ?? 0), $anio);
        $respuesta = detalleArea($conexion, (int) ($datos['id'] ?? 0), $anio);
        $respuesta["mensaje"] = $mensaje;
        responderJson($respuesta);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['accion'] ?? '') === 'cierre') {
        $datos = json_decode(file_get_contents("php://input"), true);
        $mensaje = cambiarCierreHabilitado($conexion, (int) ($datos['id'] ?? 0), (int) ($datos['periodo'] ?? 0), $anio);
        $respuesta = detalleArea($conexion, (int) ($datos['id'] ?? 0), $anio);
        $respuesta["mensaje"] = $mensaje;
        responderJson($respuesta);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['accion'] ?? '') === 'enviar_observaciones') {
        $datos = json_decode(file_get_contents("php://input"), true);
        $mensaje = enviarObservaciones($conexion, (int) ($datos['id'] ?? 0), (int) ($datos['periodo'] ?? 0), $anio);
        $respuesta = detalleArea($conexion, (int) ($datos['id'] ?? 0), $anio);
        $respuesta["mensaje"] = $mensaje;
        responderJson($respuesta);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['accion'] ?? '') === 'observacion') {
        $datos = json_decode(file_get_contents("php://input"), true);
        guardarObservacionPlaneacion($conexion, $datos, $anio);
        responderJson(["mensaje" => "Observación guardada."]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        responderJson(["error" => "Método no permitido."], 405);
    }

    // Historial ("Historial de Planes de Trabajo"): solo los PTA de los años que Planeación ya finalizó
    //   ?accion=historial            → años finalizados
    //   ?accion=historial&anio=2025  → áreas con PTA aceptado ese año
    if (($_GET['accion'] ?? '') === 'historial') {
        if (isset($_GET['anio'])) {
            $anioHistorial = anioDelHistorial($conexion, (int) $_GET['anio']);
            responderJson(["anio" => $anioHistorial, "areas" => areasDelHistorial($conexion, $anioHistorial)]);
        }
        responderJson(["anios" => aniosFinalizados($conexion)]);
    }

    if (isset($_GET['id'])) {
        // ?id=5&anio=2025 → PTA completo de un año del historial (solo lectura)
        if (isset($_GET['anio'])) {
            $anioHistorial = anioDelHistorial($conexion, (int) $_GET['anio']);
            responderJson(detalleArea($conexion, (int) $_GET['id'], $anioHistorial, true));
        }
        responderJson(detalleArea($conexion, (int) $_GET['id'], $anio));
    }
    responderJson([
        "anio" => $anio,
        // Todas las áreas activas; cada una indica si tiene PTA y si ya subió el avance del mes
        "areas" => listaAreas($conexion, $anio),
    ]);
} catch (mysqli_sql_exception $e) {
    error_log("areas.php: " . $e->getMessage());
    responderJson(["error" => "Ocurrió un error al consultar la base de datos."], 500);
}

// ---------------------------------------------------------------------

// Todas las áreas activas (incluida Planeación) para la lista de Ver áreas.
//   tiene_pta  → Planeación ya ACEPTÓ su PTA del año indicado (mientras no lo acepte, cuenta como "sin PTA")
//   con_plan   → ya guardó su Programación/PTA (aunque esté en borrador, en revisión o rechazado)
//   avance_mes → ya subió (botón "Subir avance") el avance del mes en curso
// Las tarjetas del resumen filtran la tabla con estos datos.
function listaAreas($conexion, $anio)
{
    $mes = mesDeCaptura($anio); // 0 si el PTA activo no es del año en curso
    // LEFT JOIN con planes_trabajo: también aparecen las áreas sin plan de ese año
    $consulta = mysqli_prepare(
        $conexion,
        "SELECT ur.id, ur.nombre, t.nombre AS tipo, ur.responsable_nombre AS responsable,
                p.estado AS estado_plan, p.estado_final,
                p.estado = 'APROBADO' AS tiene_pta,
                p.id IS NOT NULL AS con_plan,
                EXISTS (SELECT 1 FROM avances_subidos s WHERE s.plan_id = p.id AND s.mes = ?) AS avance_mes
         FROM unidades_responsables ur
         LEFT JOIN tipo_unidad t ON t.id = ur.tipo_unidad_id
         LEFT JOIN planes_trabajo p ON p.unidad_responsable_id = ur.id AND p.anio = ?
         WHERE ur.activo = 1
         ORDER BY ur.nombre"
    );
    mysqli_stmt_bind_param($consulta, "ii", $mes, $anio);
    mysqli_stmt_execute($consulta);
    $areas = mysqli_fetch_all(mysqli_stmt_get_result($consulta), MYSQLI_ASSOC);
    mysqli_stmt_close($consulta);

    foreach ($areas as &$area) {
        $area['id'] = (int) $area['id'];
        $area['tiene_pta'] = (bool) $area['tiene_pta'];
        $area['con_plan'] = (bool) $area['con_plan'];
        $area['avance_mes'] = (bool) $area['avance_mes'];
    }
    return $areas;
}

// $historial = true: consulta de un año ya finalizado (también áreas que después se dieron de baja)
function detalleArea($conexion, $unidadId, $anio, $historial = false)
{
    $consulta = mysqli_prepare(
        $conexion,
        "SELECT ur.id, ur.nombre, t.nombre AS tipo, ur.responsable_nombre AS responsable, c.nombre AS cargo,
                ur.telefono, ur.correo_institucional, ur.correo_personal
         FROM unidades_responsables ur
         LEFT JOIN tipo_unidad t ON t.id = ur.tipo_unidad_id
         LEFT JOIN cargos c ON c.id = ur.cargo_id
         WHERE ur.id = ?" . ($historial ? "" : " AND ur.activo = 1")
    );
    mysqli_stmt_bind_param($consulta, "i", $unidadId);
    mysqli_stmt_execute($consulta);
    $unidad = mysqli_fetch_assoc(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);

    if (!$unidad) {
        responderJson(["error" => "No se encontró el área solicitada."], 404);
    }
    $unidad['id'] = (int) $unidad['id'];

    $consulta = mysqli_prepare(
        $conexion,
        "SELECT p.id, p.estado, p.observaciones_planeacion, p.fecha_envio, p.fecha_revision
         FROM planes_trabajo p
         WHERE p.unidad_responsable_id = ? AND p.anio = ?"
    );
    mysqli_stmt_bind_param($consulta, "ii", $unidadId, $anio);
    mysqli_stmt_execute($consulta);
    $plan = mysqli_fetch_assoc(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);

    $respuesta = [
        "anio" => $anio,
        "finalizado" => ptaFinalizado($conexion, $anio),   // PTA cerrado: ya no se acepta ni rechaza
        "semestre_actual" => semestreActual($anio),         // 1 o 2: la pestaña con la que abre el detalle
        "unidad" => $unidad,
        "plan" => $plan ? [
            "estado" => $plan['estado'],
            "observaciones" => $plan['observaciones_planeacion'],
            "fecha_envio" => $plan['fecha_envio'],
            "fecha_revision" => $plan['fecha_revision'],
            // Meses subidos que Planeación puede volver a habilitar (los abiertos por la regla)
            "meses_para_habilitar" => $plan['estado'] === 'APROBADO' && !ptaFinalizado($conexion, $anio)
                ? mesesParaHabilitar($conexion, $anio, (int) $plan['id']) : [],
            // Seguimientos (1, 2) cuyas Evidencias, Causas y Acuerdos ya subió el área (bloqueados)
            "cierres_bloqueados" => $plan['estado'] === 'APROBADO' && !ptaFinalizado($conexion, $anio)
                ? cierresBloqueados($conexion, (int) $plan['id']) : [],
            // Mes del último avance que subió el área (para "Avance de noviembre enviado"); null si no hay
            "ultimo_mes_subido" => ultimoMesSubido($conexion, (int) $plan['id']),
            // Meses (1-12) cuyo Realizado ya cuenta: los que ya terminaron y los que el área ya subió.
            // Si el área no envió nada en ellos, se muestran como 0 en lugar de vacíos.
            "meses_realizado_cerrados" => $plan['estado'] === 'APROBADO'
                ? mesesRealizadoCerrados($conexion, $anio, (int) $plan['id']) : [],
            // Campos de cierre de cada seguimiento: se ven al terminar el semestre y si el área ya subió su avance;
            // Planeación escribe sus Observaciones mientras el PTA esté aceptado y sin finalizar
            // Seguimiento en el que Planeación habilitó a mano los campos de cierre (0 = ninguno, 1 o 2)
            "cierre_habilitado" => cierreHabilitadoPorPlaneacion($conexion, (int) $plan['id']),
            // ¿Hay observaciones de Planeación escritas que todavía no se envían al área?
            // ¿Hay observaciones escritas sin enviar? Por seguimiento: {1: bool, 2: bool}
            "observaciones_pendientes" => [
                1 => observacionesPendientes($conexion, (int) $plan['id'], 1),
                2 => observacionesPendientes($conexion, (int) $plan['id'], 2),
            ],
            "cierre" => [
                1 => estadoCierre($conexion, $anio, $plan, 1),
                2 => estadoCierre($conexion, $anio, $plan, 2),
            ],
        ] : null,
        "acciones" => $plan ? agregarCierres($conexion, (int) $plan['id'], accionesDelPlan($conexion, (int) $plan['id'], $historial)) : [],
    ];
    if ($historial && $plan) {
        $respuesta = ajustarDetalleHistorial($conexion, $respuesta, (int) $plan['id']);
    }
    return $respuesta;
}

// Historial: el PTA ya finalizado se muestra tal como quedó, "hasta donde llegó el área":
//   - Realizado: todo lo que el área capturó, aunque no haya presionado "Subir avance"
//   - todos los meses cuentan (un mes sin capturar se ve como 0)
//   - Evidencias, Causas, Acuerdos y Observaciones de cada seguimiento que el área empezó, en solo lectura
function ajustarDetalleHistorial($conexion, $respuesta, $planId)
{
    $respuesta['plan']['meses_realizado_cerrados'] = range(1, 12);
    foreach ([1, 2] as $periodo) {
        $respuesta['plan']['cierre'][$periodo] = [
            "visible" => obtenerSeguimientoId($conexion, $planId, $periodo) !== null,
            "subido" => true,
            "observaciones_enviadas" => fechaObservaciones($conexion, $planId, $periodo),
            "editable" => false,
        ];
    }
    return $respuesta;
}

// Id del seguimiento (1 o 2) del plan, o null si el área nunca lo abrió
function obtenerSeguimientoId($conexion, $planId, $periodo)
{
    $consulta = mysqli_prepare($conexion, "SELECT id FROM seguimientos WHERE plan_id = ? AND periodo = ?");
    mysqli_stmt_bind_param($consulta, "ii", $planId, $periodo);
    mysqli_stmt_execute($consulta);
    $fila = mysqli_fetch_row(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);
    return $fila ? (int) $fila[0] : null;
}

// ---------------------------------------------------------------------
// Historial ("Historial de Planes de Trabajo")
// ---------------------------------------------------------------------

// Años cuyo PTA ya finalizó Planeación (el más reciente primero)
function aniosFinalizados($conexion)
{
    $filas = mysqli_fetch_all(mysqli_query($conexion, "SELECT anio FROM periodos WHERE finalizado = 1 ORDER BY anio DESC"));
    return array_map(fn($fila) => (int) $fila[0], $filas);
}

// Solo se consultan en el historial los años ya finalizados
function anioDelHistorial($conexion, $anio)
{
    if (!ptaFinalizado($conexion, $anio)) {
        responderJson(["error" => "El PTA de ese año todavía no se finaliza, por eso aún no está en el historial."], 404);
    }
    return $anio;
}

// Áreas con PTA aceptado en ese año. El responsable es el que firmó el PTA de ese año.
function areasDelHistorial($conexion, $anio)
{
    $consulta = mysqli_prepare(
        $conexion,
        "SELECT ur.id, ur.nombre, t.nombre AS tipo, p.responsable_nombre AS responsable
         FROM planes_trabajo p
         JOIN unidades_responsables ur ON ur.id = p.unidad_responsable_id
         LEFT JOIN tipo_unidad t ON t.id = ur.tipo_unidad_id
         WHERE p.anio = ? AND p.estado = 'APROBADO'
         ORDER BY ur.nombre"
    );
    mysqli_stmt_bind_param($consulta, "i", $anio);
    mysqli_stmt_execute($consulta);
    $areas = mysqli_fetch_all(mysqli_stmt_get_result($consulta), MYSQLI_ASSOC);
    mysqli_stmt_close($consulta);
    foreach ($areas as &$area) {
        $area['id'] = (int) $area['id'];
    }
    return $areas;
}

// Acepta o rechaza el PTA de un área. Solo se puede revisar un PTA en revisión (ENVIADO).
// Devuelve el mensaje para mostrar; si algo está mal responde con el error.
function revisarPlan($conexion, $datos, $anio)
{
    $unidadId = (int) ($datos['id'] ?? 0);
    $decision = $datos['decision'] ?? '';
    $motivo = trim((string) ($datos['motivo'] ?? ''));

    if (!in_array($decision, ['aceptar', 'rechazar'], true)) {
        responderJson(["error" => "Decisión no válida."], 422);
    }
    if ($decision === 'rechazar' && $motivo === '') {
        responderJson(["error" => "Escribe el motivo del rechazo para que el área sepa qué corregir."], 422);
    }
    if (mb_strlen($motivo) > 2000) {
        responderJson(["error" => "El motivo es muy largo (máximo 2000 caracteres)."], 422);
    }

    if (ptaFinalizado($conexion, $anio)) {
        responderJson(["error" => "El PTA $anio ya fue finalizado; no se puede revisar."], 409);
    }

    mysqli_begin_transaction($conexion);
    $consulta = mysqli_prepare(
        $conexion,
        "SELECT id, estado FROM planes_trabajo WHERE unidad_responsable_id = ? AND anio = ? FOR UPDATE"
    );
    mysqli_stmt_bind_param($consulta, "ii", $unidadId, $anio);
    mysqli_stmt_execute($consulta);
    $plan = mysqli_fetch_assoc(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);

    if (!$plan) {
        mysqli_rollback($conexion);
        responderJson(["error" => "Esta área no tiene PTA de este año."], 404);
    }
    if ($plan['estado'] !== 'ENVIADO') {
        mysqli_rollback($conexion);
        $estados = ['APROBADO' => 'ya fue aceptado', 'CON OBSERVACIONES' => 'fue rechazado y el área lo está corrigiendo'];
        $texto = $estados[$plan['estado']] ?? 'no está en revisión';
        responderJson(["error" => "Este PTA $texto."], 409);
    }

    $planId = (int) $plan['id'];
    $nuevoEstado = $decision === 'aceptar' ? 'APROBADO' : 'CON OBSERVACIONES';
    $observaciones = $decision === 'rechazar' ? $motivo : null;
    $revisor = $_SESSION['usuario_id'] ?? null;

    $consulta = mysqli_prepare(
        $conexion,
        "UPDATE planes_trabajo
         SET estado = ?, observaciones_planeacion = ?, revisado_por = ?, fecha_revision = NOW()
         WHERE id = ?"
    );
    mysqli_stmt_bind_param($consulta, "ssii", $nuevoEstado, $observaciones, $revisor, $planId);
    mysqli_stmt_execute($consulta);
    mysqli_stmt_close($consulta);

    if ($decision === 'aceptar') {
        registrarBitacora($conexion, "planes_trabajo", $planId, "APROBAR", "PTA aceptado");
    } else {
        registrarBitacora($conexion, "planes_trabajo", $planId, "OBSERVAR", "PTA rechazado: $motivo");
    }
    mysqli_commit($conexion);

    return $decision === 'aceptar'
        ? "PTA aceptado. El área ya puede capturar sus avances en los seguimientos."
        : "PTA rechazado. El área verá el motivo y podrá corregirlo.";
}

// Acciones del plan con sus textos y los 12 meses de programado (p) y realizado (r)
// $todoLoCapturado = true (historial): Realizado es todo lo que el área capturó, lo haya subido o no
function accionesDelPlan($conexion, $planId, $todoLoCapturado = false)
{
    $consulta = mysqli_prepare(
        $conexion,
        "SELECT a.id, a.descripcion, a.con_recursos,
                a.beneficiados, a.responsables, a.participantes, a.observaciones_generales,
                CONCAT(p.clave, '. ', p.nombre) AS proyecto,
                CONCAT(l.clave, '. ', l.descripcion) AS linea,
                u.nombre AS unidad_medida
         FROM acciones_estrategicas a
         JOIN lineas_accion l ON l.id = a.lineas_accion_id
         JOIN objetivos_especificos o ON o.id = l.objetivo_id
         JOIN proyectos_institucionales p ON p.id = o.proyecto_id
         JOIN unidades_medida u ON u.id = a.unidad_medida_id
         WHERE a.plan_id = ?
         ORDER BY a.orden, a.id"
    );
    mysqli_stmt_bind_param($consulta, "i", $planId);
    mysqli_stmt_execute($consulta);
    $resultado = mysqli_stmt_get_result($consulta);

    $acciones = [];
    while ($fila = mysqli_fetch_assoc($resultado)) {
        $acciones[(int) $fila['id']] = [
            "id" => (int) $fila['id'],
            "proyecto" => $fila['proyecto'],
            "linea" => $fila['linea'],
            "descripcion" => $fila['descripcion'],
            "con_recursos" => (int) $fila['con_recursos'],
            "unidad_medida" => $fila['unidad_medida'],
            "beneficiados" => $fila['beneficiados'],
            "responsables" => $fila['responsables'],
            "participantes" => $fila['participantes'],
            "observaciones_generales" => $fila['observaciones_generales'],
            "p" => array_fill(0, 12, 0),
            "r" => array_fill(0, 12, 0),
        ];
    }
    mysqli_stmt_close($consulta);

    if ($acciones) {
        $consulta = mysqli_prepare(
            $conexion,
            // Planeación solo ve lo que el área subió con "Subir avance" (realizado_enviado),
            // no lo que el área está capturando todavía (realizado). En el historial, todo lo capturado.
            "SELECT m.accion_id, m.mes, m.programado, " . ($todoLoCapturado ? "m.realizado" : "m.realizado_enviado") . " AS realizado
             FROM metas_mensuales m JOIN acciones_estrategicas a ON a.id = m.accion_id
             WHERE a.plan_id = ?"
        );
        mysqli_stmt_bind_param($consulta, "i", $planId);
        mysqli_stmt_execute($consulta);
        $resultado = mysqli_stmt_get_result($consulta);
        while ($meta = mysqli_fetch_assoc($resultado)) {
            $indice = (int) $meta['mes'] - 1;
            $acciones[(int) $meta['accion_id']]['p'][$indice] = (int) $meta['programado'];
            $acciones[(int) $meta['accion_id']]['r'][$indice] = (int) $meta['realizado'];
        }
        mysqli_stmt_close($consulta);
    }

    return array_values($acciones);
}

// Meses que el área ya subió y que Planeación puede volver a habilitar:
// solo los que la regla deja capturar ahora (el mes en curso, o todos si están habilitados).
function mesesParaHabilitar($conexion, $anio, $planId)
{
    return array_values(array_intersect(mesesSubidos($conexion, $planId), mesesDeCaptura($conexion, $anio)));
}

// Planeación permite que el área vuelva a modificar el avance que ya subió (el del mes en curso).
function permitirModificarAvance($conexion, $unidadId, $anio)
{
    if (ptaFinalizado($conexion, $anio)) {
        responderJson(["error" => "El PTA $anio ya fue finalizado."], 409);
    }
    $consulta = mysqli_prepare($conexion, "SELECT id, estado FROM planes_trabajo WHERE unidad_responsable_id = ? AND anio = ?");
    mysqli_stmt_bind_param($consulta, "ii", $unidadId, $anio);
    mysqli_stmt_execute($consulta);
    $plan = mysqli_fetch_assoc(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);
    if (!$plan || $plan['estado'] !== 'APROBADO') {
        responderJson(["error" => "Esta área no tiene un PTA aceptado."], 409);
    }

    $planId = (int) $plan['id'];
    $meses = mesesParaHabilitar($conexion, $anio, $planId);
    $cierres = cierresBloqueados($conexion, $planId);
    if (!$meses && !$cierres) {
        responderJson(["error" => "No hay avances subidos que se puedan habilitar."], 409);
    }

    // Evidencias, Causas y Acuerdos ya subidos: se vuelven a poder modificar
    if ($cierres) {
        $consulta = mysqli_prepare($conexion, "UPDATE seguimientos SET cierre_bloqueado = 0 WHERE plan_id = ?");
        mysqli_stmt_bind_param($consulta, "i", $planId);
        mysqli_stmt_execute($consulta);
        mysqli_stmt_close($consulta);
    }

    $borrar = mysqli_prepare($conexion, "DELETE FROM avances_subidos WHERE plan_id = ? AND mes = ?");
    foreach ($meses as $mes) {
        mysqli_stmt_bind_param($borrar, "ii", $planId, $mes);
        mysqli_stmt_execute($borrar);
    }
    mysqli_stmt_close($borrar);

    $partes = [];
    if ($meses) $partes[] = "su avance de " . implode(', ', array_map('nombreMes', $meses));
    if ($cierres) $partes[] = "sus evidencias";
    $texto = implode(' y ', $partes);
    registrarBitacora($conexion, "planes_trabajo", $planId, "EDITAR", "Permitió modificar $texto");
    return "El área ya puede modificar $texto. Cuando lo vuelva a subir, se bloqueará otra vez.";
}

// Mes del último avance que subió el área (el más reciente; si subió varios a la vez, el mayor).
// null si no ha subido ninguno o si Planeación lo volvió a habilitar y todavía no lo sube otra vez.
function ultimoMesSubido($conexion, $planId)
{
    $consulta = mysqli_prepare(
        $conexion,
        "SELECT mes FROM avances_subidos WHERE plan_id = ? ORDER BY fecha_subido DESC, mes DESC LIMIT 1"
    );
    mysqli_stmt_bind_param($consulta, "i", $planId);
    mysqli_stmt_execute($consulta);
    $fila = mysqli_fetch_row(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);
    return $fila ? (int) $fila[0] : null;
}

// Seguimiento (1 o 2) del plan, solo si el área ya subió su avance; null si no
function seguimientoSubido($conexion, $planId, $periodo)
{
    $consulta = mysqli_prepare(
        $conexion,
        "SELECT id FROM seguimientos WHERE plan_id = ? AND periodo = ? AND fecha_envio IS NOT NULL"
    );
    mysqli_stmt_bind_param($consulta, "ii", $planId, $periodo);
    mysqli_stmt_execute($consulta);
    $fila = mysqli_fetch_row(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);
    return $fila ? (int) $fila[0] : null;
}

// ¿Se ven los campos de cierre de ese seguimiento y Planeación puede escribir sus Observaciones?
function estadoCierre($conexion, $anio, $plan, $periodo)
{
    $visible = cierreVisible($conexion, $anio, $periodo, (int) $plan['id']);
    $subido = seguimientoSubido($conexion, (int) $plan['id'], $periodo) !== null;
    // Planeación solo envía sus observaciones UNA vez por seguimiento: después ya no se modifican
    $enviadas = fechaObservaciones($conexion, (int) $plan['id'], $periodo);
    return [
        "visible" => $visible,
        "subido" => $subido,
        "observaciones_enviadas" => $enviadas,   // fecha en que Planeación las envió (o null)
        "editable" => $visible && $subido && $enviadas === null
            && $plan['estado'] === 'APROBADO' && !ptaFinalizado($conexion, $anio),
    ];
}

// Fecha en que Planeación envió sus observaciones de ese seguimiento (null si todavía no las envía)
function fechaObservaciones($conexion, $planId, $periodo)
{
    $consulta = mysqli_prepare($conexion, "SELECT fecha_observaciones FROM seguimientos WHERE plan_id = ? AND periodo = ?");
    mysqli_stmt_bind_param($consulta, "ii", $planId, $periodo);
    mysqli_stmt_execute($consulta);
    $fila = mysqli_fetch_row(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);
    return $fila[0] ?? null;
}

// Agrega a cada acción los campos de cierre de los 2 seguimientos (solo de los que el área ya subió)
function agregarCierres($conexion, $planId, $acciones)
{
    foreach ($acciones as &$accion) {
        $accion['cierre'] = [1 => null, 2 => null];
    }
    unset($accion);

    foreach ([1, 2] as $periodo) {
        $seguimientoId = seguimientoSubido($conexion, $planId, $periodo);
        if (!$seguimientoId) continue;
        $consulta = mysqli_prepare(
            $conexion,
            "SELECT accion_id, evidencias, causas_incumplimiento, acuerdos_compromisos, observaciones_planeacion
             FROM seguimientos_acciones WHERE seguimiento_id = ?"
        );
        mysqli_stmt_bind_param($consulta, "i", $seguimientoId);
        mysqli_stmt_execute($consulta);
        $porAccion = [];
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($consulta), MYSQLI_ASSOC) as $fila) {
            $porAccion[(int) $fila['accion_id']] = $fila;
        }
        mysqli_stmt_close($consulta);

        foreach ($acciones as &$accion) {
            $fila = $porAccion[$accion['id']] ?? [];
            $accion['cierre'][$periodo] = [
                "evidencias" => $fila['evidencias'] ?? '',
                "causas" => $fila['causas_incumplimiento'] ?? '',
                "acuerdos" => $fila['acuerdos_compromisos'] ?? '',
                "observaciones_planeacion" => $fila['observaciones_planeacion'] ?? '',
            ];
        }
        unset($accion);
    }
    return $acciones;
}

// Planeación escribe sus Observaciones de una acción en un seguimiento.
// Recibe {id: unidad, periodo: 1|2, accion_id, texto}
function guardarObservacionPlaneacion($conexion, $datos, $anio)
{
    $unidadId = (int) ($datos['id'] ?? 0);
    $periodo = (int) ($datos['periodo'] ?? 0);
    $accionId = (int) ($datos['accion_id'] ?? 0);
    $texto = trim((string) ($datos['texto'] ?? ''));
    if ($periodo !== 1 && $periodo !== 2) {
        responderJson(["error" => "Seguimiento no válido."], 422);
    }
    if (mb_strlen($texto) > 2000) {
        responderJson(["error" => "La observación es muy larga (máximo 2000 caracteres)."], 422);
    }

    $consulta = mysqli_prepare($conexion, "SELECT id, estado FROM planes_trabajo WHERE unidad_responsable_id = ? AND anio = ?");
    mysqli_stmt_bind_param($consulta, "ii", $unidadId, $anio);
    mysqli_stmt_execute($consulta);
    $plan = mysqli_fetch_assoc(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);
    if (!$plan) {
        responderJson(["error" => "Esta área no tiene PTA de este año."], 404);
    }
    $estado = estadoCierre($conexion, $anio, $plan, $periodo);
    if ($estado['observaciones_enviadas']) {
        responderJson(["error" => "Las observaciones de este seguimiento ya se enviaron y no se pueden modificar."], 409);
    }
    if (!$estado['editable']) {
        responderJson(["error" => "Todavía no se pueden escribir observaciones en este seguimiento."], 409);
    }

    // La acción tiene que ser de este plan
    $consulta = mysqli_prepare($conexion, "SELECT id FROM acciones_estrategicas WHERE id = ? AND plan_id = ?");
    $planId = (int) $plan['id'];
    mysqli_stmt_bind_param($consulta, "ii", $accionId, $planId);
    mysqli_stmt_execute($consulta);
    $existe = mysqli_fetch_row(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);
    if (!$existe) {
        responderJson(["error" => "La acción no pertenece a esta área."], 422);
    }

    $seguimientoId = seguimientoSubido($conexion, $planId, $periodo);
    $valor = $texto === '' ? null : $texto;
    $consulta = mysqli_prepare(
        $conexion,
        "INSERT INTO seguimientos_acciones (seguimiento_id, accion_id, observaciones_planeacion) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE observaciones_planeacion = VALUES(observaciones_planeacion)"
    );
    mysqli_stmt_bind_param($consulta, "iis", $seguimientoId, $accionId, $valor);
    mysqli_stmt_execute($consulta);
    mysqli_stmt_close($consulta);
    registrarBitacora($conexion, "seguimientos", $seguimientoId, "EDITAR", "Borrador de observación de Planeación (seguimiento $periodo)");
}

// Planeación habilita a mano los campos de cierre de UN seguimiento de un área ($periodo = 1 o 2),
// sin esperar a julio / diciembre; con $periodo = 0 los quita. Si ya tocan por fecha, se siguen viendo.
function cambiarCierreHabilitado($conexion, $unidadId, $periodo, $anio)
{
    if (!in_array($periodo, [0, 1, 2], true)) {
        responderJson(["error" => "Semestre no válido."], 422);
    }
    if (ptaFinalizado($conexion, $anio)) {
        responderJson(["error" => "El PTA $anio ya fue finalizado."], 409);
    }
    $consulta = mysqli_prepare($conexion, "SELECT id, estado FROM planes_trabajo WHERE unidad_responsable_id = ? AND anio = ?");
    mysqli_stmt_bind_param($consulta, "ii", $unidadId, $anio);
    mysqli_stmt_execute($consulta);
    $plan = mysqli_fetch_assoc(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);
    if (!$plan || $plan['estado'] !== 'APROBADO') {
        responderJson(["error" => "Esta área no tiene un PTA aceptado."], 409);
    }

    $planId = (int) $plan['id'];
    // Si las evidencias de ese semestre ya se muestran (por fecha), no hace falta habilitarlas
    if ($periodo && cierreVisible($conexion, $anio, $periodo, $planId)) {
        responderJson(["error" => "Las evidencias de ese semestre ya se muestran."], 409);
    }
    $consulta = mysqli_prepare($conexion, "UPDATE planes_trabajo SET cierre_habilitado = ? WHERE id = ?");
    mysqli_stmt_bind_param($consulta, "ii", $periodo, $planId);
    mysqli_stmt_execute($consulta);
    mysqli_stmt_close($consulta);

    $nombre = [1 => 'Primer seguimiento', 2 => 'Segundo seguimiento'][$periodo] ?? '';
    registrarBitacora($conexion, "planes_trabajo", $planId, "EDITAR",
        $periodo ? "Mostró Evidencias, Causas y Acuerdos del $nombre" : "Ocultó Evidencias, Causas y Acuerdos");
    return $periodo
        ? "El área ya puede llenar Evidencias, Causas y Acuerdos en su $nombre."
        : "Se ocultaron las evidencias. El área ya no las ve hasta que las vuelvas a mostrar.";
}

// ¿Hay observaciones de Planeación (borrador) distintas a las que ya se enviaron al área?
// Con $periodo, solo de ese seguimiento; sin él, de los dos.
function observacionesPendientes($conexion, $planId, $periodo = 0)
{
    $consulta = mysqli_prepare(
        $conexion,
        "SELECT COUNT(*) FROM seguimientos_acciones sa JOIN seguimientos s ON s.id = sa.seguimiento_id
         WHERE s.plan_id = ? AND (? = 0 OR s.periodo = ?)
           AND NOT (sa.observaciones_planeacion <=> sa.observaciones_enviadas)"
    );
    mysqli_stmt_bind_param($consulta, "iii", $planId, $periodo, $periodo);
    mysqli_stmt_execute($consulta);
    $total = (int) mysqli_fetch_row(mysqli_stmt_get_result($consulta))[0];
    mysqli_stmt_close($consulta);
    return $total > 0;
}

// Planeación envía al área sus observaciones de UN seguimiento: el borrador pasa a ser lo que ve el área.
// Solo se puede una vez: después quedan fijas y ya no se pueden modificar.
function enviarObservaciones($conexion, $unidadId, $periodo, $anio)
{
    if ($periodo !== 1 && $periodo !== 2) {
        responderJson(["error" => "Seguimiento no válido."], 422);
    }
    if (ptaFinalizado($conexion, $anio)) {
        responderJson(["error" => "El PTA $anio ya fue finalizado."], 409);
    }
    $consulta = mysqli_prepare($conexion, "SELECT id FROM planes_trabajo WHERE unidad_responsable_id = ? AND anio = ?");
    mysqli_stmt_bind_param($consulta, "ii", $unidadId, $anio);
    mysqli_stmt_execute($consulta);
    $plan = mysqli_fetch_assoc(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);
    if (!$plan) {
        responderJson(["error" => "Esta área no tiene PTA de este año."], 404);
    }
    $planId = (int) $plan['id'];
    if (fechaObservaciones($conexion, $planId, $periodo)) {
        responderJson(["error" => "Las observaciones de este seguimiento ya se enviaron y no se pueden modificar."], 409);
    }
    if (!observacionesPendientes($conexion, $planId, $periodo)) {
        responderJson(["error" => "Escribe al menos una observación antes de enviarlas."], 409);
    }

    // Copia el borrador a lo que ve el área y marca el seguimiento como "observaciones enviadas" (queda fijo)
    $consulta = mysqli_prepare(
        $conexion,
        "UPDATE seguimientos_acciones sa JOIN seguimientos s ON s.id = sa.seguimiento_id
         SET sa.observaciones_enviadas = sa.observaciones_planeacion
         WHERE s.plan_id = ? AND s.periodo = ?"
    );
    mysqli_stmt_bind_param($consulta, "ii", $planId, $periodo);
    mysqli_stmt_execute($consulta);
    mysqli_stmt_close($consulta);
    $consulta = mysqli_prepare(
        $conexion,
        "UPDATE seguimientos SET fecha_observaciones = NOW(), fecha_modificacion = fecha_modificacion
         WHERE plan_id = ? AND periodo = ?"
    );
    mysqli_stmt_bind_param($consulta, "ii", $planId, $periodo);
    mysqli_stmt_execute($consulta);
    mysqli_stmt_close($consulta);

    $nombre = $periodo === 1 ? 'Primer seguimiento' : 'Segundo seguimiento';
    registrarBitacora($conexion, "planes_trabajo", $planId, "OBSERVAR", "Envió sus observaciones del $nombre al área");
    return "Observaciones enviadas. El área ya las puede ver en su $nombre.";
}

// Seguimientos (1, 2) cuyas Evidencias, Causas y Acuerdos ya subió el área y quedaron bloqueados
function cierresBloqueados($conexion, $planId)
{
    $consulta = mysqli_prepare($conexion, "SELECT periodo FROM seguimientos WHERE plan_id = ? AND cierre_bloqueado = 1 ORDER BY periodo");
    mysqli_stmt_bind_param($consulta, "i", $planId);
    mysqli_stmt_execute($consulta);
    $periodos = array_map('intval', array_column(mysqli_fetch_all(mysqli_stmt_get_result($consulta)), 0));
    mysqli_stmt_close($consulta);
    return $periodos;
}

// Semestre en el que va el área: 1 (enero a junio) o 2 (julio a diciembre).
// Un PTA de un año pasado ya está en el segundo; uno de un año que no llega, en el primero.
function semestreActual($anio)
{
    $mes = mesDeCaptura($anio);
    if ($mes === 0) {
        return (int) $anio < (int) date('Y') ? 2 : 1;
    }
    return $mes <= 6 ? 1 : 2;
}
