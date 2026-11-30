import { useEffect, useRef, useState } from 'react'
import { api } from '../api'
import { useAuth } from '../auth/AuthContext'
import BarraFiltros from '../components/BarraFiltros'
import ConfirmacionEliminar from '../components/ConfirmacionEliminar'
import Paginador from '../components/Paginador'
import { Aviso, BarraCarga, Boton, Entrada, Selector, Tarjeta, Titulo } from '../components/ui'
import { usePaginacion } from '../components/usePaginacion'
import { formatearFechaLarga } from '../format'

// "historial" guarda el mismo array de mensajes que entiende Groq (formato
// OpenAI: incluye turnos "tool" con el resultado de una función, que no se
// muestran) — "mensajesVisibles" es solo lo que de verdad escribió una
// persona o lo que el asistente respondió en texto, para pintar la
// conversación. Un turno del asistente que solo pide una función trae
// content en null — por eso se filtra al final.
function mensajesVisibles(historial) {
  return historial
    .filter((turno) => turno.role === 'user' || turno.role === 'assistant')
    .map((turno) => ({ role: turno.role, texto: turno.content ?? '' }))
    .filter((m) => m.texto !== '')
}

export default function ChatbotPage() {
  const { token } = useAuth()

  const [conversaciones, setConversaciones] = useState([])
  const [conversacionId, setConversacionId] = useState(null)
  const [cargandoConversacion, setCargandoConversacion] = useState(false)
  const [conversacionAEliminar, setConversacionAEliminar] = useState(null)

  const [busquedaConversaciones, setBusquedaConversaciones] = useState('')
  const terminoConversaciones = busquedaConversaciones.trim().toLowerCase()
  const conversacionesFiltradas = terminoConversaciones
    ? conversaciones.filter((c) => c.titulo.toLowerCase().includes(terminoConversaciones))
    : conversaciones
  // Solo para la lista de escritorio — el selector de celular ya muestra
  // todo lo filtrado de una vez, un <select> no se pagina.
  const pagConversaciones = usePaginacion(conversacionesFiltradas.length, 8, busquedaConversaciones)

  const [historial, setHistorial] = useState([])
  const [mensaje, setMensaje] = useState('')
  const [enviando, setEnviando] = useState(false)
  const [error, setError] = useState('')
  const finalRef = useRef(null)

  const mensajes = mensajesVisibles(historial)

  async function cargarConversaciones() {
    try {
      const data = await api.chatbot.conversaciones.listar(token)
      setConversaciones(data)
    } catch (err) {
      setError(err.message)
    }
  }

  useEffect(() => {
    cargarConversaciones()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  useEffect(() => {
    finalRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' })
  }, [mensajes.length, enviando])

  function nuevaConversacion() {
    setConversacionId(null)
    setHistorial([])
    setError('')
  }

  async function seleccionarConversacion(id) {
    if (id === conversacionId) return
    setError('')
    setCargandoConversacion(true)
    try {
      const data = await api.chatbot.conversaciones.obtener(token, id)
      setConversacionId(data.id)
      setHistorial(data.historial)
    } catch (err) {
      setError(err.message)
    } finally {
      setCargandoConversacion(false)
    }
  }

  async function confirmarEliminar() {
    const id = conversacionAEliminar.id
    setConversacionAEliminar(null)
    setError('')
    try {
      await api.chatbot.conversaciones.eliminar(token, id)
      setConversaciones((prev) => prev.filter((c) => c.id !== id))
      if (id === conversacionId) nuevaConversacion()
    } catch (err) {
      setError(err.message)
    }
  }

  async function enviar(event) {
    event.preventDefault()
    setError('')

    const texto = mensaje.trim()
    if (!texto) return

    setMensaje('')
    setEnviando(true)
    try {
      const data = await api.chatbot.mensaje(token, texto, conversacionId)
      setHistorial(data.historial)
      setConversacionId(data.conversacion_id)
      // El título (del primer mensaje) y el orden (más reciente arriba)
      // pueden haber cambiado — más simple volver a pedir la lista que
      // mantenerla sincronizada a mano.
      await cargarConversaciones()
    } catch (err) {
      setError(err.message)
      // Si falló, no se perdió lo que ya tenía escrito.
      setMensaje(texto)
    } finally {
      setEnviando(false)
    }
  }

  return (
    <div className="flex flex-col gap-4">
      <Titulo subtitulo="Pregúntale por el histórico de un producto, o pídele que capture un dato por ti.">
        Asistente
      </Titulo>

      <div className="flex h-[70vh] min-h-[24rem] gap-4 sm:h-[75vh]">
        {/* Escritorio: lista de conversaciones a un lado. */}
        <Tarjeta className="hidden w-64 shrink-0 flex-col overflow-hidden md:flex">
          <div className="flex items-center justify-between gap-2 border-b border-borde p-3">
            <span className="font-display text-sm font-bold text-texto">Conversaciones</span>
            <Boton variante="secundario" className="min-h-0 px-3 py-1.5 text-xs" onClick={nuevaConversacion}>
              Nueva
            </Boton>
          </div>
          {conversaciones.length > 0 && (
            <div className="border-b border-borde p-2">
              <BarraFiltros
                busqueda={busquedaConversaciones}
                onBusqueda={setBusquedaConversaciones}
                placeholderBusqueda="Buscar conversación…"
              />
            </div>
          )}
          <ul className="flex-1 overflow-y-auto">
            {conversaciones.length === 0 && (
              <li className="p-3 text-xs text-texto-sec">Todavía no hay conversaciones guardadas.</li>
            )}
            {conversaciones.length > 0 && conversacionesFiltradas.length === 0 && (
              <li className="p-3 text-xs text-texto-sec">Ninguna coincide con "{busquedaConversaciones}".</li>
            )}
            {pagConversaciones.slice(conversacionesFiltradas).map((c) => (
              <li key={c.id} className="border-b border-borde last:border-b-0">
                <div
                  className={`flex items-center gap-1 px-1 ${c.id === conversacionId ? 'bg-fondo' : ''}`}
                >
                  <button
                    type="button"
                    onClick={() => seleccionarConversacion(c.id)}
                    className="min-w-0 flex-1 truncate px-2 py-2.5 text-left text-sm text-texto"
                    title={c.titulo}
                  >
                    {c.titulo}
                    <span className="block text-xs text-texto-sec">{formatearFechaLarga(new Date(c.updated_at))}</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => setConversacionAEliminar(c)}
                    aria-label={`Eliminar conversación "${c.titulo}"`}
                    className="shrink-0 px-2 py-2.5 text-texto-sec hover:text-error"
                  >
                    ✕
                  </button>
                </div>
              </li>
            ))}
          </ul>
          <Paginador {...pagConversaciones} onCambiar={pagConversaciones.setPagina} />
        </Tarjeta>

        <div className="flex min-w-0 flex-1 flex-col gap-3">
          {/* Celular: buscador + selector en vez de la lista de al lado. */}
          <div className="flex flex-col gap-2 md:hidden">
            {conversaciones.length > 0 && (
              <BarraFiltros
                busqueda={busquedaConversaciones}
                onBusqueda={setBusquedaConversaciones}
                placeholderBusqueda="Buscar conversación…"
              />
            )}
            <div className="flex gap-2">
              <Selector
                value={conversacionId ?? ''}
                onChange={(e) => (e.target.value ? seleccionarConversacion(Number(e.target.value)) : nuevaConversacion())}
                className="flex-1"
                aria-label="Conversación"
              >
                <option value="">Nueva conversación</option>
                {conversacionesFiltradas.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.titulo}
                  </option>
                ))}
              </Selector>
              {conversacionId !== null && (
                <Boton
                  variante="secundario"
                  onClick={() => setConversacionAEliminar(conversaciones.find((c) => c.id === conversacionId))}
                >
                  Eliminar
                </Boton>
              )}
            </div>
          </div>

          <div
            data-tour="chatbot-caja"
            className="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-borde bg-tarjeta shadow-md"
          >
            <div className="flex-1 overflow-y-auto p-4 sm:p-6">
              {cargandoConversacion && <BarraCarga etiqueta="Cargando conversación…" />}

              {!cargandoConversacion && mensajes.length === 0 && (
                <p className="text-sm text-texto-sec">
                  Prueba algo como: <em>"¿cuánto vendimos del producto X en 2025?"</em> o{' '}
                  <em>"guarda 500 unidades en enero 2026 para el producto X"</em>.
                </p>
              )}

              {!cargandoConversacion && (
                <ul className="flex flex-col gap-3">
                  {mensajes.map((m, i) => (
                    <li key={i} className={`flex ${m.role === 'user' ? 'justify-end' : 'justify-start'}`}>
                      <div
                        className={`max-w-[85%] whitespace-pre-wrap rounded-xl px-4 py-2.5 text-sm sm:max-w-[70%] ${
                          m.role === 'user'
                            ? 'bg-principal text-sobre-principal'
                            : 'border border-borde bg-fondo text-texto'
                        }`}
                      >
                        {m.texto}
                      </div>
                    </li>
                  ))}
                </ul>
              )}

              {enviando && <BarraCarga etiqueta="Pensando…" />}
              <div ref={finalRef} />
            </div>

            {error && <Aviso className="mx-4 mb-3 sm:mx-6">{error}</Aviso>}

            <form onSubmit={enviar} className="flex gap-3 border-t border-borde p-3 sm:p-4">
              <Entrada
                value={mensaje}
                onChange={(e) => setMensaje(e.target.value)}
                placeholder="Escribe tu mensaje…"
                maxLength={2000}
                disabled={enviando || cargandoConversacion}
                className="flex-1"
              />
              <Boton type="submit" disabled={enviando || cargandoConversacion || !mensaje.trim()}>
                Enviar
              </Boton>
            </form>
          </div>
        </div>
      </div>

      <Tarjeta className="p-4 sm:p-6">
        <details>
          <summary className="cursor-pointer font-display text-sm font-bold text-texto">
            ¿Qué puede hacer el agente?
          </summary>
          <div className="mt-4 grid gap-6 sm:grid-cols-2">
            <div>
              <p className="text-sm font-bold text-texto-sec">Responder y consultar — cualquiera puede pedirlo</p>
              <ul className="mt-2 list-disc space-y-1.5 pl-5 text-sm text-texto">
                <li>Buscar productos del catálogo.</li>
                <li>Ver el histórico mensual ya capturado de un producto.</li>
                <li>
                  Calcular el pronóstico de un producto con el método que le pidas (promedio móvil simple o
                  ponderado, suavizamiento exponencial con o sin tendencia, regresión lineal, estacional
                  multiplicativo) — no guarda nada, es solo para consultar.
                </li>
                <li>Darte un resumen de todos los productos: qué método les sirve mejor y si están en meta o hay que revisarlos.</li>
                <li>Decirte quién hizo qué cambio y cuándo (si tu cuenta puede ver la auditoría).</li>
                <li>Mostrarte qué hay en la papelera (si tu cuenta puede verla).</li>
              </ul>
            </div>
            <div>
              <p className="text-sm font-bold text-texto-sec">Hacer cambios — solo si tu cuenta tiene el permiso</p>
              <ul className="mt-2 list-disc space-y-1.5 pl-5 text-sm text-texto">
                <li>Guardar o corregir la demanda (unidades vendidas) de un mes puntual de un producto.</li>
                <li>Restaurar un producto o un usuario eliminado desde la papelera.</li>
              </ul>
              <p className="mt-3 text-xs text-texto-sec">
                Cualquier cambio que haga el agente queda auditado igual que si lo hicieras desde el formulario
                normal, y respeta exactamente los mismos permisos de tu cuenta.
              </p>
            </div>
          </div>
        </details>
      </Tarjeta>

      {conversacionAEliminar && (
        <ConfirmacionEliminar
          titulo="¿Eliminar esta conversación?"
          mensaje={`Se eliminará "${conversacionAEliminar.titulo}".`}
          permanente
          onConfirmar={confirmarEliminar}
          onCancelar={() => setConversacionAEliminar(null)}
        />
      )}
    </div>
  )
}
