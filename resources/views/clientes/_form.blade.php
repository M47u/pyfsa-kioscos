@csrf

<div>
    <label for="nombre" class="block text-sm font-medium mb-1">Nombre</label>
    <input
        id="nombre"
        type="text"
        name="nombre"
        value="{{ old('nombre', $cliente->nombre) }}"
        required
        autofocus
        class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
    >
</div>

<div>
    <label for="telefono" class="block text-sm font-medium mb-1">Teléfono</label>
    <input
        id="telefono"
        type="text"
        name="telefono"
        value="{{ old('telefono', $cliente->telefono) }}"
        class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
    >
</div>

<div>
    <label class="flex items-center gap-2 text-sm">
        <input
            type="checkbox"
            name="acepta_promociones_whatsapp"
            value="1"
            @checked(old('acepta_promociones_whatsapp', $cliente->acepta_promociones_whatsapp))
        >
        Acepta recibir promociones por WhatsApp
    </label>
    <p class="mt-1 text-xs opacity-70">Preguntale antes de tildarlo: se usa el teléfono de arriba.</p>
</div>

{{-- Solo el dueño fija el límite de crédito (ClienteController::store lo fuerza a 0 para un empleado). --}}
@if (auth()->user()->esDueno())
    <div>
        <label for="limite_credito" class="block text-sm font-medium mb-1">Límite de crédito</label>
        <input
            id="limite_credito"
            type="number"
            step="0.01"
            min="0"
            name="limite_credito"
            value="{{ old('limite_credito', $cliente->limite_credito ?? 0) }}"
            class="w-full rounded-sm border border-[#19140035] dark:border-[#3E3E3A] bg-white dark:bg-[#161615] text-[#1b1b18] dark:text-[#EDEDEC] px-3 py-2 text-sm"
        >
    </div>
@endif
