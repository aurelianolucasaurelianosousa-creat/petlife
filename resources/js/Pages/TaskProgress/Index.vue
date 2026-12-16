<script setup>
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import PetLayout from '../../Layouts/PetLayout.vue';

const props = defineProps({
    pets: { type: Array, required: true },
    filters: { type: Object, required: true },
    timezone: { type: String, required: true },
});

const initialFilters = { ...props.filters };
const filterForm = reactive({ ...props.filters });
const metrics = ref(null);
const history = ref([]);
const nextPageUrl = ref(null);
const loading = ref(false);
const loadingMore = ref(false);
const loaded = ref(false);
const error = ref('');
const retryRequest = ref({ url: null, append: false });
let removeNavigateListener = null;

class ApiError extends Error {
    constructor(message, status) {
        super(message);
        this.status = status;
    }
}

class ApiResponseError extends Error {}

function progressUrl() {
    const params = new URLSearchParams({
        from: filterForm.from,
        to: filterForm.to,
    });

    if (filterForm.pet_id) {
        params.set('pet_id', filterForm.pet_id);
    }

    return `/api/task-progress?${params.toString()}`;
}

async function requestApi(url) {
    const response = await fetch(new URL(url, window.location.origin), {
        method: 'GET',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    let payload;

    try {
        payload = await response.json();
    } catch {
        if (!response.ok) {
            throw new ApiError('Não foi possível carregar o progresso.', response.status);
        }

        throw new ApiResponseError('O servidor retornou uma resposta inválida. Tente novamente.');
    }

    if (!response.ok) {
        const message = typeof payload?.message === 'string'
            ? payload.message
            : 'Não foi possível carregar o progresso.';

        throw new ApiError(message, response.status);
    }

    if (
        !payload
        || typeof payload !== 'object'
        || !payload.metrics
        || typeof payload.metrics !== 'object'
        || Array.isArray(payload.metrics)
        || !Array.isArray(payload.history?.data)
    ) {
        throw new ApiResponseError('O servidor retornou dados incompletos. Tente novamente.');
    }

    return payload;
}

function errorMessage(requestError) {
    if (requestError instanceof ApiResponseError) {
        return requestError.message;
    }

    if (requestError instanceof ApiError) {
        if (requestError.status === 401) {
            return 'Sua sessão expirou. Entre novamente para continuar.';
        }

        if (requestError.status === 403) {
            return 'Você não tem autorização para consultar este progresso.';
        }

        if (requestError.status === 422) {
            return 'Confira o período selecionado e tente novamente.';
        }

        if (requestError.status === 404) {
            return 'O progresso solicitado não foi encontrado.';
        }

        return `O servidor respondeu com erro (HTTP ${requestError.status}). Tente novamente.`;
    }

    return 'Não foi possível conectar ao servidor. Verifique sua conexão e tente novamente.';
}

async function loadProgress({ url = null, append = false } = {}) {
    if (loading.value || loadingMore.value) {
        return;
    }

    const requestUrl = url ?? progressUrl();
    error.value = '';
    retryRequest.value = { url: requestUrl, append };

    if (append) {
        loadingMore.value = true;
    } else {
        loading.value = true;
    }

    try {
        const payload = await requestApi(requestUrl);
        metrics.value = payload.metrics;
        history.value = append
            ? [...history.value, ...payload.history.data]
            : payload.history.data;
        nextPageUrl.value = payload.history.links?.next ?? payload.history.next_page_url ?? null;
        loaded.value = true;
    } catch (requestError) {
        error.value = errorMessage(requestError);
    } finally {
        loading.value = false;
        loadingMore.value = false;
    }
}

function applyFilters() {
    history.value = [];
    metrics.value = null;
    nextPageUrl.value = null;
    loaded.value = false;
    loadProgress();
}

function clearFilters() {
    Object.assign(filterForm, initialFilters);
    applyFilters();
}

function retry() {
    loadProgress(retryRequest.value);
}

function loadMore() {
    if (nextPageUrl.value) {
        loadProgress({ url: nextPageUrl.value, append: true });
    }
}

function refreshProgressOnFocus() {
    loadProgress();
}

function refreshProgressOnNavigate(event) {
    const url = new URL(event.detail.page.url, window.location.origin);

    if (url.pathname === '/task-progress') {
        loadProgress();
    }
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

function formatTimestamp(value) {
    return new Intl.DateTimeFormat('pt-BR', {
        dateStyle: 'short',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(value));
}

function taskDate(task) {
    if (task.status === 'completed' && task.event_at) {
        return `Concluída em ${formatTimestamp(task.event_at)}`;
    }

    if (task.status === 'canceled' && task.event_at) {
        return `Cancelada em ${formatTimestamp(task.event_at)}`;
    }

    const time = task.scheduled_time ? ` às ${task.scheduled_time}` : '';

    return `Prevista para ${formatDate(task.scheduled_date)}${time}`;
}

function statusLabel(status) {
    return {
        completed: 'Concluída',
        pending: 'Pendente',
        canceled: 'Cancelada',
    }[status] ?? status;
}

function statusClasses(status) {
    return {
        completed: 'bg-emerald-100 text-emerald-800',
        pending: 'bg-amber-100 text-amber-900',
        canceled: 'bg-stone-100 text-stone-600',
    }[status] ?? 'bg-stone-100 text-stone-700';
}

function formatRate(value) {
    if (value === null || value === undefined) {
        return '—';
    }

    return new Intl.NumberFormat('pt-BR', {
        style: 'percent',
        maximumFractionDigits: 1,
    }).format(value);
}

onMounted(() => {
    loadProgress();
    removeNavigateListener = router.on('navigate', refreshProgressOnNavigate);
    window.addEventListener('focus', refreshProgressOnFocus);
});

onBeforeUnmount(() => {
    removeNavigateListener?.();
    window.removeEventListener('focus', refreshProgressOnFocus);
});
</script>

<template>
    <PetLayout title="Progresso das tarefas">
        <section class="rounded-3xl border border-white/80 bg-white/90 p-6 shadow-xl shadow-emerald-900/5 sm:p-9">
            <header>
                <p class="text-sm font-semibold uppercase tracking-[0.16em] text-emerald-700">Acompanhamento</p>
                <h1 class="mt-2 text-3xl font-bold tracking-tight">Progresso das tarefas</h1>
                <p class="mt-2 text-stone-600">Acompanhe os cuidados realizados e as próximas tarefas dos seus pets.</p>
            </header>

            <form class="mt-7 grid gap-3 rounded-2xl bg-stone-50 p-4 sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="applyFilters">
                <label for="progress-from" class="text-sm font-medium">
                    De
                    <input
                        id="progress-from"
                        v-model="filterForm.from"
                        type="date"
                        required
                        class="mt-1.5 w-full rounded-lg border border-stone-300 bg-white px-3 py-2.5 font-normal"
                    >
                </label>
                <label for="progress-to" class="text-sm font-medium">
                    Até
                    <input
                        id="progress-to"
                        v-model="filterForm.to"
                        type="date"
                        required
                        class="mt-1.5 w-full rounded-lg border border-stone-300 bg-white px-3 py-2.5 font-normal"
                    >
                </label>
                <p class="text-sm text-stone-600 sm:col-span-2 lg:col-span-4">
                    O período usa a data de conclusão ou cancelamento das tarefas resolvidas e a data agendada das pendentes.
                    Pendências vencidas antes do início aparecem se o período inclui hoje.
                    Se não houver timestamp de resolução, usa a data agendada.
                </p>
                <label for="progress-pet" class="text-sm font-medium">
                    Pet
                    <select
                        id="progress-pet"
                        v-model="filterForm.pet_id"
                        class="mt-1.5 w-full rounded-lg border border-stone-300 bg-white px-3 py-2.5 font-normal"
                    >
                        <option value="">Todos os pets</option>
                        <option v-for="pet in pets" :key="pet.id" :value="String(pet.id)">
                            {{ pet.name }}{{ pet.archived ? ' (arquivado)' : '' }}
                        </option>
                    </select>
                </label>
                <div class="flex items-end gap-2">
                    <button
                        type="submit"
                        :disabled="loading || loadingMore"
                        class="rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        Filtrar
                    </button>
                    <button
                        type="button"
                        :disabled="loading || loadingMore"
                        class="rounded-lg border border-stone-300 px-4 py-2.5 text-sm font-semibold text-stone-700 hover:bg-white disabled:cursor-not-allowed disabled:opacity-60"
                        @click="clearFilters"
                    >
                        Limpar
                    </button>
                </div>
            </form>

            <p v-if="loading && loaded" role="status" class="mt-4 text-sm text-stone-600">
                Atualizando progresso...
            </p>

            <div v-if="error" role="alert" class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800">
                <span>{{ error }}</span>
                <button type="button" class="font-semibold underline" :disabled="loading || loadingMore" @click="retry">
                    Tentar novamente
                </button>
            </div>

            <div v-if="loading && !loaded" role="status" class="mt-7 rounded-2xl bg-stone-50 px-5 py-8 text-center text-stone-600">
                Carregando progresso...
            </div>

            <template v-else-if="metrics">
                <section class="mt-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Indicadores de tarefas">
                    <article class="rounded-2xl border border-emerald-100 bg-emerald-50 p-4 sm:p-5">
                        <p class="text-sm font-semibold text-emerald-800">Concluídas</p>
                        <p class="mt-2 text-3xl font-bold text-emerald-950">{{ metrics.completed }}</p>
                    </article>
                    <article class="rounded-2xl border border-amber-100 bg-amber-50 p-4 sm:p-5">
                        <p class="text-sm font-semibold text-amber-900">Pendentes</p>
                        <p class="mt-2 text-3xl font-bold text-amber-950">{{ metrics.pending }}</p>
                    </article>
                    <article class="rounded-2xl border border-red-100 bg-red-50 p-4 sm:p-5">
                        <p class="text-sm font-semibold text-red-800">Atrasadas</p>
                        <p class="mt-2 text-3xl font-bold text-red-950">{{ metrics.overdue }}</p>
                    </article>
                    <article class="rounded-2xl border border-stone-200 bg-stone-50 p-4 sm:p-5">
                        <p class="text-sm font-semibold text-stone-700">Canceladas</p>
                        <p class="mt-2 text-3xl font-bold text-stone-900">{{ metrics.canceled }}</p>
                    </article>
                </section>

                <section class="mt-4 flex flex-wrap items-center justify-between gap-4 rounded-2xl bg-emerald-800 p-5 text-white sm:p-6" aria-label="Taxa de conclusão">
                    <div>
                        <p class="text-sm font-semibold uppercase tracking-wide text-emerald-100">Taxa de conclusão</p>
                        <p class="mt-1 text-sm text-emerald-100">
                            Concluídas ÷ (concluídas + canceladas); pendentes e atrasadas ficam fora.
                        </p>
                    </div>
                    <p class="text-4xl font-bold">{{ formatRate(metrics.completion_rate) }}</p>
                </section>

                <section class="mt-8" aria-labelledby="task-history-heading">
                    <div class="flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold uppercase tracking-wide text-emerald-700">Atividade</p>
                            <h2 id="task-history-heading" class="mt-1 text-2xl font-bold">Histórico de tarefas</h2>
                        </div>
                        <p class="text-sm text-stone-500">Mais recentes primeiro</p>
                    </div>

                    <div v-if="history.length" class="mt-5 space-y-3">
                        <article
                            v-for="task in history"
                            :key="task.id"
                            class="rounded-2xl border border-stone-200 bg-white p-4 sm:p-5"
                        >
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <h3 class="font-semibold text-stone-900">{{ task.title }}</h3>
                                    <p class="mt-1 text-sm text-stone-600">
                                        {{ task.pet_name }}
                                        <span v-if="task.pet_archived" class="font-medium text-amber-700">(arquivado)</span>
                                        · {{ taskDate(task) }}
                                    </p>
                                    <p v-if="task.series_frequency && task.occurrence_number" class="mt-1 text-xs text-stone-500">
                                        Ocorrência {{ task.occurrence_number }} · {{ task.series_frequency }}
                                    </p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <span :class="['rounded-full px-2.5 py-1 text-xs font-semibold', statusClasses(task.status)]">
                                        {{ statusLabel(task.status) }}
                                    </span>
                                    <span v-if="task.is_overdue" class="rounded-full bg-red-100 px-2.5 py-1 text-xs font-semibold text-red-800">
                                        Atrasada
                                    </span>
                                </div>
                            </div>
                        </article>
                    </div>

                    <div v-else-if="!loading && !error" class="mt-5 rounded-2xl bg-emerald-50 px-6 py-10 text-center">
                        <p class="text-4xl" aria-hidden="true">📝</p>
                        <h3 class="mt-3 text-xl font-semibold">Nenhuma tarefa neste período</h3>
                        <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-stone-600">
                            Ajuste o período ou o pet selecionado para consultar outras ocorrências.
                        </p>
                    </div>

                    <div v-if="nextPageUrl" class="mt-6 text-center">
                        <button
                            type="button"
                            :disabled="loading || loadingMore"
                            class="rounded-xl border border-stone-300 px-5 py-3 text-sm font-semibold text-stone-700 hover:bg-stone-50 disabled:cursor-not-allowed disabled:opacity-60"
                            @click="loadMore"
                        >
                            {{ loadingMore ? 'Carregando...' : 'Carregar mais tarefas' }}
                        </button>
                    </div>
                </section>
            </template>
        </section>
    </PetLayout>
</template>
