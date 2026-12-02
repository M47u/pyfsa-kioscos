@extends('layouts.app')

@section('title', 'Nueva venta')

{{-- pb-24: aire abajo para que el botón flotante de modo nocturno (layouts/app) no tape el "Quitar" de la última fila del carrito en mobile. --}}
@section('body-class', 'p-6 pb-24')
@section('container-class', 'max-w-2xl mx-auto')

@section('content')
    <h1 class="text-lg font-medium mb-1">Nueva venta</h1>
    <p class="text-xs opacity-60 mb-6">
        F2 buscar &middot; F4 cobrar &middot; Esc cancelar &middot; + / − cantidad &middot; Supr quitar
        <span class="hidden sm:inline">(con un artículo del carrito seleccionado, hacé click en la fila)</span>
    </p>

    <x-validation-errors />

    {{-- Offline (ver CLAUDE.md, arquitectura offline y resources/js/offline.js):
         mensaje de resultado del submit por fetch — éxito, guardada
         localmente (sin conexión) o error de validación. Arranca hidden, lo
         maneja el <script> de abajo; @csrf/@validation-errors de arriba
         siguen siendo el fallback si el navegador no corre JS. --}}
    <div id="venta-feedback" hidden class="mb-4 rounded-sm border px-4 py-3 text-sm"></div>

    <form method="POST" action="{{ route('ventas.store') }}" id="venta-form" class="space-y-6">
        @csrf

        {{-- Orden del flujo real de mostrador: primero se cargan los
             artículos (escaneo/búsqueda + cantidad), recién al final se
             elige cómo se cobra — no al revés. --}}
        <div>
            <label for="producto-search" class="block text-sm font-medium mb-1">Buscar o escanear artículo (F2)</label>
            {{--
                Input de texto, no <select>: un lector de código de barras
                USB/Bluetooth "tipea" el código acá adentro y manda un Enter
                solo, sin integración especial. Un <select> con el catálogo
                entero tampoco es usable pasados unos pocos cientos de
                productos. Búsqueda tolerante a texto parcial/orden de
                palabras (ver Producto::scopeSearch) y con fallback al
                catálogo cacheado en IndexedDB cuando no hay conexión (ver
                resources/js/offline.js).
            --}}
            <div class="relative flex gap-2">
                <div class="flex-1 relative">
                    <input
                        type="text"
                        id="producto-search"
                        autocomplete="off"
                        autofocus
                        placeholder="Nombre o código de barras..."
                        class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
                    >
                    <ul
                        id="producto-resultados"
                        hidden
                        class="absolute z-10 mt-1 w-full max-h-56 overflow-y-auto rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-sm shadow-lg"
                    ></ul>
                </div>
                <input
                    type="number"
                    id="cantidad-input"
                    min="1"
                    value="1"
                    class="w-20 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-2 py-2 text-sm"
                >
                {{-- Escaneo por cámara (BarcodeDetector nativo del
                     navegador — sin librería nueva de Composer/npm, ver
                     comentario en el <script> de abajo). Degradación
                     explícita: si el navegador no lo soporta (Firefox,
                     Safari de escritorio), el modal avisa en vez de fallar
                     en silencio. --}}
                <button
                    type="button"
                    id="escanear-camara-btn"
                    title="Escanear con la cámara"
                    aria-label="Escanear con la cámara"
                    class="shrink-0 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-3 py-2 text-sm"
                >
                    📷
                </button>
            </div>
            <p id="producto-sin-resultados" hidden class="mt-1 text-xs opacity-70">
                No se encontró ningún artículo con ese nombre o código.
                @if (auth()->user()->esDueno())
                    {{-- <button>, no <a>: el listener delegado de "salir sin
                         registrar la venta" (abajo) intercepta TODO <a href>
                         con el carrito cargado, incluso con target=_blank.
                         Esto abre el modal de alta rápida, nunca navega. --}}
                    <button type="button" id="crear-articulo-link" class="underline">Crear artículo nuevo</button>
                @endif
            </p>
        </div>

        {{-- Productos frecuentes (POS/UX, gap encontrado por el usuario):
             top-8 por cantidad vendida en los últimos 30 días (ver
             VentaController::productosFrecuentes()) como botones de acceso
             directo — el kiosquero no debería tener que buscar/escanear lo
             que vende todo el día. Server-rendered: sigue disponible
             offline vía el cacheo del Service Worker de /ventas/create
             (una foto de la última vez que se abrió la página con
             conexión, no en vivo). --}}
        @if ($productosFrecuentes->isNotEmpty())
            <div>
                <p class="text-xs font-medium opacity-70 mb-2">Frecuentes</p>
                <div class="flex flex-wrap gap-2">
                    @foreach ($productosFrecuentes as $producto)
                        <button
                            type="button"
                            class="frecuente-btn rounded-full border border-[#19140035] dark:border-[#3E3E3A] px-3 py-1.5 text-sm"
                            data-id="{{ $producto->id }}"
                            data-nombre="{{ $producto->nombre }}"
                            data-precio="{{ $producto->precio_venta }}"
                        >
                            {{ $producto->nombre }}
                        </button>
                    @endforeach
                </div>
            </div>
        @endif

        <div>
            <table class="w-full text-sm border-collapse">
                <thead>
                    <tr class="text-left border-b border-[#19140035] dark:border-[#3E3E3A]">
                        <th class="py-2 pr-4">Artículo</th>
                        <th class="py-2 pr-4">Cantidad</th>
                        <th class="py-2 pr-4">Precio unit.</th>
                        <th class="py-2 pr-4">Subtotal</th>
                        <th class="py-2"></th>
                    </tr>
                </thead>
                <tbody id="carrito-body"></tbody>
            </table>
            <div class="flex items-center justify-between py-2">
                <p id="carrito-vacio-msg" class="text-sm opacity-70">
                    El carrito está vacío.
                </p>
                <button type="button" id="vaciar-carrito-btn" hidden class="text-sm underline opacity-70">
                    Vaciar carrito
                </button>
            </div>
            <div id="items-inputs"></div>
        </div>

        <div class="text-right text-base font-medium">
            Total: $<span id="total-venta">0.00</span>
        </div>

        {{-- Recién acá, con los artículos ya cargados, se elige cómo se
             cobra. Botones grandes en vez de <select>: menos clicks/toques
             y coincide con el flujo TOTAL -> EFECTIVO/DÉBITO/QR/TRANSFERENCIA/
             CUENTA del documento de alcance. "Transferencia" quedó afuera en
             el rediseño original (el servidor siempre la siguió aceptando,
             ver Venta::MEDIO_PAGO_TRANSFERENCIA) — se suma acá como quinto
             botón, sin tocar backend. --}}
        {{-- Sin caja abierta no se puede cobrar (ver VentaController): el
             panel de cobro queda oculto (sigue en el DOM, el JS lo
             referencia) y se muestra un aviso con el camino a Caja. La
             búsqueda y el carrito siguen usables a propósito: el cajero
             puede ir cargando artículos mientras abre la caja, y el
             <a> a Caja dispara el aviso de "salir sin registrar la venta"
             si ya hay items. Offline se usa el último estado conocido
             (la página la cachea el Service Worker). --}}
        @unless ($cajaAbierta)
            <div id="caja-cerrada-aviso" class="border-t border-[#19140035] dark:border-[#3E3E3A] pt-4 space-y-3 text-center">
                <p class="text-lg font-medium">La caja está cerrada. Abrila para empezar a vender.</p>
                <a href="{{ route('caja.show') }}" class="block rounded-sm bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A] px-5 py-4 text-base font-medium">
                    Ir a Caja
                </a>
            </div>
        @endunless

        <div id="cobro-panel" @unless ($cajaAbierta) hidden @endunless class="border-t border-[#19140035] dark:border-[#3E3E3A] pt-4 space-y-4">
            <p class="text-sm font-medium">Cobrar (F4)</p>

            <div class="grid grid-cols-2 sm:grid-cols-5 gap-2">
                <button type="button" data-medio="efectivo" class="medio-pago-btn rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-3 text-sm font-medium">
                    💵<br>Efectivo
                </button>
                <button type="button" data-medio="debito" class="medio-pago-btn rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-3 text-sm font-medium">
                    💳<br>Débito
                </button>
                <button type="button" data-medio="qr" class="medio-pago-btn rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-3 text-sm font-medium">
                    📱<br>QR
                </button>
                <button type="button" data-medio="transferencia" class="medio-pago-btn rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-3 text-sm font-medium">
                    🏦<br>Transferencia
                </button>
                <button type="button" data-medio="fiado" class="medio-pago-btn rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-3 text-sm font-medium">
                    📒<br>Cuenta
                </button>
            </div>
            <input type="hidden" id="medio_pago" name="medio_pago">

            {{-- Solo con "Efectivo": el monto recibido es OBLIGATORIO (bloquea
                 confirmar si está vacío o no alcanza). "Pago justo" lo llena
                 con el total exacto de un toque. --}}
            <div id="monto-efectivo-wrapper" hidden>
                <label for="monto-efectivo-input" class="block text-sm font-medium mb-1">Monto abonado en efectivo</label>
                <div class="flex gap-2">
                    <input
                        type="number"
                        id="monto-efectivo-input"
                        step="0.01"
                        min="0"
                        inputmode="decimal"
                        placeholder="0.00"
                        class="flex-1 min-w-0 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-3 text-sm"
                    >
                    <button type="button" id="pago-justo-btn" class="shrink-0 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-3 text-sm font-medium">
                        Pago justo
                    </button>
                </div>
                <p id="monto-faltante-msg" hidden class="mt-1 text-xs opacity-80">
                    Escribí cuánto te dio el cliente o tocá Pago justo.
                </p>
                <p class="mt-1 text-sm">
                    Vuelto: $<span id="vuelto-venta">0.00</span>
                </p>
                <p id="monto-insuficiente-msg" hidden class="mt-1 text-xs text-[#F53003] dark:text-[#FF4433]">
                    El monto ingresado no cubre el total — no se puede confirmar el cobro todavía.
                </p>
            </div>

            {{-- Solo con "Cuenta": cliente existente o alta rápida sin salir
                 de esta pantalla. --}}
            <div id="cliente-wrapper" hidden>
                <label for="cliente_id" class="block text-sm font-medium mb-1">Cliente</label>
                <select
                    id="cliente_id"
                    name="cliente_id"
                    class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
                >
                    <option value="">-- Seleccionar cliente --</option>
                    @foreach ($clientes as $cliente)
                        <option value="{{ $cliente->id }}" data-limite="{{ (float) $cliente->limite_credito }}" data-saldo="{{ (float) $cliente->total_fiado - (float) $cliente->total_pagos }}">{{ $cliente->nombre }}</option>
                    @endforeach
                </select>
                <p id="cliente-sin-credito-aviso" hidden class="mt-1 text-xs text-[#F53003] dark:text-[#FF4433]">
                    Este cliente no tiene crédito habilitado (límite 0). Cargale un límite en su ficha para poder fiarle.
                </p>
                {{-- Credit info for clients with limit > 0. Informational only:
                     going over the limit does not block the sale. --}}
                <div id="cliente-credito-info" hidden class="mt-1 text-xs space-y-0.5">
                    <p>Debe $<span id="credito-saldo">0.00</span> &middot; Límite $<span id="credito-limite">0.00</span> &middot; Disponible $<span id="credito-disponible">0.00</span></p>
                    <p id="credito-excede" hidden class="font-medium text-[#B45309] dark:text-[#F59E0B]">
                        Esta venta supera el límite por $<span id="credito-excede-monto">0.00</span>. Podés quitar artículos o cobrar igual.
                    </p>
                </div>

                <button type="button" id="mostrar-nuevo-cliente-btn" class="mt-1 text-xs underline">
                    + Crear cliente nuevo
                </button>

                <div id="nuevo-cliente-form" hidden class="mt-2 space-y-2 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] p-3">
                    <input
                        type="text"
                        id="nuevo-cliente-nombre"
                        placeholder="Nombre"
                        class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
                    >
                    <input
                        type="text"
                        id="nuevo-cliente-telefono"
                        placeholder="Teléfono (opcional)"
                        class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
                    >
                    {{-- Solo el dueño fija el límite (ClienteController::store lo fuerza a 0 para un empleado). --}}
                    @if (auth()->user()->esDueno())
                        <input
                            type="number"
                            id="nuevo-cliente-limite"
                            min="0"
                            step="0.01"
                            placeholder="Límite de crédito"
                            aria-label="Límite de crédito"
                            class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
                        >
                        <p class="text-xs opacity-70">Con 0 no se le puede fiar.</p>
                    @endif
                    <div class="flex gap-2">
                        <button type="button" id="crear-cliente-btn" class="rounded-sm bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A] px-3 py-1.5 text-sm font-medium">
                            Crear y seleccionar
                        </button>
                        <button type="button" id="cancelar-nuevo-cliente-btn" class="text-sm underline">
                            Cancelar
                        </button>
                    </div>
                    <p id="nuevo-cliente-error" hidden class="text-xs text-[#F53003] dark:text-[#FF4433]"></p>
                </div>
            </div>

            <button
                type="submit"
                id="registrar-venta-btn"
                disabled
                class="w-full rounded-sm bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A] px-5 py-2 text-sm font-medium disabled:opacity-50"
            >
                Confirmar cobro
            </button>
        </div>
    </form>

    <div class="mt-4 text-center">
        <a href="{{ route('ventas.index') }}" class="text-sm underline">Volver a ventas</a>
    </div>

    {{-- Mismo componente que la confirmación de pago en clientes/show.blade.php
         — ver el <script> de abajo para cuándo se abre. --}}
    <x-confirm-dialog
        id="confirmar-salir-dialog"
        titulo="¿Salir sin registrar la venta?"
        confirmar-label="Salir de todos modos"
        cancelar-label="Seguir cargando"
    >
        Tenés <strong><span id="cantidad-items-carrito">0</span> artículo(s)</strong> cargados en el carrito.
        Si salís ahora, <strong>esta venta no se va a registrar</strong>.
    </x-confirm-dialog>

    {{-- Confirmación previa al cobro (evita ventas hechas por error: un
         empleado no puede anular, solo el dueño). Fuera del <form> de la
         venta: es solo UI, el envío real sigue siendo el submit handler de
         abajo vía enviarOEncolar(). Esc = Volver (cierre nativo). --}}
    <dialog id="confirmar-cobro-dialog" class="m-auto rounded-sm p-0 backdrop:bg-black/60 bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC]">
        <div class="p-5 space-y-4 w-full sm:w-[26rem] max-h-[90vh] overflow-y-auto">
            <p class="text-lg font-medium">¿Confirmás el cobro?</p>
            <div class="space-y-1">
                <p class="text-4xl font-semibold">$<span id="cc-total">0.00</span></p>
                <p class="text-lg"><span id="cc-medio"></span> &middot; <span id="cc-items"></span></p>
            </div>
            <div id="cc-efectivo" hidden class="text-lg space-y-1">
                <p>Recibido: <strong>$<span id="cc-recibido">0.00</span></strong></p>
                <p>Vuelto: <strong>$<span id="cc-vuelto">0.00</span></strong></p>
            </div>
            <p id="cc-cliente-wrapper" hidden class="text-lg">Cliente: <strong id="cc-cliente"></strong></p>
            <div id="cc-limite-aviso" hidden class="rounded-sm border border-[#F59E0B] bg-[#FEF3C7] dark:bg-[#3A2A05] text-[#78350F] dark:text-[#FDE68A] p-3 text-sm space-y-1">
                <p class="font-medium">Supera el límite de crédito por $<span id="cc-excede">0.00</span></p>
                <p>Disponible: $<span id="cc-disponible">0.00</span> (límite $<span id="cc-limite">0.00</span>, debe $<span id="cc-saldo">0.00</span>)</p>
                <p>Tocá <strong>Volver</strong> para quitar artículos, o cobrá igual.</p>
            </div>
            <div class="flex flex-col sm:flex-row gap-2">
                <button type="button" id="cc-confirmar-btn" class="flex-1 rounded-sm bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A] px-3 py-3 text-base font-medium">
                    Sí, cobrar
                </button>
                <button type="button" id="cc-volver-btn" class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-3 py-3 text-base">
                    Volver
                </button>
            </div>
        </div>
    </dialog>

    {{-- Modal de escaneo por cámara. <dialog> nativo (no x-confirm-dialog:
         ese componente es para confirmar/cancelar una acción, esto necesita
         un <video> en vivo y su propio ciclo de vida de MediaStream). --}}
    <dialog id="camara-dialog" class="m-auto rounded-sm p-0 backdrop:bg-black/60">
        <div class="p-4 space-y-3 w-full sm:w-96">
            <p class="text-sm font-medium">Escaneá un código de barras</p>
            <video id="camara-video" class="w-full rounded-sm bg-black aspect-video" playsinline muted></video>
            <p id="camara-error" hidden class="text-xs text-[#F53003] dark:text-[#FF4433]"></p>
            <button type="button" id="cerrar-camara-btn" class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-4 py-2 text-sm">
                Cerrar (Esc)
            </button>
        </div>
    </dialog>

    {{-- Alta rápida de artículo (dueño-only, igual que productos.store). Está
         FUERA del <form id="venta-form"> a propósito: son campos sueltos
         con fetch() a productos.store (Accept: JSON), nunca un submit ni una
         navegación — así el carrito y el aviso de "salir sin registrar la
         venta" no se tocan. Mismo patrón que el cliente rápido. --}}
    @if (auth()->user()->esDueno())
        <dialog id="nuevo-producto-dialog" class="m-auto rounded-sm p-0 backdrop:bg-black/60 bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC]">
            <div class="p-4 space-y-3 w-full sm:w-96 max-h-[90vh] overflow-y-auto">
                <p class="text-sm font-medium">Crear artículo nuevo</p>
                <div>
                    <label for="np-nombre" class="block text-xs mb-1">Nombre</label>
                    <input type="text" id="np-nombre" maxlength="255" class="np-campo w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] px-3 py-3 text-sm">
                </div>
                <div>
                    <label for="np-codigo" class="block text-xs mb-1">Código de barras (opcional)</label>
                    <input type="text" id="np-codigo" maxlength="255" class="np-campo w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] px-3 py-3 text-sm">
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label for="np-venta" class="block text-xs mb-1">Precio de venta</label>
                        <input type="number" id="np-venta" step="0.01" min="0.01" inputmode="decimal" class="np-campo w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] px-3 py-3 text-sm">
                    </div>
                    <div>
                        <label for="np-costo" class="block text-xs mb-1">Precio de costo</label>
                        <input type="number" id="np-costo" step="0.01" min="0" inputmode="decimal" class="np-campo w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] px-3 py-3 text-sm">
                    </div>
                </div>
                <div>
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" id="np-controla-stock">
                        Controlar stock
                    </label>
                    <p class="mt-1 text-xs opacity-70">Podés activarlo después en Artículos si querés llevar el stock.</p>
                </div>
                <div id="np-stock-wrapper" hidden>
                    <label for="np-stock" class="block text-xs mb-1">Stock inicial (unidades)</label>
                    <input type="number" id="np-stock" min="1" step="1" inputmode="numeric" class="np-campo w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] px-3 py-3 text-sm">
                </div>
                <div id="np-errores" hidden class="space-y-1 text-xs text-[#F53003] dark:text-[#FF4433]"></div>
                <div class="flex flex-col sm:flex-row gap-2">
                    <button type="button" id="np-guardar-btn" class="flex-1 rounded-sm bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A] px-3 py-3 text-sm font-medium">
                        Crear y agregar al carrito
                    </button>
                    <button type="button" id="np-cancelar-btn" class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-3 py-3 text-sm">
                        Cancelar
                    </button>
                </div>
            </div>
        </dialog>
    @endif

    <script>
        (function () {
            // Solo para MOSTRAR: mismo formato que number_format($x, 2) de los
            // listados Blade (25,000.00). Lo que viaja al servidor y las
            // comparaciones siguen usando números crudos.
            const formatoDinero = (n) => new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n);
            const ventaForm = document.getElementById('venta-form');
            const ventaFeedback = document.getElementById('venta-feedback');
            const productoSearch = document.getElementById('producto-search');
            const productoResultados = document.getElementById('producto-resultados');
            const productoSinResultados = document.getElementById('producto-sin-resultados');
            const crearArticuloLink = document.getElementById('crear-articulo-link');
            const cantidadInput = document.getElementById('cantidad-input');
            const carritoBody = document.getElementById('carrito-body');
            const carritoVacioMsg = document.getElementById('carrito-vacio-msg');
            const vaciarCarritoBtn = document.getElementById('vaciar-carrito-btn');
            const itemsInputs = document.getElementById('items-inputs');
            const totalSpan = document.getElementById('total-venta');
            const registrarBtn = document.getElementById('registrar-venta-btn');
            const medioPagoInput = document.getElementById('medio_pago');
            const medioPagoBotones = document.querySelectorAll('.medio-pago-btn');
            const clienteWrapper = document.getElementById('cliente-wrapper');
            const clienteSelect = document.getElementById('cliente_id');
            const montoEfectivoWrapper = document.getElementById('monto-efectivo-wrapper');
            const montoEfectivoInput = document.getElementById('monto-efectivo-input');
            const vueltoSpan = document.getElementById('vuelto-venta');
            const montoInsuficienteMsg = document.getElementById('monto-insuficiente-msg');
            const montoFaltanteMsg = document.getElementById('monto-faltante-msg');
            const pagoJustoBtn = document.getElementById('pago-justo-btn');
            const mostrarNuevoClienteBtn = document.getElementById('mostrar-nuevo-cliente-btn');
            const nuevoClienteForm = document.getElementById('nuevo-cliente-form');
            const nuevoClienteNombre = document.getElementById('nuevo-cliente-nombre');
            const nuevoClienteTelefono = document.getElementById('nuevo-cliente-telefono');
            const nuevoClienteLimite = document.getElementById('nuevo-cliente-limite');
            const clienteSinCreditoAviso = document.getElementById('cliente-sin-credito-aviso');
            const crearClienteBtn = document.getElementById('crear-cliente-btn');
            const cancelarNuevoClienteBtn = document.getElementById('cancelar-nuevo-cliente-btn');
            const nuevoClienteError = document.getElementById('nuevo-cliente-error');
            const escanearCamaraBtn = document.getElementById('escanear-camara-btn');
            const camaraDialog = document.getElementById('camara-dialog');
            const camaraVideo = document.getElementById('camara-video');
            const camaraError = document.getElementById('camara-error');
            const cerrarCamaraBtn = document.getElementById('cerrar-camara-btn');

            const RUTA_BUSCAR = '{{ route('productos.buscar') }}';
            const RUTA_CATALOGO = '{{ route('productos.catalogo') }}';
            const RUTA_CLIENTES_STORE = '{{ route('clientes.store') }}';
            const RUTA_PRODUCTOS_STORE = '{{ route('productos.store') }}';

            const CAJA_ABIERTA = @json($cajaAbierta);

            let carrito = [];
            let totalActual = 0;
            let filaSeleccionada = null;
            let medioPagoActual = null;

            function debounce(fn, ms) {
                let timeoutId;
                return (...args) => {
                    clearTimeout(timeoutId);
                    timeoutId = setTimeout(() => fn(...args), ms);
                };
            }

            // Offline (ver CLAUDE.md, arquitectura offline): sincroniza el
            // catálogo local apenas carga la página, si hay conexión —
            // es el fallback que usa buscarProductosConFallback() de abajo
            // cuando la señal se corta a mitad de una venta.
            if (window.offlineSync) {
                window.offlineSync.sincronizarCatalogoProductos(RUTA_CATALOGO);
            }

            async function buscarProductosRemoto(term) {
                const respuesta = await fetch(`${RUTA_BUSCAR}?buscar=${encodeURIComponent(term)}`, {
                    headers: { Accept: 'application/json' },
                });

                if (!respuesta.ok) {
                    throw new Error('busqueda_fallo');
                }

                return respuesta.json();
            }

            async function buscarProductosConFallback(term) {
                try {
                    return await buscarProductosRemoto(term);
                } catch (error) {
                    return window.offlineSync ? window.offlineSync.buscarEnCatalogoLocal(term) : [];
                }
            }

            async function buscarProductoPorCodigoExacto(term) {
                try {
                    const productos = await buscarProductosRemoto(term);
                    return productos.find((producto) => producto.codigo_barras === term) ??
                        (productos.length === 1 ? productos[0] : null);
                } catch (error) {
                    if (!window.offlineSync) {
                        return null;
                    }

                    const exacto = await window.offlineSync.buscarPorCodigoExactoLocal(term);
                    if (exacto) {
                        return exacto;
                    }

                    const locales = await window.offlineSync.buscarEnCatalogoLocal(term);
                    return locales.length === 1 ? locales[0] : null;
                }
            }

            // Último término buscado/escaneado sin resultado: precarga el
            // modal de alta rápida (ver más abajo).
            let ultimoTermSinResultado = '';

            function mostrarSinResultados(term) {
                productoSinResultados.hidden = false;
                ultimoTermSinResultado = term;
            }

            function agregarProducto(producto) {
                const cantidad = parseInt(cantidadInput.value, 10);
                if (!producto || !cantidad || cantidad < 1) {
                    return;
                }

                // Código de barras / frecuente ya en el carrito: suma la
                // cantidad en vez de duplicar la fila (documento de
                // alcance, flujo de código de barras: "incrementar cantidad
                // si ya existe").
                const indiceExistente = carrito.findIndex((item) => item.productoId === producto.id);

                if (indiceExistente !== -1) {
                    carrito[indiceExistente].cantidad += cantidad;
                    filaSeleccionada = indiceExistente;
                } else {
                    carrito.push({
                        productoId: producto.id,
                        nombre: producto.nombre,
                        precio: producto.precio_venta,
                        cantidad,
                    });
                    filaSeleccionada = carrito.length - 1;
                }

                productoSearch.value = '';
                cantidadInput.value = 1;
                ocultarResultados();
                render();
                productoSearch.focus();
            }

            function ocultarResultados() {
                productoResultados.hidden = true;
                productoResultados.innerHTML = '';
                productoSinResultados.hidden = true;
            }

            // Arma los <li> con DOM + textContent en vez de innerHTML con el
            // nombre/código interpolados a mano: son datos que vienen de la
            // base (nombre de producto), no confiables como HTML — con
            // innerHTML un nombre de producto con '<' adentro terminaría
            // interpretado como markup en vez de texto plano.
            function mostrarResultados(productos) {
                productoSinResultados.hidden = productos.length !== 0;
                productoResultados.hidden = productos.length === 0;
                productoResultados.innerHTML = '';

                if (productos.length === 0) {
                    return;
                }

                productos.forEach((producto) => {
                    const li = document.createElement('li');
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'block w-full text-left px-3 py-2 hover:bg-[#f5f5f4] dark:hover:bg-[#1f1f1d]';
                    btn.textContent = `${producto.nombre} (${producto.codigo_barras ?? 's/código'}) — $${formatoDinero(producto.precio_venta)}`;
                    btn.addEventListener('click', () => agregarProducto(producto));
                    li.appendChild(btn);
                    productoResultados.appendChild(li);
                });
            }

            const buscarProductos = debounce(async (term) => {
                if (term.length < 2) {
                    ocultarResultados();
                    return;
                }

                mostrarResultados(await buscarProductosConFallback(term));
            }, 200);

            productoSearch.addEventListener('input', () => buscarProductos(productoSearch.value.trim()));

            // El lector de código de barras "tipea" el código y manda un
            // Enter solo, casi sin pausa. Enter dispara su propia búsqueda
            // inmediata (no reusa el debounce de 200ms del 'input', que a
            // esa velocidad puede no haber resuelto todavía) y agrega el
            // producto cuyo código coincide EXACTO con lo tipeado; si no
            // hay coincidencia exacta pero la búsqueda deja un único
            // resultado (alguien tipeando un nombre a mano), se agrega ese.
            productoSearch.addEventListener('keydown', async (event) => {
                if (event.key !== 'Enter') {
                    return;
                }

                event.preventDefault(); // no confundir con el submit del form de la venta

                const term = productoSearch.value.trim();
                if (term === '') {
                    return;
                }

                const match = await buscarProductoPorCodigoExacto(term);
                ocultarResultados();

                if (match) {
                    agregarProducto(match);
                } else {
                    mostrarSinResultados(term);
                }
            });

            // Productos frecuentes: mismo agregarProducto() que la búsqueda
            // — no hay campo controla_stock acá porque el backend
            // (VentaRequest/VentaController) es quien decide bloquear o no
            // por stock, este botón solo carga el carrito.
            document.querySelectorAll('.frecuente-btn').forEach((btn) => {
                btn.addEventListener('click', () => {
                    agregarProducto({
                        id: Number(btn.dataset.id),
                        nombre: btn.dataset.nombre,
                        precio_venta: parseFloat(btn.dataset.precio),
                    });
                });
            });

            // ---- Cobro: medios de pago (botones, no <select>) ----
            const CLASE_MEDIO_BASE = 'medio-pago-btn rounded-sm border px-3 py-3 text-sm font-medium';
            const CLASE_MEDIO_INACTIVO = 'border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC]';
            const CLASE_MEDIO_ACTIVO = 'border-transparent bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A]';

            function actualizarBotonesMedioPago() {
                medioPagoBotones.forEach((btn) => {
                    const activo = btn.dataset.medio === medioPagoActual;
                    btn.className = `${CLASE_MEDIO_BASE} ${activo ? CLASE_MEDIO_ACTIVO : CLASE_MEDIO_INACTIVO}`;
                });
            }

            function seleccionarMedioPago(medio) {
                medioPagoActual = medio;
                medioPagoInput.value = medio;
                actualizarBotonesMedioPago();

                clienteWrapper.hidden = medio !== 'fiado';
                montoEfectivoWrapper.hidden = medio !== 'efectivo';
                // Al cambiar de medio (y volver) el monto arranca vacío.
                montoEfectivoInput.value = '';

                if (!montoEfectivoWrapper.hidden) {
                    actualizarVuelto();
                }

                actualizarEstadoBoton();
            }

            medioPagoBotones.forEach((btn) => {
                btn.addEventListener('click', () => seleccionarMedioPago(btn.dataset.medio));
            });

            // Montos en centavos enteros: comparar floats directo puede
            // dar "no alcanza" por 0.1+0.2 != 0.3 aunque el monto sea justo.
            const centavos = (n) => Math.round(n * 100);

            // Vuelto = lo que abona el cliente en efectivo - el total de la
            // venta. Se recalcula acá (input del monto) Y desde render() de
            // abajo (el total cambia cada vez que se agrega/quita un
            // artículo). El monto es OBLIGATORIO en efectivo (decisión del
            // usuario, 2026-10-05): vacío o insuficiente BLOQUEA confirmar
            // (ver actualizarEstadoBoton). Es solo un guard de UX: el monto
            // no viaja al servidor (el input no tiene `name`).
            function actualizarVuelto() {
                const montoEfectivo = parseFloat(montoEfectivoInput.value);
                const vacio = isNaN(montoEfectivo);
                const insuficiente = !vacio && centavos(montoEfectivo) < centavos(totalActual);

                // Nunca negativo: con monto insuficiente el aviso de abajo
                // ya explica qué falta, un "Vuelto: $-1000" confunde.
                vueltoSpan.textContent = formatoDinero(vacio || insuficiente ? 0 : (centavos(montoEfectivo) - centavos(totalActual)) / 100);
                vueltoSpan.classList.toggle('text-[#F53003]', insuficiente);
                vueltoSpan.classList.toggle('dark:text-[#FF4433]', insuficiente);
                montoInsuficienteMsg.hidden = !insuficiente;
                montoFaltanteMsg.hidden = !(vacio && carrito.length > 0);

                actualizarEstadoBoton();
            }

            // Un toque: el monto pasa a ser el total exacto (vuelto 0) y el
            // foco queda en "Confirmar cobro" para Enter -> dialog -> Enter.
            pagoJustoBtn.addEventListener('click', () => {
                if (carrito.length === 0) {
                    return;
                }
                montoEfectivoInput.value = totalActual.toFixed(2);
                actualizarVuelto();
                if (!registrarBtn.disabled) {
                    registrarBtn.focus();
                }
            });

            montoEfectivoInput.addEventListener('input', actualizarVuelto);
            // Enter en este campo debe poder confirmar el cobro (submit
            // "inteligente" — ver el resto del flujo de teclado), no
            // insertar un salto de línea ni nada raro: type="number" ya lo
            // evita, no hace falta un handler propio.

            clienteSelect.addEventListener('change', actualizarEstadoBoton);

            function actualizarEstadoBoton() {
                const montoEfectivo = parseFloat(montoEfectivoInput.value);
                // Efectivo: monto obligatorio (vacío, inválido o menor al total bloquea).
                const efectivoInsuficiente = medioPagoActual === 'efectivo'
                    && (isNaN(montoEfectivo) || centavos(montoEfectivo) < centavos(totalActual));
                const faltaCliente = medioPagoActual === 'fiado' && !clienteSelect.value;

                // Aviso informativo (no bloquea: el servidor decide, y una
                // venta de la cola offline nunca se rechaza por esto).
                const limite = clienteSelect.selectedOptions[0]?.dataset.limite;
                clienteSinCreditoAviso.hidden = !(clienteSelect.value && limite !== undefined && parseFloat(limite) <= 0);
                actualizarInfoCredito();

                registrarBtn.disabled = !CAJA_ABIERTA || carrito.length === 0 || !medioPagoActual || efectivoInsuficiente || faltaCliente;
            }

            // Credit state of the selected client for the current cart, or null
            // when it does not apply (not fiado, no client, or limit 0 — that
            // case has its own blocking notice). Balance is a snapshot from
            // page load (bumped locally after each fiado sale); the server
            // re-checks and still answers with its own warning.
            function estadoCredito() {
                const opcion = clienteSelect.selectedOptions[0];
                if (medioPagoActual !== 'fiado' || !clienteSelect.value || !opcion) {
                    return null;
                }
                const limite = parseFloat(opcion.dataset.limite) || 0;
                if (limite <= 0) {
                    return null;
                }
                const saldo = parseFloat(opcion.dataset.saldo) || 0;
                const disponible = (centavos(limite) - centavos(saldo)) / 100;
                const excede = (centavos(saldo) + centavos(totalActual) - centavos(limite)) / 100;
                return { limite, saldo, disponible, excede };
            }

            function actualizarInfoCredito() {
                const info = document.getElementById('cliente-credito-info');
                const estado = estadoCredito();
                info.hidden = estado === null;
                if (estado === null) {
                    return;
                }
                document.getElementById('credito-saldo').textContent = formatoDinero(estado.saldo);
                document.getElementById('credito-limite').textContent = formatoDinero(estado.limite);
                document.getElementById('credito-disponible').textContent = formatoDinero(Math.max(estado.disponible, 0));
                document.getElementById('credito-excede').hidden = estado.excede <= 0;
                document.getElementById('credito-excede-monto').textContent = formatoDinero(Math.max(estado.excede, 0));
            }

            // ---- Cliente rápido (alta sin salir de la pantalla de venta) ----
            mostrarNuevoClienteBtn.addEventListener('click', () => {
                nuevoClienteForm.hidden = false;
                nuevoClienteNombre.focus();
            });

            cancelarNuevoClienteBtn.addEventListener('click', () => {
                nuevoClienteForm.hidden = true;
                nuevoClienteNombre.value = '';
                nuevoClienteTelefono.value = '';
                if (nuevoClienteLimite) nuevoClienteLimite.value = '';
                nuevoClienteError.hidden = true;
            });

            async function crearClienteRapido() {
                const nombre = nuevoClienteNombre.value.trim();

                if (nombre === '') {
                    nuevoClienteError.hidden = false;
                    nuevoClienteError.textContent = 'Ingresá un nombre.';
                    return;
                }

                crearClienteBtn.disabled = true;

                try {
                    const respuesta = await fetch(RUTA_CLIENTES_STORE, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': ventaForm.querySelector('input[name="_token"]').value,
                        },
                        // Límite vacío = 0 (ClienteRequest lo normaliza igual). Un
                        // empleado no ve el input (nuevoClienteLimite null) y el
                        // servidor fuerza 0 igual.
                        body: JSON.stringify({
                            nombre,
                            telefono: nuevoClienteTelefono.value.trim() || null,
                            limite_credito: (nuevoClienteLimite?.value ?? '').trim() === '' ? 0 : nuevoClienteLimite.value,
                        }),
                    });

                    if (!respuesta.ok) {
                        const cuerpo = await respuesta.json().catch(() => null);
                        nuevoClienteError.hidden = false;
                        nuevoClienteError.textContent = cuerpo && cuerpo.errors
                            ? Object.values(cuerpo.errors).flat().join(' ')
                            : 'No se pudo crear el cliente (¿estás sin conexión?).';
                        return;
                    }

                    const cliente = await respuesta.json();
                    const option = document.createElement('option');
                    option.value = cliente.id;
                    option.textContent = cliente.nombre;
                    option.dataset.limite = String(parseFloat(cliente.limite_credito) || 0);
                    option.dataset.saldo = '0';
                    clienteSelect.appendChild(option);
                    clienteSelect.value = String(cliente.id);

                    nuevoClienteForm.hidden = true;
                    nuevoClienteNombre.value = '';
                    nuevoClienteTelefono.value = '';
                    if (nuevoClienteLimite) nuevoClienteLimite.value = '';
                    nuevoClienteError.hidden = true;
                    actualizarEstadoBoton();
                } catch (error) {
                    nuevoClienteError.hidden = false;
                    nuevoClienteError.textContent = 'No se pudo crear el cliente (¿estás sin conexión?).';
                } finally {
                    crearClienteBtn.disabled = false;
                }
            }

            crearClienteBtn.addEventListener('click', crearClienteRapido);

            // ---- Alta rápida de artículo (dueño-only) ----
            // El <dialog> solo existe en el DOM si el usuario es dueño
            // (ver arriba); productos.store además queda protegido en el
            // servidor por EnsureUserIsDueno. Nunca navega: fetch() JSON y
            // el producto creado entra al carrito actual tal cual está.
            const nuevoProductoDialog = document.getElementById('nuevo-producto-dialog');

            if (crearArticuloLink && nuevoProductoDialog) {
                const npNombre = document.getElementById('np-nombre');
                const npCodigo = document.getElementById('np-codigo');
                const npCosto = document.getElementById('np-costo');
                const npVenta = document.getElementById('np-venta');
                const npControlaStock = document.getElementById('np-controla-stock');
                const npStockWrapper = document.getElementById('np-stock-wrapper');
                const npStock = document.getElementById('np-stock');
                const npErrores = document.getElementById('np-errores');
                const npGuardarBtn = document.getElementById('np-guardar-btn');
                const npCancelarBtn = document.getElementById('np-cancelar-btn');
                const CLASES_ERROR = ['border-[#F53003]', 'dark:border-[#FF4433]'];
                // Por campo, en el orden visual del modal (el foco va al primero).
                const npCampos = { nombre: npNombre, codigo_barras: npCodigo, precio_venta: npVenta, precio_costo: npCosto, stock_inicial: npStock };
                const MSG_STOCK = 'Poné cuántas unidades tenés. Si no, no vas a poder venderlo.';

                function limpiarErroresNuevoProducto() {
                    npErrores.hidden = true;
                    npErrores.innerHTML = '';
                    Object.values(npCampos).forEach((el) => el.classList.remove(...CLASES_ERROR));
                }

                // errores: { campo: mensaje, general?: mensaje }. Una línea
                // por error, marca el input y enfoca el primero.
                function mostrarErroresNuevoProducto(errores) {
                    limpiarErroresNuevoProducto();
                    npErrores.hidden = false;
                    let primero = null;
                    Object.entries(npCampos).forEach(([campo, el]) => {
                        if (!errores[campo]) {
                            return;
                        }
                        const linea = document.createElement('p');
                        linea.textContent = errores[campo];
                        npErrores.appendChild(linea);
                        el.classList.add(...CLASES_ERROR);
                        primero = primero ?? el;
                    });
                    if (errores.general) {
                        const linea = document.createElement('p');
                        linea.textContent = errores.general;
                        npErrores.appendChild(linea);
                    }
                    if (primero) {
                        primero.focus();
                    }
                }

                function abrirNuevoProducto() {
                    npNombre.value = '';
                    npCodigo.value = '';
                    npCosto.value = '';
                    npVenta.value = '';
                    npStock.value = '';
                    npControlaStock.checked = false;
                    npStockWrapper.hidden = true;
                    limpiarErroresNuevoProducto();

                    // Un código (solo dígitos) precarga el código de
                    // barras; texto libre precarga el nombre.
                    if (/^\d{4,}$/.test(ultimoTermSinResultado)) {
                        npCodigo.value = ultimoTermSinResultado;
                    } else {
                        npNombre.value = ultimoTermSinResultado;
                    }

                    nuevoProductoDialog.showModal();
                    (npNombre.value === '' ? npNombre : npVenta).focus();
                }

                // Mensajes en español por campo (la validación del servidor
                // sigue en inglés, otra ronda): se mapea por campo, no se
                // vuelca el texto del servidor.
                function traducirErrores(errores) {
                    const out = {};
                    if (errores.nombre) {
                        out.nombre = 'Escribí el nombre del artículo.';
                    }
                    if (errores.codigo_barras) {
                        out.codigo_barras = 'Ese código ya está cargado en otro artículo. Buscalo por nombre.';
                    }
                    if (errores.precio_venta) {
                        out.precio_venta = npVenta.value !== '' && Number(npVenta.value) <= 0
                            ? 'El precio de venta tiene que ser mayor a 0'
                            : 'Poné el precio de venta.';
                    }
                    if (errores.precio_costo) {
                        out.precio_costo = 'Poné el precio de costo.';
                    }
                    if (errores.stock_inicial) {
                        out.stock_inicial = MSG_STOCK;
                    }
                    return out;
                }

                async function guardarNuevoProducto() {
                    if (npGuardarBtn.disabled) {
                        return;
                    }
                    limpiarErroresNuevoProducto();

                    // Con "Controlar stock" tildado nunca se manda 0 en
                    // silencio: el producto quedaría invendible.
                    if (npControlaStock.checked && !(parseInt(npStock.value, 10) >= 1)) {
                        mostrarErroresNuevoProducto({ stock_inicial: MSG_STOCK });
                        return;
                    }

                    npGuardarBtn.disabled = true;

                    // controla_stock va SIEMPRE explícito: un JSON sin el
                    // campo se normaliza a false (ver ProductoRequest::
                    // prepareForValidation()).
                    const cuerpo = {
                        nombre: npNombre.value.trim(),
                        codigo_barras: npCodigo.value.trim() || null,
                        precio_costo: npCosto.value,
                        precio_venta: npVenta.value,
                        controla_stock: npControlaStock.checked,
                        stock_inicial: npControlaStock.checked ? parseInt(npStock.value, 10) : 0,
                    };

                    try {
                        const respuesta = await fetch(RUTA_PRODUCTOS_STORE, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                Accept: 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': ventaForm.querySelector('input[name="_token"]').value,
                            },
                            body: JSON.stringify(cuerpo),
                        });

                        if (!respuesta.ok) {
                            const GENERICO = { general: 'No se pudo crear el artículo. Probá de nuevo.' };
                            if (respuesta.status === 422) {
                                const datos = await respuesta.json().catch(() => null);
                                const traducidos = traducirErrores((datos && datos.errors) || {});
                                mostrarErroresNuevoProducto(Object.keys(traducidos).length ? traducidos : GENERICO);
                            } else if (respuesta.status === 419 || respuesta.status === 401) {
                                mostrarErroresNuevoProducto({ general: 'Se cerró tu sesión. Recargá la página (perdés el carrito) o terminá esta venta y volvé a entrar.' });
                            } else {
                                mostrarErroresNuevoProducto(GENERICO);
                            }
                            return;
                        }

                        const producto = await respuesta.json();

                        // Que una búsqueda posterior offline lo encuentre.
                        if (window.offlineSync) {
                            window.offlineSync.agregarProductoAlCatalogoLocal(producto);
                        }

                        nuevoProductoDialog.close();
                        // Cantidad 1 al agregar: el input de cantidad puede
                        // tener otro valor tipeado antes de buscar.
                        cantidadInput.value = 1;
                        agregarProducto(producto);
                    } catch (error) {
                        mostrarErroresNuevoProducto({ general: 'Sin conexión: no se puede crear el artículo ahora. Cobrá lo demás y cargalo después.' });
                    } finally {
                        npGuardarBtn.disabled = false;
                    }
                }

                crearArticuloLink.addEventListener('click', abrirNuevoProducto);
                npGuardarBtn.addEventListener('click', guardarNuevoProducto);
                npCancelarBtn.addEventListener('click', () => nuevoProductoDialog.close());
                npControlaStock.addEventListener('change', () => {
                    npStockWrapper.hidden = !npControlaStock.checked;
                    if (npControlaStock.checked) {
                        npStock.focus();
                    }
                });
                nuevoProductoDialog.querySelectorAll('.np-campo').forEach((input) => {
                    input.addEventListener('keydown', (event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault(); // nunca submit de la venta
                            guardarNuevoProducto();
                        }
                    });
                });
            }

            [nuevoClienteNombre, nuevoClienteTelefono].forEach((input) => {
                input.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault(); // no confundir con el submit de la venta
                        crearClienteRapido();
                    }
                });
            });

            // ---- Carrito: render, selección de fila y cantidades ----
            function bloquearEnterYCommitear(input) {
                input.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault(); // no confundir con el submit de la venta
                        input.blur(); // dispara 'change' para confirmar el valor
                    }
                });
            }

            bloquearEnterYCommitear(cantidadInput);

            function enfocarFilaSeleccionada() {
                if (filaSeleccionada === null) {
                    return;
                }

                const fila = carritoBody.querySelector(`[data-index="${filaSeleccionada}"]`);
                if (fila) {
                    fila.focus();
                }
            }

            function render() {
                carritoBody.innerHTML = '';
                itemsInputs.innerHTML = '';
                let total = 0;

                if (filaSeleccionada !== null && (filaSeleccionada < 0 || filaSeleccionada >= carrito.length)) {
                    filaSeleccionada = null;
                }

                carrito.forEach((item, index) => {
                    const subtotal = item.precio * item.cantidad;
                    total += subtotal;

                    const seleccionada = index === filaSeleccionada;

                    // textContent para item.nombre (viene de la base, no es
                    // HTML de confianza) en vez de interpolarlo en innerHTML.
                    const row = document.createElement('tr');
                    row.tabIndex = 0;
                    row.dataset.index = String(index);
                    row.className = 'cursor-pointer border-b border-[#19140035] dark:border-[#3E3E3A]'
                        + (seleccionada ? ' bg-[#f5f5f4] dark:bg-[#1f1f1d] outline outline-2 outline-[#1b1b18] dark:outline-[#eeeeec] -outline-offset-2' : '');

                    const tdNombre = document.createElement('td');
                    tdNombre.className = 'py-2 pr-4';
                    tdNombre.textContent = item.nombre;
                    row.appendChild(tdNombre);

                    row.insertAdjacentHTML('beforeend', `
                        <td class="py-2 pr-4">
                            <input
                                type="number"
                                min="1"
                                value="${item.cantidad}"
                                data-index="${index}"
                                class="cantidad-item w-16 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-2 py-1 text-sm"
                            >
                        </td>
                        <td class="py-2 pr-4">${formatoDinero(item.precio)}</td>
                        <td class="py-2 pr-4">${formatoDinero(subtotal)}</td>
                        <td class="py-2"><button type="button" data-index="${index}" class="quitar-item underline text-sm">Quitar</button></td>
                    `);
                    carritoBody.appendChild(row);

                    // Seleccionar una fila (click o foco por teclado) es lo
                    // que habilita los atajos +/-/Supr sobre ESA fila — ver
                    // el listener de document abajo.
                    row.addEventListener('click', (event) => {
                        if (event.target.closest('button') || event.target.closest('input')) {
                            return;
                        }
                        filaSeleccionada = index;
                        render();
                    });
                    row.addEventListener('focus', () => {
                        filaSeleccionada = index;
                    });

                    itemsInputs.insertAdjacentHTML('beforeend', `
                        <input type="hidden" name="items[${index}][producto_id]" value="${item.productoId}">
                        <input type="hidden" name="items[${index}][cantidad]" value="${item.cantidad}">
                    `);
                });

                carritoVacioMsg.hidden = carrito.length > 0;
                vaciarCarritoBtn.hidden = carrito.length === 0;
                totalActual = total;
                totalSpan.textContent = formatoDinero(total);

                if (!montoEfectivoWrapper.hidden) {
                    actualizarVuelto();
                }

                actualizarEstadoBoton();

                // 'change' (blur/Enter), no 'input': cada cambio dispara
                // render(), que reconstruye el <tbody> entero — si
                // reaccionara a cada tecla, el input perdería el foco a
                // mitad de tipear un número de más de un dígito.
                carritoBody.querySelectorAll('.cantidad-item').forEach((input) => {
                    bloquearEnterYCommitear(input);
                    input.addEventListener('change', () => {
                        const index = Number(input.dataset.index);
                        const cantidad = parseInt(input.value, 10);

                        if (!cantidad || cantidad < 1) {
                            input.value = carrito[index].cantidad; // revierte, no deja cantidad inválida
                            return;
                        }

                        carrito[index].cantidad = cantidad;
                        filaSeleccionada = index;
                        render();
                    });
                });

                carritoBody.querySelectorAll('.quitar-item').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const index = Number(btn.dataset.index);
                        carrito.splice(index, 1);

                        if (filaSeleccionada !== null) {
                            if (filaSeleccionada === index) {
                                filaSeleccionada = null;
                            } else if (filaSeleccionada > index) {
                                filaSeleccionada -= 1;
                            }
                        }

                        render();
                    });
                });
            }

            vaciarCarritoBtn.addEventListener('click', () => {
                carrito = [];
                filaSeleccionada = null;
                render();
            });

            render();
            seleccionarMedioPago('efectivo'); // default: minimiza pasos para el caso más común

            // ---- Atajos de teclado (POS/UX) ----
            function esElementoEditable(el) {
                if (!el) {
                    return false;
                }
                const tag = el.tagName;
                return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || el.isContentEditable;
            }

            document.addEventListener('keydown', (event) => {
                // Con el modal de alta rápida abierto, los atajos de la
                // venta (F2/F4/Esc) no deben actuar por detrás; Esc lo
                // cierra el <dialog> nativo.
                const modalProducto = document.getElementById('nuevo-producto-dialog');
                const modalCobro = document.getElementById('confirmar-cobro-dialog');
                if ((modalProducto && modalProducto.open) || (modalCobro && modalCobro.open)) {
                    if (event.key === 'F2' || event.key === 'F4') {
                        event.preventDefault();
                    }
                    return;
                }

                if (event.key === 'F2') {
                    event.preventDefault();
                    productoSearch.focus();
                    productoSearch.select();
                    return;
                }

                if (event.key === 'F4') {
                    event.preventDefault();
                    if (!registrarBtn.disabled) {
                        ventaForm.requestSubmit();
                    } else if (!CAJA_ABIERTA) {
                        document.getElementById('caja-cerrada-aviso')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    } else if (carrito.length > 0) {
                        document.getElementById('cobro-panel').scrollIntoView({ behavior: 'smooth', block: 'center' });
                        medioPagoBotones[0].focus();
                    }
                    return;
                }

                if (event.key === 'Escape') {
                    if (camaraDialog.open) {
                        cerrarCamara();
                        return;
                    }
                    if (!productoResultados.hidden) {
                        ocultarResultados();
                        return;
                    }
                    if (filaSeleccionada !== null) {
                        filaSeleccionada = null;
                        render();
                    }
                    return;
                }

                // +/-/Supr: solo cuando el foco NO está en un campo de
                // edición (input/textarea/select) — así el lector de
                // código, el monto en efectivo o el alta rápida de cliente
                // siguen aceptando esos caracteres con normalidad. Estos
                // atajos son para cuando el cajero seleccionó una fila del
                // carrito con el mouse/touch (o Tab) y quiere ajustarla sin
                // volver al mouse.
                if (esElementoEditable(document.activeElement) || filaSeleccionada === null) {
                    return;
                }

                if (event.key === '+') {
                    event.preventDefault();
                    carrito[filaSeleccionada].cantidad += 1;
                    render();
                    enfocarFilaSeleccionada();
                } else if (event.key === '-') {
                    event.preventDefault();
                    carrito[filaSeleccionada].cantidad = Math.max(1, carrito[filaSeleccionada].cantidad - 1);
                    render();
                    enfocarFilaSeleccionada();
                } else if (event.key === 'Delete') {
                    event.preventDefault();
                    carrito.splice(filaSeleccionada, 1);
                    filaSeleccionada = null;
                    render();
                }
            });

            // ---- Escaneo por cámara ----
            // BarcodeDetector es una API nativa del navegador (Chrome/Edge/
            // Android WebView) — sin librería nueva de Composer/npm. Se
            // degrada explícitamente en vez de fallar en silencio: Firefox
            // y Safari de escritorio no la soportan hoy, y en ese caso el
            // modal avisa que hay que usar el lector USB o la búsqueda
            // manual (documento de alcance: "no complicar la UX").
            let streamCamara = null;
            let detectorCamara = null;
            let frameCamara = null;

            async function abrirCamara() {
                camaraError.hidden = true;

                if (!('BarcodeDetector' in window)) {
                    camaraError.hidden = false;
                    camaraError.textContent = 'Este navegador no soporta escaneo por cámara. Usá el lector USB o buscá manualmente.';
                    camaraDialog.showModal();
                    return;
                }

                try {
                    streamCamara = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
                } catch (error) {
                    camaraError.hidden = false;
                    camaraError.textContent = 'No se pudo acceder a la cámara. Revisá los permisos del navegador.';
                    camaraDialog.showModal();
                    return;
                }

                camaraVideo.srcObject = streamCamara;
                camaraDialog.showModal();
                await camaraVideo.play();

                detectorCamara = new BarcodeDetector();
                detectarLoop();
            }

            async function detectarLoop() {
                if (!streamCamara) {
                    return;
                }

                try {
                    const codigos = await detectorCamara.detect(camaraVideo);

                    if (codigos.length > 0) {
                        const valor = codigos[0].rawValue;
                        cerrarCamara();

                        const match = await buscarProductoPorCodigoExacto(valor);
                        if (match) {
                            agregarProducto(match);
                        } else {
                            mostrarSinResultados(valor);
                            productoSearch.focus();
                        }
                        return;
                    }
                } catch (error) {
                    // Sigue intentando en el próximo frame.
                }

                frameCamara = requestAnimationFrame(detectarLoop);
            }

            function cerrarCamara() {
                if (frameCamara) {
                    cancelAnimationFrame(frameCamara);
                    frameCamara = null;
                }
                if (streamCamara) {
                    streamCamara.getTracks().forEach((track) => track.stop());
                    streamCamara = null;
                }
                if (camaraDialog.open) {
                    camaraDialog.close();
                }
            }

            escanearCamaraBtn.addEventListener('click', abrirCamara);
            cerrarCamaraBtn.addEventListener('click', cerrarCamara);
            // Por si se cierra con el Esc nativo del <dialog> en vez del
            // botón (el listener de document de arriba también lo cubre,
            // pero cerrarCamara() es idempotente — no pasa nada si corre
            // dos veces).
            camaraDialog.addEventListener('close', cerrarCamara);

            // Offline (ver CLAUDE.md, arquitectura offline y
            // resources/js/offline.js): antes de esto el submit era un POST
            // nativo del browser (el form ya tenía todos los hidden inputs
            // que necesita, ver render() arriba) — ahora se intercepta para
            // poder intentar un fetch primero y, si falla por falta de
            // conexión, encolar la venta en IndexedDB en vez de perderla.
            const CLASES_FEEDBACK = {
                exito: 'bg-[#f0fff2] dark:bg-[#00220a] border-[#03F53B] text-[#0a7d1e] dark:text-[#44FF66]',
                advertencia: 'bg-[#fffbea] dark:bg-[#2a2200] border-[#F5A623] text-[#8a6100] dark:text-[#F5C453]',
                error: 'bg-[#fff2f2] dark:bg-[#1D0002] border-[#F53003] text-[#F53003] dark:text-[#FF4433]',
            };

            function mostrarFeedback(tipo, mensaje) {
                ventaFeedback.className = `mb-4 rounded-sm border px-4 py-4 text-lg font-medium ${CLASES_FEEDBACK[tipo]}`;
                ventaFeedback.textContent = mensaje;
                ventaFeedback.hidden = false;
                // Visible aunque el cajero haya scrolleado al panel de cobro.
                ventaFeedback.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }

            // Vacía el carrito (y el uuid_dispositivo ya usado, para que la
            // PRÓXIMA venta genere uno nuevo — ver enviarOEncolar en
            // offline.js) y deja la página lista para cargar la siguiente
            // venta sin navegar a ningún lado: es el flujo real de un
            // mostrador, una venta atrás de la otra.
            function resetearParaProximaVenta() {
                carrito = [];
                filaSeleccionada = null;
                const uuidInput = ventaForm.querySelector('input[name="uuid_dispositivo"]');
                if (uuidInput) {
                    uuidInput.remove();
                }
                montoEfectivoInput.value = '';
                clienteSelect.value = '';
                nuevoClienteForm.hidden = true;
                render();
                seleccionarMedioPago('efectivo');
                // preventScroll: que el foco no pise el scroll al mensaje de éxito.
                productoSearch.focus({ preventScroll: true });
            }

            // Confirmación previa (ver #confirmar-cobro-dialog): TODO camino
            // que antes enviaba la venta (botón, F4 -> requestSubmit(), Enter
            // en el monto) cae en este submit; acá solo se abre el dialog.
            // El envío real corre recién al confirmar (procesarVenta()).
            const ETIQUETAS_MEDIO_PAGO = @json(\App\Models\Venta::ETIQUETAS_MEDIO_PAGO);
            const confirmarCobroDialog = document.getElementById('confirmar-cobro-dialog');
            const ccConfirmarBtn = document.getElementById('cc-confirmar-btn');
            const ccVolverBtn = document.getElementById('cc-volver-btn');
            let ventaEnVuelo = false;

            ventaForm.addEventListener('submit', (event) => {
                event.preventDefault();

                if (carrito.length === 0 || registrarBtn.disabled || ventaEnVuelo || confirmarCobroDialog.open) {
                    return;
                }

                const unidades = carrito.reduce((suma, item) => suma + item.cantidad, 0);
                const montoEfectivo = parseFloat(montoEfectivoInput.value);
                const esEfectivo = medioPagoActual === 'efectivo';

                document.getElementById('cc-total').textContent = formatoDinero(totalActual);
                document.getElementById('cc-medio').textContent = ETIQUETAS_MEDIO_PAGO[medioPagoActual] ?? medioPagoActual;
                document.getElementById('cc-items').textContent = `${unidades} ${unidades === 1 ? 'artículo' : 'artículos'}`;

                // En efectivo el monto es obligatorio: el botón ya garantiza
                // que acá es un número que cubre el total.
                const recibido = montoEfectivo;
                document.getElementById('cc-efectivo').hidden = !esEfectivo;
                document.getElementById('cc-recibido').textContent = esEfectivo ? formatoDinero(recibido) : '';
                document.getElementById('cc-vuelto').textContent = esEfectivo ? formatoDinero((centavos(recibido) - centavos(totalActual)) / 100) : formatoDinero(0);

                const esFiado = medioPagoActual === 'fiado';
                document.getElementById('cc-cliente-wrapper').hidden = !esFiado;
                if (esFiado) {
                    document.getElementById('cc-cliente').textContent = clienteSelect.selectedOptions[0]?.textContent ?? '';
                }

                // Over the credit limit: warn and default the focus to "Volver"
                // so a reflex Enter (F4+Enter) does not push it through; the
                // cashier can still charge with an explicit click.
                const credito = estadoCredito();
                const superaLimite = credito !== null && credito.excede > 0;
                document.getElementById('cc-limite-aviso').hidden = !superaLimite;
                ccConfirmarBtn.textContent = superaLimite ? 'Cobrar igual' : 'Sí, cobrar';
                if (superaLimite) {
                    document.getElementById('cc-excede').textContent = formatoDinero(credito.excede);
                    document.getElementById('cc-disponible').textContent = formatoDinero(Math.max(credito.disponible, 0));
                    document.getElementById('cc-limite').textContent = formatoDinero(credito.limite);
                    document.getElementById('cc-saldo').textContent = formatoDinero(credito.saldo);
                }

                confirmarCobroDialog.showModal();
                (superaLimite ? ccVolverBtn : ccConfirmarBtn).focus();
            });

            ccVolverBtn.addEventListener('click', () => confirmarCobroDialog.close());

            ccConfirmarBtn.addEventListener('click', () => {
                // Guard doble Enter / doble click: el flag se prende de forma
                // síncrona, antes del primer await.
                if (ventaEnVuelo) {
                    return;
                }
                confirmarCobroDialog.close();
                procesarVenta();
            });

            // Mensaje de éxito grande, con el total cobrado y el vuelto en
            // efectivo (si el monto recibido quedó vacío fue cobro "justo").
            function mensajeExito(total, medio, recibido) {
                let texto = `Venta registrada: $${formatoDinero(total)}`;
                if (medio === 'efectivo' && centavos(recibido) > centavos(total)) {
                    texto += ` — Vuelto: $${formatoDinero((centavos(recibido) - centavos(total)) / 100)}`;
                }
                return texto;
            }

            async function procesarVenta() {
                if (carrito.length === 0 || registrarBtn.disabled || ventaEnVuelo) {
                    return;
                }

                ventaEnVuelo = true;

                // Datos para el mensaje de éxito: se capturan ANTES de
                // resetear el carrito.
                const totalCobrado = totalActual;
                const montoRecibido = parseFloat(montoEfectivoInput.value);
                const medioCobrado = medioPagoActual;
                const opcionCliente = medioCobrado === 'fiado' ? clienteSelect.selectedOptions[0] : null;
                // Keep the local balance snapshot current for the next sale to
                // the same client (sent or queued: either way it is now owed).
                const sumarAlSaldoLocal = () => {
                    if (opcionCliente && opcionCliente.value) {
                        opcionCliente.dataset.saldo = String(((centavos(parseFloat(opcionCliente.dataset.saldo) || 0) + centavos(totalCobrado)) / 100));
                    }
                };

                registrarBtn.disabled = true;
                ventaFeedback.hidden = true;

                const resultado = await window.offlineSync.enviarOEncolar(ventaForm, 'venta');
                ventaEnVuelo = false;

                if (resultado.estado === 'enviada') {
                    // Fiado por encima del límite de crédito: la venta se
                    // registró igual (no bloquea), pero el cajero tiene que
                    // enterarse en el momento — el servidor la manda en el
                    // JSON (ver VentaController::respuestaVentaRegistrada).
                    let advertencia = null;
                    try {
                        const cuerpo = await resultado.response.json();
                        advertencia = cuerpo && cuerpo.advertencia ? cuerpo.advertencia : null;
                    } catch (error) {
                        // Sin cuerpo JSON: no hay advertencia que mostrar.
                    }

                    const exito = mensajeExito(totalCobrado, medioCobrado, montoRecibido);
                    if (advertencia) {
                        mostrarFeedback('advertencia', `${exito} — Atención: ${advertencia}`);
                    } else {
                        mostrarFeedback('exito', exito);
                    }
                    sumarAlSaldoLocal();
                    resetearParaProximaVenta();
                    return;
                }

                if (resultado.estado === 'encolada') {
                    mostrarFeedback('advertencia', `Venta de $${formatoDinero(totalCobrado)} guardada localmente, se va a sincronizar sola cuando vuelva la conexión.`);
                    sumarAlSaldoLocal();
                    resetearParaProximaVenta();
                    return;
                }

                // 'error': el servidor respondió pero rechazó la venta (no es
                // un problema de conectividad — reintentar el mismo carrito
                // no lo arregla solo). Mostramos el detalle si vino como JSON
                // de validación; el carrito queda tal cual para corregirlo.
                let mensaje = 'No se pudo registrar la venta.';
                try {
                    const cuerpo = await resultado.response.json();
                    if (cuerpo && cuerpo.errors) {
                        mensaje = Object.values(cuerpo.errors).flat().join(' ');
                    }
                } catch (error) {
                    // La respuesta no era JSON: nos quedamos con el mensaje genérico.
                }

                mostrarFeedback('error', mensaje);
                actualizarEstadoBoton();
            }

            // Avisar antes de perder una venta a medio cargar. Dos capas,
            // porque no hay una sola API que cubra todas las formas de
            // "salir" de una página server-rendered como esta:
            //
            // 1) beforeunload: red de seguridad para lo que NO pasa por un
            //    <a> de acá adentro — cerrar la pestaña, escribir otra URL,
            //    recargar, atrás/adelante del navegador. Todos los
            //    navegadores modernos IGNORAN el mensaje custom por
            //    seguridad (anti-spam de popups) y muestran el suyo
            //    genérico — no hay forma de poner "esta venta no se va a
            //    registrar" ahí, es una limitación real del navegador.
            // 2) Click en cualquier <a> de la página: layouts/nav.blade.php
            //    se renderiza como parte de ESTE MISMO documento (Blade
            //    @@include), así que un solo listener delegado en document
            //    cubre el nav entero + "Volver a ventas" sin tocar el
            //    layout compartido. Acá SÍ podemos mostrar el modal propio
            //    con el mensaje real, porque interceptamos el click ANTES
            //    de que el navegador dispare la navegación (y por lo tanto
            //    antes de que dispare beforeunload).
            const confirmarSalirDialog = document.getElementById('confirmar-salir-dialog');
            const confirmarSalirBtn = document.getElementById('confirmar-salir-dialog-confirmar');
            const cancelarSalirBtn = document.getElementById('confirmar-salir-dialog-cancelar');
            const cantidadItemsCarritoSpan = document.getElementById('cantidad-items-carrito');
            const logoutForm = document.querySelector('form[action*="logout"]');
            let destinoPendiente = null;

            function hayVentaSinRegistrar() {
                return carrito.length > 0;
            }

            function avisarAntesDeSalir(event) {
                if (!hayVentaSinRegistrar()) {
                    return;
                }
                event.preventDefault();
                event.returnValue = ''; // requerido por Chrome para mostrar el prompt
            }
            window.addEventListener('beforeunload', avisarAntesDeSalir);

            document.addEventListener('click', (event) => {
                const link = event.target.closest('a[href]');
                if (!link || !hayVentaSinRegistrar()) {
                    return;
                }

                event.preventDefault();
                destinoPendiente = link.href;
                cantidadItemsCarritoSpan.textContent = carrito.length;
                confirmarSalirDialog.showModal();
            });

            // "Salir" (logout) es un <form> que se manda con submit, no un
            // link — mismo aviso, mismo modal.
            if (logoutForm) {
                logoutForm.addEventListener('submit', (event) => {
                    if (!hayVentaSinRegistrar()) {
                        return;
                    }
                    event.preventDefault();
                    destinoPendiente = logoutForm;
                    cantidadItemsCarritoSpan.textContent = carrito.length;
                    confirmarSalirDialog.showModal();
                });
            }

            confirmarSalirBtn.addEventListener('click', () => {
                confirmarSalirDialog.close();

                // Sin esto, salir "de verdad" tras confirmar acá dispararía
                // TAMBIÉN el prompt nativo de beforeunload — dos avisos
                // seguidos por la misma salida ya confirmada.
                window.removeEventListener('beforeunload', avisarAntesDeSalir);

                if (destinoPendiente instanceof HTMLFormElement) {
                    destinoPendiente.submit();
                } else if (destinoPendiente) {
                    window.location.href = destinoPendiente;
                }
            });

            cancelarSalirBtn.addEventListener('click', () => {
                confirmarSalirDialog.close();
                destinoPendiente = null;
            });
        })();
    </script>
@endsection
