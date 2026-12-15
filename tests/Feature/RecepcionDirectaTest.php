<?php

namespace Tests\Feature;

use App\Filament\Pages\RecepcionMercaderia;
use App\Models\Recepcion;
use App\Models\RecepcionDetalle;
use App\Models\User;
use App\Services\ComprobanteErp;
use App\Services\RecepcionDirecta;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Guardado directo de recepciones (SIS_GUARDADO_DIRECTO): escribe
 * stkmov + stkmovart + stksaldos en la base del ERP sin pasar por el
 * paso3 de la API. Se prueba contra un esquema espejo en sqlite con las
 * mismas columnas que usa el servicio.
 */
class RecepcionDirectaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.mutualnew' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'recursos.admins' => ['test-user'],
        ]);

        DB::purge('mutualnew');

        $schema = DB::connection('mutualnew')->getSchemaBuilder();

        $schema->create('stkmov', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('usrregis');
            $table->dateTime('fecregis');
            $table->string('wksregis', 4);
            $table->integer('ss');
            $table->integer('cbtcod');
            $table->integer('cemcod');
            $table->integer('cbtnro');
            $table->integer('succod');
            $table->dateTime('cbtfec');
            $table->integer('tmscod');
            $table->boolean('inactivo');
            $table->boolean('contabilizado');
            $table->string('cmpsiscod');
            $table->integer('cmpctacod');
            $table->integer('cmpnrohoj');
        });

        $schema->create('stkmovart', function (Blueprint $table) {
            $table->string('id');
            $table->integer('sec');
            $table->integer('secori');
            $table->string('artcod');
            $table->string('depcod');
            $table->decimal('stkcan', 17, 6);
            $table->decimal('stkpre', 15, 3);
            $table->decimal('stkcanana', 17, 6);
            $table->boolean('stkcmp');
            $table->decimal('stkcancmp', 17, 6);
            $table->integer('unicomcod');
            $table->decimal('us2uc', 17, 6);
            $table->decimal('stkcancom', 17, 6);
            $table->decimal('stkcandsp', 17, 6);
            $table->integer('stkmovcnt');
            $table->string('depcodcnt');
            $table->primary(['id', 'sec']);
        });

        $schema->create('stksaldos', function (Blueprint $table) {
            $table->string('artcod');
            $table->string('depcod');
            $table->string('lotnro');
            $table->decimal('stkcan', 18, 6);
            $table->decimal('stkcanana', 18, 6);
        });

        $schema->create('stkartic0', function (Blueprint $table) {
            $table->string('artcod');
            $table->decimal('artultprecom', 15, 3)->nullable();
        });

        Http::fake([
            '*/stock/depositos/*' => Http::response([
                ['depcod' => 'D1', 'depnom' => 'Depósito Central', 'succod' => 3],
            ]),
            '*' => Http::response([]),
        ]);

        $user = new User(['sisusrcod' => 'maxi']);
        $user->sisusrnom = 'Maxi';

        $this->actingAs($user);
    }

    protected function tearDown(): void
    {
        DB::purge('mutualnew');

        parent::tearDown();
    }

    /** Recepción de prueba (ptovta 3, comprobante 11, hoja 2, prov 11961). */
    private function recepcion(): Recepcion
    {
        $recepcion = Recepcion::create([
            'fecha' => '2026-12-15',
            'deposito_cod' => 'D1',
            'deposito_nom' => 'Depósito Central',
            'proveedor_cod' => '11961',
            'proveedor_nom' => 'PETZ MARICEL',
            'ptovta' => '3',
            'hoja' => '2',
            'comprobante' => '11',
            'estado' => 'borrador',
            'user_id' => 'maxi',
        ]);

        RecepcionDetalle::create([
            'recepcion_id' => $recepcion->id,
            'artcod' => '07211',
            'artdes' => 'Artículo Test',
            'cantidad' => 21,
        ]);

        RecepcionDetalle::create([
            'recepcion_id' => $recepcion->id,
            'artcod' => '02888',
            'artdes' => 'Otro Artículo',
            'cantidad' => 8.5,
        ]);

        return $recepcion;
    }

    private function articulos(Recepcion $recepcion): array
    {
        return $recepcion->detalles
            ->map(fn ($d) => ['artcod' => $d->artcod, 'stkcan' => round((float) $d->cantidad, 2)])
            ->values()
            ->all();
    }

    /* ----------------------------------------------------------------
     |  Escritura directa
     * ------------------------------------------------------------- */

    public function test_el_id_tiene_el_formato_del_erp(): void
    {
        $recepcion = $this->recepcion();

        app(RecepcionDirecta::class)->guardar($recepcion, $this->articulos($recepcion));

        $escrito = DB::connection('mutualnew')->table('stkmov')->first();

        // I3080 + cemcod(4) + cbtnro(8) + succod(3) + tmscod(2) + ctacod(5) + hoja(2)
        $this->assertSame('I3080000300000011003061196102', $escrito->id);
        $this->assertSame(29, strlen($escrito->id));
    }

    public function test_escribe_la_cabecera_con_los_campos_del_erp(): void
    {
        $recepcion = $this->recepcion();

        $mensaje = app(RecepcionDirecta::class)->guardar($recepcion, $this->articulos($recepcion));

        $this->assertSame('Movimiento de stock creado', $mensaje);

        $cabecera = DB::connection('mutualnew')->table('stkmov')->first();

        $this->assertSame(80, $cabecera->cbtcod);
        $this->assertSame(6, $cabecera->tmscod);
        $this->assertSame(30, $cabecera->ss);
        $this->assertSame('01', $cabecera->cmpsiscod);
        $this->assertSame('api', $cabecera->wksregis);
        $this->assertSame('maxi', $cabecera->usrregis);
        $this->assertSame(3, $cabecera->cemcod);
        $this->assertSame(11, $cabecera->cbtnro);
        $this->assertSame(3, $cabecera->succod);
        $this->assertSame(11961, $cabecera->cmpctacod);
        $this->assertSame(2, $cabecera->cmpnrohoj);
        $this->assertSame('2026-12-15', substr($cabecera->cbtfec, 0, 10));
        $this->assertEquals(0, $cabecera->inactivo);
        $this->assertEquals(0, $cabecera->contabilizado);
    }

    public function test_escribe_un_renglon_por_articulo_con_los_campos_del_erp(): void
    {
        $recepcion = $this->recepcion();

        // Precio de compra del primer artículo.
        DB::connection('mutualnew')->table('stkartic0')->insert([
            ['artcod' => '07211', 'artultprecom' => 7873.32],
            ['artcod' => '02888', 'artultprecom' => null],
        ]);

        app(RecepcionDirecta::class)->guardar($recepcion, $this->articulos($recepcion));

        $filas = DB::connection('mutualnew')->table('stkmovart')->orderBy('sec')->get();

        $this->assertCount(2, $filas);

        $primero = $filas[0];
        $this->assertSame(1, $primero->sec);
        $this->assertSame(0, $primero->secori);
        $this->assertSame('07211', $primero->artcod);
        $this->assertSame('D1', $primero->depcod);
        $this->assertEquals(21, $primero->stkcan);
        $this->assertEquals(7873.32, $primero->stkpre);
        $this->assertEquals(21, $primero->stkcancom);
        $this->assertSame(31, $primero->unicomcod);
        $this->assertEquals(1, $primero->us2uc);
        $this->assertEquals(0, $primero->stkcanana);

        $segundo = $filas[1];
        $this->assertSame(2, $segundo->sec);
        $this->assertEquals(8.5, $segundo->stkcan);
        $this->assertEquals(0, $segundo->stkpre);
    }

    public function test_incrementa_el_saldo_en_stksaldos(): void
    {
        $recepcion = $this->recepcion();

        DB::connection('mutualnew')->table('stksaldos')->insert([
            ['artcod' => '07211', 'depcod' => 'D1', 'lotnro' => 'L', 'stkcan' => 10, 'stkcanana' => 0],
        ]);

        app(RecepcionDirecta::class)->guardar($recepcion, $this->articulos($recepcion));

        // 10 + 21 = 31 (el saldo NO se reemplaza: se incrementa).
        $this->assertEquals(
            31,
            DB::connection('mutualnew')->table('stksaldos')
                ->where('artcod', '07211')->where('depcod', 'D1')
                ->value('stkcan')
        );

        // El otro artículo no tenía fila: se crea.
        $this->assertEquals(
            8.5,
            DB::connection('mutualnew')->table('stksaldos')
                ->where('artcod', '02888')->where('depcod', 'D1')
                ->value('stkcan')
        );
    }

    public function test_es_atomico_si_falla_un_detalle_no_queda_la_cabecera(): void
    {
        $recepcion = $this->recepcion();

        // Artículo inexistente no debería romper, pero un id repetido sí:
        // se simula reintentando sobre la misma recepción.
        $servicio = app(RecepcionDirecta::class);

        $servicio->guardar($recepcion, $this->articulos($recepcion));

        $this->assertSame(1, DB::connection('mutualnew')->table('stkmov')->count());

        try {
            $servicio->guardar($recepcion, $this->articulos($recepcion));
            $this->fail('Debía fallar por clave primaria repetida');
        } catch (\Exception $e) {
            // Como es transacción, la cabecera del segundo intento no
            // queda a medias: sigue habiendo exactamente una fila.
            $this->assertSame(1, DB::connection('mutualnew')->table('stkmov')->count());
            $this->assertSame(2, DB::connection('mutualnew')->table('stkmovart')->count());
        }
    }

    /* ----------------------------------------------------------------
     |  Enganche en la pantalla
     * ------------------------------------------------------------- */

    public function test_usa_el_guardado_directo_cuando_el_flag_esta_activado(): void
    {
        config(['sis.guardado_directo' => true]);

        Http::fake([
            '*/stock/depositos/*' => Http::response([
                ['depcod' => 'D1', 'depnom' => 'Depósito Central', 'succod' => 3],
            ]),
            '*/compras-proveedores/cuentas/*' => Http::response([
                ['ctacod' => '11961', 'ctanom' => 'PETZ MARICEL'],
            ]),
            '*/recepcion-mercaderia/paso1/*' => Http::response(['message' => 'OK']),
            '*/recepcion-mercaderia/paso2/*' => Http::response(['message' => 'OK']),
            '*' => Http::response([]),
        ]);

        $this->instance(ComprobanteErp::class, tap(Mockery::mock(ComprobanteErp::class), function ($mock) {
            $mock->shouldReceive('buscar')->andReturn(null);
            $mock->shouldReceive('recepcionEnErp')->andReturn(null);
        }));

        $this->recepcion();

        Livewire::test(RecepcionMercaderia::class)
            ->set('recepcion', Recepcion::first()->id)
            ->call('finalizar');

        // No se llamó al paso3 de la API del ERP.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/recepcion-mercaderia/paso3/'));

        // Y quedó escrito en la base (espejo en memoria).
        $this->assertSame(1, DB::connection('mutualnew')->table('stkmov')->count());
        $this->assertSame(2, DB::connection('mutualnew')->table('stkmovart')->count());

        $this->assertSame('finalizada', Recepcion::first()->estado);
    }

    public function test_usa_el_paso3_cuando_el_flag_esta_desactivado(): void
    {
        config(['sis.guardado_directo' => false]);

        Http::fake([
            '*/stock/depositos/*' => Http::response([
                ['depcod' => 'D1', 'depnom' => 'Depósito Central', 'succod' => 3],
            ]),
            '*/compras-proveedores/cuentas/*' => Http::response([
                ['ctacod' => '11961', 'ctanom' => 'PETZ MARICEL'],
            ]),
            '*/recepcion-mercaderia/paso1/*' => Http::response(['message' => 'OK']),
            '*/recepcion-mercaderia/paso2/*' => Http::response(['message' => 'OK']),
            '*/recepcion-mercaderia/paso3/*' => Http::response(['message' => 'Movimiento de stock creado']),
        ]);

        $this->instance(ComprobanteErp::class, tap(Mockery::mock(ComprobanteErp::class), function ($mock) {
            $mock->shouldReceive('buscar')->andReturn(null);
            $mock->shouldReceive('recepcionEnErp')->andReturn(null);
        }));

        $this->recepcion();

        Livewire::test(RecepcionMercaderia::class)
            ->set('recepcion', Recepcion::first()->id)
            ->call('finalizar');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/recepcion-mercaderia/paso3/'));

        // Sin escritura directa.
        $this->assertSame(0, DB::connection('mutualnew')->table('stkmov')->count());
    }

    /**
     * El número ya existe en el ERP con OTRO proveedor: con guardado
     * directo no se corta, porque el `id` incluye la cuenta (y la hoja)
     * y no hay choque de clave. Sólo corta `buscar()` (mismo proveedor +
     * misma hoja), que es el caso que sí chocaría.
     */
    public function test_con_guardado_directo_no_corta_si_el_numero_es_de_otro_proveedor(): void
    {
        config(['sis.guardado_directo' => true]);

        Http::fake([
            '*/stock/depositos/*' => Http::response([
                ['depcod' => 'D1', 'depnom' => 'Depósito Central', 'succod' => 3],
            ]),
            '*/compras-proveedores/cuentas/*' => Http::response([
                ['ctacod' => '11961', 'ctanom' => 'PETZ MARICEL'],
            ]),
            '*/recepcion-mercaderia/paso1/*' => Http::response(['message' => 'OK']),
            '*/recepcion-mercaderia/paso2/*' => Http::response(['message' => 'OK']),
        ]);

        $this->instance(ComprobanteErp::class, tap(Mockery::mock(ComprobanteErp::class), function ($mock) {
            $mock->shouldReceive('buscar')->andReturn(null);
            $mock->shouldReceive('recepcionEnErp')->andReturn([
                'ptovta' => 3,
                'comprobante' => 11,
                'fecha' => '2026-02-20 00:00:00',
                'proveedor' => null,
                'proveedor_cod' => 11977,
                'usuario' => 'Tbazan',
                'hoja' => 1,
                'origen' => 'stkmov',
                'parcial' => false,
            ]);
        }));

        $this->recepcion();

        Livewire::test(RecepcionMercaderia::class)
            ->set('recepcion', Recepcion::first()->id)
            ->call('finalizar')
            ->assertNotified('Recepción guardada');

        $this->assertSame('finalizada', Recepcion::first()->estado);
        $this->assertSame(1, DB::connection('mutualnew')->table('stkmov')->count());
    }

    /**
     * Mismo caso sin el flag: manda al paso3, que rechaza el duplicado
     * entre proveedores, así que nuestro control lo corta antes.
     */
    public function test_sin_guardado_directo_corta_si_el_numero_es_de_otro_proveedor(): void
    {
        config(['sis.guardado_directo' => false]);

        Http::fake([
            '*/stock/depositos/*' => Http::response([
                ['depcod' => 'D1', 'depnom' => 'Depósito Central', 'succod' => 3],
            ]),
            '*/compras-proveedores/cuentas/*' => Http::response([
                ['ctacod' => '11961', 'ctanom' => 'PETZ MARICEL'],
            ]),
            '*/recepcion-mercaderia/paso1/*' => Http::response(['message' => 'OK']),
            '*/recepcion-mercaderia/paso2/*' => Http::response(['message' => 'OK']),
            '*/recepcion-mercaderia/paso3/*' => Http::response(['message' => 'Movimiento de stock creado']),
        ]);

        $this->instance(ComprobanteErp::class, tap(Mockery::mock(ComprobanteErp::class), function ($mock) {
            $mock->shouldReceive('buscar')->andReturn(null);
            $mock->shouldReceive('recepcionEnErp')->andReturn([
                'ptovta' => 3,
                'comprobante' => 11,
                'fecha' => '2026-02-20 00:00:00',
                'proveedor' => null,
                'proveedor_cod' => 11977,
                'usuario' => 'Tbazan',
                'hoja' => 1,
                'origen' => 'stkmov',
                'parcial' => false,
            ]);
        }));

        $this->recepcion();

        Livewire::test(RecepcionMercaderia::class)
            ->set('recepcion', Recepcion::first()->id)
            ->call('finalizar')
            ->assertNotified('Comprobante ya existe en el ERP');

        $this->assertSame('borrador', Recepcion::first()->estado);
        $this->assertSame(0, DB::connection('mutualnew')->table('stkmov')->count());
    }
}
