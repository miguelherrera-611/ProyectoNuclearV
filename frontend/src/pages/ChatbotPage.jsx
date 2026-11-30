import { useEffect, useRef, useState } from 'react'
import { api } from '../api'
import { useAuth } from '../auth/AuthContext'
import { Aviso, BarraCarga, Boton, Entrada, Titulo } from '../components/ui'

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
  const [historial, setHistorial] = useState([])
  const [mensaje, setMensaje] = useState('')
  const [enviando, setEnviando] = useState(false)
  const [error, setError] = useState('')
  const finalRef = useRef(null)

  const mensajes = mensajesVisibles(historial)

  useEffect(() => {
    finalRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' })
  }, [mensajes.length, enviando])

  async function enviar(event) {
    event.preventDefault()
    setError('')

    const texto = mensaje.trim()
    if (!texto) return

    setMensaje('')
    setEnviando(true)
    try {
      const data = await api.chatbot.mensaje(token, texto, historial)
      setHistorial(data.historial)
    } catch (err) {
      setError(err.message)
      // Si falló, no se perdió lo que ya tenía escrito.
      setMensaje(texto)
    } finally {
      setEnviando(false)
    }
  }

  return (
    <div className="flex h-[70vh] min-h-[24rem] flex-col sm:h-[75vh]" data-tour="chatbot-caja">
      <Titulo subtitulo="Pregúntale por el histórico de un producto, o pídele que capture un dato por ti.">
        Asistente
      </Titulo>

      <div className="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-borde bg-tarjeta shadow-md">
        <div className="flex-1 overflow-y-auto p-4 sm:p-6">
          {mensajes.length === 0 && (
            <p className="text-sm text-texto-sec">
              Prueba algo como: <em>"¿cuánto vendimos del producto X en 2025?"</em> o{' '}
              <em>"guarda 500 unidades en enero 2026 para el producto X"</em>.
            </p>
          )}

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
            disabled={enviando}
            className="flex-1"
          />
          <Boton type="submit" disabled={enviando || !mensaje.trim()}>
            Enviar
          </Boton>
        </form>
      </div>
    </div>
  )
}
