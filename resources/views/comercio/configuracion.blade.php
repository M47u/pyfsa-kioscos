@extends('layouts.app')

@section('title', 'Configuración del comercio')

@section('container-class', 'max-w-lg mx-auto')

@section('content')
    <h1 class="text-lg font-medium mb-2">Configuración del comercio</h1>
    <p class="text-sm opacity-70 mb-6">Promos por WhatsApp para tus clientes.</p>

    <x-status-banner />
    <x-validation-errors />

    <form method="POST" action="{{ route('comercio.configuracion.update') }}" class="space-y-3">
        @csrf
        @method('PUT')

        <div>
            <label for="whatsapp_canal_url" class="block text-sm font-medium mb-1">Link de tu canal de WhatsApp (opcional)</label>
            <input
                id="whatsapp_canal_url"
                type="url"
                name="whatsapp_canal_url"
                value="{{ old('whatsapp_canal_url', $canalUrl) }}"
                placeholder="https://whatsapp.com/channel/..."
                class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
            >
            <p class="mt-1 text-xs opacity-70">
                Creá un canal desde WhatsApp (pestaña Novedades) y pegá acá el link. Con él armamos un QR para el mostrador.
            </p>
        </div>

        <button
            type="submit"
            class="w-full rounded-sm bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A] px-5 py-2 text-sm font-medium"
        >
            Guardar
        </button>
    </form>

    @if (filled($canalUrl))
        <div class="mt-6 rounded-sm border border-[#19140035] dark:border-[#3E3E3A] px-4 py-3 text-sm">
            <p class="mb-2">Ya podés imprimir el afiche con el QR para el mostrador.</p>
            <a href="{{ route('comercio.whatsapp-qr') }}" class="underline font-medium">Ver e imprimir el QR</a>
        </div>
    @endif
@endsection
