<?php

namespace Tests\Unit;

use App\Services\ComprobanteErp;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * La validación de duplicados es por **proveedor + punto de venta +
 * comprobante**: se prueban las dos tablas que consulta el ERP
 * (`mutualnew.comcbt` y `mutualnew.stkmov`) contra una base en memoria.
 */
class ComprobanteErpTest extends TestCase
{
    private ComprobanteErp $erp;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.mutualnew' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);

        DB::purge('mutualnew');

        $schema = DB::connection('mutualnew')->getSchemaBuilder();

        $schema->create('comcbt', function ($table) {
            $table->increments('id');
            $table->integer('cemcod');
            $table->integer('cbtnro');
            $table->integer('cbtcod');
            $table->string('cbtfec')->nullable();
            $table->string('ctanom')->nullable();
            $table->string('ctacod');
            $table->string('usrregis')->nullable();
        });

        $schema->create('stkmov', function ($table) {
            $table->increments('id');
            $table->integer('cemcod');
            $table->integer('cbtnro');
            $table->integer('cbtcod');
            $table->integer('tmscod');
            $table->integer('inactivo');
            $table->integer('cmpnrohoj')->default(1);
            $table->string('cbtfec')->nullable();
            $table->string('cmpctacod');
            $table->string('usrregis')->nullable();
        });

        $schema->create('stkmovart', function ($table) {
            $table->integer('id');
        });

        $this->erp = new ComprobanteErp();
    }

    protected function tearDown(): void
    {
        DB::purge('mutualnew');

        parent::tearDown();
    }

    private function comcbt(int $puntoDeVenta, int $comprobante, string $proveedorCod): void
    {
        DB::connection('mutualnew')->table('comcbt')->insert([
            'cemcod' => $puntoDeVenta,
            'cbtnro' => $comprobante,
            'cbtcod' => 5,
            'cbtfec' => '2026-10-07',
            'ctanom' => 'PROVEEDOR ' . $proveedorCod,
            'ctacod' => $proveedorCod,
            'usrregis' => 'Carlos',
        ]);
    }

    private function stkmov(int $puntoDeVenta, int $comprobante, string $proveedorCod, int $detalles = 1, int $hoja = 1): void
    {
        $id = DB::connection('mutualnew')->table('stkmov')->insertGetId([
            'cemcod' => $puntoDeVenta,
            'cbtnro' => $comprobante,
            'cbtcod' => 80,
            'tmscod' => 6,
            'inactivo' => 0,
            'cmpnrohoj' => $hoja,
            'cbtfec' => '2026-10-07',
            'cmpctacod' => $proveedorCod,
            'usrregis' => 'Carlos',
        ]);

        for ($i = 0; $i < $detalles; $i++) {
            DB::connection('mutualnew')->table('stkmovart')->insert(['id' => $id]);
        }
    }

    public function test_encuentra_el_comprobante_del_mismo_proveedor_en_comcbt(): void
    {
        $this->comcbt(1, 2, '14487');

        $fila = $this->erp->buscar(1, 2, 14487);

        $this->assertNotNull($fila);
        $this->assertSame('comcbt', $fila['origen']);
        $this->assertSame('14487', $fila['proveedor_cod']);
    }

    public function test_no_bloquea_en_comcbt_si_el_comprobante_es_de_otro_proveedor(): void
    {
        $this->comcbt(1, 2, '12023');

        $this->assertNull($this->erp->buscar(1, 2, 14487));
    }

    public function test_encuentra_el_movimiento_del_mismo_proveedor_en_stkmov(): void
    {
        $this->stkmov(1, 2, '14487');

        $fila = $this->erp->buscar(1, 2, 14487);

        $this->assertNotNull($fila);
        $this->assertSame('stkmov', $fila['origen']);
        $this->assertSame('14487', $fila['proveedor_cod']);
        $this->assertFalse($fila['parcial']);
    }

    public function test_no_bloquea_en_stkmov_si_el_movimiento_es_de_otro_proveedor(): void
    {
        // El caso real: comprobante 1-2 cargado a nombre del proveedor
        // 12023 y ahora se quiere cargar con el 14487.
        $this->stkmov(1, 2, '12023');

        $this->assertNull($this->erp->buscar(1, 2, 14487));
    }

    public function test_sigue_bloqueando_la_carga_interrumpida_del_mismo_proveedor(): void
    {
        $this->stkmov(1, 2, '14487', detalles: 0);

        $fila = $this->erp->buscar(1, 2, 14487);

        $this->assertNotNull($fila);
        $this->assertTrue($fila['parcial']);
    }

    public function test_sin_proveedor_compara_solo_por_punto_de_venta_y_comprobante(): void
    {
        $this->stkmov(1, 2, '12023');

        $this->assertNotNull($this->erp->buscar(1, 2));
    }

    public function test_no_encuentra_el_comprobante_de_otro_punto_de_venta(): void
    {
        $this->stkmov(1, 2, '14487');

        $this->assertNull($this->erp->buscar(2, 2, 14487));
        $this->assertNull($this->erp->buscar(1, 3, 14487));
    }

    public function test_recepcion_en_erp_no_filtra_por_proveedor(): void
    {
        // Es la regla con la que valida el ERP al guardar: el número ya es
        // recepción de otro proveedor y el paso3 lo rechaza igual.
        $this->stkmov(1, 2, '12023');

        $fila = $this->erp->recepcionEnErp(1, 2);

        $this->assertNotNull($fila);
        $this->assertSame('stkmov', $fila['origen']);
        $this->assertSame('12023', $fila['proveedor_cod']);
        $this->assertSame('Carlos', $fila['usuario']);
    }

    public function test_recepcion_en_erp_devuelve_null_si_no_existe(): void
    {
        $this->stkmov(1, 2, '12023');

        $this->assertNull($this->erp->recepcionEnErp(1, 3));
        $this->assertNull($this->erp->recepcionEnErp(2, 2));
        $this->assertNull($this->erp->recepcionEnErp(1, 77412));
    }

    /* ----------------------------------------------------------------
     |  Hojas de una misma factura
     * ------------------------------------------------------------- */

    public function test_no_bloquea_si_en_el_erp_esta_cargada_otra_hoja(): void
    {
        // La factura 1-2 tiene la hoja 1 cargada: la hoja 2 es otra hoja
        // y no es duplicado (el ERP guarda la hoja en cmpnrohoj).
        $this->stkmov(1, 2, '14487', hoja: 1);

        $this->assertNull($this->erp->buscar(1, 2, 14487, 2));
        $this->assertNull($this->erp->recepcionEnErp(1, 2, 2));
    }

    public function test_bloquea_si_esa_hoja_ya_esta_en_el_erp(): void
    {
        $this->stkmov(1, 2, '14487', hoja: 2);

        $fila = $this->erp->buscar(1, 2, 14487, 2);

        $this->assertNotNull($fila);
        $this->assertSame('stkmov', $fila['origen']);

        // La hoja 1 de esa misma factura no está cargada: no corta.
        $this->assertNull($this->erp->buscar(1, 2, 14487, 1));
        $this->assertNull($this->erp->recepcionEnErp(1, 2, 1));
    }

    public function test_sin_hoja_sigue_como_antes(): void
    {
        // Sin hoja (los llamados viejos) no se filtra por cmpnrohoj.
        $this->stkmov(1, 2, '14487', hoja: 3);

        $this->assertNotNull($this->erp->buscar(1, 2, 14487));
        $this->assertNotNull($this->erp->recepcionEnErp(1, 2));
    }

    public function test_con_hoja_mayor_a_uno_no_mira_comcbt(): void
    {
        // comcbt es una fila por comprobante + proveedor, sin hoja: si
        // sólo se mirara, la hoja 2 nunca podría cargarse.
        $this->comcbt(1, 2, '14487');

        $this->assertNotNull($this->erp->buscar(1, 2, 14487, 1));
        $this->assertNull($this->erp->buscar(1, 2, 14487, 2));
    }
}
