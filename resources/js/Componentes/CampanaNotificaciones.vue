<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import EtiquetaNotificacion from './EtiquetaNotificacion.vue';

const INTERVALO_CONSULTA_MS = 60_000;

// ruta base del panel en el que vive la campana: '/panel' o '/partner'
const props = defineProps({
    base: { type: String, required: true },
});

const page = usePage();
const campana = computed(() => page.props.campana);
const noLeidas = computed(() => campana.value?.no_leidas ?? 0);
// las que requieren acción no se marcan con "Marcar todas": se apagan al
// resolverse
const marcables = computed(() => noLeidas.value - (campana.value?.requieren_accion ?? 0));
const recientes = computed(() => campana.value?.recientes ?? []);

const abierta = ref(false);

// Consulta periódica: un endpoint JSON propio (no un partial reload, que
// volvería a ejecutar el controller de la página) y solo con la pestaña
// visible. Si falla (sesión vencida, red), se ignora: la campana se
// actualiza igual en la próxima navegación.
const consultarCampana = async () => {
    try {
        const respuesta = await fetch(`${props.base}/notificaciones/campana`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });

        if (respuesta.ok) {
            router.replaceProp('campana', await respuesta.json());
        }
    } catch {
        // sin conexión: se reintenta en el siguiente intervalo
    }
};

let intervalo = null;

const alCambiarVisibilidad = () => {
    if (document.visibilityState === 'visible') {
        consultarCampana();
    }
};

onMounted(() => {
    intervalo = setInterval(() => {
        if (document.visibilityState === 'visible') {
            consultarCampana();
        }
    }, INTERVALO_CONSULTA_MS);
    document.addEventListener('visibilitychange', alCambiarVisibilidad);
});

onUnmounted(() => {
    clearInterval(intervalo);
    document.removeEventListener('visibilitychange', alCambiarVisibilidad);
});

const cerrar = () => {
    abierta.value = false;
};

// abrir la marca leída en el servidor y redirige a su destino
const abrirNotificacion = (notificacion) => {
    cerrar();
    router.post(`${props.base}/notificaciones/${notificacion.id}/abrir`);
};

const marcarTodasLeidas = () => router.post(`${props.base}/notificaciones/leer`, {}, { preserveScroll: true });
</script>

<template>
    <div class="relative">
        <button
            type="button"
            class="relative rounded-md p-1.5 text-gray-500 hover:bg-gray-50 hover:text-gray-900"
            :aria-label="noLeidas ? `Notificaciones: ${noLeidas} sin leer` : 'Notificaciones'"
            :aria-expanded="abierta"
            @click="abierta = !abierta"
        >
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0"
                />
            </svg>
            <span
                v-if="noLeidas"
                class="absolute -right-1 -top-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-semibold text-white"
                aria-hidden="true"
            >
                {{ noLeidas > 9 ? '9+' : noLeidas }}
            </span>
        </button>

        <template v-if="abierta">
            <!-- clic fuera del desplegable: lo cierra -->
            <button type="button" class="fixed inset-0 z-10 cursor-default" aria-label="Cerrar notificaciones" @click="cerrar" />

            <div class="absolute right-0 z-20 mt-2 w-80 rounded-lg border border-gray-200 bg-white shadow-lg">
                <div class="flex items-center justify-between border-b border-gray-100 px-4 py-2">
                    <p class="text-sm font-semibold text-gray-900">Notificaciones</p>
                    <button
                        v-if="marcables > 0"
                        type="button"
                        class="text-xs text-indigo-700 hover:underline"
                        @click="marcarTodasLeidas"
                    >
                        Marcar todas como leídas
                    </button>
                </div>

                <ul v-if="recientes.length" class="max-h-96 divide-y divide-gray-100 overflow-y-auto">
                    <li v-for="notificacion in recientes" :key="notificacion.id">
                        <button
                            type="button"
                            class="block w-full px-4 py-3 text-left hover:bg-gray-50"
                            :class="notificacion.leida ? '' : (notificacion.requiere_accion ? 'bg-amber-50/60' : 'bg-indigo-50/50')"
                            @click="abrirNotificacion(notificacion)"
                        >
                            <p class="flex items-center gap-2 text-sm font-medium text-gray-900">
                                <EtiquetaNotificacion :notificacion="notificacion" />
                                {{ notificacion.titulo }}
                            </p>
                            <p class="mt-0.5 text-xs text-gray-600">{{ notificacion.mensaje }}</p>
                            <p class="mt-1 text-[11px] text-gray-400">{{ notificacion.creada_en }}</p>
                        </button>
                    </li>
                </ul>
                <p v-else class="px-4 py-6 text-center text-sm text-gray-500">No tienes notificaciones.</p>

                <Link
                    :href="`${base}/notificaciones`"
                    class="block border-t border-gray-100 px-4 py-2 text-center text-xs font-medium text-indigo-700 hover:bg-gray-50"
                    @click="cerrar"
                >
                    Ver todas
                </Link>
            </div>
        </template>
    </div>
</template>
