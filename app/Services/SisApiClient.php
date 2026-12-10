<?php

namespace App\Services;

use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SisApiClient
{
    public function __construct(
        protected ?string $empresa = null,
    ) {
        $this->empresa = $empresa ?? config('sis.empresa');
    }

    /**
     * Código de empresa que usa la API (SIS_EMPRESA).
     */
    public function empresa(): string
    {
        return (string) $this->empresa;
    }

    /**
     * Configuración mínima para hablar con la API: si falta algo devuelve un
     * mensaje claro (producción casi siempre arranca sin el token en `.env`
     * o con la configuración cacheada).
     */
    public function configFaltante(): ?string
    {
        if (blank(config('sis.token'))) {
            return 'Falta la variable SIS_API_TOKEN en el archivo .env de la aplicación. '
                . 'Si ya está cargada, borre la caché de configuración (php artisan config:clear) y recargue.';
        }

        if (blank(config('sis.empresa'))) {
            return 'Falta la variable SIS_EMPRESA en el archivo .env de la aplicación (ej.: Mutual). '
                . 'Si ya está cargada, borre la caché de configuración (php artisan config:clear) y recargue.';
        }

        return null;
    }

    /**
     * Depósitos del ERP: [{depcod, depnom}, ...]
     */
    public function depositos(): array
    {
        return $this->desdeCache('sis.depositos', fn () => $this->collection($this->get("/{$this->empresa()}/stock/depositos/")));
    }

    /**
     * Proveedores del ERP: [{ctacod, ctanom}, ...] — excluye las cuentas inactivas.
     */
    public function proveedores(): array
    {
        return $this->desdeCache('sis.proveedores', fn () => $this->collection($this->get("/{$this->empresa()}/compras-proveedores/cuentas/?inactivo=0&ordering=ctanom")));
    }

    /**
     * Numeración de movimientos: {manual: bool, ...}
     *
     * La API exige el código de sucursal: se toma el del depósito indicado
     * (o la primera sucursal de la empresa como respaldo).
     */
    public function numeracion(string $depcod = ''): array
    {
        $deposito = collect($this->depositos())->firstWhere('depcod', $depcod);

        $succod = is_array($deposito) ? ($deposito['succod'] ?? null) : null;

        if (blank($succod)) {
            $succod = $this->sucursales()[0]['succod'] ?? null;
        }

        if (blank($succod)) {
            return [];
        }

        $succod = (string) $succod;

        return $this->desdeCache("sis.numeracion.{$succod}", fn () => $this->collection($this->get("/{$this->empresa()}/stock/movimientos/numeracion/66/?succod={$succod}")));
    }

    /**
     * Sucursales de la empresa: [{succod, sucnom}, ...]
     */
    public function sucursales(): array
    {
        return $this->desdeCache('sis.sucursales', fn () => $this->collection($this->get("/{$this->empresa()}/api/sucursales/")));
    }

    /**
     * Listas que cambian poco: se cachean para no consultar el ERP en
     * cada render de las pantallas.
     *
     * Si el ERP no contesta se guarda una marca de falla: durante unos
     * segundos las siguientes consultas fallan rápido en lugar de esperar
     * el timeout en cada render.
     */
    protected function desdeCache(string $clave, callable $obtener): array
    {
        $lista = Cache::get($clave);

        if (! is_null($lista)) {
            return $lista;
        }

        if (Cache::get('sis.api.fallo')) {
            throw new ApiNoRespondeException('La API del ERP no responde. Inténtelo de nuevo en unos segundos.');
        }

        try {
            $lista = $obtener();
        } catch (ApiNoRespondeException $e) {
            Cache::put('sis.api.fallo', true, now()->addSeconds(30));

            throw $e;
        }

        if (is_array($lista) && $lista !== []) {
            Cache::forget('sis.api.fallo');

            Cache::put($clave, $lista, now()->addMinutes(30));
        }

        return is_array($lista) ? $lista : [];
    }

    /**
     * Busca un artículo por código de barras, código interno o descripción.
     */
    public function buscarArticulo(string $codigo): array
    {
        $codigo = trim($codigo);

        $base = "/{$this->empresa()}/articulos/?";

        if ($codigo === '') {
            return [];
        }

        $urls = preg_match('/[A-Za-z]/', $codigo)
            ? [$base . "artdes__icontains={$codigo}"]
            : [
                $base . "artcodbar={$codigo}",
                $base . "artcod={$codigo}",
                $base . "artdes__icontains={$codigo}",
            ];

        foreach ($urls as $url) {
            $data = $this->get($url);

            if (! empty($data)) {
                return $this->filtrarActivos($this->collection($data));
            }
        }

        return [];
    }

    /**
     * Stock de un artículo en un depósito determinado.
     */
    public function stockPorDeposito(string $codigo, string $depcod): array
    {
        $codigo = trim($codigo);

        $base = "/{$this->empresa()}/stock/consulta-stock/?";

        $urls = [
            "{$base}artcodbar={$codigo}&depcod={$depcod}",
            "{$base}artcod={$codigo}&depcod={$depcod}",
            "{$base}artdes__icontains={$codigo}&depcod={$depcod}",
        ];

        foreach ($urls as $url) {
            $data = $this->get($url);

            if (! empty($data)) {
                return $this->filtrarActivos($this->collection($data));
            }
        }

        return [];
    }

    /**
     * Stock de un artículo en todos los depósitos, sin filtrar por depósito
     * (lo usa la pantalla de consulta de stock).
     *
     * Devuelve una fila por depósito con el código y la descripción del
     * artículo, sumando las filas repetidas que devuelve el ERP.
     */
    public function stockPorArticulo(string $codigo): array
    {
        $codigo = trim($codigo);

        if ($codigo === '') {
            return [];
        }

        $base = "/{$this->empresa()}/stock/consulta-stock/?";

        $urls = [
            "{$base}artcodbar={$codigo}",
            "{$base}artcod={$codigo}",
            "{$base}artdes__icontains={$codigo}",
        ];

        foreach ($urls as $url) {
            $data = $this->get($url);

            if (! empty($data)) {
                $filtrado = $this->filtrarActivos($this->collection($data));

                if (empty($filtrado)) {
                    continue;
                }

                return $this->agruparPorDeposito($filtrado);
            }
        }

        return [];
    }

    /**
     * Excluye los artículos inactivos de una lista devuelta por la API.
     *
     * La API no siempre aplica el filtro inactivo, así que se verifica
     * contra la tabla stkartic0 de la base del ERP.
     */
    protected function filtrarActivos(array $filas): array
    {
        if (empty($filas)) {
            return $filas;
        }

        $codigos = [];

        foreach ($filas as $fila) {
            $artcod = $fila['artcod'] ?? ($fila['articulo']['codigo'] ?? null);

            if (filled($artcod)) {
                $codigos[] = (string) $artcod;
            }
        }

        if (empty($codigos)) {
            return $filas;
        }

        $inactivos = DB::connection('mutualnew')
            ->table('stkartic0')
            ->whereIn('artcod', $codigos)
            ->where('inactivo', 1)
            ->pluck('artcod')
            ->map(fn ($c) => (string) $c)
            ->all();

        if (empty($inactivos)) {
            return $filas;
        }

        return array_values(array_filter($filas, function ($fila) use ($inactivos) {
            $artcod = (string) ($fila['artcod'] ?? ($fila['articulo']['codigo'] ?? ''));

            return ! in_array($artcod, $inactivos);
        }));
    }

    /**
     * Agrupa el stock por depósito: el ERP devuelve varias filas por
     * depósito y hay que sumarlas.
     */
    protected function agruparPorDeposito(array $filas): array
    {
        $agrupado = [];

        foreach ($filas as $fila) {
            $deposito = is_array($fila['deposito'] ?? null) ? $fila['deposito'] : [];
            $depcod = $deposito['codigo'] ?? null;

            if (blank($depcod)) {
                continue;
            }

            if (! isset($agrupado[$depcod])) {
                $articulo = is_array($fila['articulo'] ?? null) ? $fila['articulo'] : [];

                $agrupado[$depcod] = [
                    'artcod' => $articulo['codigo'] ?? null,
                    'artdes' => $articulo['descripcion'] ?? null,
                    'depcod' => $depcod,
                    'depnom' => $deposito['nombre'] ?? null,
                    'stock' => 0,
                ];
            }

            $agrupado[$depcod]['stock'] += (float) ($fila['stock'] ?? 0);
        }

        return collect($agrupado)
            // Orden por número de depósito (1000, 3000, 4000, 5000, 6000,
            // 8000, 9000), que es el que usan los depósitos del ERP.
            ->sortBy(fn ($saldo) => (int) $saldo['depcod'])
            ->values()
            ->map(function ($saldo) {
                $saldo['stock'] = round($saldo['stock'], 2);

                return $saldo;
            })
            ->all();
    }

    /**
     * Recepción de mercadería - paso 1: valida depósito y proveedor.
     * Devuelve el mensaje de la API (string).
     */
    public function recepcionPaso1(string $fecha, string $deposito, string $proveedor): string
    {
        return $this->mensaje($this->post("/{$this->empresa()}/compras-proveedores/recepcion-mercaderia/paso1/", [
            'fecha' => $fecha,
            'deposito' => $deposito,
            'proveedor' => $proveedor,
        ]));
    }

    /**
     * Recepción de mercadería - paso 2: punto de venta y hoja.
     *
     * Se mandan como **enteros**: el ERP guarda `punto_venta`/`hoja` en la
     * sesión (`session['temp']`) y con esos valores construye el `id` de
     * `stkmov` (`I3080{cemcod:04d}{cbtnro:08d}...`). Comparado contra la
     * sesión de la pantalla que sí guarda (decodificada de `django_session`):
     * la pantalla tiene `"punto_venta": 1, "hoja": 1` (ints, salen de columnas
     * numéricas de MySQL) y la nuestra `"punto_venta": "1"` (strings) — con
     * strings el ERP generaba IDs con formato distinto y moría en Python justo
     * después del INSERT de la cabecera, sin escribir el detalle.
     */
    public function recepcionPaso2(string $fecha, string $puntoVenta, string $hoja): string
    {
        return $this->mensaje($this->post("/{$this->empresa()}/compras-proveedores/recepcion-mercaderia/paso2/", [
            'fecha_emision' => $fecha,
            'punto_venta' => (int) $puntoVenta,
            'hoja' => (int) $hoja,
        ]));
    }

    /**
     * Recepción de mercadería - paso 3: guarda la factura con su detalle.
     *
     * Tipos y campos replicados de la pantalla que funciona en producción
     * (`Darregueira`) — la secuencia se verificó con general_log del MySQL y
     * con la sesión ERP decodificada (`django_session`):
     *
     * - `cemcod`, `cbtnro`, `remcbtnro` van como **enteros**: la pantalla los
     *   manda desde columnas numéricas y el ERP hace aritmética con ellos
     *   justo después del INSERT de la cabecera (`numnro = cbtnro + 1` en
     *   `fsmnumer` — la recepción exitosa de la pantalla grabó `numnro = 7`
     *   = 6+1). Con nuestro `"6"` de string el Python revienta con TypeError
     *   sin llegar a ejecutar ninguna SQL más: la cabecera quedaba huérfana.
     * - `cbtnro` además lo lee la validación inicial: sin él contesta *"Debe
     *   ingresar el número de comprobante manualmente"* —probado contra la
     *   API real: `remcbtnro` sólo truena ahí, `cbtnro` pasa—. Los dos campos
     *   se mandan juntos por si el ERP usa `remcbtnro` en otra rama (es el
     *   campo del payload original de la pantalla).
     * - `stkcan` entero cuando no tiene decimales (la pantalla manda ints).
     * - `hoja`: **va también en el paso3**, no sólo en el paso2. El ERP
     *   construye el `id` de `stkmov` con la hoja y, sin este campo, la
     *   escribe siempre como `00` (verificado en la base: las 5.272
     *   recepciones que entraron por la API tienen `...00` en el `id`
     *   aunque `cmpnrohoj` sea 1, 2, 3 o 4; las del escritorio escriben
     *   `01`, `02`, `03`). Con la hoja mal escrita, cargar la hoja 2 de
     *   una factura que ya tiene la hoja 1 generaba **el mismo `id`** y
     *   el ERP contestaba *"Ya existe un comprobante con los datos clave
     *   asociados"*.
     *
     * Cada artículo va sólo con `artcod` y `stkcan`, igual que la pantalla
     * (`depcod`/`stkpre` viajan a nivel de cabecera).
     *
     * @param  array{artcod: string, stkcan: float}[]  $articulos
     */
    public function recepcionPaso3(string $fecha, string $puntoVenta, string $proveedor, string $comprobante, string $hoja, string $deposito, array $articulos): array
    {
        $detalles = array_map(function ($articulo) {
            $stkcan = $articulo['stkcan'];

            // Entero cuando es integral, como la pantalla (columnas int).
            if (is_float($stkcan) && floor($stkcan) == $stkcan) {
                $articulo['stkcan'] = (int) $stkcan;
            }

            return $articulo;
        }, $articulos);

        $payload = [
            'cemcod' => (int) $puntoVenta,
            'cbtfec' => $fecha,
            'ctacod' => $proveedor,
            'cbtnro' => (int) $comprobante,
            'remcbtnro' => (int) $comprobante,
            'remcbtfec' => $fecha,
            'hoja' => (int) $hoja,
            'succod' => $this->sucursalDelDeposito($deposito),
            'depcod' => $deposito,
            'articulos' => $detalles,
        ];

        // El cuerpo exacto que se manda al ERP: con esto se pudo comparar
        // este envío con el de la pantalla del ERP cuando el paso3 respondió
        // 500 sin detalle (la cabecera quedaba creada en stkmov y el detalle
        // no se escribía).
        Log::debug('SIS API paso3 payload', $payload);

        $data = $this->post("/{$this->empresa()}/compras-proveedores/recepcion-mercaderia/paso3/", $payload);

        if (is_array($data) && isset($data['error'])) {
            return ['message' => (string) $data['error']];
        }

        return is_array($data) ? $data : ['message' => (string) $data];
    }

    /**
     * Sucursal a la que pertenece el depósito de la recepción.
     *
     * El ERP tiene depósitos en varias sucursales (Darregueira y CAB son la
     * 1, Felipe Sola la 2, Salliquelo la 3, etc.): `paso3` se venía mandando
     * con `succod` fijo en 1, igual que hace `numeracion()` con la sucursal
     * real del depósito. Si no se puede resolver se manda 1, el valor que se
     * usaba hasta ahora.
     */
    protected function sucursalDelDeposito(string $depcod): int
    {
        try {
            $deposito = collect($this->depositos())->firstWhere('depcod', $depcod);
        } catch (Exception) {
            return 1;
        }

        $succod = is_array($deposito) ? ($deposito['succod'] ?? null) : null;

        return blank($succod) ? 1 : (int) $succod;
    }

    /**
     * Transferencia entre depósitos.
     *
     * @param  array{artcod: string, stkcan: float}[]  $articulos
     * @return array{message: ?string, cbtnro: ?string}
     */
    public function transferir(string $comprobante, string $depositoOrigen, string $depositoDestino, array $articulos): array
    {
        $data = $this->post("/{$this->empresa()}/stock/movimientos/", [
            'cbtnro' => $comprobante,
            'cbtcod' => 0,
            'tmscod' => 66,
            'depcod' => (string) $depositoOrigen,
            'depdstcod' => (string) $depositoDestino,
            'articulos' => $articulos,
        ]);

        if (! is_array($data)) {
            return ['message' => (string) $data, 'cbtnro' => null];
        }

        return [
            'message' => $data['message'] ?? $data['error'] ?? null,
            'cbtnro' => $data['aditional-data']['cbtnro'] ?? null,
        ];
    }

    /**
     * Cabecera de sesión que envía la API del SIS (se cachea por usuario y empresa).
     *
     * Se autentica con el usuario ERP que tiene la sesión abierta en la app.
     * `sisusrseg` guarda la contraseña precedida por un carácter de control y
     * separada del resto del campo por espacios, así que se prueban un par de
     * variantes. Como respaldo se pueden fijar SIS_API_USER / SIS_API_PASSWORD.
     */
    public function sesion(): ?string
    {
        $clave = $this->claveSesion();

        $sesion = Cache::get($clave);

        if (filled($sesion)) {
            return $sesion;
        }

        // Si el login falló hace un rato no se vuelve a martillar la API.
        if (Cache::get($clave . '.sin-sesion')) {
            return null;
        }

        foreach ($this->candidatas() as [$username, $password]) {
            $sesion = $this->loguear($username, $password);

            if (filled($sesion)) {
                Cache::forget($clave . '.sin-sesion');
                Cache::put($clave, $sesion, now()->addHours(8));

                return $sesion;
            }
        }

        Cache::put($clave . '.sin-sesion', true, now()->addSeconds(60));

        return null;
    }

    /**
     * Intenta abrir sesión y conectar la empresa de trabajo.
     */
    protected function loguear(string $username, string $password): ?string
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Token ' . config('sis.token'),
                'Accept' => 'application/json',
            ])
                ->timeout(config('sis.timeout'))
                ->asForm()
                ->post(rtrim(config('sis.url'), '/') . '/sis/login/', [
                    'sisusrcod' => $username,
                    'sisusrpwd' => $password,
                ]);
        } catch (ConnectionException $e) {
            Log::warning('SIS API sin respuesta al iniciar sesión: ' . $e->getMessage());

            return null;
        }

        if (! $response->successful()) {
            Log::warning('SIS API rechazó la sesión', ['status' => $response->status(), 'usuario' => $username]);

            return null;
        }

        $sesion = collect($response->header('Session'))->first() ?? null;

        if (blank($sesion)) {
            Log::warning('SIS API no devolvió la cabecera Session', ['usuario' => $username]);

            return null;
        }

        return $this->conectarEmpresa($sesion) ? $sesion : null;
    }

    /**
     * La sesión sólo sirve para la empresa con la que se conectó.
     */
    protected function conectarEmpresa(string $sesion): bool
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Token ' . config('sis.token'),
                'Accept' => 'application/json',
                'Session' => $sesion,
            ])
                ->timeout(config('sis.timeout'))
                ->asForm()
                ->post(rtrim(config('sis.url'), '/') . '/sis/conectar-empresa/', [
                    'sisempcod' => $this->empresa(),
                ]);
        } catch (ConnectionException $e) {
            Log::warning('SIS API sin respuesta al conectar la empresa: ' . $e->getMessage());

            return false;
        }

        if (! $response->successful()) {
            Log::warning('SIS API no conectó la empresa', [
                'empresa' => $this->empresa(),
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Olvida la sesión cacheada (para reintentar después de un 401/403).
     */
    public function olvidarSesion(): void
    {
        Cache::forget($this->claveSesion());
        Cache::forget($this->claveSesion() . '.sin-sesion');
    }

    /**
     * Pares usuario/contraseña a probar, en orden de prioridad.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    protected function candidatas(): array
    {
        $usuario = auth()->user();

        $variantes = [];

        if (filled($usuario?->sisusrcod) && filled($usuario?->sisusrseg)) {
            $username = (string) $usuario->sisusrcod;

            foreach ($this->variantesDeClave((string) $usuario->sisusrseg) as $clave) {
                $variantes[] = [$username, $clave];
            }
        }

        if (filled(config('sis.username')) && filled(config('sis.password'))) {
            $variantes[] = [(string) config('sis.username'), (string) config('sis.password')];
        }

        return $variantes;
    }

    /**
     * Variantes posibles de `sisusrseg`: la contraseña real ocupa hasta el
     * primer espacio después del carácter de control inicial.
     *
     * @return array<int, string>
     */
    protected function variantesDeClave(string $seg): array
    {
        $seg = trim($seg);

        $variantes = [];

        if (preg_match('/^.(.+?)(?:\s|$)/', $seg, $coincide)) {
            $variantes[] = $coincide[1];
        }

        if ($seg !== '') {
            $variantes[] = $seg;
        }

        foreach (preg_split('/\s+/', $seg, -1, PREG_SPLIT_NO_EMPTY) as $parte) {
            $variantes[] = $parte;
        }

        return array_values(array_unique($variantes));
    }

    /**
     * La sesión se guarda por usuario y empresa: no debe mezclarse entre cuentas.
     */
    protected function claveSesion(): string
    {
        [$username] = $this->candidatas()[0] ?? [null];

        return config('sis.session_cache') . '.' . ($username ?: 'anonimo') . '.' . $this->empresa();
    }

    /**
     * @return array<string, string>
     */
    protected function autorizacion(): array
    {
        $headers = [
            'Authorization' => 'Token ' . config('sis.token'),
            'Accept' => 'application/json',
        ];

        if (filled($sesion = $this->sesion())) {
            $headers['Session'] = $sesion;
        }

        return $headers;
    }

    protected function get(string $url): mixed
    {
        return $this->llamar('get', $url);
    }

    protected function post(string $url, array $data): mixed
    {
        return $this->llamar('post', $url, $data);
    }

    protected function llamar(string $metodo, string $url, array $data = [], bool $reintentado = false): mixed
    {
        if ($falta = $this->configFaltante()) {
            throw new Exception($falta);
        }

        $absoluta = rtrim(config('sis.url'), '/') . $url;

        $autorizacion = $this->autorizacion();

        try {
            $http = Http::withHeaders($autorizacion)
                ->timeout(config('sis.timeout'));

            $response = $metodo === 'post'
                ? $http->post($absoluta, $data)
                : $http->get($absoluta);
        } catch (ConnectionException $e) {
            Log::error('SIS API sin respuesta', ['url' => $absoluta, 'error' => $e->getMessage()]);

            throw new ApiNoRespondeException('No se pudo conectar con la API del ERP (' . $absoluta . ').');
        }

        if ($response->unauthorized() || $response->forbidden()) {
            // Si la sesión ya no sirve se pide otra y se reintenta una vez.
            if (isset($autorizacion['Session']) && ! $reintentado) {
                $this->olvidarSesion();

                return $this->llamar($metodo, $url, $data, true);
            }

            if (! isset($autorizacion['Session'])) {
                throw new Exception('No se pudo iniciar sesión en la API del ERP. Revise su usuario y contraseña.');
            }

            throw new Exception('La sesión con la API del ERP expiró. Vuelva a intentarlo.');
        }

        if ($response->failed()) {
            Log::error('SIS API devolvió error', [
                'url' => $absoluta,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            $json = $response->json();

            // La API responde los errores de negocio como {"message": "..."}
            if (is_array($json) && isset($json['message'])) {
                return ['error' => $json['message']];
            }

            return ['error' => 'Error ' . $response->status() . ' al consultar la API del ERP.'];
        }

        $json = $response->json();

        Log::debug('SIS API', ['url' => $absoluta, 'status' => $response->status()]);

        return $json;
    }

    /**
     * Normaliza la respuesta de la API (lista directa o paginada).
     */
    protected function collection(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        if (isset($data['results']) && is_array($data['results'])) {
            return $data['results'];
        }

        if (isset($data['error'])) {
            return [];
        }

        return $data;
    }

    /**
     * Extrae el mensaje de una respuesta de la API.
     */
    protected function mensaje(mixed $data): string
    {
        if (is_array($data)) {
            if (isset($data['error'])) {
                return (string) $data['error'];
            }

            return (string) ($data['message'] ?? '');
        }

        return (string) $data;
    }
}
