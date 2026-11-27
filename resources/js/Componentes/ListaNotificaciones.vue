<script setup>
import { Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';

// listado de notificaciones paginado; `base` es la ruta del panel en el
// que se muestra: '/panel' o '/partner'
const props = defineProps({
    notificaciones: { type: Object, required: true },
    base: { type: String, required: true },
});

const hayNoLeidas = computed(() => props.notificaciones.data.some((notificacion) => !notificacion.leida));

const abrirNotificacion = (notificacion) => router.post(`${props.base}/notificaciones/${notificacion.id}/abrir`);

const marcarTodasLeidas = () => router.post(`${props.base}/notificaciones/leer`, {}, { preserveScroll: true });
</script>

<template>
    <div>
        <div class="mb-6 flex items-center justify-between">
            <h1 class="text-lg font-semibold text-gray-900">Notificaciones</h1>
            <button
                v-if="hayNoLeidas"
                type="button"
                class="rounded-md border border-gray-300 px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-50"
                @click="marcarTodasLeidas"
            >
                Marcar todas como leídas
            </button>
        </div>

        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white">
            <ul v-if="notificaciones.data.length" class="divide-y divide-gray-100">
                <li v-for="notificacion in notificaciones.data" :key="notificacion.id">
                    <button
                        type="button"
                        class="flex w-full items-start justify-between gap-4 px-6 py-4 text-left hover:bg-gray-50"
                        :class="notificacion.leida ? '' : 'bg-indigo-50/50'"
                        @click="abrirNotificacion(notificacion)"
                    >
                        <div>
                            <p class="flex items-center gap-2 text-sm font-medium text-gray-900">
                                <span
                                    v-if="!notificacion.leida"
                                    class="inline-flex items-center gap-1 rounded-full bg-indigo-100 px-1.5 text-[10px] font-semibold text-indigo-700"
                                >● Nueva</span>
                                {{ notificacion.titulo }}
                            </p>
                            <p class="mt-0.5 text-sm text-gray-600">{{ notificacion.mensaje }}</p>
                        </div>
                        <p class="shrink-0 text-xs text-gray-400">{{ notificacion.creada_en }}</p>
                    </button>
                </li>
            </ul>
            <p v-else class="px-6 py-10 text-center text-sm text-gray-500">No tienes notificaciones.</p>
        </div>

        <nav v-if="notificaciones.last_page > 1" class="mt-4 flex justify-center gap-1" aria-label="Paginación">
            <template v-for="enlace in notificaciones.links" :key="enlace.label">
                <Link
                    v-if="enlace.url"
                    :href="enlace.url"
                    class="rounded-md px-3 py-1.5 text-sm"
                    :class="enlace.active ? 'bg-indigo-600 text-white' : 'text-gray-600 hover:bg-gray-100'"
                    v-html="enlace.label"
                />
                <span v-else class="px-3 py-1.5 text-sm text-gray-300" v-html="enlace.label" />
            </template>
        </nav>
    </div>
</template>
