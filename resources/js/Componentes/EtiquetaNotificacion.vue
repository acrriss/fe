<script setup>
import { computed } from 'vue';

const props = defineProps({
    notificacion: { type: Object, required: true },
});

// estado con etiqueta + icono, nunca solo color: una que requiere acción
// sigue sin leer hasta resolverse, y la etiqueta explica por qué
const etiqueta = computed(() => {
    if (props.notificacion.leida) {
        return null;
    }

    return props.notificacion.requiere_accion
        ? { texto: '⚠ Requiere acción', clase: 'bg-amber-100 text-amber-800' }
        : { texto: '● Nueva', clase: 'bg-indigo-100 text-indigo-700' };
});
</script>

<template>
    <span
        v-if="etiqueta"
        class="inline-flex shrink-0 items-center gap-1 rounded-full px-1.5 text-[10px] font-semibold"
        :class="etiqueta.clase"
    >{{ etiqueta.texto }}</span>
</template>
