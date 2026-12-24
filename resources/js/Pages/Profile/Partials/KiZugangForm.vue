<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import ActionSection from '@/Components/ActionSection.vue';
import ConfirmationModal from '@/Components/ConfirmationModal.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

defineProps({
    kiZugang: Object,
});

const zuTrennen = ref(null);
const wirdGetrennt = ref(false);

const trennen = () => {
    router.delete(route('mcp-verbindungen.destroy', zuTrennen.value.client_id), {
        preserveScroll: true,
        onStart: () => (wirdGetrennt.value = true),
        onSuccess: () => (zuTrennen.value = null),
        onFinish: () => (wirdGetrennt.value = false),
    });
};

const datum = (wert) => new Date(wert).toLocaleString('de-DE');
</script>

<template>
    <ActionSection>
        <template #title>
            KI-Zugang
        </template>

        <template #description>
            goods mit Claude oder ChatGPT verbinden.
        </template>

        <template #content>
            <div class="max-w-xl text-sm text-gray-600">
                Freigeschaltet: <span class="font-medium text-gray-900">{{ kiZugang.bezeichnung }}</span>
            </div>

            <div v-if="kiZugang.erlaubt" class="mt-3 max-w-xl text-sm text-gray-600">
                Diese Adresse in Claude oder ChatGPT als eigenen Connector eintragen:
                <code class="mt-1 block break-all rounded-sm bg-gray-100 px-3 py-2 text-gray-900">{{ kiZugang.adresse }}</code>
            </div>

            <div v-else class="mt-3 max-w-xl text-sm text-gray-600">
                Der Zugang wird vom Betreiber freigeschaltet.
            </div>

            <div v-if="kiZugang.verbindungen.length > 0" class="mt-5 space-y-4">
                <div
                    v-for="verbindung in kiZugang.verbindungen"
                    :key="verbindung.client_id"
                    class="flex items-center justify-between"
                >
                    <div>
                        <div class="text-sm text-gray-900">
                            {{ verbindung.name }}
                        </div>
                        <div class="text-xs text-gray-500">
                            Zugang zuletzt erneuert: {{ datum(verbindung.zuletzt_erneuert) }}
                        </div>
                    </div>

                    <button
                        type="button"
                        class="cursor-pointer text-sm text-red-500"
                        @click="zuTrennen = verbindung"
                    >
                        Trennen
                    </button>
                </div>
            </div>

            <ConfirmationModal :show="zuTrennen !== null" @close="zuTrennen = null">
                <template #title>
                    Verbindung trennen
                </template>

                <template #content>
                    {{ zuTrennen?.name }} hat danach keinen Zugriff mehr auf goods.
                </template>

                <template #footer>
                    <SecondaryButton @click="zuTrennen = null">
                        Abbrechen
                    </SecondaryButton>

                    <DangerButton
                        class="ms-3"
                        :class="{ 'opacity-25': wirdGetrennt }"
                        :disabled="wirdGetrennt"
                        @click="trennen"
                    >
                        Trennen
                    </DangerButton>
                </template>
            </ConfirmationModal>
        </template>
    </ActionSection>
</template>
