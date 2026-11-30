<?php

namespace Tests\Feature\Chatbot;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Auth\Auditoria;
use Modules\Auth\User;
use Modules\Chatbot\Herramientas;
use Modules\Productos\Producto;
use Modules\Pronosticos\Observacion;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HerramientasTest extends TestCase
{
    use RefreshDatabase;

    private function usuarioConPermisos(array $permisos): User
    {
        return User::factory()->create(['role' => User::ROLE_GERENTE, 'permisos' => $permisos]);
    }

    private function productoConHistorico(int $meses = 3): Producto
    {
        $producto = Producto::factory()->create();

        for ($i = 0; $i < $meses; $i++) {
            Observacion::create([
                'producto_id' => $producto->id,
                'periodo' => sprintf('2026-%02d-01', $i + 1),
                'cantidad' => 100 + $i * 10,
            ]);
        }

        return $producto;
    }

    #[Test]
    public function calcular_pronostico_rechaza_sin_el_permiso(): void
    {
        $usuario = $this->usuarioConPermisos([]);
        $producto = $this->productoConHistorico();

        $resultado = Herramientas::ejecutar($usuario, 'calcular_pronostico', [
            'producto' => $producto->codigo,
            'metodo' => 'promedio_movil_simple',
            'n' => 2,
        ]);

        $this->assertArrayHasKey('error', $resultado);
    }

    #[Test]
    public function calcular_pronostico_devuelve_el_proximo_periodo_y_el_estado(): void
    {
        $usuario = $this->usuarioConPermisos(['pronostico.calcular']);
        $producto = $this->productoConHistorico();

        $resultado = Herramientas::ejecutar($usuario, 'calcular_pronostico', [
            'producto' => $producto->codigo,
            'metodo' => 'promedio_movil_simple',
            'n' => 2,
        ]);

        $this->assertSame($producto->nombre, $resultado['producto']);
        $this->assertSame('promedio_movil_simple', $resultado['metodo']);
        $this->assertArrayHasKey('proximo_periodo', $resultado);
        $this->assertArrayHasKey('pronostico', $resultado);
        $this->assertContains($resultado['estado'], ['en_meta', 'revisar']);
        // "filas" es la tabla completa mes a mes — no debe viajar al chat.
        $this->assertArrayNotHasKey('filas', $resultado);
    }

    #[Test]
    public function calcular_pronostico_rechaza_un_metodo_desconocido(): void
    {
        $usuario = $this->usuarioConPermisos(['pronostico.calcular']);
        $producto = $this->productoConHistorico();

        $resultado = Herramientas::ejecutar($usuario, 'calcular_pronostico', [
            'producto' => $producto->codigo,
            'metodo' => 'algo_que_no_existe',
        ]);

        $this->assertArrayHasKey('error', $resultado);
    }

    #[Test]
    public function calcular_pronostico_avisa_si_falta_historico(): void
    {
        $usuario = $this->usuarioConPermisos(['pronostico.calcular']);
        $producto = Producto::factory()->create();

        $resultado = Herramientas::ejecutar($usuario, 'calcular_pronostico', [
            'producto' => $producto->codigo,
            'metodo' => 'regresion_lineal',
        ]);

        $this->assertArrayHasKey('error', $resultado);
    }

    #[Test]
    public function resumen_pronosticos_no_exige_ningun_permiso_puntual(): void
    {
        $usuario = $this->usuarioConPermisos([]);
        $producto = $this->productoConHistorico(6);

        $resultado = Herramientas::ejecutar($usuario, 'resumen_pronosticos', []);

        $this->assertNotEmpty($resultado['productos']);
        $nombres = array_column($resultado['productos'], 'producto');
        $this->assertContains($producto->nombre, $nombres);
    }

    #[Test]
    public function consultar_auditoria_rechaza_sin_el_permiso(): void
    {
        $usuario = $this->usuarioConPermisos([]);

        $resultado = Herramientas::ejecutar($usuario, 'consultar_auditoria', []);

        $this->assertArrayHasKey('error', $resultado);
    }

    #[Test]
    public function consultar_auditoria_filtra_por_entidad_y_busqueda(): void
    {
        $usuario = $this->usuarioConPermisos(['auditoria.ver']);
        Auditoria::registrar('crear', 'Producto', 1, 'Creó el producto IMP-900 (Pieza de prueba)');
        Auditoria::registrar('crear', 'Usuario', 2, 'Creó al usuario Ana');

        $resultado = Herramientas::ejecutar($usuario, 'consultar_auditoria', [
            'entidad' => 'Producto',
            'buscar' => 'IMP-900',
        ]);

        $this->assertCount(1, $resultado['registros']);
        $this->assertSame('Producto', $resultado['registros'][0]['entidad']);
    }

    #[Test]
    public function ver_papelera_rechaza_sin_el_permiso(): void
    {
        $usuario = $this->usuarioConPermisos([]);

        $resultado = Herramientas::ejecutar($usuario, 'ver_papelera', []);

        $this->assertArrayHasKey('error', $resultado);
    }

    #[Test]
    public function ver_papelera_lista_lo_eliminado(): void
    {
        $usuario = $this->usuarioConPermisos(['papelera.ver']);
        $producto = Producto::factory()->create();
        $producto->delete();

        $resultado = Herramientas::ejecutar($usuario, 'ver_papelera', []);

        $this->assertCount(1, $resultado['items']);
        $this->assertSame('productos', $resultado['items'][0]['tipo']);
    }

    #[Test]
    public function restaurar_de_papelera_exige_el_permiso_especifico_del_tipo(): void
    {
        // Tiene el permiso genérico de papelera pero no productos.eliminar —
        // mismo control que ya se le puso a PapeleraController.
        $usuario = $this->usuarioConPermisos(['papelera.restaurar']);
        $producto = Producto::factory()->create(['nombre' => 'Pieza Única']);
        $producto->delete();

        $resultado = Herramientas::ejecutar($usuario, 'restaurar_de_papelera', [
            'tipo' => 'productos',
            'busqueda' => 'Pieza Única',
        ]);

        $this->assertArrayHasKey('error', $resultado);
        $this->assertSoftDeleted('productos', ['id' => $producto->id]);
    }

    #[Test]
    public function restaurar_de_papelera_restaura_un_producto_por_nombre(): void
    {
        $usuario = $this->usuarioConPermisos(['papelera.restaurar', 'productos.eliminar']);
        $producto = Producto::factory()->create(['nombre' => 'Pieza Única']);
        $producto->delete();

        $resultado = Herramientas::ejecutar($usuario, 'restaurar_de_papelera', [
            'tipo' => 'productos',
            'busqueda' => 'Pieza Única',
        ]);

        $this->assertTrue($resultado['ok'] ?? false);
        $this->assertDatabaseHas('productos', ['id' => $producto->id, 'deleted_at' => null]);
    }

    #[Test]
    public function restaurar_de_papelera_rechaza_observaciones_por_texto(): void
    {
        $usuario = $this->usuarioConPermisos(['papelera.restaurar', 'observaciones.eliminar']);

        $resultado = Herramientas::ejecutar($usuario, 'restaurar_de_papelera', [
            'tipo' => 'observaciones',
            'busqueda' => 'cualquier cosa',
        ]);

        $this->assertArrayHasKey('error', $resultado);
    }

    #[Test]
    public function restaurar_de_papelera_avisa_si_hay_varias_coincidencias(): void
    {
        $usuario = $this->usuarioConPermisos(['papelera.restaurar', 'productos.eliminar']);
        Producto::factory()->create(['nombre' => 'Tornillo A'])->delete();
        Producto::factory()->create(['nombre' => 'Tornillo B'])->delete();

        $resultado = Herramientas::ejecutar($usuario, 'restaurar_de_papelera', [
            'tipo' => 'productos',
            'busqueda' => 'Tornillo',
        ]);

        $this->assertArrayHasKey('error', $resultado);
    }

    // Bug real reportado por el cliente: "Server Error" al pedirle al
    // agente que guardara datos de un mes que ya existió y estaba en la
    // papelera — mismo caso que ObservacionAuthorizationTest, ahora por
    // guardar_observacion.
    #[Test]
    public function guardar_observacion_restaura_un_mes_que_estaba_en_la_papelera(): void
    {
        $usuario = $this->usuarioConPermisos(['observaciones.capturar']);
        $producto = Producto::factory()->create();
        $observacion = Observacion::create(['producto_id' => $producto->id, 'periodo' => '2026-12-01', 'cantidad' => 999]);
        $observacion->delete();

        $resultado = Herramientas::ejecutar($usuario, 'guardar_observacion', [
            'producto' => $producto->codigo,
            'periodo' => '2026-12',
            'cantidad' => 277,
        ]);

        $this->assertTrue($resultado['ok'] ?? false);
        $this->assertDatabaseHas('observaciones', [
            'id' => $observacion->id,
            'cantidad' => 277,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseCount('observaciones', 1);
    }
}
