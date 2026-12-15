<?php

namespace App\Services;

use App\Models\Recepcion;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Guarda una recepción escribiendo directo en la base del ERP
 * (`stkmov` + `stkmovart` + `stksaldos`), sin pasar por el `paso3` de
 * la API del ERP.
 *
 * Motivo: el `paso3` valida el duplicado por centro emisor + número +
 * tipo de movimiento **sin mirar la cuenta** y rechaza un número que ya
 * tiene una recepción de otro proveedor, mientras que la pantalla del
 * ERP sí lo permite (caso real:3-11 proveedor 11961 contra el 3-11 del
 * proveedor 433).
 *
 * Todo lo que se escribe está tomado de filas reales creadas por la API
 * y por la pantalla del ERP:
 *
 *  - `stkmov.id`      = `I3080` + cemcod(4) + cbtnro(8) + succod(3) +
 *                       tmscod(2) + ctacod(5) + hoja(2) — todas las
 *                       recepciones de la base empiezan con `I3080`.
 *  - `ss = 30`, `cmpsiscod = '01'`, `contabilizado = 0`, `inactivo = 0`.
 *  - `stkmovart`: `secori = 0`, `unicomcod = 31`, `us2uc = 1`,
 *    `stkcancom = stkcan`, `stkcanana/stkcancmp/stkcandsp = 0`,
 *    `stkcmp = 0`, `stkmovcnt = 0`, `depcodcnt = ''`.
 *  - `stkmovart.stkpre` = `stkartic0.artultprecom` (el último precio de
 *    coincide en5 de6 muestras; es lo más cercano sin tener el precio
 *    de la factura).
 *  - `stksaldos`: el saldo **no** es la suma de movimientos (tiene
 *    saldo inicial), así que se **incrementa** con la cantidad recibida.
 *    `lotnro` es siempre el mismo en toda la tabla.
 *
 * Se ejecuta en una transacción: si falla un detalle no queda la
 * cabecera huérfana.
 *
 * Activable con `SIS_GUARDADO_DIRECTO=true` (ver `config/sis.php`).
 */
class RecepcionDirecta
{
    /** Prefijo de todas las recepciones de la base (5.400+ filas). */
    private const PREFIJO_ID = 'I3080';

    /** Recepción de mercadería: cbtcod = 80, tmscod = 6. */
    private const CBTCOD = 80;

    private const TMSCOD = 6;

    /** Sistema que firma el movimiento. */
    private const SISCOD = '01';

    /** Unidad de medida fija en todas las recepciones. */
    private const UNICOMCOD = 31;

    /** Secuencia interna que usan todas las recepciones recientes. */
    private const SS = 30;

    /**
     * Escribe la recepción en la base del ERP y devuelve el mensaje de
     * éxito (el mismo que devolvería la API: "Movimiento de stock
     * creado"), para que la pantalla siga igual.
     *
     * @param  array<int, array{artcod: string, stkcan: float}>  $articulos
     *
     * @throws Exception si algo falla (queda todo o nada por la transacción)
     */
    public function guardar(Recepcion $recepcion, array $articulos): string
    {
        $cn = DB::connection('mutualnew');

        $id = $this->id($recepcion);
        $succod = $this->sucursal($recepcion->deposito_cod);
        $depcod = (string) $recepcion->deposito_cod;
        $usuario = $this->usuario();
        $ahora = now();

        $cn->transaction(function () use ($cn, $recepcion, $articulos, $id, $succod, $depcod, $usuario, $ahora) {
            $cn->table('stkmov')->insert([
                'id' => $id,
                'usrregis' => $usuario,
                'fecregis' => $ahora,
                'wksregis' => 'api',
                'ss' => self::SS,
                'cbtcod' => self::CBTCOD,
                'cemcod' => (int) $recepcion->ptovta,
                'cbtnro' => (int) $recepcion->comprobante,
                'succod' => $succod,
                'cbtfec' => $recepcion->fecha,
                'tmscod' => self::TMSCOD,
                'inactivo' => 0,
                'contabilizado' => 0,
                'cmpsiscod' => self::SISCOD,
                'cmpctacod' => (int) $recepcion->proveedor_cod,
                'cmpnrohoj' => (int) $recepcion->hoja,
            ]);

            $sec = 0;

            foreach ($articulos as $articulo) {
                $sec++;

                $cantidad = round((float) $articulo['stkcan'], 6);

                $cn->table('stkmovart')->insert([
                    'id' => $id,
                    'sec' => $sec,
                    'secori' => 0,
                    'artcod' => (string) $articulo['artcod'],
                    'depcod' => $depcod,
                    'stkcan' => $cantidad,
                    'stkpre' => $this->precio((string) $articulo['artcod']),
                    'stkcanana' => 0,
                    'stkcmp' => 0,
                    'stkcancmp' => 0,
                    'unicomcod' => self::UNICOMCOD,
                    'us2uc' => 1,
                    'stkcancom' => $cantidad,
                    'stkcandsp' => 0,
                    'stkmovcnt' => 0,
                    'depcodcnt' => '',
                ]);

                $this->incrementarSaldo($cn, (string) $articulo['artcod'], $depcod, $cantidad);
            }
        });

        Log::info('Recepción guardada directamente en la base del ERP', [
            'id' => $id,
            'recepcion' => $recepcion->id,
            'articulos' => count($articulos),
        ]);

        return 'Movimiento de stock creado';
    }

    /**
     * `I3080` + cemcod(4) + cbtnro(8) + succod(3) + tmscod(2) +
     * ctacod(5) + hoja(2), todo con ceros a la izquierda (29 chars).
     */
    protected function id(Recepcion $recepcion): string
    {
        return self::PREFIJO_ID
            . str_pad((string) (int) $recepcion->ptovta, 4, '0', STR_PAD_LEFT)
            . str_pad((string) (int) $recepcion->comprobante, 8, '0', STR_PAD_LEFT)
            . str_pad((string) $this->sucursal($recepcion->deposito_cod), 3, '0', STR_PAD_LEFT)
            . str_pad((string) self::TMSCOD, 2, '0', STR_PAD_LEFT)
            . str_pad((string) (int) $recepcion->proveedor_cod, 5, '0', STR_PAD_LEFT)
            . str_pad((string) (int) $recepcion->hoja, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Sucursal del depósito (la resuelve la API del ERP, cacheada 30
     * minutos). Si no se puede resolver se usa1, igual que la API.
     */
    protected function sucursal(string $depositoCod): int
    {
        try {
            $deposito = collect(app(SisApiClient::class)->depositos())
                ->firstWhere('depcod', $depositoCod);

            $succod = is_array($deposito) ? ($deposito['succod'] ?? null) : null;

            if (filled($succod)) {
                return (int) $succod;
            }
        } catch (Exception $e) {
            Log::warning('No se pudo resolver la sucursal del depósito: '.$e->getMessage());
        }

        return 1;
    }

    /** Último precio de compra del artículo (0 si no tiene). */
    protected function precio(string $artcod): float
    {
        try {
            $precio = DB::connection('mutualnew')
                ->table('stkartic0')
                ->where('artcod', $artcod)
                ->value('artultprecom');

            return $precio === null ? 0 : (float) $precio;
        } catch (Exception $e) {
            Log::warning('No se pudo leer el precio del artículo '.$artcod.': '.$e->getMessage());

            return 0;
        }
    }

    /**
     * El saldo no es la suma de movimientos (tiene saldo inicial): se
     * incrementa con lo recibido. Si no existe la fila, se crea.
     */
    protected function incrementarSaldo(object $cn, string $artcod, string $depcod, float $cantidad): void
    {
        $actualizados = $cn->table('stksaldos')
            ->where('artcod', $artcod)
            ->where('depcod', $depcod)
            ->update(['stkcan' => DB::raw(sprintf('stkcan + %.6f', $cantidad))]);

        if ($actualizados > 0) {
            return;
        }

        // Sin fila: se crea con el mismo lote que usa toda la tabla.
        $lotnro = $cn->table('stksaldos')->value('lotnro') ?? '';

        $cn->table('stksaldos')->insert([
            'artcod' => $artcod,
            'depcod' => $depcod,
            'lotnro' => $lotnro,
            'stkcan' => $cantidad,
            'stkcanana' => 0,
        ]);
    }

    /** Usuario ERP logueado (el mismo que usaría la API). */
    protected function usuario(): string
    {
        $usuario = auth()->user();

        return substr((string) ($usuario->sisusrcod ?? 'api'), 0, 10);
    }
}
