<script setup>
import { computed, ref, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import PetLayout from '../../Layouts/PetLayout.vue';

const props = defineProps({
    pet: {
        type: Object,
        required: true,
    },
    needs: {
        type: Object,
        required: true,
    },
    inventory: {
        type: Object,
        required: true,
    },
    experience: {
        type: Object,
        required: true,
    },
    progress: {
        type: Object,
        required: true,
    },
    milestones: {
        type: Array,
        required: true,
    },
    streak: {
        type: Number,
        required: true,
    },
})

const archiveForm = useForm({});
const deleteForm = useForm({});
const feedForm = useForm({});
const waterForm = useForm({});

const needMeters = [
    { key: 'hunger', label: 'Fome' },
    { key: 'thirst', label: 'Sede' },
    { key: 'happiness', label: 'Felicidade' },
];

const taskMetrics = [
    { key: 'completed', label: 'Concluídas' },
    { key: 'pending', label: 'Pendentes' },
    { key: 'overdue', label: 'Atrasadas' },
    { key: 'canceled', label: 'Canceladas' },
];

const moodThresholds = {
    happyEnter: 70,
    happyExit: 55,
    sadEnter: 30,
    sadExit: 45,
};

const moods = {
    happy: { expression: '😊', label: 'Feliz' },
    neutral: { expression: '😐', label: 'Neutro' },
    sad: { expression: '😟', label: 'Triste' },
    unavailable: { expression: '😶', label: 'Indisponível' },
};

function percentage(value) {
    if (value === null || value === undefined || value === '') {
        return null
    }

    const number = Number(value);

    return Number.isFinite(number) ? Math.min(100, Math.max(0, number)) : null;
}

function initialMood(value) {
    const happiness = percentage(value);

    if (happiness === null) {
        return 'unavailable';
    }

    if (happiness >= moodThresholds.happyEnter) {
        return 'happy';
    }

    if (happiness <= moodThresholds.sadEnter) {
        return 'sad';
    }

    return 'neutral';
}

function nextMood(value, currentMood) {
    const happiness = percentage(value);

    if (happiness === null) {
        return 'unavailable';
    }

    if (currentMood === 'happy') {
        if (happiness > moodThresholds.happyExit) {
            return 'happy';
        }

        return happiness <= moodThresholds.sadEnter ? 'sad' : 'neutral';
    }

    if (currentMood === 'sad') {
        if (happiness < moodThresholds.sadExit) {
            return 'sad';
        }

        return happiness >= moodThresholds.happyEnter ? 'happy' : 'neutral';
    }

    return initialMood(happiness);
}

const moodState = ref(initialMood(props.needs.happiness));
const petMood = computed(() => moods[moodState.value]);

watch(
    () => props.needs.happiness,
    (happiness) => {
        moodState.value = nextMood(happiness, moodState.value);
    },
);

function formatNeed(value) {
    const normalized = percentage(value);

    return normalized === null
        ? 'Indisponível'
        : `${new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 }).format(normalized)}%`;
}

function formatCompletionRate(value) {
    if (value === null || value === undefined || value === '') {
        return '—'
    }

    const rate = Number(value);

    return Number.isFinite(rate)
        ? new Intl.NumberFormat('pt-BR', { style: 'percent', maximumFractionDigits: 0 }).format(rate)
        : '—';
}

function formatDate(value) {
    const [year, month, day] = value.split('-').map(Number);

    return new Intl.DateTimeFormat('pt-BR', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day)));
}

function archivePet() {
    if (window.confirm(`Tem certeza que deseja arquivar ${props.pet.name}?`)) {
        archiveForm.delete(`/pets/${props.pet.id}`);
    }
}

function permanentlyDeletePet() {
    if (window.confirm(`Tem certeza que deseja excluir permanentemente ${props.pet.name} (ID ${props.pet.id})? Esta ação não pode ser desfeita e apagará o histórico e os dados associados a este pet.`)) {
        deleteForm.delete(`/pets/${props.pet.id}/permanent`);
    }
}

function feedPet() {
    feedForm.post(`/pets/${props.pet.id}/feed`);
}

function givePetWater() {
    waterForm.post(`/pets/${props.pet.id}/water`);
}
</script>

<template>
    <PetLayout :title="pet.name">
        <div class="space-y-6">
            <section class="grid gap-6 lg:grid-cols-[minmax(0,1.05fr)_minmax(0,0.95fr)]">
                <article class="rounded-3xl border border-amber-100 bg-white p-4 shadow-sm sm:p-6">
                    <div class="mx-auto w-full max-w-xl">
                        <div class="aspect-[4/3] overflow-hidden rounded-[1.75rem] bg-gradient-to-br from-amber-50 via-orange-50 to-rose-100">
                            <img
                                v-if="pet.photo_url"
                                :src="pet.photo_url"
                                :alt="`Foto de ${pet.name}`"
                                class="h-full w-full object-cover object-center"
                            >
                            <div
                                v-else
                                class="flex h-full items-center justify-center text-7xl text-amber-300"
                                aria-label="Sem foto do pet"
                            >
                                🐾
                            </div>
                        </div>
                    </div>
                    <p class="mt-4 text-center text-sm font-medium text-slate-500">
                        {{ pet.species_label }}<span v-if="pet.breed"> · {{ pet.breed }}</span>
                    </p>
                </article>

                <div class="flex flex-col gap-5">
                    <article class="rounded-3xl bg-gradient-to-br from-violet-700 via-purple-700 to-indigo-800 p-6 text-white shadow-lg shadow-violet-200 sm:p-8">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <span class="rounded-full bg-white/15 px-3 py-1 text-sm font-semibold">
                                {{ pet.species_label }}
                            </span>
                            <span
                                v-if="pet.deleted_at"
                                class="rounded-full bg-amber-200 px-3 py-1 text-sm font-semibold text-amber-950"
                            >
                                Arquivado
                            </span>
                        </div>

                        <h1 class="mt-4 text-4xl font-black tracking-tight sm:text-5xl">
                            {{ pet.name }}
                        </h1>
                        <p v-if="pet.breed" class="mt-2 text-violet-100">{{ pet.breed }}</p>

                        <div class="mt-7 grid gap-3 sm:grid-cols-3">
                            <div class="rounded-2xl bg-white/10 p-4">
                                <p class="text-xs font-bold uppercase tracking-wider text-violet-200">Nível</p>
                                <p class="mt-2 text-lg font-bold">Nível {{ experience.level }}</p>
                                <p class="mt-1 text-xs text-violet-100">{{ experience.xp }} XP total</p>
                                <div
                                    class="mt-3 h-2 overflow-hidden rounded-full bg-white/20"
                                    role="progressbar"
                                    :aria-label="`Progresso para o nível ${experience.level + 1}`"
                                    aria-valuemin="0"
                                    aria-valuemax="100"
                                    :aria-valuenow="experience.xp_progress"
                                >
                                    <div
                                        class="h-full rounded-full bg-amber-300 transition-all"
                                        :style="{ width: `${experience.xp_progress}%` }"
                                    />
                                </div>
                                <p class="mt-1 text-xs text-violet-100">
                                    {{ experience.xp_progress }}/100 XP para o próximo nível
                                </p>
                            </div>
                            <div class="rounded-2xl bg-white/10 p-4">
                                <p class="text-xs font-bold uppercase tracking-wider text-violet-200">Humor</p>
                                <p class="mt-2 flex items-center gap-2 text-lg font-bold">
                                    <span
                                        role="img"
                                        :aria-label="`Humor: ${petMood.label}`"
                                        class="text-2xl"
                                    >
                                        {{ petMood.expression }}
                                    </span>
                                    {{ petMood.label }}
                                </p>
                                <p class="mt-1 text-xs text-violet-100">
                                    Felicidade: {{ formatNeed(needs.happiness) }}
                                </p>
                            </div>
                            <div class="rounded-2xl bg-white/10 p-4">
                                <p class="text-xs font-bold uppercase tracking-wider text-violet-200">🔥 Sequência</p>
                                <p class="mt-2 text-lg font-bold">
                                    {{ streak }} {{ streak === 1 ? 'dia' : 'dias' }}
                                </p>
                                <p class="mt-1 text-xs text-violet-100">
                                    {{ streak > 0
                                        ? 'Consecutivos com sessão concluída. Continue hoje!'
                                        : 'Conclua uma sessão de foco para começar.' }}
                                </p>
                            </div>
                        </div>

                        <div v-if="pet.deleted_at" class="mt-6 rounded-xl bg-amber-100 p-4 text-sm text-amber-950">
                            Este pet está arquivado e disponível somente para consulta.
                        </div>

                        <div class="mt-6 flex flex-wrap gap-3">
                            <Link
                                v-if="!pet.deleted_at"
                                :href="`/pets/${pet.id}/edit`"
                                class="rounded-xl bg-white px-4 py-2.5 text-sm font-bold text-violet-800 transition hover:bg-violet-50"
                            >
                                Editar pet
                            </Link>
                            <button
                                v-if="!pet.deleted_at"
                                type="button"
                                class="rounded-xl border border-white/40 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-white/10"
                                :disabled="archiveForm.processing"
                                @click="archivePet"
                            >
                                {{ archiveForm.processing ? 'Arquivando...' : 'Arquivar pet' }}
                            </button>
                            <button
                                type="button"
                                class="rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm font-bold text-red-800 transition hover:bg-red-100 disabled:cursor-not-allowed disabled:opacity-60"
                                :disabled="deleteForm.processing"
                                @click="permanentlyDeletePet"
                            >
                                {{ deleteForm.processing ? 'Excluindo...' : 'Excluir pet' }}
                            </button>
                        </div>
                    </article>

                    <article class="rounded-3xl border border-violet-100 bg-white p-5 shadow-sm">
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <h2 class="text-lg font-bold text-slate-900">Progresso deste mês</h2>
                                <p class="text-sm text-slate-500">Tarefas deste pet</p>
                            </div>
                            <Link
                                href="/task-progress"
                                class="text-sm font-bold text-violet-700 hover:text-violet-900"
                            >
                                Ver progresso
                            </Link>
                        </div>
                        <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3">
                            <div
                                v-for="metric in taskMetrics"
                                :key="metric.key"
                                class="rounded-2xl bg-slate-50 p-3"
                            >
                                <p class="text-xs font-medium text-slate-500">{{ metric.label }}</p>
                                <p class="mt-1 text-2xl font-black text-slate-900">{{ progress[metric.key] ?? 0 }}</p>
                            </div>
                            <div class="rounded-2xl bg-violet-50 p-3">
                                <p class="text-xs font-medium text-violet-700">Taxa de conclusão</p>
                                <p class="mt-1 text-2xl font-black text-violet-900">
                                    {{ formatCompletionRate(progress.completion_rate) }}
                                </p>
                            </div>
                        </div>
                    </article>
                </div>
            </section>

            <section class="grid gap-6 lg:grid-cols-2">
                <article class="rounded-3xl border border-emerald-100 bg-white p-5 shadow-sm sm:p-6">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="text-xl font-bold text-slate-900">Necessidades</h2>
                            <p class="mt-1 text-sm text-slate-500">Indicadores atuais do seu pet</p>
                        </div>
                        <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-800">
                            Ao vivo
                        </span>
                    </div>
                    <div class="mt-6 space-y-5">
                        <div v-for="need in needMeters" :key="need.key">
                            <div class="mb-2 flex items-center justify-between gap-3">
                                <span class="font-semibold text-slate-700">{{ need.label }}</span>
                                <span class="text-sm font-bold text-slate-900">{{ formatNeed(needs[need.key]) }}</span>
                            </div>
                            <div
                                class="h-3 overflow-hidden rounded-full bg-slate-100"
                                role="progressbar"
                                :aria-label="need.label"
                                aria-valuemin="0"
                                aria-valuemax="100"
                                :aria-valuenow="percentage(needs[need.key]) ?? 0"
                            >
                                <div
                                    class="h-full rounded-full bg-gradient-to-r from-emerald-400 to-teal-500 transition-all"
                                    :style="{ width: `${percentage(needs[need.key]) ?? 0}%` }"
                                />
                            </div>
                        </div>
                    </div>
                    <p class="mt-5 text-sm font-medium text-slate-600">
                        Inventário: {{ inventory.food_count }} alimentos · {{ inventory.water_count }} águas
                    </p>
                    <div v-if="!pet.deleted_at" class="mt-6 flex flex-wrap gap-3">
                        <button
                            type="button"
                            class="rounded-xl bg-emerald-700 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-60"
                            :disabled="feedForm.processing || inventory.food_count < 1"
                            @click="feedPet"
                        >
                            {{ feedForm.processing ? 'Alimentando...' : `🍖 Alimentar (${inventory.food_count}/3)` }}
                        </button>
                        <button
                            type="button"
                            class="rounded-xl border border-sky-200 bg-sky-50 px-4 py-2.5 text-sm font-bold text-sky-900 transition hover:bg-sky-100 disabled:cursor-not-allowed disabled:opacity-60"
                            :disabled="waterForm.processing || inventory.water_count < 1"
                            @click="givePetWater"
                        >
                            {{ waterForm.processing ? 'Oferecendo água...' : `💧 Dar água (${inventory.water_count}/3)` }}
                        </button>
                    </div>
                </article>

                <article class="rounded-3xl border border-amber-100 bg-white p-5 shadow-sm sm:p-6">
                    <div>
                        <h2 class="text-xl font-bold text-slate-900">Mapa de conquistas</h2>
                        <p class="mt-1 text-sm text-slate-500">Marcos reais registrados para este pet</p>
                    </div>

                    <ol v-if="milestones.length" class="relative mt-6 space-y-4 before:absolute before:bottom-4 before:left-[15px] before:top-4 before:w-px before:bg-amber-200">
                        <li v-for="milestone in milestones" :key="milestone.id" class="relative flex gap-4">
                            <span class="z-10 flex h-8 w-8 shrink-0 items-center justify-center rounded-full border-2 border-amber-300 bg-amber-50 text-sm text-amber-700">
                                ✦
                            </span>
                            <div class="min-w-0 flex-1 rounded-2xl bg-amber-50/70 p-4">
                                <p class="text-xs font-bold uppercase tracking-wide text-amber-800">Marco registrado</p>
                                <h3 class="mt-1 font-bold text-slate-900">{{ milestone.title }}</h3>
                                <time class="mt-1 block text-sm text-slate-500" :datetime="milestone.occurred_at">
                                    {{ formatDate(milestone.occurred_at) }}
                                </time>
                            </div>
                        </li>
                    </ol>
                    <p v-else class="mt-5 rounded-2xl bg-amber-50 p-4 text-sm text-slate-600">
                        Ainda não há marcos registrados para este pet.
                    </p>

                    <p class="mt-5 rounded-2xl border border-dashed border-slate-300 p-4 text-sm leading-6 text-slate-600">
                        As etapas concluídas, em andamento ou bloqueadas não estão disponíveis: ainda não há um catálogo
                        de conquistas nem estados reais para essas etapas.
                    </p>
                </article>
            </section>

            <section class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-xl font-bold text-slate-900">Detalhes do pet</h2>
                        <p class="mt-1 text-sm text-slate-500">Informações cadastradas</p>
                    </div>
                    <Link
                        v-if="!pet.deleted_at"
                        :href="`/pets/${pet.id}/edit`"
                        class="text-sm font-bold text-violet-700 hover:text-violet-900"
                    >
                        Editar informações
                    </Link>
                </div>
                <dl class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <dt class="text-sm text-slate-500">Espécie</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ pet.species_label }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-slate-500">Raça</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ pet.breed || 'Não informada' }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-slate-500">Nascimento</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ pet.birth_date || 'Não informado' }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-slate-500">Sexo</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ pet.sex_label || 'Não informado' }}</dd>
                    </div>
                    <div v-if="pet.weight">
                        <dt class="text-sm text-slate-500">Peso</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ pet.weight }} kg</dd>
                    </div>
                </dl>
                <div v-if="pet.notes" class="mt-5 rounded-2xl bg-slate-50 p-4">
                    <h3 class="text-sm font-bold text-slate-700">Observações</h3>
                    <p class="mt-2 whitespace-pre-wrap text-sm leading-6 text-slate-600">{{ pet.notes }}</p>
                </div>
            </section>

            <nav aria-label="Atalhos do pet" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <Link
                    :href="`/pets/${pet.id}/development`"
                    class="rounded-2xl border border-sky-100 bg-sky-50 p-4 transition hover:-translate-y-0.5 hover:shadow-md"
                >
                    <span class="text-2xl" aria-hidden="true">🌱</span>
                    <span class="mt-2 block font-bold text-slate-900">Desenvolvimento</span>
                    <span class="mt-1 block text-sm text-slate-600">Marcos e observações</span>
                </Link>
                <Link
                    href="/tasks"
                    class="rounded-2xl border border-indigo-100 bg-indigo-50 p-4 transition hover:-translate-y-0.5 hover:shadow-md"
                >
                    <span class="text-2xl" aria-hidden="true">📋</span>
                    <span class="mt-2 block font-bold text-slate-900">Tarefas</span>
                    <span class="mt-1 block text-sm text-slate-600">Rotina deste pet</span>
                </Link>
                <Link
                    href="/task-progress"
                    class="rounded-2xl border border-violet-100 bg-violet-50 p-4 transition hover:-translate-y-0.5 hover:shadow-md"
                >
                    <span class="text-2xl" aria-hidden="true">📈</span>
                    <span class="mt-2 block font-bold text-slate-900">Progresso</span>
                    <span class="mt-1 block text-sm text-slate-600">Acompanhe sua evolução</span>
                </Link>
            </nav>

            <div class="pb-2">
                <Link href="/pets" class="text-sm font-semibold text-violet-700 hover:text-violet-900">
                    ← Voltar para meus pets
                </Link>
            </div>
        </div>
    </PetLayout>
</template>
