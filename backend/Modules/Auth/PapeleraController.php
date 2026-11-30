<?php

namespace Modules\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Modules\Productos\Producto;
use Modules\Pronosticos\Observacion;

// Punto único para ver/restaurar/purgar lo que haya en la papelera, sin
// importar de cuál de los 3 modelos venga (Producto, Observacion, Usuario)
// — una sola pantalla en el frontend en vez de tres.
class PapeleraController
{
    private const TIPOS = [
        'productos' => Producto::class,
        'observaciones' => Observacion::class,
        'usuarios' => User::class,
    ];

    // "papelera.restaurar"/"papelera.eliminar_permanente" son genéricos (la
    // misma pantalla sirve para los 3 tipos), pero cada tipo tiene su propio
    // permiso de por sí más específico — alguien con papelera.restaurar pero
    // sin usuarios.eliminar no debería poder reactivar una cuenta de usuario
    // solo porque también puede recuperar productos. Se exige el mismo
    // permiso que ya hacía falta para borrar ese tipo en primer lugar: quien
    // puede borrarlo, puede deshacer ese borrado (o hacerlo definitivo).
    // Público: Modules\Chatbot\Herramientas también lo necesita para saber
    // qué permiso de por sí exigir cuando restaura algo desde el chat.
    public const PERMISO_POR_TIPO = [
        'productos' => 'productos.eliminar',
        'observaciones' => 'observaciones.eliminar',
        'usuarios' => 'usuarios.eliminar',
    ];

    public const DIAS_PARA_PURGAR = 30;

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->obtenerItems()]);
    }

    // Separado de index() para que Herramientas::verPapelera (el chatbot)
    // pueda reusar exactamente la misma lista sin pasar por una petición HTTP.
    public function obtenerItems(): array
    {
        $items = [];

        foreach (self::TIPOS as $tipo => $clase) {
            foreach ($clase::onlyTrashed()->get() as $registro) {
                $items[] = [
                    'tipo' => $tipo,
                    'id' => $registro->id,
                    'descripcion' => self::describir($tipo, $registro),
                    'eliminado_en' => $registro->deleted_at,
                    'se_purga_en' => $registro->deleted_at->copy()->addDays(self::DIAS_PARA_PURGAR),
                ];
            }
        }

        usort($items, fn ($a, $b) => $b['eliminado_en']->timestamp <=> $a['eliminado_en']->timestamp);

        return $items;
    }

    // "restaurar" lo audita el trigger de la tabla correspondiente (ver
    // database/migrations/..._create_triggers_auditoria_*.php) — acá solo se
    // deja escrito "actor_id" antes del restore() real, igual que en los
    // demás controladores (ver ProductoController::destroy()).
    public function restaurar(Request $request, string $tipo, int $id): JsonResponse
    {
        $this->exigirPermisoDelTipo($request, $tipo);

        $this->restaurarRegistro($request->user()->id, $tipo, $id);

        return response()->json(['data' => ['tipo' => $tipo, 'id' => $id]]);
    }

    // Separado de restaurar() para que Herramientas::restaurarDePapelera (el
    // chatbot) pueda restaurar sin pasar por una petición HTTP — igual exige
    // que quien llame ya haya revisado el permiso antes (ver
    // exigirPermisoDelTipo()), este método no vuelve a revisarlo.
    public function restaurarRegistro(int $actorId, string $tipo, int $id): void
    {
        $registro = $this->buscarEnPapelera($tipo, $id);

        $registro->update(['actor_id' => $actorId]);
        $registro->restore();
    }

    // Pide la contraseña de quien está haciendo la acción (no la del
    // registro que se va a borrar, obvio) como una confirmación extra: esto
    // sí no tiene papelera detrás, no hay vuelta atrás.
    public function eliminarPermanente(Request $request, string $tipo, int $id): JsonResponse
    {
        $this->exigirPermisoDelTipo($request, $tipo);

        $request->validate(['password' => ['required', 'string']]);

        if (! Hash::check($request->string('password'), $request->user()->password)) {
            return response()->json(['message' => 'Contraseña incorrecta.'], 422);
        }

        $registro = $this->buscarEnPapelera($tipo, $id);

        $descripcion = self::describir($tipo, $registro);

        // La foto de perfil no vive en la base de datos — si no se borra
        // acá, queda huérfana en el disco para siempre.
        if ($tipo === 'usuarios' && $registro->avatar_path) {
            Storage::disk('public')->delete($registro->avatar_path);
        }

        $registro->forceDelete();

        Auditoria::registrar('eliminar_permanente', self::entidadDe($tipo), $id, "Eliminó para siempre: {$descripcion}");

        return response()->json(['data' => ['tipo' => $tipo, 'id' => $id]]);
    }

    private function buscarEnPapelera(string $tipo, int $id)
    {
        $clase = self::TIPOS[$tipo] ?? null;
        abort_if($clase === null, 404, 'Tipo de papelera desconocido.');

        return $clase::onlyTrashed()->findOrFail($id);
    }

    private function exigirPermisoDelTipo(Request $request, string $tipo): void
    {
        $permiso = self::PERMISO_POR_TIPO[$tipo] ?? null;
        abort_if($permiso === null, 404, 'Tipo de papelera desconocido.');

        abort_if(
            ! $request->user()->tienePermiso($permiso),
            403,
            'Esta cuenta no tiene permiso para hacer esto con este tipo de elemento.',
        );
    }

    private static function entidadDe(string $tipo): string
    {
        return match ($tipo) {
            'productos' => 'Producto',
            'observaciones' => 'Observacion',
            'usuarios' => 'Usuario',
        };
    }

    private static function describir(string $tipo, $registro): string
    {
        return match ($tipo) {
            'productos' => "{$registro->codigo} ({$registro->nombre})",
            'observaciones' => "Producto #{$registro->producto_id} · {$registro->periodo->toDateString()} ({$registro->cantidad} u)",
            'usuarios' => "{$registro->name} ({$registro->email})",
        };
    }
}
