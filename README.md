<p align="center"><img src="public/images/fondo.jpg" width="520" alt="Mutual La Emancipación"></p>

# Sistema de Inventario

Aplicación web para **tomar el inventario por sucursal** de la Mutual La Emancipación. Permite abrir un inventario, cargar los artículos escaneados con la colectora, consultar los últimos movimientos, exportar los resultados a Excel, **registrar recepción de mercadería** y **transferencias entre depósitos** y **consultar el stock de un artículo en cada depósito** contra la API del ERP (SIS).

Construida sobre **Laravel 13** con **Filament 5** (panel de administración) y **Livewire**.

---

## Funcionalidades

### Autenticación
- Login con los **usuarios del ERP** (base `siserpy`, tabla `sisusuar`): campos *Usuario* (`sisusrcod`) y *Contraseña*.
- El proveedor de autenticación `siserpy` valida contra el campo `sisusrseg` sin hashing, para mantener la compatibilidad con las contraseñas del ERP.

### Inventarios
- **Alta / edición / baja** de inventarios con descripción, **depósito (tomado del ERP: código 1000, 3000, …, obligatorio)**, fecha de inicio y estado (`abierto` / `cerrado`).
- **Listado** con columnas ID, Descripción, Depósito (el nombre se resuelve desde el ERP), Estado (badge verde/rojo) y Fecha; búsqueda por descripción o depósito, orden por ID descendente y **filtro de estado con "Abierto" por defecto**.
- **Acciones por fila**:
  - `Editar` — modificar la cabecera del inventario (incluido el estado).
  - `Tomar` — abre la colectora; **solo visible mientras el inventario esté abierto**.
  - `Exportar Excel` — resumen por artículo (`ARTICULO`, `DESCRIPCION`, `CANTIDAD` total).
  - `Exportar Movimientos` — detalle (`ID`, `ARTICULO`, `DESCRIPCION`, `CODIGO_BARRA`, `CANTIDAD`, `UBICACION`, `USUARIO`, `FECHA`).
- Para **cerrar** un inventario: `Editar` → estado *Cerrado*. Al cerrarlo desaparece el botón `Tomar` y la colectora rechaza cualquier carga (verificación del estado en el servidor, no solo en la interfaz).

### Colectora de Inventario (`/admin/tomar-inventario/{id}`)
- Campo **Código de barras / artículo**: busca por `artbar.artcodbar` (lector) o por `stkartic0.artcod` (código interno). Si no existe, avisa *Artículo no encontrado*.
- **Cantidad** (con decimales) y **Ubicación** (Góndola / Depósito / Exhibidor).
- Muestra el artículo encontrado (código, descripción y cantidad) antes de guardar.
- Al pulsar **GUARDAR** registra el movimiento y **vuelve a enfocar el campo de escaneo** para seguir sin tocar el mouse.
- Sección **Últimos movimientos**: los 10 últimos artículos cargados **por el usuario logueado**, con su descripción.
- Si el inventario está **cerrado**, no se muestran los inputs ni el botón de guardar y aparece el aviso correspondiente.

### Dashboard
- Pantalla de inicio con el **logo de la Mutual** a todo el ancho.

### Recepción de Mercadería (`/admin/recepcion-mercaderia`)
- Cabecera de la factura: **fecha, depósito, proveedor, punto de venta, hoja y comprobante** (depósitos y proveedores se leen de la API del ERP). El proveedor se puede **buscar por nombre, CUIT o número de cuenta**: al tipear se filtra el desplegable localmente (la lista de 3.095 cuentas viene cacheada 30 minutos), cada opción muestra *nombre (cuenta N - CUIT N)*, si no hay coincidencias se avisa y el proveedor ya elegido se mantiene visible aunque no coincida. El campo **hoja** nace con `1` y vuelve a `1` al cancelar o finalizar.
- Al pulsar **INICIAR RECEPCIÓN** se valida que el **comprobante ya no esté cargado** por ningún usuario con el **mismo proveedor + punto de venta + hoja + comprobante** (comparados como números: `0001` = `1`). Si está, no se abre la carga y se avisa quién lo cargó, cuándo y en qué estado; el mismo número con **otro proveedor** no es duplicado y la carga se abre. También corta el comprobante que quedó en estado `error` cuando el ERP lo rechazó por duplicado (*"Se encontraron duplicados del número de comprobante…"*), porque reintentar siempre termina en el mismo error; los demás errores (p. ej. proveedor inexistente) sí permiten reintentar. **La validación contra el ERP también es por hoja**: el ERP guarda la hoja en `stkmov.cmpnrohoj` y cada hoja de una misma factura es una fila distinta (hay 94 en la base), así que sólo corta si **esa** hoja ya está cargada — cargar la hoja 2 de una factura cuya hoja 1 ya está en el ERP no es duplicado. (`comcbt` no distingue hojas: es una fila por comprobante + proveedor, así que con hoja > 1 no se mira.) **El ERP manda sobre el registro local**: un registro `finalizada` o `error` sólo corta si el comprobante **todavía está en el ERP** (`comcbt`/`stkmov` con `inactivo = 0`); si se borró o desactivó de allí, el registro queda como historial, se avisa con *"Registro local sin respaldo en el ERP"* y se permite volver a cargar (sin tener que borrar nada a mano). Los **borradores** sí cortan siempre, porque son trabajo en curso de otro usuario. Además, al iniciar se llama a la API del SIS con `paso1` (depósito y proveedor) y `paso2` (punto de venta y **hoja**) para detectar el duplicado **antes** de cargar los artículos: el ERP exige que el `paso1` corra **antes** que el `paso2` dentro de la misma sesión (si no, el `paso2` responde 500 y la validación no llega a ejecutarse). Ese `paso2` es además el **veredicto final del ERP** (recibe la hoja): si el ERP no acepta la carga, corta ahí sin crear ningún dato.
- Además se consulta el **comprobante en el ERP** contra `mutualnew.comcbt` y `mutualnew.stkmov` (`cemcod` = punto de venta, `cbtnro` = número, `ctacod` / `cmpctacod` = proveedor; ~2 ms por el índice primario): si ya existe **con el mismo proveedor** —aunque se haya cargado desde otro sistema o directo en el ERP— no se abre la carga y se avisa fecha, proveedor y usuario que lo registró. La comparación es **proveedor + punto de venta + comprobante** (el 1-2 de un proveedor no bloquea el 1-2 de otro); si existe con **otra cuenta** se deja cargar pero se muestra el aviso *"El ERP puede rechazar este comprobante"*, porque el ERP valida el duplicado al guardar por **centro emisor + tipo de movimiento** (`stkmov`, sin mirar la cuenta) y ese envío terminaría en error — **confirmado el 15/12/2026**: la factura 3-11 del proveedor 11961 fue rechazada con ese mensaje cuando el ERP ya tenía el 3-11 del proveedor 433. Si el número existe en **otra hoja** también se deja cargar y se avisa *"El ERP ya tiene este comprobante"* (indicando la hoja y quién la cargó), porque la validación del `paso3` puede no distinguir hojas. La API del SIS no expone esa consulta (el `GET` de `recepcion-mercaderia/` da 500 y el índice del módulo sólo publica `zonas` y `cuentas`). Si la base del negocio no responde, no se bloquea la carga.
- Al escanear, el artículo se busca en `/{empresa}/articulos/` (código de barras → código interno → descripción) y se muestra la **descripción debajo del campo** antes de cargar la cantidad. Si el código contiene letras y la búsqueda trae **varios artículos** se muestra una lista con código y descripción para elegir cuál agregar; si hay uno solo se muestra directo. **Enter en el código pasa al campo de cantidad** (el colector manda Enter al escanear); **Enter en la cantidad agrega el artículo**. Cada captura genera **un renglón nuevo**, aunque se repita el artículo (no se suman): *Quitar* borra sólo ese renglón y el envío al ERP lleva un renglón por cada uno.
- Botón **CANCELAR CARGA** borra el borrador; **GUARDAR EN EL ERP** **re valida el comprobante justo antes de enviar** y sólo si no existe llama a los 3 pasos de la API (`paso1` → `paso2` → `paso3`) con la fecha en formato `d-m-Y`, con el **`succod` de la sucursal a la que pertenece el depósito** (el ERP tiene depósitos en varias sucursales: Darregueira y CAB son la 1, Felipe Sola la 2, Salliquelo la 3, Jacinto Arauz la 4, Villa Iris la 5 y Doblas la 6) y con la **`hoja`**: el ERP construye el `id` de `stkmov` con ella y, si no viene en el `paso3`, la escribe siempre como `00` (verificado en la base: las 5.272 recepciones que entraron por la API tienen `...00` en el `id` aunque `cmpnrohoj` sea 1, 2, 3 o 4; las del escritorio escriben `01`, `02`, `03`), con lo que **cargar la hoja 2 de una factura que ya tiene la hoja 1 generaba el mismo `id`** y el ERP contestaba *"Ya existe un comprobante con los datos clave asociados"*. La revalidación corre la misma regla que al iniciar (acá: proveedor + punto de venta + hoja + comprobante; ERP: proveedor + punto de venta + comprobante) **y además corta el número que ya es recepción del ERP con cualquier proveedor** (`ComprobanteErp::recepcionEnErp()`), porque el `paso3` lo rechazaría igual: si algo ya existe no se envía nada, queda la recepción en `borrador` y se avisa; si no existe, se guarda.
- Se detectan los errores conocidos (`El proveedor no se encontró.`, `Error al guardar informe de recepción`, comprobante duplicado / manual) y el estado queda `finalizada` o `error`. Si el ERP responde 500 **sin detalle** el mensaje que queda en la notificación y en *Últimas recepciones* es *Error 500 al consultar la API del ERP.*: el body real (`A server error occurred…`) se registra en `storage/logs/laravel.log` con la URL exacta que falló.
- Sección **Últimas recepciones**: historial con estado y mensaje del ERP; el comprobante se muestra como `punto de venta-comprobante / hoja` (ej.: `4-12345 / 7`). Viene **oculta por defecto** con el botón *Mostrar últimos movimientos* (mismo mecanismo que la cabecera) y se despliega sólo cuando se la necesita. Cada fila muestra el **usuario que la creó** (nombre y código del ERP) para identificar quién deja recepciones abiertas. Los registros que quedaron en estado `error` traen un botón **Limpiar registro** (con confirmación) que borra ese registro y sus artículos de la base de datos; sólo se pueden borrar los que están en error (los borradores se retoman y las finalizadas son el historial).
- El borrador queda guardado por usuario y se retoma si la página se recarga.
- La cabecera se puede **plegar** con el botón *Ocultar cabecera* (y se pliega sola al iniciar la recepción): queda una línea con el resumen (fecha · depósito · proveedor · Pto Vta · Hoja · Comprobante) y el campo de escaneo queda a la vista sin hacer scroll, sobre todo en el móvil. *Mostrar cabecera* la despliega de nuevo; al cancelar o finalizar vuelve a quedar desplegada.

### Transferencia entre Depósitos (`/admin/transferencias`)
- Cabecera: **fecha, depósito origen, depósito destino** y comprobante.
- El comprobante es **obligatorio sólo si la numeración del ERP es manual** (`/{empresa}/stock/movimientos/numeracion/66/?succod=...`, con la sucursal del depósito seleccionado); si es automática lo asigna el ERP.
- Al escanear se consulta el stock en el depósito origen (`/{empresa}/stock/consulta-stock/`), se muestra la **descripción debajo del campo** antes de cargar la cantidad y **Enter pasa al campo de cantidad**. Repetir el artículo genera **un renglón nuevo** (no se suma la cantidad) y *Quitar* borra sólo ese renglón. Si la búsqueda trae **varios artículos** se muestra la lista con código, descripción y stock para elegir cuál agregar.
- **GUARDAR EN EL ERP** envía `POST /{empresa}/stock/movimientos/` (`tmscod: 66`) y guarda el `cbtnro` devuelto.
- Origen y destino deben ser distintos; historial de las últimas transferencias con estado y mensaje, **oculto por defecto** con el botón *Mostrar últimos movimientos* (mismo mecanismo que la cabecera) y con el **usuario que la creó** (nombre y código del ERP) para identificar quién deja transferencias abiertas.
- La cabecera también se **pliega** con el botón *Ocultar cabecera* (y sola al iniciar la transferencia): resumen de una línea (fecha · origen → destino · comprobante) para que el campo de escaneo quede arriba sin scroll en el móvil.

### Consulta de Stock (`/admin/consulta-stock`)
- **Recurso restringido por defecto**: sólo lo tienen los administradores del `.env` (`SIS_ADMINS`), salvo que se lo habilite manualmente desde el apartado Usuarios. Para el resto el menú no lo muestra y la URL redirige a la primera sección habilitada.
- **Depósitos visibles por usuario**: desde `/admin/usuarios`, con Consulta de Stock habilitada, se marcan los depósitos que ese usuario verá (tabla local `usuario_depositos`; sin filas ve **todos**, mismo criterio que el resto de los permisos). Los saldos se filtran del lado servidor: si el artículo sólo tiene stock en depósitos que el usuario no ve, se avisa *Sin stock en sus depósitos*.
- Al escanear el código de barras o el código del artículo se muestra el **stock de cada depósito** (`GET /{empresa}/stock/consulta-stock/` sin `depcod`), con una fila por depósito y total al pie.
- En la vista se muestran el **código y la descripción** del artículo consultado, tomados de la respuesta del ERP.
- El ERP devuelve varias filas por depósito (por lote o ubicación): se **suman** y se ordenan por nombre de depósito.
- Si la búsqueda por descripción trae **varios artículos** se muestra una lista con código y descripción para elegir cuál consultar; si hay uno solo va directo al stock.
- Si el artículo no tiene stock en ningún depósito se busca igual en `/{empresa}/articulos/` para mostrar su código y descripción con el aviso *Sin stock en ningún depósito*; si no existe, avisa *Código no encontrado*.
- Si el ERP no responde muestra el aviso correspondiente en lugar de un error.

### Control de Diferencias (`/admin/control-diferencias`)
- **Recurso restringido por defecto**: sólo lo tienen los administradores del `.env` (`SIS_ADMINS`), salvo que se lo habilite manualmente desde el apartado Usuarios. Para el resto el menú no lo muestra y la URL redirige a la primera sección habilitada.
- Se elige un **inventario** y un **fecha de corte** ("Stock al día") y se compara **lo contado en la colectora** (suma de `inventario_movimientos` por artículo) contra el **stock del depósito del inventario en el ERP** a esa fecha.
- Con la fecha de hoy (por defecto) se lee `stksaldos` directamente, igual que antes (el endpoint completo de `consulta-stock` supera los 60 s; los números coinciden con los de la API). Con una **fecha pasada el stock se reconstruye con los movimientos del ERP** (`stkmov` + `stkmovart` + `stktmstk`): `stock_a_fecha = vigente − Σ stkcan × afestk de los movimientos posteriores`. El catálogo `stktmstk.afestk` (+1 suma / −1 resta) gobierna el signo y los movimientos **inactivos también se descuentan** (el saldo vigente los refleja; verificado:8.848/8.848 artículos del depósito 1000 cuadran y0 inconsistencias entre fechas consecutivas).
- Para **fechas antiguas** (anteriores al punto medio del rango de datos,2020-06-30 a hoy) se usa la dirección inversa, `Σ de los movimientos anteriores`, que tiene menos filas que procesar (no hay índice en `stkmovart.depcod`): ambas direcciones dan el mismo resultado salvo el saldo inicial no registrado de2020 (1 artículo,36 unidades en el depósito1000).
- El stock reconstruido se **cachea5 minutos** (`ComparadorInventario::TTL_STOCK_FECHA`) para que filtros y paginación no repitan la consulta; el botón **ACTUALIZAR** lo borra y vuelve a calcular. Con la fecha de hoy no se cachea: el stock vigente se lee en cada request.
- La fecha se acepta sólo entre el **30/06/2020** (inicio de los datos del ERP) y **hoy**; lo que quede fuera se ajusta y se avisa.
- Cada artículo queda en uno de tres estados: **Sin diferencia** (contado = stock), **Diferencia** (contado ≠ stock, con el número de unidades de más o de menos) y **No contado** (el ERP tiene existencia en ese depósito —incluidos los saldos negativos— y el artículo no aparece en el inventario). Los artículos **sin existencia y sin contar no se muestran**.
- **Resumen** con los conteos de cada estado y el total del depósito (indicando contra qué fecha se compara). **Filtros** (Pendientes por defecto, Diferencias, No contados, Sin diferencia, Todos) con sus cantidades, **búsqueda** por código o descripción y **paginación** de 50 en 50.
- El `artcod` de `stksaldos` viene a veces con espacios iniciales (campo `char(20)`), así que la comparación se hace con `TRIM`; las descripciones se resuelven contra `stkartic0` y el nombre del depósito contra `stkdepos`.
- Botón **EXPORTAR EXCEL** con el filtro y la búsqueda actuales (artículo, descripción, contado, stock ERP, diferencia y estado; el nombre del archivo incluye la fecha de corte), y botón **ACTUALIZAR** para volver a leer el ERP. También se llega desde el listado de Inventarios con la acción *Control de diferencias* (y con `?inventario={id}` para abrirlo directo).
- Si el inventario **no tiene depósito** o no existe se muestra el aviso en lugar de comparar.

### Usuarios (`/admin/usuarios`)
- Apartado para **habilitar o bloquear los recursos del menú por usuario**: Dashboard, Inventarios, Recepción de Mercadería, Transferencia entre Depósitos, Consulta de Stock, Control de Diferencias y Usuarios.
- Los usuarios se leen del ERP (`siserpy.sisusuar`, **sólo lectura**) con búsqueda por código o nombre; los permisos se guardan en la tabla **local** `usuario_recursos` — el ERP no se modifica.
- **Dos tipos de recurso**: los comunes están **habilitados por defecto** para todos los usuarios del ERP; los marcados como **restringidos** (`Consulta de Stock`, `Control de Diferencias` y `Usuarios`, flag `restringido` en `config/recursos.php`) **no están habilitados por defecto**: sólo los tienen los administradores de `SIS_ADMINS`, salvo que se los habilite a mano desde esta pantalla. Una fila en `usuario_recursos` (habilitada o bloqueada) manda sobre el default, incluso para admins.
- **Depósitos de Consulta de Stock**: cuando el recurso está habilitado para el usuario elegido se muestra la lista de depósitos del ERP (`mutualnew.stkdepos`, ordenados por número) para marcar cuáles puede ver. Se guardan en `usuario_depositos`; **sin ninguna marca ve todos**.
- **Sólo los administradores del `.env`** (variable `SIS_ADMINS`, códigos `sisusrcod` separados por coma) ven y pueden entrar al apartado Usuarios; para el resto la sección no aparece en el menú y la URL responde 403/redirección. La pantalla **no permite bloquearse a uno mismo** la sección Usuarios, para que nunca quede un administrador afuera.
- El bloqueo se aplica en **dos capas**: la navegación se oculta (`shouldRegisterNavigation` en cada página) y un **middleware** (`EnsureRecursoHabilitado`) corta el acceso directo por URL, redirigiendo a la primera sección habilitada o respondiendo 403 si no hay ninguna. La acción *Control de diferencias* del listado de Inventarios también se oculta a quien no tiene acceso.
- El catálogo de recursos (títulos, rutas y el flag `restringido`) vive en `config/recursos.php`: toda página nueva del panel hay que agregarla ahí.

### API del SIS (ERP)
- Cliente propio: `app/Services/SisApiClient.php` + `config/sis.php`.
- Headers `Authorization: Token ...` y `Session`. La sesión se abre con `POST /sis/login/` **usando el usuario ERP logueado** y se cachea **8 horas por usuario y empresa**. `SIS_API_USER` / `SIS_API_PASSWORD` sirven sólo como respaldo si no hay sesión de aplicación.
- La contraseña sale de `sisusrseg`, que la guarda con un **carácter de control al inicio y relleno con espacios** (`N<clave>   <relleno>`): se manda la clave hasta el primer espacio y, si el ERP la rechaza, se prueban el resto de variantes. Tras loguear se llama a `POST /sis/conectar-empresa/` porque **cada sesión queda atada a una empresa**.
- Si la API contesta 401/403 se olvida la sesión, se vuelve a loguear y se reintenta **una sola vez**; si el login falla no se insiste durante 60 segundos. Si no hay sesión (401 sin credenciales) el aviso dice *"No se pudo iniciar sesión en la API del ERP. Revise su usuario y contraseña."*.
- Si el ERP no responde, las pantallas muestran los listados vacíos con el aviso correspondiente en vez de un error 500. Además se marca la falla **30 segundos**: durante ese tiempo los listados fallan rápido (sin esperar el timeout configurado en cada render) y se vuelven a consultar solos.
- Depósitos, proveedores, sucursales y numeración se cachean **30 minutos** para no consultar el ERP en cada render.
- **Artículos y cuentas inactivos excluidos**: la API no aplica el filtro `inactivo`, así que después de cada respuesta se verifican los códigos contra `mutualnew.stkartic0.artcod` / `mutualnew.cctcuent.ctacod` y se descartan los que tienen `inactivo = 1`. Aplica a `buscarArticulo`, `stockPorDeposito`, `stockPorArticulo` y `proveedores`.
- Variables en `.env`: `SIS_API_URL`, `SIS_API_TOKEN` (obligatorio: no está en el código), `SIS_EMPRESA`; opcionales `SIS_API_USER`, `SIS_API_PASSWORD`, `SIS_API_TIMEOUT` (segundos de espera por llamada, default 60; subir si el guardado de comprobantes con muchos artículos se corta). Si falta alguna, las pantallas de recepción y transferencia muestran en rojo **cuál variable falta** (y la indicación de `php artisan config:clear` si la configuración quedó cacheada) en lugar del aviso genérico.

### Guardado directo de recepciones (`SIS_GUARDADO_DIRECTO`)

- **Problema que resuelve**: el `paso3` de la API valida el duplicado por **centro emisor + número + tipo de movimiento sin mirar la cuenta**, así que rechaza cargar un número que ya tiene una recepción de **otro proveedor** (caso real: la 3-11 del proveedor 11961, rechazada el 15/12/2026 con *"Se encontraron duplicados del número de comprobante…"* cuando el 3-11 del proveedor 433 ya estaba cargado). La pantalla con la que se cargó ese caso **no pasa por el `paso3`** (guarda con `GET /finalizarCarga` en otra aplicación, `10.0.0.45:80`, Laravel) y por eso lo permitió.
- **Qué hace**: con `SIS_GUARDADO_DIRECTO=true`, la recepción se escribe **directo en la base del ERP** desde la aplicación (`app/Services/RecepcionDirecta.php`), sin llamar al `paso3`. El `paso1` y el `paso2` siguen corriendo (validan depósito y proveedor).
- **Qué escribe** (todo tomado de filas reales de la base):
  - `stkmov`: `id` = `I3080` + `cemcod(4)` + `cbtnro(8)` + `succod(3)` + `tmscod(2)` + `ctacod(5)` + `hoja(2)` — las 5.400+ recepciones de la base empiezan con `I3080`; `ss = 30`, `cmpsiscod = '01'`, `cbtcod = 80`, `tmscod = 6`, `inactivo = 0`, `contabilizado = 0`.
  - `stkmovart`: un renglón por artículo con `secori = 0`, `unicomcod = 31`, `us2uc = 1`, `stkcancom = stkcan`, `stkcanana/stkcancmp/stkcandsp = 0`, `stkcmp = 0`, `stkmovcnt = 0`, `depcodcnt = ''`, y `stkpre = stkartic0.artultprecom` (último precio de compra: coincide en 5 de 6 muestras; es lo más cercano sin tener el precio de la factura, que la app no pide).
  - `stksaldos`: el saldo **no** es la suma de movimientos (tiene saldo inicial), así que se **incrementa** (`stkcan = stkcan + cantidad`); si no existe la fila se crea con el `lotnro` que usa el resto de la tabla.
  - Todo en **una transacción**: si falla un detalle no queda la cabecera huérfana.
- **Riesgos y qué validar ANTES de activarlo** (escribir directo en las tablas del ERP):
  1. **Saldo**: verificar con una carga de prueba que `stksaldos` queda correcto para los artículos cargados.
  2. **Precio**: `stkpre` se toma de `artultprecom`; si el ERP usa el precio de la factura, la valuación puede diferir.
  3. **Numeración**: la app siempre manda el número explícito (como la pantalla), pero **no se actualiza `fsmnumer`** (que el ERP incrementa en su `paso3`); conviene verificar que no genere conflictos de numeración después.
  4. **Efectos no detectados**: no hay triggers en `stkmov`/`stkmovart` y `comcbt` no se toca en las recepciones, pero puede haber otros efectos que no se pudieron observar desde afuera.
- **Activación**: `SIS_GUARDADO_DIRECTO=true` en el `.env` + `php artisan config:clear`. **Desactivado por defecto**: sin la variable, se usa el `paso3` como hasta ahora.
- **Prueba realizada el 15/12/2026**: la recepción **1-11** (proveedor 11961, depósito 3000, hoja 1, artículo 28889 × 4) se cargó por la pantalla con el flag activo y quedó correcta en el ERP: `id = I3080000100000011003061196101` (con la hoja `01`, que el `paso3` no escribe), `succod=3` resuelto desde el depósito, `unicomcod=31`, `stkpre=5785` (de `artultprecom`) y `stksaldos` incrementado. Además, con el flag activo **no corta** un número que ya es recepción de otro proveedor (el `id` incluye la cuenta y la hoja, así que no hay choque de clave); sin el flag sí lo corta, porque ese caso lo rechaza el `paso3`.

### Exportaciones a Excel
- Generadas con `maatwebsite/excel` 4 (`InventarioExport` y `InventarioMovimientosExport`).
- Las descripciones se resuelven contra `mutualnew.stkartic0`.

---

## Modelo de datos

### Diagrama ERD

```mermaid
erDiagram
    users {
        id PK
        name
        email
        password
        sisusrcod "código usuario ERP"
        sisusrseg "clave ERP (texto plano)"
        created_at
        updated_at
    }

    inventarios {
        id PK
        descripcion
        deposito "código ERP, nullable en BD"
        fecha_inicio "datetime"
        fecha_fin "datetime, nullable"
        estado "abierto | cerrado"
        user_id FK
        created_at
        updated_at
    }

    inventario_movimientos {
        id PK
        inventario_id FK
        artcod "código artículo"
        codigo_barra "nullable"
        cantidad "decimal(12,2)"
        ubicacion "nullable"
        usuario
        created_at
    }

    recepciones {
        id PK
        fecha "date"
        deposito_cod
        deposito_nom
        proveedor_cod
        proveedor_nom
        ptovta "punto de venta"
        hoja
        comprobante
        estado "borrador | finalizada | error"
        mensaje "nullable"
        user_id FK "nullable"
        created_at
        updated_at
    }

    recepcion_detalles {
        id PK
        recepcion_id FK
        artcod
        artdes "nullable"
        cantidad "decimal(12,2)"
        created_at
        updated_at
    }

    transferencias {
        id PK
        fecha "date"
        deposito_origen_cod
        deposito_origen_nom
        deposito_destino_cod
        deposito_destino_nom
        comprobante "nullable"
        cbtnro "nullable, # comprobante ERP"
        estado "borrador | finalizada | error"
        mensaje "nullable"
        user_id FK "nullable"
        created_at
        updated_at
    }

    transferencia_detalles {
        id PK
        transferencia_id FK
        artcod
        artdes "nullable"
        cantidad "decimal(12,2)"
        created_at
        updated_at
    }

    users ||--o{ inventarios : "crea"
    inventarios ||--o{ inventario_movimientos : "registra"
    users ||--o{ recepciones : "carga"
    recepciones ||--o{ recepcion_detalles : "tiene"
    users ||--o{ transferencias : "carga"
    transferencias ||--o{ transferencia_detalles : "tiene"
```

### Tablas

| Tabla | Columnas |
| --- | --- |
| `users` | `id`, `name`, `email`, `password`, `sisusrcod`, `sisusrseg`, timestamps |
| `inventarios` | `id`, `descripcion`, `deposito`, `fecha_inicio`, `fecha_fin`, `estado`, `user_id`, timestamps |
| `inventario_movimientos` | `id`, `inventario_id`, `artcod`, `codigo_barra`, `cantidad`, `ubicacion`, `usuario`, `created_at` |
| `recepciones` | `id`, `fecha`, `deposito_cod`, `deposito_nom`, `proveedor_cod`, `proveedor_nom`, `ptovta`, `hoja`, `comprobante`, `estado`, `mensaje`, `user_id`, timestamps |
| `recepcion_detalles` | `id`, `recepcion_id`, `artcod`, `artdes`, `cantidad`, timestamps |
| `transferencias` | `id`, `fecha`, `deposito_origen_cod`, `deposito_origen_nom`, `deposito_destino_cod`, `deposito_destino_nom`, `comprobante`, `cbtnro`, `estado`, `mensaje`, `user_id`, timestamps |
| `transferencia_detalles` | `id`, `transferencia_id`, `artcod`, `artdes`, `cantidad`, timestamps |
| `usuario_recursos` | `id`, `sisusrcod`, `recurso`, `habilitado`, timestamps — unique(`sisusrcod`, `recurso`); permisos del apartado Usuarios (sin fila = habilitado) |
| `usuario_depositos` | `id`, `sisusrcod`, `depcod`, timestamps — unique(`sisusrcod`, `depcod`); depósitos visibles en Consulta de Stock (sin filas = todos) |

> La descripción del artículo **no se almacena** en los movimientos de inventario: se resuelve en pantalla y en los Excel desde `mutualnew`. En recepciones y transferencias sí se guarda `artdes` para el historial.

### Tablas del ERP (`mutualnew`)

| Tabla | Uso |
| --- | --- |
| `stkartic0` | Artículos (`artcod`, `artdes`, `inactivo`) — se usa para filtrar inactivos |
| `artbar` | Códigos de barras (`artcodbar` → `artcod`) |
| `comcbt` | Comprobantes de compras (`cemcod`, `cbtnro`, `cbtfec`, `ctacod`) — valida duplicados |
| `stkmov` / `stkmovart` | Movimientos de stock de la recepción (`cbtcod = 80`, `tmscod = 6`; `cmpctacod` = proveedor) — valida duplicados y detecta cargas interrumpidas |
| `cctcuent` | Cuentas / proveedores (`ctacod`, `ctanom`, `inactivo`) — se usa para filtrar inactivos |
| `sisusuar` | Usuarios del ERP (`sisusrcod`, `sisusrseg`) — login |

## Conexiones a bases de datos

| Conexión | Origen | Uso |
| --- | --- | --- |
| `default` | SQLite (`database/database.sqlite`) | Inventario de la aplicación (migraciones, sesiones, colas) |
| `siserpy` | MySQL | Usuarios / login (`sisusuar`) |
| `mutualnew` | MySQL | Artículos (`stkartic0`), códigos de barras (`artbar`) y comprobantes de compras del ERP (`comcbt`) |
| API `SIS_API_URL` | HTTP (SIS) | Depósitos, proveedores, artículos, stock y movimientos (recepción / transferencia) |

---

## Stack tecnológico

- PHP **^8.3** · Laravel **^13** · Filament **^5.9** · Livewire
- `maatwebsite/excel` **^4.0** · PHPUnit **^12** · Vite (assets)

## Requisitos

- PHP >= 8.3 con las extensiones `pdo_sqlite` y `pdo_mysql`.
- Composer.
- Node.js 20+ (sólo para compilar assets).
- Acceso a las bases MySQL `siserpy` y `mutualnew`.
- Acceso de red a la API del SIS (`SIS_API_URL`) para recepción, transferencias y consulta de stock.

## Instalación

```bash
git clone https://github.com/mcarabajal2020/Inventario.git
cd Inventario

composer install
cp .env.example .env
php artisan key:generate
```

Completar en `.env` las conexiones del ERP:

```env
DB_CONNECTION=sqlite

# Hora del servidor: todos los registros (inventarios, movimientos, etc.)
# se guardan con esta zona horaria
APP_TIMEZONE=America/Argentina/Buenos_Aires

# Interfaz en español (Filament) y mensajes de validación (lang/es)
APP_LOCALE=es

DB_SISERPY_HOST=...
DB_SISERPY_PORT=3306
DB_SISERPY_DATABASE=...
DB_SISERPY_USERNAME=...
DB_SISERPY_PASSWORD=...

DB_MUTUALNEW_HOST=...
DB_MUTUALNEW_PORT=3306
DB_MUTUALNEW_DATABASE=...
DB_MUTUALNEW_USERNAME=...
DB_MUTUALNEW_PASSWORD=...

# API del SIS (recepción de mercadería y transferencias)
SIS_API_URL=http://10.0.0.45:8000
SIS_EMPRESA=Mutual
# opcionales:
# SIS_API_TOKEN=...
# SIS_API_USER=...
# SIS_API_PASSWORD=...

# Administradores de los recursos restringidos: Consulta de Stock,
# Control de Diferencias y Usuarios (código sisusrcod del ERP,
# separados por coma). Sólo ellos los tienen habilitados por defecto.
# SIS_ADMINS=maxi,otro
```

Continuar con:

```bash
touch database/database.sqlite
php artisan migrate --force

npm install
npm run build
npm run build:css   # regenera public/css/inventario.css (utilidades Tailwind de las vistas del panel)

php artisan serve        # http://127.0.0.1:8000
```

> **Nota:** el CSS del panel se sirve desde `public/css/inventario.css` (registrado como asset en `AdminPanelProvider`). Si se agregan o cambian clases Tailwind en los blades de Filament, volver a ejecutar `npm run build:css` y subir el archivo generado; no requiere Node en el servidor de producción.

> **Nota:** el servidor necesita acceso de red a las bases MySQL; sin ellas el login y la búsqueda de artículos no funcionan.

---

## Uso rápido

1. Ingresar con un usuario del ERP.
2. **Inventarios → + Nuevo**: cargar descripción, depósito (opciones del ERP), fecha y estado *Abierto*.
3. En el listado (filtra abiertos por defecto) presionar **Tomar**.
4. Escanear el código de barras → verificar artículo → cantidad y ubicación → **GUARDAR**.
5. Repetir; los últimos 10 movimientos aparecen abajo.
6. **Editar** → estado *Cerrado* para finalizar la toma.
7. **Exportar Excel** / **Exportar Movimientos** para descargar los resultados.

### Recepción de mercadería
1. **Recepción de Mercadería** → cargar fecha, depósito, proveedor (buscar por nombre, CUIT o número de cuenta), punto de venta, hoja y comprobante → **Iniciar recepción**.
2. Escanear el artículo → **Enter** (salta a cantidad) → cargar cantidad → **Enter** (agrega el renglón). Repetir.
3. **GUARDAR EN EL ERP** y verificar el estado en *Últimas recepciones*.

### Transferencia entre depósitos
1. **Transferencia entre Depósitos** → fecha, depósito origen y destino (+ comprobante si la numeración es manual) → **Iniciar transferencia**.
2. Escanear → **Enter** → cantidad → **Enter**. Repetir.
3. **GUARDAR EN EL ERP**: se guarda el número de comprobante (`cbtnro`) devuelto por la API.

### Consulta de stock
1. **Consulta de Stock** → escanear el código de barras (o el código del artículo) → **CONSULTAR** (o Enter).
2. Se muestra el artículo (código y descripción) y su stock en cada depósito, con total al pie.
3. **LIMPIAR** o volver a escanear para consultar otro artículo.

---

## Tests

```bash
php artisan test
```

190 tests que cubren: filtro de estado del listado, bloqueo de inventarios cerrados, descripciones en los últimos movimientos, el logo del dashboard, la zona horaria del servidor (`APP_TIMEZONE`) en los registros, la interfaz en español (`APP_LOCALE=es`, listado y validaciones), **el apartado Inventario con descripción y depósito obligatorio (opciones del ERP, se guarda el código, aviso si el ERP no responde sin romper el formulario ni el listado)**, **el control de diferencias (comparación contra `stksaldos`, los tres estados con sus conteos en el resumen, el filtro por defecto Pendientes, la búsqueda por código o descripción, el `TRIM` del `artcod` del ERP, la exclusión de los artículos sin existencia sin contar, los avisos de inventario sin depósito o inexistente, la comparación sólo contra el depósito del inventario y la exportación a Excel) y su fecha de corte (las dos direcciones de la reconstrucción, el descuento de los movimientos inactivos, el stock vigente con la fecha de hoy, el cache de 5 minutos borrado desde ACTUALIZAR, el ajuste de la fecha fuera de rango y el aviso en pantalla de la fecha comparada)**, **el control de acceso por usuario (el mapeo de rutas a recursos sin pisar `/admin/login`, los recursos comunes habilitados por defecto, los restringidos —Consulta de Stock, Control de Diferencias y Usuarios— cerrados para no admins salvo habilitación manual, el bloqueo de URLs y rutas hijas, la redirección a la primera sección habilitada, el 403 sin recursos, el menú que oculta lo bloqueado, la sección Usuarios sólo para `SIS_ADMINS`, el guardado de permisos desde la pantalla, la protección de no quitarse la sección a uno mismo, la búsqueda de usuarios del ERP) y los depósitos de Consulta de Stock (la lista desde el ERP ordenada por número, la selección que se guarda y recarga al elegir el usuario, el filtrado de los saldos por depósito habilitado y el aviso "Sin stock en sus depósitos")**, la sesión de la API del SIS (usuario logueado, cacheo, respaldo en `.env`, aviso cuando faltan credenciales y marca de falla cuando el ERP no responde) y los flujos de recepción de mercadería (hoja por defecto, comprobante duplicado local **por proveedor + punto de venta + hoja + comprobante** que sólo corta si el comprobante **sigue en el ERP** (si se borró de allí se avisa *"Registro local sin respaldo en el ERP"* y deja de cortar, tanto al iniciar como al guardar; los borradores de otro usuario cortan siempre), **el guardado directo** (`RecepcionDirecta`: el formato del `id` de 29 caracteres, la cabecera con `ss=30` y `cmpsiscod='01'`, un renglón por artículo con `unicomcod=31` y `stkcancom=stkcan`, el precio desde `artultprecom`, el incremento y la creación de `stksaldos`, la atomicidad por transacción, el enganche por `SIS_GUARDADO_DIRECTO` con el `paso3` sólo cuando el flag está apagado, y que con el flag prendido **no corta** un número que ya es recepción de otro proveedor —caso real 2-11— mientras que sin el flag sí lo corta), y **la validación contra el ERP por hoja** (`stkmov.cmpnrohoj`: sólo corta si esa hoja concreta ya está cargada, `comcbt` no se mira con hoja > 1, y el `paso2` sigue siendo el veredicto final del ERP), **la `hoja` en el payload del `paso3`** (sin ella el ERP escribía `00` en el `id` y la hoja 2 chocaba con la hoja 1) y **el aviso cuando el número ya está en otra hoja**, comprobante ya existente en el ERP **por proveedor + punto de venta + comprobante, contra `comcbt` y `stkmov` con una base en memoria**, aviso y corte al guardar cuando el número ya es recepción del ERP **aunque sea de otro proveedor** (confirmado el 15/12/2026: el ERP lo rechaza con *"Se encontraron duplicados del número de comprobante…"*), duplicado detectado por la API en paso2, el `paso1` antes que el `paso2` al iniciar, el `succod` real de la sucursal al finalizar, el **número de comprobante en `cbtnro` y `remcbtnro`** (los dos campos que usa el ERP, enteros como la pantalla original) y el **botón Limpiar registro** que borra un registro en `error` y sus artículos —sin tocar borradores ni finalizadas—, y la búsqueda de proveedor por CUIT o número de cuenta), transferencia entre depósitos y consulta de stock (agrupación por depósito **ordenada por número de depósito: 1000, 3000, 4000, 5000, 6000, 8000 y 9000**, artículos sin stock y **lista de coincidencias cuando la búsqueda por descripción trae varios artículos**), con `Http::fake()` sobre la API del ERP. En recepción y transferencia se verifica además que **cada captura sea un renglón** (aunque se repita el artículo), que *Quitar* borre sólo ese renglón, que al finalizar se envíe un renglón por cada captura, que la **cabecera se pueda plegar/desplegar** (queda plegada con resumen al iniciar), que **al leer el artículo la cantidad quede vacía con el foco puesto** en ese campo para seguir tipeando, y que **los últimos movimientos de recepción y transferencia vengan ocultos con el botón Mostrar** (se despliegan y vuelven a plegarse) **mostrando el usuario que creó cada registro**.

## Estructura

```
app/
├── Exports/                  # InventarioExport, InventarioMovimientosExport, ControlDiferenciasExport
├── Filament/
│   ├── Pages/                # TomarInventario (colectora), RecepcionMercaderia,
│   │                         # TransferenciaDepositos, ConsultaStock, ControlDiferencias y Login
│   ├── Resources/Inventarios # CRUD + tabla + acciones
│   └── Widgets/              # LogoMutual (dashboard)
├── Models/                   # Inventario, InventarioMovimiento, Recepcion*, Transferencia*, User, Mutualnew\*
├── Services/                 # SisApiClient (API del SIS), ComparadorInventario (control de diferencias)
└── Providers/                # Proveedor de autenticación siserpy
resources/views/filament/     # Vistas de colectora, recepción, transferencia, consulta de stock, control de diferencias y widget
tests/Feature/                # Tests funcionales
```

## Consideraciones

- Las contraseñas del ERP se comparan en texto plano (`str_contains` sobre `sisusrseg`): es un requisito de compatibilidad con el sistema existente.
- `vendor/bin/pint --test` muestra deudas de estilo heredadas del código original; no se aplicó para no reescribir todo el proyecto.
- El logo utilizado en el dashboard es `public/images/fondo.jpg`.

## Licencia

MIT.
