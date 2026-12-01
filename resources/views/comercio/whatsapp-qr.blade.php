@extends('layouts.app')

@section('title', 'QR del canal de WhatsApp')

@section('container-class', 'max-w-md mx-auto')

@section('content')
    {{-- Al imprimir solo sale el afiche (#afiche-qr): se esconden el nav, el
         botón de modo nocturno y los controles de pantalla. El afiche fuerza
         colores claros para que salga igual aunque esté activo el modo nocturno. --}}
    <style>
        @media print {
            nav, #theme-toggle, .no-imprimir { display: none !important; }
            body { background: #fff !important; min-height: 0 !important; }
            #afiche-qr { border: 0 !important; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>

    <div class="no-imprimir mb-4 flex items-center justify-between text-sm">
        <a href="{{ route('comercio.configuracion.edit') }}" class="underline">Volver a la configuración</a>
        <button type="button" onclick="window.print()" class="rounded-sm bg-[#1b1b18] dark:bg-[#eeeeec] text-white dark:text-[#1C1C1A] px-4 py-2 font-medium">
            Imprimir
        </button>
    </div>

    <div id="afiche-qr" class="bg-white text-black rounded-sm border border-[#19140035] p-8 text-center">
        <h1 class="text-2xl font-semibold mb-2">{{ $comercioNombre }}</h1>
        <p class="text-lg mb-6">Seguinos en WhatsApp y enterate de las promos</p>

        <div class="mx-auto w-full max-w-xs [&>svg]:w-full [&>svg]:h-auto">
            {!! $svg !!}
        </div>

        <p class="mt-4 text-xs break-all opacity-60">{{ $canalUrl }}</p>
    </div>
@endsection
