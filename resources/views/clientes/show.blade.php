@extends('layouts.app')

@section('title', $cliente->nombre)

@section('body-class', 'p-6')
@section('container-class', 'max-w-2xl mx-auto')

@section('content')
    <div class="flex items-center justify-between mb-6">
        <h1 class="text-lg font-medium">{{ $cliente->nombre }}</h1>
        <div class="flex items-center gap-4">
            @if (auth()->user()->esDueno())
                <a href="{{ route('clientes.edit', $cliente) }}" class="text-sm underline">Editar</a>
            @endif
            <a href="{{ route('clientes.index') }}" class="text-sm underline">Volver a clientes</a>
        </div>
    </div>

    <x-status-banner />
    <x-validation-errors />

    {{-- Offline (ver CLAUDE.md, arquitectura offline y resources/js/offline.js):
         mismo criterio que ventas/create.blade.php para el form de
         "Registrar pago" — éxito / guardado localmente / error, sin
         navegar a ningún lado. --}}
    <div id="pago-feedback" hidden class="mb-4 rounded-sm border px-4 py-3 text-sm"></div>

    {{-- $saldo se calcula UNA sola vez y se pasa a superaLimite() en
         las dos veces que se usa más abajo, en vez de dejar que cada
         llamada recalcule saldo() desde cero (mismo bug ya arreglado
         en productos/index, ver Cliente::superaLimite()). --}}
    @php
        $saldo = $cliente->saldo();
        $superaLimite = $cliente->superaLimite($saldo);
        $esDueno = auth()->user()->esDueno();
    @endphp

    {{-- Datos del cliente + alerta visual si superó su límite de
         crédito (avisa, no bloquea — ver VentaController::store). --}}
    <div class="mb-6 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] p-4">
        <dl class="grid grid-cols-2 gap-y-2 text-sm">
            <dt class="opacity-70">Teléfono</dt>
            <dd>{{ $cliente->telefono ?? '—' }}</dd>

            <dt class="opacity-70">Límite de crédito</dt>
            <dd>{{ number_format((float) $cliente->limite_credito, 2) }}</dd>

            <dt class="opacity-70">Saldo actual</dt>
            <dd class="{{ $superaLimite ? 'text-[#F53003] dark:text-[#FF4433] font-medium' : '' }}">
                {{ number_format($saldo, 2) }}
            </dd>
        </dl>

        @if ($superaLimite)
            <div class="mt-3 rounded-sm bg-[#fff2f2] dark:bg-[#1D0002] border border-[#F53003] text-[#F53003] dark:text-[#FF4433] px-3 py-2 text-sm">
                Este cliente superó su límite de crédito.
            </div>
        @endif
    </div>

    {{-- Registrar un pago nuevo, mismo patrón visual que "Reponer" en
         productos/index.blade.php. El botón ya no manda el form directo:
         abre el modal de confirmación de abajo, que muestra el monto
         tipeado antes de mandarlo — un pago mal tipeado (un 0 de más) no
         se puede deshacer con un "Volver atrás" del navegador. --}}
    <div class="mb-6 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] p-4">
        <h2 class="text-sm font-medium mb-3">Registrar pago</h2>
        <form id="pago-form" method="POST" action="{{ route('clientes.pagos.store', $cliente) }}" class="flex gap-2">
            @csrf
            <input
                type="number"
                id="monto"
                name="monto"
                step="0.01"
                min="0.01"
                placeholder="Monto"
                required
                class="flex-1 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
            >
            <button
                type="button"
                id="abrir-confirmar-pago"
                class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-4 py-2 text-sm font-medium"
            >
                Registrar pago
            </button>
        </form>
    </div>

    <x-confirm-dialog
        id="confirmar-pago-dialog"
        titulo="Confirmar pago"
        confirmar-label="Sí, registrar pago"
        cancelar-label="Cancelar"
    >
        Vas a registrar un pago de <strong>$<span id="monto-a-confirmar">0.00</span></strong>
        para <strong>{{ $cliente->nombre }}</strong>. Esta acción no se puede deshacer.
    </x-confirm-dialog>

    {{-- Anular un pago es dueño-only (documento de alcance — corrección de
         error humano, ver ClienteController::anularPago). Solo los pagos
         tienen acción de anular en esta vista — anular una venta fiada se
         hace desde ventas/index.blade.php. --}}
    @if ($esDueno)
        <x-confirm-dialog
            id="confirmar-anular-pago-dialog"
            titulo="Anular pago"
            confirmar-label="Sí, anular pago"
            cancelar-label="Cancelar"
        >
            Esta acción hace que el pago vuelva a sumar al saldo de {{ $cliente->nombre }} (deja de restarlo). El
            pago queda en el historial marcado como anulado — no se borra.

            <label for="motivo-anulacion-pago" class="block mt-3 text-xs opacity-70">Motivo (opcional)</label>
            <input
                type="text"
                id="motivo-anulacion-pago"
                maxlength="255"
                placeholder="Ej: monto mal tipeado"
                class="mt-1 w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-2 py-1 text-sm"
            >
        </x-confirm-dialog>
    @endif

    {{-- Historial cronológico: ventas fiadas y pagos mezclados (ver
         ClienteController::show), más reciente primero. Una venta o pago
         anulado NO se esconde (auditoría), solo se marca visualmente y deja
         de contar para $saldo (ver Cliente::saldo()). --}}
    <div class="overflow-x-auto">
        <table class="w-full text-sm border-collapse">
            <thead>
                <tr class="text-left border-b border-[#19140035] dark:border-[#3E3E3A]">
                    <th class="py-2 px-3">Fecha</th>
                    <th class="py-2 px-3">Tipo</th>
                    <th class="py-2 px-3">Monto</th>
                    <th class="py-2 px-3">Registró</th>
                    @if ($esDueno)
                        <th class="py-2 px-3"></th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($movimientos as $movimiento)
                    <tr class="border-b border-[#19140035] dark:border-[#3E3E3A] even:bg-[#f5f5f4] dark:even:bg-[#1f1f1d] {{ ($movimiento['anulado'] ?? false) ? 'opacity-50' : '' }}">
                        <td class="py-2 px-3">{{ $movimiento['fecha']->format('d/m/Y H:i') }}</td>
                        <td class="py-2 px-3">
                            @if ($movimiento['tipo'] === 'venta')
                                Venta fiada
                            @else
                                Pago
                            @endif
                            @if ($movimiento['anulado'] ?? false)
                                <span class="ml-1 rounded-sm bg-[#fff2f2] dark:bg-[#1D0002] text-[#F53003] dark:text-[#FF4433] px-1.5 py-0.5 text-xs font-medium">
                                    Anulado
                                </span>
                                @if ($movimiento['anulado_por'] ?? null)
                                    <span class="text-xs opacity-70">por {{ $usuarios->get($movimiento['anulado_por'])?->name ?? '—' }}</span>
                                @endif
                            @endif
                        </td>
                        <td class="py-2 px-3 {{ ($movimiento['anulado'] ?? false) ? 'line-through' : '' }} {{ $movimiento['tipo'] === 'venta' ? 'text-[#F53003] dark:text-[#FF4433]' : 'text-[#0a7d1e] dark:text-[#44FF66]' }}">
                            {{ $movimiento['tipo'] === 'venta' ? '+' : '-' }}{{ number_format($movimiento['monto'], 2) }}
                        </td>
                        {{-- users es central: nombre resuelto en el controller
                             (User::porIds, withTrashed). --}}
                        <td class="py-2 px-3">{{ $usuarios->get($movimiento['user_id'])?->name ?? '—' }}</td>
                        @if ($esDueno)
                            <td class="py-2 px-3">
                                @if ($movimiento['tipo'] === 'pago' && ! ($movimiento['anulado'] ?? false))
                                    <form method="POST" action="{{ route('clientes.pagos.anular', $movimiento['id']) }}" class="anular-pago-form">
                                        @csrf
                                        <button type="button" class="anular-pago-btn underline text-sm text-[#F53003] dark:text-[#FF4433]">
                                            Anular
                                        </button>
                                    </form>
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $esDueno ? 5 : 4 }}" class="py-4 text-center text-sm opacity-70">
                            Este cliente todavía no tiene movimientos de cuenta corriente.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <script>
        (function () {
            const pagoForm = document.getElementById('pago-form');
            const pagoFeedback = document.getElementById('pago-feedback');
            const montoInput = document.getElementById('monto');
            const abrirConfirmarBtn = document.getElementById('abrir-confirmar-pago');
            const dialog = document.getElementById('confirmar-pago-dialog');
            const montoConfirmarSpan = document.getElementById('monto-a-confirmar');
            const confirmarBtn = document.getElementById('confirmar-pago-dialog-confirmar');
            const cancelarBtn = document.getElementById('confirmar-pago-dialog-cancelar');

            const CLASES_FEEDBACK = {
                exito: 'bg-[#f0fff2] dark:bg-[#00220a] border-[#03F53B] text-[#0a7d1e] dark:text-[#44FF66]',
                advertencia: 'bg-[#fffbea] dark:bg-[#2a2200] border-[#F5A623] text-[#8a6100] dark:text-[#F5C453]',
                error: 'bg-[#fff2f2] dark:bg-[#1D0002] border-[#F53003] text-[#F53003] dark:text-[#FF4433]',
            };

            function mostrarFeedback(tipo, mensaje) {
                pagoFeedback.className = `mb-4 rounded-sm border px-4 py-3 text-sm ${CLASES_FEEDBACK[tipo]}`;
                pagoFeedback.textContent = mensaje;
                pagoFeedback.hidden = false;
            }

            abrirConfirmarBtn.addEventListener('click', () => {
                // El botón ya no es type="submit", así que la validación
                // nativa del input (required, min, step) no dispara sola
                // al hacer click — la pedimos a mano antes de abrir el modal,
                // para no confirmar un monto vacío o inválido.
                if (!pagoForm.reportValidity()) {
                    return;
                }

                montoConfirmarSpan.textContent = parseFloat(montoInput.value).toFixed(2);
                dialog.showModal();
            });

            // Offline (ver CLAUDE.md, arquitectura offline y
            // resources/js/offline.js): antes de esto confirmar disparaba un
            // POST nativo (pagoForm.submit()) — ahora se intenta un fetch
            // primero y, si falla por falta de conexión, se encola el pago
            // en IndexedDB en vez de perderlo.
            confirmarBtn.addEventListener('click', async () => {
                dialog.close();
                pagoFeedback.hidden = true;

                const resultado = await window.offlineSync.enviarOEncolar(pagoForm, 'pago');

                if (resultado.estado === 'enviada') {
                    mostrarFeedback('exito', 'Pago registrado correctamente.');
                    // Recarga para reflejar el saldo y el historial ya
                    // actualizados — el mensaje de arriba se alcanza a ver
                    // un instante antes de refrescar.
                    window.setTimeout(() => window.location.reload(), 700);
                    return;
                }

                if (resultado.estado === 'encolada') {
                    mostrarFeedback('advertencia', 'Pago guardado localmente, se va a sincronizar solo cuando vuelva la conexión.');
                    montoInput.value = '';
                    const uuidInput = pagoForm.querySelector('input[name="uuid_dispositivo"]');
                    if (uuidInput) {
                        uuidInput.remove();
                    }
                    return;
                }

                // 'error': el servidor respondió pero rechazó el pago (no es
                // un problema de conectividad).
                let mensaje = 'No se pudo registrar el pago.';
                try {
                    const cuerpo = await resultado.response.json();
                    if (cuerpo && cuerpo.errors) {
                        mensaje = Object.values(cuerpo.errors).flat().join(' ');
                    }
                } catch (error) {
                    // La respuesta no era JSON: nos quedamos con el mensaje genérico.
                }

                mostrarFeedback('error', mensaje);
            });

            cancelarBtn.addEventListener('click', () => dialog.close());
        })();

        @if ($esDueno)
            (function () {
                const dialog = document.getElementById('confirmar-anular-pago-dialog');
                const confirmarBtn = document.getElementById('confirmar-anular-pago-dialog-confirmar');
                const cancelarBtn = document.getElementById('confirmar-anular-pago-dialog-cancelar');
                const motivoInput = document.getElementById('motivo-anulacion-pago');

                let formAAnular = null;

                document.querySelectorAll('.anular-pago-btn').forEach((btn) => {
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
        @endif
    </script>
@endsection
