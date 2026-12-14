<script setup>
import { Link } from '@inertiajs/vue3';
import { computed, onMounted, reactive, ref } from 'vue';
import PetLayout from '../../Layouts/PetLayout.vue';
import PetDevelopmentForm from '../../Modules/Progress/PetDevelopmentForm.vue';
import {
    ProgressApiError,
    ProgressApiResponseError,
    requestProgressApi,
} from '../../Modules/Progress/requestProgressApi.js';

const props = defineProps({
    pet: { type: Object, required: true },
});

const categories = [
    { key: 'milestone', label: 'Marcos', path: 'milestones', dateKey: 'occurred_at' },
    { key: 'development', label: 'Evolução', path: 'development-records', dateKey: 'observed_at' },
];

const recordStates = reactive(Object.fromEntries(
    categories.map(({ key }) => [key, {
        data: [],
        total: null,
        next: null,
        loading: false,
        error: null,
        retryRequest: null,
    }]),
));
const activeCategory = ref('milestone');
const editor = reactive({ open: false, category: 'milestone', record: null });
const formErrors = ref({});
const actionError = ref('');
const saving = ref(false);
const deleting = ref('');

const currentCategory = computed(() => categories.find(({ key }) => key === activeCategory.value));
const currentState = computed(() => recordStates[activeCategory.value]);

function collectionUrl(category) {
    return `/api/pets/${props.pet.id}/${category.path}`;
}

function errorMessage(error) {
    if (error instanceof ProgressApiResponseError) {
        return error.message;
    }

    if (error instanceof ProgressApiError) {
        if (error.status === 401) {
            return 'Sua sessão expirou. Entre novamente para continuar.';
        }

        if (error.status === 403) {
            return 'Este pet está arquivado e permite apenas consultar os registros.';
        }

        if (error.status === 404) {
            return 'Este registro não foi encontrado.';
        }

        if (error.status === 422) {
            return 'Confira os campos destacados e tente novamente.';
        }

        return `O servidor respondeu com erro (HTTP ${error.status}). Tente novamente.`;
    }

    return 'Não foi possível conectar ao servidor. Verifique sua conexão e tente novamente.';
}

async function loadCategory(categoryKey, { url = null, append = false } = {}) {
    const category = categories.find(({ key }) => key === categoryKey);
    const state = recordStates[categoryKey];
    state.loading = true;
    state.error = null;
    state.retryRequest = { url, append };

    try {
        const response = await requestProgressApi(url ?? collectionUrl(category));
        state.data = append ? [...state.data, ...response.data] : response.data;
        state.total = Number.isFinite(response.meta?.total) ? response.meta.total : null;
        state.next = response.links?.next ?? null;
        state.retryRequest = null;
    } catch (error) {
        state.error = errorMessage(error);
    } finally {
        state.loading = false;
    }
}

function openCreate() {
    if (props.pet.archived) {
        return;
    }

    editor.category = activeCategory.value;
    editor.record = null;
    editor.open = true;
    formErrors.value = {};
    actionError.value = '';
}

function openEdit(record) {
    if (props.pet.archived) {
        return;
    }

    editor.category = activeCategory.value;
    editor.record = record;
    editor.open = true;
    formErrors.value = {};
    actionError.value = '';
}

function closeEditor() {
    editor.open = false;
    editor.record = null;
    formErrors.value = {};
    actionError.value = '';
}

async function saveRecord(data) {
    if (props.pet.archived) {
        return;
    }

    saving.value = true;
    formErrors.value = {};
    actionError.value = '';

    const categoryKey = editor.category;
    const category = categories.find(({ key }) => key === categoryKey);
    const baseUrl = collectionUrl(category);
    const url = editor.record ? `${baseUrl}/${editor.record.id}` : baseUrl;

    try {
        await requestProgressApi(url, editor.record ? 'PUT' : 'POST', data);
        closeEditor();
        await loadCategory(categoryKey);
    } catch (error) {
        if (error instanceof ProgressApiError && error.status === 422) {
            formErrors.value = error.validationErrors;
        }

        actionError.value = errorMessage(error);
    } finally {
        saving.value = false;
    }
}

function recordTitle(category, record) {
    if (record.title) {
        return record.title;
    }

    return category.key === 'milestone' ? 'Marco do desenvolvimento' : 'Registro de evolução';
}

function formatDate(value) {
    const [year, month, day] = value.split('-').map(Number);

    return new Intl.DateTimeFormat('pt-BR', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day)));
}

async function deleteRecord(record) {
    if (props.pet.archived) {
        return;
    }

    const category = currentCategory.value;
    const title = recordTitle(category, record);

    if (!window.confirm(`Excluir "${title}"? Esta ação não pode ser desfeita.`)) {
        return;
    }

    const deleteKey = `${category.key}:${record.id}`;
    deleting.value = deleteKey;
    actionError.value = '';

    try {
        await requestProgressApi(`${collectionUrl(category)}/${record.id}`, 'DELETE');
        await loadCategory(category.key);
    } catch (error) {
        actionError.value = errorMessage(error);
    } finally {
        deleting.value = '';
    }
}

function retryCategory(categoryKey) {
    const state = recordStates[categoryKey];

    if (state.retryRequest && !state.loading) {
        loadCategory(categoryKey, state.retryRequest);
    }
}

function loadMore() {
    if (currentState.value.next && !currentState.value.loading) {
        loadCategory(activeCategory.value, { url: currentState.value.next, append: true });
    }
}

function loadAll() {
    categories.forEach(({ key }) => loadCategory(key));
}

onMounted(loadAll);
</script>

<template>
    <PetLayout :title="`Desenvolvimento de ${pet.name}`">
        <section class="rounded-3xl border border-white/80 bg-white/90 p-6 shadow-xl shadow-emerald-900/5 sm:p-9">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-sm font-semibold uppercase tracking-[0.16em] text-emerald-700">Acompanhamento</p>
                    <h1 class="mt-2 text-3xl font-bold tracking-tight">Desenvolvimento de {{ pet.name }}</h1>
                    <p class="mt-2 text-stone-600">Acompanhe marcos e mudanças importantes ao longo do tempo.</p>
                </div>
                <button
                    v-if="!pet.archived && !editor.open"
                    type="button"
                    class="rounded-xl bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800"
                    @click="openCreate"
                >
                    {{ activeCategory === 'milestone' ? 'Adicionar marco' : 'Adicionar evolução' }}
                </button>
            </header>

            <p v-if="pet.archived" role="status" class="mt-6 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                Pet arquivado: os registros estão disponíveis somente para consulta.
            </p>

            <div v-if="editor.open" class="mt-7 rounded-2xl border border-emerald-100 bg-emerald-50/60 p-5 sm:p-6">
                <p class="text-sm font-semibold uppercase tracking-[0.14em] text-emerald-700">
                    {{ editor.record ? 'Atualizar registro' : 'Novo registro' }}
                </p>
                <h2 class="mb-5 mt-1 text-xl font-bold">
                    {{ categories.find(({ key }) => key === editor.category)?.label }}
                </h2>
                <p v-if="actionError" role="alert" class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ actionError }}
                </p>
                <PetDevelopmentForm
                    :key="`${editor.category}:${editor.record?.id ?? 'new'}`"
                    :kind="editor.category"
                    :record="editor.record"
                    :errors="formErrors"
                    :processing="saving"
                    @submit="saveRecord"
                    @cancel="closeEditor"
                />
            </div>

            <nav class="mt-7 flex gap-2 overflow-x-auto pb-2" aria-label="Históricos de desenvolvimento">
                <button
                    v-for="category in categories"
                    :key="category.key"
                    type="button"
                    :aria-pressed="activeCategory === category.key"
                    :class="['shrink-0 rounded-full px-4 py-2 text-sm font-semibold transition', activeCategory === category.key ? 'bg-emerald-700 text-white' : 'border border-stone-300 bg-white text-stone-700 hover:bg-stone-50']"
                    @click="activeCategory = category.key"
                >
                    {{ category.label }}
                    <span class="ml-1 opacity-75">({{ recordStates[category.key].total ?? recordStates[category.key].data.length }})</span>
                </button>
            </nav>

            <p v-if="actionError && !editor.open" role="alert" class="mt-5 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800">
                {{ actionError }}
            </p>
            <div v-if="currentState.error" role="alert" class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800">
                <span>{{ currentState.error }}</span>
                <button type="button" class="font-semibold underline" :disabled="currentState.loading" @click="retryCategory(activeCategory)">
                    Tentar novamente
                </button>
            </div>
            <div v-if="currentState.loading && !currentState.data.length" role="status" class="mt-5 rounded-2xl bg-stone-50 px-5 py-8 text-center text-stone-600">
                Carregando histórico...
            </div>

            <div v-else-if="currentState.data.length" class="mt-5 space-y-3">
                <article
                    v-for="record in currentState.data"
                    :key="record.id"
                    class="rounded-2xl border border-stone-200 bg-white p-4 sm:p-5"
                >
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0">
                            <h2 class="font-semibold text-stone-900">{{ recordTitle(currentCategory, record) }}</h2>
                            <p class="mt-1 text-sm text-stone-500">
                                {{ formatDate(record[currentCategory.dateKey]) }}
                            </p>
                            <p v-if="record.description" class="mt-2 whitespace-pre-wrap text-sm leading-6 text-stone-600">
                                {{ record.description }}
                            </p>
                        </div>
                        <div v-if="!pet.archived" class="flex shrink-0 gap-2">
                            <button
                                type="button"
                                class="rounded-lg border border-stone-300 px-3 py-2 text-sm font-semibold text-stone-700 hover:bg-stone-50"
                                @click="openEdit(record)"
                            >
                                Editar
                            </button>
                            <button
                                type="button"
                                :disabled="deleting === `${activeCategory}:${record.id}`"
                                class="rounded-lg border border-red-200 px-3 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:opacity-60"
                                @click="deleteRecord(record)"
                            >
                                {{ deleting === `${activeCategory}:${record.id}` ? 'Excluindo...' : 'Excluir' }}
                            </button>
                        </div>
                    </div>
                </article>
            </div>

            <div v-else-if="!currentState.error && !currentState.loading && !editor.open" class="mt-5 rounded-2xl bg-emerald-50 px-6 py-10 text-center">
                <p class="text-4xl" aria-hidden="true">{{ activeCategory === 'milestone' ? '🌱' : '🐾' }}</p>
                <h2 class="mt-3 text-xl font-semibold">
                    {{ activeCategory === 'milestone' ? 'Nenhum marco registrado' : 'Nenhuma evolução registrada' }}
                </h2>
                <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-stone-600">
                    {{ activeCategory === 'milestone' ? 'Registre conquistas e momentos importantes do seu pet.' : 'Registre observações sobre o desenvolvimento do seu pet.' }}
                </p>
                <button
                    v-if="!pet.archived"
                    type="button"
                    class="mt-5 rounded-xl bg-emerald-700 px-5 py-3 font-semibold text-white hover:bg-emerald-800"
                    @click="openCreate"
                >
                    Adicionar primeiro registro
                </button>
            </div>

            <div v-if="currentState.next" class="mt-6 text-center">
                <button
                    type="button"
                    :disabled="currentState.loading"
                    class="rounded-xl border border-stone-300 px-5 py-3 text-sm font-semibold text-stone-700 hover:bg-stone-50 disabled:cursor-not-allowed disabled:opacity-60"
                    @click="loadMore"
                >
                    {{ currentState.loading ? 'Carregando...' : 'Carregar mais registros' }}
                </button>
            </div>

            <Link :href="`/pets/${pet.id}`" class="mt-7 inline-flex text-sm font-semibold text-emerald-800 hover:underline">
                ← Voltar para {{ pet.name }}
            </Link>
        </section>
    </PetLayout>
</template>
