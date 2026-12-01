// Archivo PHP que lee (GET) y guarda (POST) el seguimiento. periodo=2 → julio a diciembre
const API_SEGUIMIENTO = '../php/seguimiento.php?periodo=2';
const PAGINA_LOGIN = '../InicioSesion/inicioSesion.html';
const PAGINA_PROGRAMACION = '../Programacion/programacion.html';

document.addEventListener('DOMContentLoaded', () => {
  cargarSeguimiento();

  // Evento para guardar el formulario con confirmación
  const formSeg2 = document.getElementById('formSeguimiento2');
  const modalConfirmar = document.getElementById('ventanaConfirmar');
  const btnConfirmarSi = document.getElementById('btnConfirmarSi');
  const btnConfirmarNo = document.getElementById('btnConfirmarNo');
  const btnCerrarVentana = document.getElementById('btnCerrarVentana');

  if (formSeg2) {
    formSeg2.addEventListener('submit', (e) => {
      e.preventDefault();
      abrirModalConfirmacion('¿Subir tu avance a Planeación? Planeación verá lo que capturaste hasta ahora.');
    });
  }

  if (btnConfirmarNo) {
    btnConfirmarNo.addEventListener('click', cerrarModalConfirmacion);
  }

  if (btnCerrarVentana) {
    btnCerrarVentana.addEventListener('click', cerrarModalConfirmacion);
  }

  if (btnConfirmarSi) {
    btnConfirmarSi.addEventListener('click', () => {
      cerrarModalConfirmacion();
      guardarSeguimiento();
    });
  }

  // Cerrar al hacer clic en el fondo fuera del modal
  if (modalConfirmar) {
    modalConfirmar.addEventListener('click', (e) => {
      if (e.target === modalConfirmar) {
        cerrarModalConfirmacion();
      }
    });
  }

  // Cerrar modal con tecla Escape
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      cerrarModalConfirmacion();
    }
  });
});

// FUNCIONES DEL MODAL DE CONFIRMACIÓN
function abrirModalConfirmacion(mensaje) {
  const modal = document.getElementById('ventanaConfirmar');
  const titulo = document.getElementById('ventanaTitulo');
  const icono = document.getElementById('ventanaIcono');
  const texto = document.getElementById('ventanaTexto');

  if (titulo) titulo.innerText = 'Confirmación';
  if (icono) icono.innerText = '';
  if (texto) texto.innerText = mensaje;

  if (modal) modal.style.display = 'flex';
}

function cerrarModalConfirmacion() {
  const modal = document.getElementById('ventanaConfirmar');
  if (modal) modal.style.display = 'none';
}

// ---------------------------------------------------------------------
// Comunicación con el servidor
// ---------------------------------------------------------------------

// Pide al servidor las acciones del plan con lo programado y lo realizado de julio a diciembre
async function cargarSeguimiento() {
  try {
    const resultado = await leerRespuesta(await fetch(API_SEGUIMIENTO));

    mostrarNombreUnidad(resultado.unidad.nombre);
    const encabezado = document.getElementById('encabezadoSemestre');
    if (encabezado) encabezado.innerText = `SEGUNDO SEMESTRE (${resultado.anio})`;
    mostrarAnioEncabezado(resultado.anio);

    // PTA todavía no aceptado (en revisión, rechazado o sin enviar): la tabla se queda vacía
    // y solo se explica por qué
    if (resultado.hayPlan && resultado.seguimiento.estado_programacion !== 'APROBADO') {
      mostrarMensaje(resultado.seguimiento.motivo_bloqueo || 'Podrás capturar tus avances cuando Planeación acepte tu PTA.', 'info');
      return;
    }

    if (!resultado.hayPlan || resultado.acciones.length === 0) {
      mostrarAvisoSinProgramacion();
      return;
    }

    pintarTabla(resultado.acciones);
    mostrarEstadoSeguimiento(resultado.seguimiento);
    mostrarAvisoAvanceSubido();
  } catch (error) {
    mostrarMensaje(error.message, 'error');
  }
}

// Envía lo realizado de cada acción al servidor
async function guardarSeguimiento() {
  const btnGuardar = document.getElementById('btnGuardarSeguimiento');
  btnGuardar.disabled = true;
  clearTimeout(temporizadorAutoguardado);
  versionGuardada = versionCambios; // lo que sigue guarda todo; evita un envío doble al salir

  try {
    // "Subir avance": guarda y además deja que Planeación vea lo capturado
    const resultado = await leerRespuesta(await fetch(API_SEGUIMIENTO + '&accion=subir', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ acciones: recolectarRealizado() })
    }));
    avisarRealizadoGuardado();
    // Se queda en la misma pestaña: se recarga para ver los meses subidos ya bloqueados,
    // y al cargar se muestra el aviso "Tu avance se subió…"
    try { sessionStorage.setItem(CLAVE_AVANCE_SUBIDO, resultado.mensaje); } catch (e) { /* sin almacenamiento: solo no sale el aviso */ }
    window.location.reload();
  } catch (error) {
    marcarErrores(error.errores);
    mostrarMensaje(error.message, 'error', error.errores);
    btnGuardar.disabled = false;
  }
}

// ---------------------------------------------------------------------
// Guardado automático: lo realizado se guarda solo, un momento después
// de dejar de escribir. No hace falta presionar el botón de guardar.
// ---------------------------------------------------------------------
const ESPERA_AUTOGUARDADO = 1000;   // milisegundos sin escribir antes de guardar
let temporizadorAutoguardado = null;
let versionCambios = 0;             // sube cada vez que el usuario cambia un mes
let versionGuardada = 0;            // la última versión que ya está en el servidor
let guardandoAhora = false;

// Se llama al escribir en un mes de "Realizado": espera a que el usuario deje de escribir
function programarAutoguardado() {
  versionCambios++;
  clearTimeout(temporizadorAutoguardado);
  temporizadorAutoguardado = setTimeout(autoguardar, ESPERA_AUTOGUARDADO);
}

async function autoguardar() {
  clearTimeout(temporizadorAutoguardado);
  if (versionCambios === versionGuardada || guardandoAhora) return;

  guardandoAhora = true;
  const version = versionCambios;
  let huboError = false;

  try {
    await leerRespuesta(await fetch(API_SEGUIMIENTO, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ acciones: recolectarRealizado() })
    }));
    versionGuardada = version;
    marcarErrores(null);
    ocultarAvisoDeError();
    avisarRealizadoGuardado();
  } catch (error) {
    huboError = true;
    marcarErrores(error.errores);
    mostrarMensaje(error.message, 'error', error.errores);
  } finally {
    guardandoAhora = false;
    // Si el usuario siguió escribiendo mientras se guardaba, guardar también eso
    if (!huboError && versionCambios !== versionGuardada) autoguardar();
  }
}

// Si el usuario sale de la página antes de que se guarde, enviar lo pendiente
window.addEventListener('pagehide', () => {
  if (versionCambios === versionGuardada) return;
  try {
    fetch(API_SEGUIMIENTO, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ acciones: recolectarRealizado() }),
      keepalive: true   // permite que el envío termine aunque la página se cierre
    });
  } catch (e) { /* sin conexión: no hay nada más que hacer */ }
});

// Quita el aviso rojo de un error anterior cuando ya se pudo guardar
function ocultarAvisoDeError() {
  const cajaAvisos = document.getElementById('cajaAvisos');
  if (cajaAvisos && cajaAvisos.className === 'caja-aviso') cajaAvisos.style.display = 'none';
}

// Convierte la respuesta del servidor en datos, o lanza un error con su mensaje
async function leerRespuesta(respuesta) {
  if (respuesta.status === 401) {
    window.location.href = PAGINA_LOGIN;
    throw new Error('Tu sesión expiró. Inicia sesión de nuevo.');
  }

  let resultado;
  try {
    resultado = await respuesta.json();
  } catch {
    throw new Error('El servidor no respondió correctamente. Intenta de nuevo.');
  }

  if (!respuesta.ok) {
    const error = new Error(resultado.error || 'Ocurrió un error.');
    error.errores = resultado.errores;
    throw error;
  }
  return resultado;
}

// Junta lo realizado de cada acción: [{id, r: [6 meses]}]
function recolectarRealizado() {
  return filasDeAcciones().map(trP => ({
    id: trP.dataset.accionId,
    r: Array.from(document.querySelectorAll(`.seg2-r-${trP.dataset.fila}`)).map(inp => parseInt(inp.value, 10) || 0),
    // Evidencias, Causas y Acuerdos (solo se guardan cuando ya terminó el semestre)
    ...Object.fromEntries(Array.from(trP.querySelectorAll('textarea.campo-cierre'))
      .map(campo => [campo.dataset.campo, campo.value]))
  }));
}

// ---------------------------------------------------------------------
// Estado de la página
// ---------------------------------------------------------------------

function mostrarNombreUnidad(nombre) {
  const nombrePagina = document.getElementById('nombreUnidadPagina');
  const menuNombreUnidad = document.getElementById('menuNombreUnidad');
  if (nombrePagina) nombrePagina.textContent = nombre;
  if (menuNombreUnidad) menuNombreUnidad.textContent = nombre;
}

// Aviso después de "Subir avance" (la página se recargó): se muestra una sola vez
const CLAVE_AVANCE_SUBIDO = 'pta-avance-subido';
function mostrarAvisoAvanceSubido() {
  let mensaje = null;
  try {
    mensaje = sessionStorage.getItem(CLAVE_AVANCE_SUBIDO);
    sessionStorage.removeItem(CLAVE_AVANCE_SUBIDO);
  } catch (e) { /* sin almacenamiento */ }
  if (mensaje) mostrarMensaje(mensaje, 'exito');
}

function mostrarAvisoSinProgramacion() {
  const cajaAvisos = document.getElementById('cajaAvisos');
  cajaAvisos.innerHTML = `Todavía no hay acciones programadas. Primero guarda tu <a href="${PAGINA_PROGRAMACION}">Programación</a>.`;
  cajaAvisos.className = 'caja-aviso aviso-info';
  cajaAvisos.style.display = 'block';
}

// Habilita el botón, o bloquea la tabla si el seguimiento ya se envió a Planeación
function mostrarEstadoSeguimiento(seguimiento) {
  const btnGuardar = document.getElementById('btnGuardarSeguimiento');

  // Campos de cierre: aparecen al terminar el semestre (se ven aunque el seguimiento esté bloqueado)
  mostrarCamposCierre(seguimiento);

  if (!seguimiento.editable) {
    document.querySelectorAll('#cuerpoSeguimiento2 input').forEach(input => {
      input.readOnly = true;
      input.classList.add('campo-bloqueado');
    });
    // El botón se queda en su lugar (abajo a la derecha de la tabla), en gris y sin poder usarse
    btnGuardar.disabled = true;
    btnGuardar.title = 'No hay avances por subir en este momento';

    // Bloqueado: PTA en revisión, rechazado o ya cerrado. El servidor manda el motivo.
    mostrarMensaje(seguimiento.motivo_bloqueo || 'Todavía no puedes capturar tus avances.', 'info');
    return;
  }

  // Solo se escriben los meses que manda el servidor: el mes en curso (o todos, si Planeación
  // los habilitó), menos los que el área ya subió. Si no queda ninguno, no hay nada que capturar.
  const hayMesesAbiertos = bloquearMesesCerrados(seguimiento.meses_abiertos, seguimiento.primer_mes, seguimiento.aviso_meses, seguimiento.meses_cerrados);
  // Sin meses abiertos todavía se puede capturar si ya están los campos de cierre
  if (!hayMesesAbiertos && !seguimiento.cierre_editable) {
    // El botón se queda en su lugar (abajo a la derecha de la tabla), en gris y sin poder usarse
    btnGuardar.disabled = true;
    btnGuardar.title = 'No hay avances por subir en este momento';
    // Si ya subió sus evidencias, ese es el aviso que importa
    if (seguimiento.aviso_cierre) mostrarMensaje(seguimiento.aviso_cierre, 'aviso');
    return;
  }

  btnGuardar.disabled = false;

  // Guardado automático: cualquier cambio en un mes de Realizado se guarda solo
  document.getElementById('cuerpoSeguimiento2').addEventListener('input', (e) => {
    if (e.target.matches('input.campo-mes:not([readonly]), textarea.campo-cierre:not([readonly])')) programarAutoguardado();
  });
}

// Muestra las columnas de cierre (Evidencias, Causas, Acuerdos y Observaciones de Planeación)
// cuando ya terminó el semestre. Si no se pueden modificar, quedan de solo lectura.
function mostrarCamposCierre(seguimiento) {
  if (!seguimiento.cierre_visible) return;
  document.querySelectorAll('#cuerpoSeguimiento2 .col-cierre, table .col-cierre').forEach(celda => { celda.hidden = false; });
  if (!seguimiento.cierre_editable) {
    document.querySelectorAll('#cuerpoSeguimiento2 textarea.campo-cierre').forEach(campo => { campo.readOnly = true; });
  }
}

// Bloquea los meses de "Realizado" que no se pueden escribir (ya pasaron, no llegan o ya se subieron).
// mesesAbiertos = meses que sí se pueden escribir (ej. [11]); primerMes = 1 (enero) o 7 (julio);
// aviso = texto que se muestra si no queda ningún mes abierto. Devuelve true si hay alguno abierto.
function bloquearMesesCerrados(mesesAbiertos, primerMes, aviso, mesesCerrados = []) {
  document.querySelectorAll('#cuerpoSeguimiento2 tr.fila-realizado').forEach(fila => {
    fila.querySelectorAll('input[class*="seg2-r-"]').forEach((input, indice) => {
      if (mesesAbiertos.includes(primerMes + indice)) return; // este mes se puede escribir
      input.readOnly = true;
      input.classList.add('campo-bloqueado');
      input.title = 'Este mes no se puede modificar';
      // Mes que ya terminó sin nada enviado: se toma como 0
      if (input.value === '' && mesesCerrados.includes(primerMes + indice)) input.value = 0;
    });
  });

  if (mesesAbiertos.length === 0) {
    mostrarMensaje(aviso || 'No hay meses abiertos para capturar.', 'aviso');
  }
  return mesesAbiertos.length > 0;
}

// Muestra un aviso arriba de la tabla. tipo: 'error' (rojo), 'info' (azul) o 'exito' (verde)
function mostrarMensaje(texto, tipo, errores) {
  const cajaAvisos = document.getElementById('cajaAvisos');
  if (!cajaAvisos) return;

  const estilos = {
    error: ['', 'caja-aviso'],
    info: ['', 'caja-aviso aviso-info'],
    aviso: ['', 'caja-aviso aviso-info'],   // azul, sin icono
    exito: ['', 'caja-aviso aviso-exito']
  };
  const [icono, clase] = estilos[tipo] || estilos.info;

  let contenido = icono + texto;
  if (errores) {
    errores.forEach(e => { contenido += '\n• ' + e.mensaje; });
  }

  cajaAvisos.innerText = contenido;
  cajaAvisos.className = clase;
  cajaAvisos.style.display = 'block';
  cajaAvisos.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

// Marca en rojo lo realizado de las acciones que el servidor rechazó (errores = [{fila, mensaje}])
function marcarErrores(errores) {
  document.querySelectorAll('#cuerpoSeguimiento2 .campo-error').forEach(el => el.classList.remove('campo-error'));
  if (!errores) return;
  const filas = filasDeAcciones();
  errores.forEach(({ fila }) => {
    const trP = filas[fila - 1];
    if (trP) {
      document.querySelectorAll(`.seg2-r-${trP.dataset.fila}`).forEach(input => input.classList.add('campo-error'));
    }
  });
}

function filasDeAcciones() {
  return Array.from(document.querySelectorAll('#cuerpoSeguimiento2 tr.fila-programado'));
}

// ---------------------------------------------------------------------
// Construcción de la tabla
// ---------------------------------------------------------------------

// FUNCIONES AUXILIARES DE VALIDACIÓN (solo números enteros)
function soloEnteros(event) {
  const charCode = event.which ? event.which : event.keyCode;
  if (charCode < 48 || charCode > 57) {
    event.preventDefault();
    return false;
  }
  return true;
}

function validarPegadoEnteros(event) {
  const clipboardData = event.clipboardData || window.clipboardData;
  const pastedData = clipboardData.getData('Text');
  if (!/^\d+$/.test(pastedData)) {
    event.preventDefault();
    return false;
  }
}

// Evita que un texto escrito por el usuario se interprete como HTML
function escaparHtml(texto) {
  return String(texto ?? '')
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

// Texto seguro para la página en el que los enlaces (http://, https:// o www.) se pueden abrir con un clic.
// Se abren en otra pestaña para no perder la página en la que se está.
const PATRON_ENLACE = /(https?:\/\/[^\s<>"']+|www\.[^\s<>"']+)/gi;
function textoConEnlaces(texto) {
  return String(texto ?? '').split(PATRON_ENLACE).map((parte, i) => {
    if (i % 2 === 0) return escaparHtml(parte);            // texto normal
    const limpio = parte.replace(/[.,;:)\]]+$/, '');        // sin el punto o paréntesis final de la oración
    const resto = parte.slice(limpio.length);
    const destino = /^https?:\/\//i.test(limpio) ? limpio : 'https://' + limpio;
    return `<a href="${escaparHtml(destino)}" target="_blank" rel="noopener noreferrer" class="enlace-evidencia">${escaparHtml(limpio)}</a>${escaparHtml(resto)}`;
  }).join('');
}



// acciones viene del servidor: [{id, proyecto, linea, descripcion, con_recursos, unidad_medida, p[6], r[6]}]
function pintarTabla(acciones) {
  const tbody = document.getElementById('cuerpoSeguimiento2');
  if (!tbody) return;
  tbody.innerHTML = '';

  acciones.forEach((item, index) => {
    const id = index + 1;
    const txtRecursos = item.con_recursos ? 'CON RECURSOS ECONÓMICOS' : 'SIN RECURSOS ECONÓMICOS';

    const trP = document.createElement('tr');
    trP.className = 'fila-programado';
    trP.id = `seg2-fila-${id}-p`;
    trP.dataset.fila = id;
    trP.dataset.accionId = item.id;

    trP.innerHTML = `
      <!-- No.: número de la acción. Lo pone el CSS (contador), así se renumera solo al agregar o quitar filas -->
      <td rowspan="2" class="col-numero"></td>
      <!-- Proyecto Estratégico y Línea de Acción no se muestran en los seguimientos (están en la Programación) -->
      <td rowspan="2" class="col-accion-est celda-texto">${escaparHtml(item.descripcion)}</td>
      <td rowspan="2" class="col-recursos celda-texto">${txtRecursos}</td>
      <td rowspan="2" class="col-unidad celda-texto">${escaparHtml(item.unidad_medida)}</td>
      <td class="col-var"><span class="etiqueta-programado">Programado</span></td>

      <!-- Meses 2do Semestre P (LECTURA Y PLACEHOLDER 0) -->
      ${item.p.map((val) => `
        <td>
          <input type="number" class="campo-mes campo-bloqueado seg2-p-${id}" value="${val !== 0 ? val : ''}" placeholder="0" readonly title="Definido en Programación">
        </td>
      `).join('')}

      <!-- Seguimiento: Abs y % de Programado -->
      <td class="celda-subtotal" id="seg2-absP-${id}">0</td>
      <td class="celda-subtotal" id="seg2-pctP-${id}">0%</td>

      <!-- Campos de cierre: el área escribe los 3 primeros; el último lo escribe Planeación -->
      <td rowspan="2" class="col-cierre" hidden><textarea class="campo-cierre" data-campo="evidencias" maxlength="2000">${escaparHtml(item.cierre?.evidencias)}</textarea></td>
      <td rowspan="2" class="col-cierre" hidden><textarea class="campo-cierre" data-campo="causas" maxlength="2000">${escaparHtml(item.cierre?.causas)}</textarea></td>
      <td rowspan="2" class="col-cierre" hidden><textarea class="campo-cierre" data-campo="acuerdos" maxlength="2000">${escaparHtml(item.cierre?.acuerdos)}</textarea></td>
      <td rowspan="2" class="col-cierre" hidden><div class="texto-planeacion">${textoConEnlaces(item.cierre?.observaciones_planeacion)}</div></td>
    `;

    const trR = document.createElement('tr');
    trR.className = 'fila-realizado';
    trR.id = `seg2-fila-${id}-r`;

    trR.innerHTML = `
      <td class="col-var"><span class="etiqueta-realizado">Realizado</span></td>

      <!-- Meses 2do Semestre R (EDITABLE CON PLACEHOLDER 0) -->
      ${item.r.map((val) => `
        
        <td>
          <input type="number" min="0" step="1" class="campo-mes seg2-r-${id}" value="${val !== 0 ? val : ''}" placeholder="0" onkeypress="return soloEnteros(event)" onpaste="return validarPegadoEnteros(event)" oninput="calcularTotalesSeguimiento2(${id})">
        </td>
      `).join('')}

      <!-- Seguimiento: Abs y % de Realizado -->
      <td class="celda-realizado" id="seg2-absR-${id}">0</td>
      <td id="seg2-pctR-${id}">0%</td>
    `;

    if (index > 0) {
      const trEspaciador = document.createElement('tr');
      trEspaciador.className = 'fila-separador';
      trEspaciador.innerHTML = `<td colspan="17"></td>`;
      tbody.appendChild(trEspaciador);
    }

    tbody.appendChild(trP);
    tbody.appendChild(trR);

    calcularTotalesSeguimiento2(id);
  });

  calcularTotalesUnidad();
}

function calcularTotalesSeguimiento2(id) {
  const pInputs = Array.from(document.querySelectorAll(`.seg2-p-${id}`));
  const rInputs = Array.from(document.querySelectorAll(`.seg2-r-${id}`));

  let subP = pInputs.reduce((sum, inp) => sum + (parseInt(inp.value, 10) || 0), 0);
  let subR = rInputs.reduce((sum, inp) => sum + (parseInt(inp.value, 10) || 0), 0);

  // % de Programado = Abs P * 100 / Abs P (siempre 100 si hay datos capturados)
  let pctP = subP > 0 ? ((subP / subP) * 100).toFixed(1) : 0;
  // % de Realizado = Abs R * 100 / Abs P (porcentaje real de cumplimiento)
  let pctR = subP > 0 ? ((subR / subP) * 100).toFixed(1) : 0;

  const cellAbsP = document.getElementById(`seg2-absP-${id}`);
  const cellPctP = document.getElementById(`seg2-pctP-${id}`);
  const cellAbsR = document.getElementById(`seg2-absR-${id}`);
  const cellPctR = document.getElementById(`seg2-pctR-${id}`);

  if (cellAbsP) cellAbsP.innerText = subP;
  if (cellAbsR) cellAbsR.innerText = subR;
  if (cellPctP) {
    cellPctP.innerText = `${pctP}%`;
    cellPctP.className = 'celda-subtotal ' + clasePorcentaje(pctP);
  }

  if (cellPctR) {
    cellPctR.innerText = `${pctR}%`;
    cellPctR.className = clasePorcentaje(pctR);
  }

  // Cada cambio en una acción también cambia el total de la unidad
  calcularTotalesUnidad();
}

// Fila "TOTAL DE LA UNIDAD RESPONSABLE" (tfoot), solo de este semestre:
//   Abs          → suma de los Abs de todas las acciones
//   % Realizado  → suma de los % de Realizado de cada acción ÷ número de acciones (promedio)
//   % Programado → 100% si hay algo programado
function calcularTotalesUnidad() {
  const filas = filasDeAcciones();
  const pie = document.getElementById('pieTotalUnidad');
  if (pie) pie.hidden = filas.length === 0;   // sin acciones (p. ej. PTA rechazado) no se muestra

  let absP = 0, absR = 0, sumaPct = 0;
  filas.forEach(trP => {
    const id = trP.dataset.fila;
    absP += parseInt(document.getElementById(`seg2-absP-${id}`)?.innerText, 10) || 0;
    absR += parseInt(document.getElementById(`seg2-absR-${id}`)?.innerText, 10) || 0;
    sumaPct += parseFloat(document.getElementById(`seg2-pctR-${id}`)?.innerText) || 0;   // parseFloat ignora el "%"
  });
  const pctP = absP > 0 ? '100.0' : 0;
  const pctR = filas.length > 0 ? (sumaPct / filas.length).toFixed(1) : 0;

  document.getElementById('total-unidad-absP').innerText = absP;
  document.getElementById('total-unidad-absR').innerText = absR;
  const celdaPctP = document.getElementById('total-unidad-pctP');
  celdaPctP.innerText = `${pctP}%`;
  celdaPctP.className = 'celda-subtotal ' + clasePorcentaje(pctP);
  const celdaPctR = document.getElementById('total-unidad-pctR');
  celdaPctR.innerText = `${pctR}%`;
  celdaPctR.className = clasePorcentaje(pctR);
}

// Color según el porcentaje: verde >= 80, amarillo >= 60, naranja > 40, rojo el resto
function clasePorcentaje(pct) {
  if (pct >= 80) return 'pct-bueno';
  if (pct >= 60) return 'pct-regular';
  if (pct > 30) return 'pct-medio';
  return 'pct-bajo';
}

// Abre y cierra el menú lateral de navegación (botón de tres líneas)
document.addEventListener('DOMContentLoaded', () => {
  const botonMenu = document.getElementById('botonMenu');
  const menuFondo = document.getElementById('menuFondo');

  function cerrarMenu() {
    document.body.classList.remove('menu-abierto');
    if (botonMenu) botonMenu.setAttribute('aria-expanded', 'false');
  }

  function abrirMenu() {
    document.body.classList.add('menu-abierto');
    if (botonMenu) botonMenu.setAttribute('aria-expanded', 'true');
  }

  if (botonMenu) {
    botonMenu.addEventListener('click', () => {
      if (document.body.classList.contains('menu-abierto')) {
        cerrarMenu();
      } else {
        abrirMenu();
      }
    });
  }

  if (menuFondo) {
    menuFondo.addEventListener('click', cerrarMenu);
  }

  // Si ya estás en esa página, el enlace activo no debe recargarla
  const enlaceActivo = document.querySelector('.menu-enlace.menu-enlace-activo');
  if (enlaceActivo) {
    enlaceActivo.addEventListener('click', (e) => {
      e.preventDefault();
      cerrarMenu();
    });
  }

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') cerrarMenu();
  });
});

// Muestra la opción "Ver áreas" del menú solo a la cuenta de Planeación
document.addEventListener('DOMContentLoaded', async () => {
  const opcion = document.getElementById('menuVerAreas');
  if (!opcion) return;
  try {
    const respuesta = await fetch('../php/usuario.php');
    if (respuesta.ok && (await respuesta.json()).esPlaneacion) {
      opcion.hidden = false;
      // "Historial de Planes de Trabajo" (historial de PTA): también solo para Planeación
      const misPlanes = document.getElementById('menuMisPlanes');
      if (misPlanes) misPlanes.hidden = false;
    }
  } catch (e) { /* si falla, la opción simplemente queda oculta */ }
});

// Avisa a Programación (si está abierta en otra pestaña) que lo realizado cambió,
// para que actualice su fila "Realizado" sin recargar la página.
function avisarRealizadoGuardado() {
  try {
    const canal = new BroadcastChannel('pta-realizado');
    canal.postMessage('guardado');
    canal.close();
  } catch (e) { /* navegador sin BroadcastChannel: Programación se actualiza al volver a verla */ }
}

// Año del PTA en el encabezado (el <span id="anioEncabezado"> del <h2>)
function mostrarAnioEncabezado(anio) {
  const span = document.getElementById('anioEncabezado');
  if (span) span.textContent = anio;
}

// Pestañas de "Mi plan de trabajo": la pestaña de la pantalla en la que ya estás no recarga la página
document.addEventListener('DOMContentLoaded', () => {
  const activa = document.querySelector('#pestanasPlan .pestana-activa');
  if (activa) activa.addEventListener('click', (e) => e.preventDefault());
});
