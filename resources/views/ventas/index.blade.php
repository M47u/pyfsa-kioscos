@extends('layouts.app')

@section('title', 'Ventas')

@section('content')
    <div class="flex items-center justify-between mb-6">
        <h1 class="text-lg font-medium">{{ auth()->user()->esDueno() ? 'Ventas' : 'Mis ventas' }}</h1>
        <a
            href="{{ route('ventas.create') }}"
            class="rounded-sm bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A] px-4 py-2 text-sm font-medium"
        >
            Nueva venta
        </a>
    </div>

    <x-status-banner />

    {{-- Advertencia no bloqueante: cliente fiado que superó su límite de
         crédito (ver VentaController::store). La venta ya se registró;
         esto es solo un aviso para el kiosquero. --}}
    @if (session('advertencia'))
        <div class="mb-4 rounded-sm bg-[#fffbea] dark:bg-[#2a2200] border border-[#F5A623] text-[#8a6100] dark:text-[#F5C453] px-4 py-3 text-sm">
            {{ session('advertencia') }}
        </div>
    @endif

    <x-validation-errors />

    {{-- Anular es dueño-only (documento de alcance — corrección de error
         humano, ver VentaController::anular): un empleado ve solo SUS
         ventas (filtradas en VentaController::index, columna "Estado"
         siempre visible) pero no ve la acción, y el controller la bloquea igual
         por EnsureUserIsDueno aunque intente a mano por URL. --}}
    @php
        $esDueno = auth()->user()->esDueno();
    @endphp

    @if ($esDueno)
        <x-confirm-dialog
            id="confirmar-anular-venta-dialog"
            titulo="Anular venta"
            confirmar-label="Sí, anular venta"
            cancelar-label="Cancelar"
        >
            Esta acción revierte el stock de los artículos vendidos y deja de contar la venta en reportes y en el
            saldo del cliente (si era fiada). La venta queda en el historial marcada como anulada — no se borra.

            <label for="motivo-anulacion-venta" class="block mt-3 text-xs opacity-70">Motivo (opcional)</label>
            <input
                type="text"
                id="motivo-anulacion-venta"
                maxlength="255"
                placeholder="Ej: cargada por error"
                class="mt-1 w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-2 py-1 text-sm"
            >
        </x-confirm-dialog>
    @endif

    <div class="overflow-x-auto">
        <table class="w-full text-sm border-collapse">
            <thead>
                <tr class="text-left border-b border-[#19140035] dark:border-[#3E3E3A]">
                    <th class="py-2 px-3">Fecha</th>
                    <th class="py-2 px-3">Medio de pago</th>
                    <th class="py-2 px-3">Cliente</th>
                    <th class="py-2 px-3">Vendedor</th>
                    <th class="py-2 px-3">Total</th>
                    <th class="py-2 px-3">Estado</th>
                    @if ($esDueno)
                        <th class="py-2 px-3"></th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($ventas as $venta)
                    <tr class="border-b border-[#19140035] dark:border-[#3E3E3A] even:bg-[#f5f5f4] dark:even:bg-[#1f1f1d] {{ $venta->estaAnulada() ? 'opacity-50' : '' }}">
                        <td class="py-2 px-3">{{ $venta->created_at->format('d/m/Y H:i') }}</td>
                        <td class="py-2 px-3">{{ $venta->etiquetaMedioPago() }}</td>
                        <td class="py-2 px-3">{{ $venta->cliente?->nombre ?? '—' }}</td>
                        {{-- users es central: nombre resuelto en el controller
                             (User::porIds, withTrashed). --}}
                        <td class="py-2 px-3">{{ $usuarios->get($venta->user_id)?->name ?? '—' }}</td>
                        <td class="py-2 px-3 {{ $venta->estaAnulada() ? 'line-through' : '' }}">
                            {{ number_format((float) $venta->total, 2) }}
                        </td>
                        <td class="py-2 px-3">
                            @if ($venta->estaAnulada())
                                <span
                                    class="rounded-sm bg-[#fff2f2] dark:bg-[#1D0002] text-[#F53003] dark:text-[#FF4433] px-2 py-0.5 text-xs font-medium"
                                    @if ($venta->motivo_anulacion) title="{{ $venta->motivo_anulacion }}" @endif
                                >
                                    Anulada
                                </span>
                                @if ($venta->anulada_por)
                                    <span class="text-xs opacity-70">por {{ $usuarios->get($venta->anulada_por)?->name ?? '—' }}</span>
                                @endif
                            @endif
                            {{-- Offline (ver CLAUDE.md, arquitectura offline):
                                 venta sincronizada desde la cola offline que
                                 dejó stock negativo — dueño y empleado la ven
                                 los dos por igual, es información, no una
                                 acción restringida (ver
                                 VentaController::store). --}}
                            @if ($venta->sincronizada_con_stock_insuficiente)
                                <span
                                    class="rounded-sm bg-[#fffbea] dark:bg-[#2a2200] border border-[#F5A623] text-[#8a6100] dark:text-[#F5C453] px-2 py-0.5 text-xs font-medium"
                                    title="Esta venta se sincronizó desde la cola offline dejando stock negativo. Revisar el stock del artículo."
                                >
                                    ⚠ sincronizada con stock insuficiente
                                </span>
                            @endif
                        </td>
                        @if ($esDueno)
                            <td class="py-2 px-3">
                                @unless ($venta->estaAnulada())
                                    <form method="POST" action="{{ route('ventas.anular', $venta) }}" class="anular-venta-form">
                                        @csrf
                                        <button type="button" class="anular-venta-btn underline text-sm text-[#F53003] dark:text-[#FF4433]">
                                            Anular
                                        </button>
                                    </form>
                                @endunless
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $esDueno ? 7 : 6 }}" class="py-4 text-center text-sm opacity-70">
                            No hay ventas registradas todavía.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($esDueno)
        <script>
            (function () {
                const dialog = document.getElementById('confirmar-anular-venta-dialog');
                const confirmarBtn = document.getElementById('confirmar-anular-venta-dialog-confirmar');
                const cancelarBtn = document.getElementById('confirmar-anular-venta-dialog-cancelar');
                const motivoInput = document.getElementById('motivo-anulacion-venta');

                let formAAnular = null;

                document.querySelectorAll('.anular-venta-btn').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        formAAnular = btn.closest('form');
                        motivoInput.value = '';
                        dialog.showModal();
                    });
                });

                confirmarBtn.addEventListener('click', () => {
                    dialog.close();

                    if (!formAAnular) {
                        return;
                    }

                    let motivoHidden = formAAnular.querySelector('input[name="motivo_anulacion"]');
                    if (!motivoHidden) {
                        motivoHidden = document.createElement('input');
                        motivoHidden.type = 'hidden';
                        motivoHidden.name = 'motivo_anulacion';
                        formAAnular.appendChild(motivoHidden);
                    }
                    motivoHidden.value = motivoInput.value;

                    formAAnular.submit();
                });

                cancelarBtn.addEventListener('click', () => dialog.close());
            })();
        </script>
    @endif
@endsection
