<script setup>
import { Head } from '@inertiajs/vue3';
import PartnerLayout from '../../Layouts/PartnerLayout.vue';
import ListaNotificaciones from '../../Componentes/ListaNotificaciones.vue';

defineProps({
    notificaciones: { type: Object, required: true },
});
</script>

<template>
    <PartnerLayout>
        <Head title="Notificaciones" />

        <ListaNotificaciones :notificaciones="notificaciones" base="/partner" />
    </PartnerLayout>
</template>
