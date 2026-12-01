<script setup>
import { Head } from '@inertiajs/vue3';
import PanelLayout from '../../Layouts/PanelLayout.vue';
import ListaNotificaciones from '../../Componentes/ListaNotificaciones.vue';

defineProps({
    notificaciones: { type: Object, required: true },
});
</script>

<template>
    <PanelLayout>
        <Head title="Notificaciones" />

        <ListaNotificaciones :notificaciones="notificaciones" base="/panel" />
    </PanelLayout>
</template>
