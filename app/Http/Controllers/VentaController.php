<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AnularVentaRequest;
use App\Http\Requests\VentaRequest;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\ItemVenta;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VentaController extends Controller
{
    public const MENSAJE_CAJA_CERRADA = 'La caja está cerrada. Abrila para empezar a vender.';

    public const MENSAJE_CLIENTE_SIN_CREDITO = 'Este cliente no tiene crédito habilitado (límite 0). Cargale un límite en su ficha para poder fiarle.';

    /**
     * ?stock_insuficiente=1: usado por el link "Ver ventas" del resumen de
     * ventas offline con stock insuficiente pendientes de revisar en
     * Reportes (ver ReporteController) — mismo criterio que
     * ?bajo_minimo=1 en ProductoController::index().
     *
     * Un empleado ve SOLO sus propias ventas (user_id); el historial
     * completo del comercio es dueño-only. El filtro vive acá y no en la
     * vista: es autorización de datos, no presentación.
     */
    public function index(): View
    {
        $stockInsuficiente = request()->boolean('stock_insuficiente');
        $usuario = auth()->user();

        $ventas = Venta::query()
            ->with('cliente')
            ->when($usuario->esEmpleado(), fn ($query) => $query->where('user_id', $usuario->id))
            ->when($stockInsuficiente, fn ($query) => $query->where('sincronizada_con_stock_insuficiente', true))
            ->latest()
            ->get();

        return view('ventas.index', [
            'ventas' => $ventas,
            // Vendedor y "anulada por": users es central, sin join posible —
            // UNA query para toda la lista (ver User::porIds()).
            'usuarios' => User::porIds($ventas->pluck('user_id')->merge($ventas->pluck('anulada_por'))),
        ]);
    }

    /**
     * No le pasamos el catálogo completo de productos a la vista: con más
     * de unos pocos cientos de productos, volcarlos todos en un <select>
     * deja de ser usable (y no es compatible con un lector de código de
     * barras, que necesita un input de texto donde "tipear" el código, no
     * un dropdown). El buscador de productos en el carrito hace fetch
     * contra ProductoController::index() con Accept: application/json.
     */
    public function create(): View
    {
        return view('ventas.create', [
            // Fiado balance per client, aggregated in a single query (same
            // pattern as ReporteController::rankingDeudores()): the POS shows
            // available credit and warns before charging over the limit.
            'clientes' => Cliente::query()
                ->withSum(['ventas as total_fiado' => fn ($query) => $query->where('medio_pago', Venta::MEDIO_PAGO_FIADO)->whereNull('anulada_en')], 'total')
                ->withSum(['pagos as total_pagos' => fn ($query) => $query->whereNull('anulado_en')], 'monto')
                ->orderBy('nombre')
                ->get(),
            'productosFrecuentes' => $this->productosFrecuentes(),
            // Estado al momento de cargar la página (offline queda el último
            // conocido, cacheado por el SW). El servidor lo re-valida igual.
            'cajaAbierta' => Caja::abierta() !== null,
        ]);
    }

    /**
     * Productos frecuentes (POS/UX, gap encontrado por el usuario): top-N
     * por CANTIDAD vendida en los últimos 30 días (no anuladas), pensados
     * como botones de acceso rápido en la pantalla de venta — el kiosquero
     * no debería tener que buscar/escanear la gaseosa que vende 40 veces
     * por día. Mismo patrón join+groupBy+limit a nivel SQL que
     * ReporteController::topProductosPorCantidad(), sin duplicar ese
     * método porque acá el filtro es por fecha relativa (30 días), no por
     * tramo de mes/fin de semana, y no necesita las demás secciones de
     * Reportes. Server-rendered en ventas.create (no un endpoint aparte):
     * así queda cacheado por el Service Worker junto con el resto del app
     * shell de /ventas/create y sigue disponible offline (ver CLAUDE.md,
     * arquitectura offline), aunque sea la foto de la última vez que se
     * abrió la página con conexión.
     *
     * @return Collection<int, Producto>
     */
    private function productosFrecuentes(int $limite = 8): Collection
    {
        $desde = now()->subDays(30);

        $filas = DB::table('items_venta')
            ->join('ventas', 'ventas.id', '=', 'items_venta.venta_id')
            ->whereNull('ventas.anulada_en')
            ->where('ventas.created_at', '>=', $desde)
            ->selectRaw('items_venta.producto_id, SUM(items_venta.cantidad) as cantidad_total')
            ->groupBy('items_venta.producto_id')
            ->orderByDesc('cantidad_total')
            ->limit($limite)
            ->get();

        $productos = Producto::whereIn('id', $filas->pluck('producto_id'))->get()->keyBy('id');

        return $filas
            ->map(fn ($fila) => $productos->get($fila->producto_id))
            ->filter()
            ->values();
    }

    /**
     * Crea la venta, sus ítems (con snapshot de precio_venta) y el
     * MovimientoStock negativo de cada ítem, todo en una transacción: si
     * algo falla a mitad de camino no queda una venta a medio crear ni
     * movimientos de stock sueltos. La venta SE BLOQUEA si dejaría el stock
     * de algún producto negativo.
     *
     * El pre-check de VentaRequest::withValidator (SELECT simple, sin lock)
     * da buen UX -falla rápido, con mensaje claro- pero NO es la garantía
     * real: dos ventas concurrentes del mismo producto (dos cajas, o un
     * doble submit) pueden pasar esa validación las dos antes de que
     * ninguna confirme. La garantía real vive ACÁ: lockForUpdate() sobre
     * los productos involucrados serializa el acceso entre transacciones
     * concurrentes, y el stock se recalcula después de tomar el lock, ya
     * con los datos confirmados por cualquier venta que haya llegado
     * primero.
     *
     * Offline (documento de alcance — ver CLAUDE.md, arquitectura offline):
     * uuid_dispositivo llega tanto de una venta mandada online al toque como
     * de una que se encoló en IndexedDB y recién ahora sincroniza (el
     * frontend lo manda SIEMPRE). Dos ajustes respecto del camino normal:
     *
     * 1. Idempotencia (gateada por la presencia de uuid_dispositivo): si ya existe una Venta con este uuid_dispositivo, es
     *    un reintento de sync (red flaky, doble intento), no una venta
     *    nueva — se responde como éxito sin crear nada. El chequeo de abajo
     *    (antes de la transacción) cubre el caso normal (reintento
     *    secuencial); el catch de QueryException al final cubre la carrera
     *    real de dos intentos casi simultáneos chocando contra la
     *    constraint UNIQUE de la columna, que es la garantía dura.
     * 2. Stock (gateado por el header X-Sincronizacion-Cola, NO por el uuid:
     *    al ser siempre presente, una venta online en vivo con uuid nunca se
     *    bloqueaba — bug corregido): una venta que viene de la cola offline no pudo validar el stock contra el
     *    servidor en el momento real (el cliente ya se fue con el producto
     *    en mano) — se crea igual aunque deje stock negativo, marcada
     *    sincronizada_con_stock_insuficiente para que el dueño la revise
     *    (ver ventas/index.blade.php y reportes/index.blade.php). Una venta
     *    en vivo (sin el header) se bloquea siempre si deja stock negativo.
     *    Límite aceptado: el header lo pone el cliente.
     */
    public function store(VentaRequest $request): RedirectResponse|JsonResponse
    {
        $data = $request->validated();
        $uuidDispositivo = $data['uuid_dispositivo'] ?? null;

        if ($uuidDispositivo !== null && Venta::where('uuid_dispositivo', $uuidDispositivo)->exists()) {
            return $this->respuestaVentaRegistrada($request, null);
        }

        try {
            $this->crearVenta($data, $uuidDispositivo, ! $request->esSincronizacionDeCola(), $request->esSincronizacionDeCola());
        } catch (QueryException $e) {
            if ($uuidDispositivo !== null && str_contains($e->getMessage(), 'uuid_dispositivo')) {
                return $this->respuestaVentaRegistrada($request, null);
            }

            throw $e;
        }

        // A diferencia del stock (que bloquea), el límite de crédito de un
        // cliente fiado solo advierte: el kiosquero puede decidir fiarle de
        // más a un cliente de confianza (decisión de negocio confirmada).
        // Se chequea DESPUÉS de la transacción para reflejar el saldo ya
        // actualizado con la venta recién creada.
        $advertencia = null;

        if ($data['medio_pago'] === Venta::MEDIO_PAGO_FIADO) {
            $cliente = Cliente::find($data['cliente_id']);

            if ($cliente !== null) {
                $saldo = $cliente->saldo();

                if ($cliente->superaLimite($saldo)) {
                    // Mismo formato de dinero que las vistas (number_format(x, 2)).
                    $saldoTexto = number_format((float) $saldo, 2);
                    $limiteTexto = number_format((float) $cliente->limite_credito, 2);
                    $advertencia = "{$cliente->nombre} superó su límite de crédito (saldo: {$saldoTexto}, límite: {$limiteTexto}).";
                }
            }
        }

        return $this->respuestaVentaRegistrada($request, $advertencia);
    }

    /**
     * La pantalla de venta (ventas/create.blade.php vía offline.js) manda
     * Accept: application/json y lee la respuesta con fetch(). Con un
     * redirect + flash, fetch seguía el 302 internamente y el GET de
     * ventas.index consumía la 'advertencia' de límite de crédito: el cajero
     * nunca la veía al cobrar (bug encontrado en QA E2E, 30/11/2026). Con
     * JSON la advertencia viaja en el cuerpo. Un form nativo sigue
     * recibiendo el redirect con flash de siempre. offline.js
     * (escrituraConfirmada) acepta un 2xx sin redirect como confirmación.
     */
    private function respuestaVentaRegistrada(VentaRequest $request, ?string $advertencia): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Venta registrada correctamente.',
                'advertencia' => $advertencia,
            ], 201);
        }

        $redirect = redirect()->route('ventas.index')->with('status', 'Venta registrada correctamente.');

        return $advertencia === null ? $redirect : $redirect->with('advertencia', $advertencia);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function crearVenta(array $data, ?string $uuidDispositivo, bool $exigirCajaAbierta, bool $relajarStock): void
    {
        DB::transaction(function () use ($data, $uuidDispositivo, $exigirCajaAbierta, $relajarStock) {
            // Garantía real de "no se vende sin caja abierta" (el pre-check
            // de VentaRequest es solo UX): lockForUpdate() sobre la caja
            // abierta serializa contra un cierre concurrente
            // (CajaController::cerrar() hace UPDATE de esa fila). Se saltea
            // para ventas que vienen de la cola offline — nunca se rechazan.
            if ($exigirCajaAbierta && Caja::whereNull('cerrada_en')->lockForUpdate()->first() === null) {
                throw ValidationException::withMessages(['caja' => self::MENSAJE_CAJA_CERRADA]);
            }

            // Límite 0 = no se le fía (decisión del usuario, 1/12/2026).
            // Garantía real (el pre-check de VentaRequest es solo UX): se
            // relee el cliente con lock dentro de la transacción. La venta
            // que viene de la cola offline (relajarStock = header
            // X-Sincronizacion-Cola) NUNCA se rechaza por esto: se registra y
            // recibe la advertencia de siempre.
            if (! $relajarStock && $data['medio_pago'] === Venta::MEDIO_PAGO_FIADO) {
                $cliente = Cliente::query()->whereKey($data['cliente_id'])->lockForUpdate()->first();

                // null: el cliente se borró entre la validación y el lock;
                // sin esto se seguiría hasta una FK QueryException (500).
                if ($cliente === null) {
                    throw ValidationException::withMessages(['cliente_id' => 'El cliente seleccionado ya no existe.']);
                }

                if ((float) $cliente->limite_credito <= 0) {
                    throw ValidationException::withMessages(['cliente_id' => self::MENSAJE_CLIENTE_SIN_CREDITO]);
                }
            }

            $productoIds = collect($data['items'])->pluck('producto_id')->unique();

            // lockForUpdate() bloquea las filas de estos productos a nivel
            // de base de datos: si otra venta concurrente del mismo
            // producto ya está adentro de su propia transacción, esta
            // query espera a que esa termine (commit o rollback) antes de
            // poder leer, en vez de leer un stock desactualizado.
            $productos = Producto::query()
                ->whereIn('id', $productoIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Mismo criterio que VentaRequest::withValidator: sumar por
            // producto (puede repetirse en más de una fila del carrito) y
            // comparar el total pedido contra el stock ya recalculado bajo
            // el lock.
            $cantidadesPorProducto = collect($data['items'])
                ->groupBy('producto_id')
                ->map(fn ($filas) => (int) $filas->sum('cantidad'));

            // sincronizada_con_stock_insuficiente: true si ALGÚN producto del
            // carrito quedó negativo. Si $relajarStock (la venta
            // viene de la cola offline, header X-Sincronizacion-Cola) esto
            // NUNCA bloquea (ver el comentario grande arriba de store()); una
            // venta en vivo, lleve o no uuid_dispositivo, siempre bloquea.
            $stockInsuficiente = false;

            foreach ($cantidadesPorProducto as $productoId => $cantidadPedida) {
                $producto = $productos[$productoId];

                // Control de stock opcional (ver Producto::controla_stock):
                // nunca bloquea la venta ni se marca
                // sincronizada_con_stock_insuficiente para este producto,
                // sea cual sea la cantidad pedida — el kiosquero decidió
                // explícitamente no llevarle la cuenta.
                if (! $producto->controla_stock) {
                    continue;
                }

                $stockActual = $producto->stockActual();

                if ($cantidadPedida > $stockActual) {
                    if (! $relajarStock) {
                        // ValidationException, no una excepción custom: así
                        // Laravel la maneja igual que cualquier otro fallo de
                        // validación de la app (redirect back con el error en
                        // la misma clave 'items' que ya usa el pre-check),
                        // sin necesidad de un catch manual acá.
                        throw ValidationException::withMessages([
                            'items' => "No hay stock suficiente de {$producto->nombre}: quedan {$stockActual}, se pidieron {$cantidadPedida}.",
                        ]);
                    }

                    $stockInsuficiente = true;
                }
            }

            $total = collect($data['items'])->sum(
                fn (array $item) => $productos[$item['producto_id']]->precio_venta * $item['cantidad']
            );

            $venta = Venta::create([
                'cliente_id' => $data['cliente_id'] ?? null,
                'user_id' => auth()->id(),
                'medio_pago' => $data['medio_pago'],
                'total' => $total,
                'uuid_dispositivo' => $uuidDispositivo,
                'sincronizada_con_stock_insuficiente' => $stockInsuficiente,
            ]);

            foreach ($data['items'] as $item) {
                $producto = $productos[$item['producto_id']];

                $venta->items()->create([
                    'producto_id' => $producto->id,
                    'cantidad' => $item['cantidad'],
                    'precio_unitario' => $producto->precio_venta,
                ]);

                $producto->movimientos()->create([
                    'tipo' => MovimientoStock::TIPO_VENTA,
                    'cantidad' => -$item['cantidad'],
                    'user_id' => auth()->id(),
                ]);
            }
        });
    }

    /**
     * Anular una venta (documento de alcance — corrección de error humano:
     * no hay forma de arreglar una venta mal cargada más que anularla y, si
     * corresponde, cargar una nueva). Nunca se borra ni se edita nada de lo
     * ya creado: la Venta, sus ItemVenta y sus MovimientoStock originales
     * quedan intactos, es historia. Lo que hace esta acción es:
     *
     * 1. Tomar lockForUpdate() sobre la Venta DENTRO de la transacción, para
     *    que un doble-click/doble-submit no la anule dos veces ni duplique
     *    el movimiento de reversa — mismo patrón que store() con los
     *    productos, ver el comentario ahí.
     * 2. Chequear anulada_en === null DESPUÉS de tomar el lock (no antes):
     *    si dos requests llegan casi al mismo tiempo, la segunda espera a
     *    que la primera confirme y recién ahí ve anulada_en ya seteado.
     * 3. Por cada ItemVenta, crear un MovimientoStock con cantidad POSITIVA
     *    (reversa exacta de la cantidad negativa que dejó la venta
     *    original) tipo TIPO_ANULACION_VENTA — el stock queda como si la
     *    venta nunca hubiera pasado, calculado igual que siempre
     *    (Producto::stockActual() suma todos los movimientos).
     * 4. Marcar anulada_en/anulada_por/motivo_anulacion en la Venta.
     *
     * Autorización: solo dueño, resuelta por EnsureUserIsDueno en
     * routes/tenant.php (guard duro, no solo el botón oculto en la vista).
     */
    public function anular(AnularVentaRequest $request, Venta $venta): RedirectResponse
    {
        DB::transaction(function () use ($request, $venta) {
            $venta = Venta::query()
                ->with('items.producto')
                ->whereKey($venta->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($venta->estaAnulada()) {
                throw ValidationException::withMessages([
                    'venta' => 'Esta venta ya fue anulada.',
                ]);
            }

            // Lock explícito de los productos afectados (ids ordenados, mismo
            // orden que crearVenta) para serializar la reversa con ventas y
            // ajustes manuales. Hoy la FK movimientos_stock.producto_id ya lo
            // garantiza (InnoDB toma un lock compartido sobre la fila padre
            // al insertar, que choca con el FOR UPDATE del ajuste); esto deja
            // la garantía explícita, sin depender de que esa FK exista.
            Producto::query()
                ->whereIn('id', $venta->items->pluck('producto_id')->unique()->sort()->values())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $venta->items->each(function (ItemVenta $item) {
                $item->producto->movimientos()->create([
                    'tipo' => MovimientoStock::TIPO_ANULACION_VENTA,
                    'cantidad' => $item->cantidad,
                    'user_id' => auth()->id(),
                ]);
            });

            $venta->update([
                'anulada_en' => now(),
                'anulada_por' => auth()->id(),
                'motivo_anulacion' => $request->validated('motivo_anulacion'),
            ]);
        });

        return redirect()->route('ventas.index')->with('status', 'Venta anulada correctamente.');
    }
}
