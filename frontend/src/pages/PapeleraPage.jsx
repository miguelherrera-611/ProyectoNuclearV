import { useEffect, useState } from 'react'
import { api } from '../api'
import { useAuth } from '../auth/AuthContext'
import BarraFiltros from '../components/BarraFiltros'
import ConfirmacionEliminar from '../components/ConfirmacionEliminar'
import Paginador from '../components/Paginador'
import { Aviso, BarraCarga, Boton, Fila, Tabla, Td, Tarjeta, Th, Titulo } from '../components/ui'
import { usePaginacion } from '../components/usePaginacion'

const NOMBRE_TIPO = {
  productos: 'Producto',
  observaciones: 'Observación',
  usuarios: 'Usuario',
}

const OPCIONES_TIPO = [
  { valor: '', etiqueta: 'Todos los tipos' },
  ...Object.entries(NOMBRE_TIPO).map(([valor, etiqueta]) => ({ valor, etiqueta })),
]

function formatearFecha(iso) {
  return new Date(iso).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' })
}

// Cuántos días faltan para que se purgue solo — en vez de solo mostrar la
// fecha, que el administrador vea de un vistazo si hay algo con poco tiempo.
function diasRestantes(sePurgaEn) {
  const ms = new Date(sePurgaEn).getTime() - Date.now()
  return Math.max(0, Math.ceil(ms / (1000 * 60 * 60 * 24)))
}

// Un producto y una observación pueden compartir id — hace falta el tipo
// también para identificar sin ambigüedad una fila de la papelera.
function clave(item) {
  return `${item.tipo}-${item.id}`
}

export default function PapeleraPage() {
  const { token, user } = useAuth()
  const puedeVer = user?.permisos?.includes('papelera.ver')
  const puedeRestaurar = user?.permisos?.includes('papelera.restaurar')
  const puedeEliminarPermanente = user?.permisos?.includes('papelera.eliminar_permanente')

  const [items, setItems] = useState([])
  const [cargando, setCargando] = useState(true)
  const [error, setError] = useState('')
  const [exito, setExito] = useState('')

  const [busqueda, setBusqueda] = useState('')
  const [filtroTipo, setFiltroTipo] = useState('')
  const termino = busqueda.trim().toLowerCase()
  const itemsFiltrados = items.filter(
    (i) => (filtroTipo === '' || i.tipo === filtroTipo) && i.descripcion.toLowerCase().includes(termino),
  )

  const pag = usePaginacion(itemsFiltrados.length, 10, `${busqueda}|${filtroTipo}`)
  const filasPagina = pag.slice(itemsFiltrados)

  // Claves ("tipo-id") de lo seleccionado — se mantiene aunque se cambie de
  // página o de filtro, para poder seleccionar de a poco y actuar sobre todo
  // junto al final.
  const [seleccionados, setSeleccionados] = useState(new Set())
  const itemsSeleccionados = items.filter((i) => seleccionados.has(clave(i)))
  const todasEnPaginaSeleccionadas = filasPagina.length > 0 && filasPagina.every((i) => seleccionados.has(clave(i)))

  function quitarDeSeleccion(claves) {
    setSeleccionados((prev) => {
      const copia = new Set(prev)
      claves.forEach((k) => copia.delete(k))
      return copia
    })
  }

  function alternarSeleccion(item) {
    setSeleccionados((prev) => {
      const copia = new Set(prev)
      const k = clave(item)
      if (copia.has(k)) copia.delete(k)
      else copia.add(k)
      return copia
    })
  }

  function alternarSeleccionPagina() {
    setSeleccionados((prev) => {
      const copia = new Set(prev)
      filasPagina.forEach((item) => {
        if (todasEnPaginaSeleccionadas) copia.delete(clave(item))
        else copia.add(clave(item))
      })
      return copia
    })
  }

  async function cargar() {
    setCargando(true)
    try {
      setItems(await api.papelera.listar(token))
    } catch (err) {
      setError(err.message)
    } finally {
      setCargando(false)
    }
  }

  useEffect(() => {
    if (puedeVer) cargar()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  async function handleRestaurar(item) {
    setError('')
    try {
      await api.papelera.restaurar(token, item.tipo, item.id)
      quitarDeSeleccion([clave(item)])
      await cargar()
      setExito(`"${item.descripcion}" se restauró.`)
    } catch (err) {
      setError(err.message)
    }
  }

  const [restaurandoSeleccion, setRestaurandoSeleccion] = useState(false)

  async function handleRestaurarSeleccion() {
    setError('')
    setRestaurandoSeleccion(true)
    const objetivos = itemsSeleccionados
    let fallos = 0

    for (const item of objetivos) {
      try {
        await api.papelera.restaurar(token, item.tipo, item.id)
      } catch {
        fallos++
      }
    }

    quitarDeSeleccion(objetivos.map(clave))
    await cargar()
    setRestaurandoSeleccion(false)

    const exitosos = objetivos.length - fallos
    if (fallos === 0) {
      setExito(`${exitosos} elemento${exitosos === 1 ? '' : 's'} restaurado${exitosos === 1 ? '' : 's'}.`)
    } else {
      setError(`Se restauraron ${exitosos} de ${objetivos.length}; ${fallos} fallaron.`)
    }
  }

  // "itemsAEliminarPermanente" es siempre un array — un solo elemento
  // (botón de la fila) o varios (botón de "eliminar seleccionados") usan el
  // mismo diálogo y la misma confirmación.
  const [itemsAEliminarPermanente, setItemsAEliminarPermanente] = useState(null)
  const [errorPermanente, setErrorPermanente] = useState('')
  const [eliminandoPermanente, setEliminandoPermanente] = useState(false)

  function pedirEliminarPermanente(item) {
    setItemsAEliminarPermanente([item])
    setErrorPermanente('')
  }

  function pedirEliminarPermanenteSeleccion() {
    setItemsAEliminarPermanente(itemsSeleccionados)
    setErrorPermanente('')
  }

  // Si la contraseña está mal, el diálogo se queda abierto mostrando el
  // error apenas falla el primero (todos van a fallar igual) — no tiene
  // sentido seguir intentando los demás ni obligar a abrirlo de nuevo.
  async function confirmarEliminarPermanente(password) {
    setEliminandoPermanente(true)
    const objetivos = itemsAEliminarPermanente
    let fallos = 0

    for (const item of objetivos) {
      try {
        await api.papelera.eliminarPermanente(token, item.tipo, item.id, password)
      } catch (err) {
        if (err.status === 422) {
          setErrorPermanente(err.message)
          setEliminandoPermanente(false)
          return
        }
        fallos++
      }
    }

    setItemsAEliminarPermanente(null)
    quitarDeSeleccion(objetivos.map(clave))
    await cargar()
    setEliminandoPermanente(false)

    const exitosos = objetivos.length - fallos
    if (fallos === 0) {
      setExito(
        objetivos.length === 1
          ? `"${objetivos[0].descripcion}" se eliminó para siempre.`
          : `${exitosos} elementos se eliminaron para siempre.`,
      )
    } else {
      setError(`Se eliminaron ${exitosos} de ${objetivos.length}; ${fallos} fallaron.`)
    }
  }

  if (!puedeVer) {
    return (
      <div>
        <Titulo>Papelera</Titulo>
        <Tarjeta className="p-6 text-texto-sec">Esta sección es solo para administradores.</Tarjeta>
      </div>
    )
  }

  return (
    <div>
      <Titulo subtitulo="Lo que se eliminó de Productos, Observaciones y Usuarios. Se borra solo a los 30 días.">
        Papelera
      </Titulo>

      {error && <Aviso className="mb-6">{error}</Aviso>}
      {exito && <Aviso tipo="exito" className="mb-6">{exito}</Aviso>}
      {cargando && <BarraCarga etiqueta="Cargando la papelera…" />}

      {!cargando && items.length === 0 && (
        <Tarjeta className="p-6 text-texto-sec">La papelera está vacía.</Tarjeta>
      )}

      {!cargando && items.length > 0 && (
        <BarraFiltros
          busqueda={busqueda}
          onBusqueda={setBusqueda}
          placeholderBusqueda="Buscar por descripción…"
          filtros={[{ id: 'filtro-tipo', value: filtroTipo, onChange: setFiltroTipo, opciones: OPCIONES_TIPO }]}
        />
      )}

      {!cargando && items.length > 0 && itemsFiltrados.length === 0 && (
        <Tarjeta className="p-6 text-texto-sec">Nada en la papelera coincide con el filtro.</Tarjeta>
      )}

      {!cargando && itemsFiltrados.length > 0 && (puedeRestaurar || puedeEliminarPermanente) && seleccionados.size > 0 && (
        <Tarjeta className="mb-4 flex flex-wrap items-center gap-3 p-3">
          <span className="text-sm text-texto-sec">
            {seleccionados.size} seleccionado{seleccionados.size === 1 ? '' : 's'}
          </span>
          {puedeRestaurar && (
            <Boton variante="exito" disabled={restaurandoSeleccion} onClick={handleRestaurarSeleccion}>
              {restaurandoSeleccion ? 'Restaurando…' : 'Restaurar seleccionados'}
            </Boton>
          )}
          {puedeEliminarPermanente && (
            <Boton variante="destructivo-solido" onClick={pedirEliminarPermanenteSeleccion}>
              Eliminar para siempre
            </Boton>
          )}
        </Tarjeta>
      )}

      {!cargando && itemsFiltrados.length > 0 && (
        <div data-tour="papelera-tabla">
          <Tabla etiqueta="Papelera" pie={<Paginador {...pag} onCambiar={pag.setPagina} />}>
            <thead>
              <tr>
                {(puedeRestaurar || puedeEliminarPermanente) && (
                  <Th className="w-0">
                    <input
                      type="checkbox"
                      className="size-4 accent-principal"
                      checked={todasEnPaginaSeleccionadas}
                      onChange={alternarSeleccionPagina}
                      aria-label="Seleccionar todo en esta página"
                    />
                  </Th>
                )}
                <Th>Tipo</Th>
                <Th>Descripción</Th>
                <Th>Eliminado</Th>
                <Th>Se purga en</Th>
                {(puedeRestaurar || puedeEliminarPermanente) && <Th>Acciones</Th>}
              </tr>
            </thead>
            <tbody>
              {filasPagina.map((item) => {
                const dias = diasRestantes(item.se_purga_en)
                return (
                  <Fila key={clave(item)}>
                    {(puedeRestaurar || puedeEliminarPermanente) && (
                      <Td>
                        <input
                          type="checkbox"
                          className="size-4 accent-principal"
                          checked={seleccionados.has(clave(item))}
                          onChange={() => alternarSeleccion(item)}
                          aria-label={`Seleccionar ${item.descripcion}`}
                        />
                      </Td>
                    )}
                    <Td>{NOMBRE_TIPO[item.tipo]}</Td>
                    <Td className="break-words">{item.descripcion}</Td>
                    <Td className="whitespace-nowrap text-texto-sec">{formatearFecha(item.eliminado_en)}</Td>
                    <Td className="whitespace-nowrap">
                      {dias === 0 ? (
                        <span className="font-medium text-error">Hoy</span>
                      ) : (
                        `${dias} día${dias === 1 ? '' : 's'}`
                      )}
                    </Td>
                    {(puedeRestaurar || puedeEliminarPermanente) && (
                      <Td>
                        <div className="flex gap-3">
                          {puedeRestaurar && (
                            <Boton variante="exito" className="min-h-0 px-0 py-0" onClick={() => handleRestaurar(item)}>
                              Restaurar
                            </Boton>
                          )}
                          {puedeEliminarPermanente && (
                            <Boton
                              variante="destructivo"
                              className="min-h-0 px-0 py-0"
                              onClick={() => pedirEliminarPermanente(item)}
                            >
                              Eliminar para siempre
                            </Boton>
                          )}
                        </div>
                      </Td>
                    )}
                  </Fila>
                )
              })}
            </tbody>
          </Tabla>
        </div>
      )}

      {itemsAEliminarPermanente && (
        <ConfirmacionEliminar
          titulo={
            itemsAEliminarPermanente.length === 1
              ? '¿Eliminar para siempre?'
              : `¿Eliminar ${itemsAEliminarPermanente.length} elementos para siempre?`
          }
          mensaje={
            itemsAEliminarPermanente.length === 1
              ? `Se eliminará definitivamente: ${itemsAEliminarPermanente[0].descripcion}.`
              : `Se eliminarán definitivamente ${itemsAEliminarPermanente.length} elementos.`
          }
          textoConfirmar="Eliminar para siempre"
          permanente
          requierePassword
          error={errorPermanente}
          enviando={eliminandoPermanente}
          onConfirmar={confirmarEliminarPermanente}
          onCancelar={() => setItemsAEliminarPermanente(null)}
        />
      )}
    </div>
  )
}
