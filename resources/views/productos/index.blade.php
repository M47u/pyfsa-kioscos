@extends('layouts.app')

@section('title', 'Artículos')

@section('content')
    {{-- Shared with the employee: list + restock only. Cost, create/import,
         edit and stock adjustment are owner-only (routes enforce it too). --}}
    @php
        $esDueno = auth()->user()->esDueno();
    @endphp
    <div class="flex items-center justify-between mb-6">
        <h1 class="text-lg font-medium">Artículos</h1>
        @if ($esDueno)
        <div class="flex items-center gap-3">
            <a
                href="{{ route('productos.importar') }}"
                class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-4 py-2 text-sm font-medium"
            >
                Importar CSV
            </a>
            <a
                href="{{ route('productos.create') }}"
                class="rounded-sm bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A] px-4 py-2 text-sm font-medium"
            >
                Nuevo artículo
            </a>
        </div>
        @endif
    </div>

    <x-status-banner />
    <x-validation-errors />

    {{-- Link desde el resumen de stock bajo mínimo en Reportes (ver
         ReporteController): ?bajo_minimo=1 filtra el listado a solo esos
         productos. Se preserva con un hidden al buscar por nombre/código
         para que ambos filtros puedan combinarse en vez de que buscar
         pise silenciosamente el filtro anterior. --}}
    @if ($bajoMinimo)
        <div class="mb-4 flex items-center justify-between rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-[#f5f5f4] dark:bg-[#161615] px-3 py-2 text-sm">
            <span>Mostrando solo artículos bajo el stock mínimo.</span>
            <a href="{{ route('productos.index', ['buscar' => $buscar]) }}" class="underline">Quitar filtro</a>
        </div>
    @endif

    <form method="GET" action="{{ route('productos.index') }}" class="mb-6 flex gap-2">
        @if ($bajoMinimo)
            <input type="hidden" name="bajo_minimo" value="1">
        @endif
        <input
            type="text"
            name="buscar"
            value="{{ $buscar }}"
            placeholder="Buscar por nombre o código de barras..."
            autofocus
            class="flex-1 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
        >
        <button
            type="submit"
            class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-4 py-2 text-sm font-medium"
        >
            Buscar
        </button>
    </form>

    <div class="overflow-x-auto">
        <table class="w-full text-sm border-collapse">
            <thead>
                <tr class="text-left border-b border-[#19140035] dark:border-[#3E3E3A]">
                    <th class="py-2 px-3">Nombre</th>
                    <th class="py-2 px-3">Código de barras</th>
                    @if ($esDueno)
                        <th class="py-2 px-3">Precio costo</th>
                    @endif
                    <th class="py-2 px-3">Precio venta</th>
                    <th class="py-2 px-3">Stock actual</th>
                    <th class="py-2 px-3">Mínimo</th>
                    <th class="py-2 px-3">Reponer</th>
                    @if ($esDueno)
                        <th class="py-2 px-3">Ajustar</th>
                        <th class="py-2 px-3"></th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($productos as $producto)
                    @php
                        $stockActual = $producto->stockActual();
                        $bajoMinimo = $producto->controla_stock && $stockActual < $producto->stock_minimo;
                    @endphp
                    <tr class="border-b border-[#19140035] dark:border-[#3E3E3A] {{ $bajoMinimo ? 'bg-[#fff2f2] dark:bg-[#1D0002]' : 'even:bg-[#f5f5f4] dark:even:bg-[#1f1f1d]' }}">
                        <td class="py-2 px-3">{{ $producto->nombre }}</td>
                        <td class="py-2 px-3">{{ $producto->codigo_barras ?? '—' }}</td>
                        @if ($esDueno)
                            <td class="py-2 px-3">{{ number_format((float) $producto->precio_costo, 2) }}</td>
                        @endif
                        <td class="py-2 px-3">{{ number_format((float) $producto->precio_venta, 2) }}</td>
                        {{-- Sin control de stock: no tiene sentido mostrar un
                             número que el kiosquero decidió no llevar (ver
                             Producto::controla_stock). --}}
                        @if (! $producto->controla_stock)
                            <td class="py-2 px-3 text-xs opacity-60">Sin control</td>
                        @else
                            <td class="py-2 px-3 {{ $bajoMinimo ? 'text-[#F53003] dark:text-[#FF4433] font-medium' : '' }}">
                                {{ $stockActual }}
                                @if ($bajoMinimo)
                                    <span class="ml-1 text-xs">(bajo mínimo)</span>
                                @endif
                            </td>
                        @endif
                        <td class="py-2 px-3">{{ $producto->controla_stock ? $producto->stock_minimo : '—' }}</td>
                        <td class="py-2 px-3">
                            @if ($producto->controla_stock)
                                {{-- El submit se intercepta en JS (ver el modal
                                     compartido al final de la vista) para pedir
                                     confirmación antes de reponer — data-nombre
                                     es lo único que este form necesita exponerle
                                     al script, la cantidad la lee directo del
                                     input en el momento del submit. --}}
                                <form
                                    method="POST"
                                    action="{{ route('productos.reponer', $producto) }}"
                                    class="reponer-form flex gap-1"
                                    data-nombre="{{ $producto->nombre }}"
                                >
                                    @csrf
                                    <input
                                        type="number"
                                        inputmode="numeric"
                                        name="cantidad"
                                        min="1"
                                        placeholder="Cant."
                                        required
                                        class="w-20 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-2 py-1 text-sm"
                                    >
                                    <button
                                        type="submit"
                                        class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-3 py-1 text-sm font-medium"
                                    >
                                        Reponer
                                    </button>
                                </form>
                            @endif
                        </td>
                        @if ($esDueno)
                        <td class="py-2 px-3">
                            @if ($producto->controla_stock)
                                {{-- Ajuste manual (rotura, vencimiento, robo,
                                     conteo): se carga el stock REAL CONTADO,
                                     el sistema calcula la diferencia (ver
                                     ProductoController::ajustarStock). --}}
                                <details>
                                    <summary class="cursor-pointer underline text-sm">Ajustar</summary>
                                    <form
                                        method="POST"
                                        action="{{ route('productos.ajustar', $producto) }}"
                                        class="ajustar-form mt-2 flex flex-col gap-1 w-44"
                                    >
                                        @csrf
                                        <input
                                            type="number"
                                            inputmode="numeric"
                                            name="stock_contado"
                                            min="0"
                                            step="1"
                                            placeholder="Stock real contado"
                                            required
                                            class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-2 py-1 text-sm"
                                        >
                                        <select
                                            name="motivo"
                                            class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-2 py-1 text-sm"
                                        >
                                            <option value="">Motivo (opcional)</option>
                                            @foreach (\App\Models\MovimientoStock::MOTIVOS_AJUSTE as $valor => $etiqueta)
                                                <option value="{{ $valor }}">{{ $etiqueta }}</option>
                                            @endforeach
                                        </select>
                                        <button
                                            type="submit"
                                            class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-3 py-1 text-sm font-medium"
                                        >
                                            Ajustar stock
                                        </button>
                                    </form>
                                </details>
                            @endif
                        </td>
                        <td class="py-2 px-3">
                            <a href="{{ route('productos.edit', $producto) }}" class="underline text-sm">Editar</a>
                        </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $esDueno ? 9 : 6 }}" class="py-4 text-center text-sm opacity-70">
                            No hay artículos cargados todavía.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- Un solo modal compartido por todas las filas — mismo patrón que
         "Eliminar" en usuarios/index.blade.php: cada form de reponer
         intercepta su propio submit, y recién al confirmar lo manda de
         verdad. --}}
    <x-confirm-dialog
        id="confirmar-reponer-dialog"
        titulo="¿Reponer stock?"
        confirmar-label="Sí, reponer"
        cancelar-label="Cancelar"
    >
        Vas a sumar <strong><span id="cantidad-a-reponer"></span> unidad(es)</strong> al stock de
        <strong><span id="nombre-articulo-a-reponer"></span></strong>.
    </x-confirm-dialog>

    <script>
        (function () {
            const dialog = document.getElementById('confirmar-reponer-dialog');
            const nombreSpan = document.getElementById('nombre-articulo-a-reponer');
            const cantidadSpan = document.getElementById('cantidad-a-reponer');
            const confirmarBtn = document.getElementById('confirmar-reponer-dialog-confirmar');
            const cancelarBtn = document.getElementById('confirmar-reponer-dialog-cancelar');
            let formPendiente = null;

            document.querySelectorAll('.reponer-form').forEach((form) => {
                form.addEventListener('submit', (event) => {
                    event.preventDefault();

                    // required + min="1" del input: si no es válido, el
                    // navegador muestra su propio globo de error acá y no
                    // llegamos a abrir el modal con una cantidad vacía.
                    if (!form.reportValidity()) {
                        return;
                    }

                    formPendiente = form;
                    nombreSpan.textContent = form.dataset.nombre;
                    cantidadSpan.textContent = form.querySelector('input[name="cantidad"]').value;
                    dialog.showModal();
                });
            });

            confirmarBtn.addEventListener('click', () => {
                dialog.close();
                if (formPendiente) {
                    formPendiente.submit();
                }
            });

            cancelarBtn.addEventListener('click', () => dialog.close());
        })();
    </script>
@endsection
