<script setup>
import { Link, router } from '@inertiajs/vue3';
import PetLayout from '../../Layouts/PetLayout.vue';

defineProps({
    pets: { type: Object, required: true },
    archived: { type: Boolean, required: true },
});

function restore(id) {
    router.patch(`/pets/${id}/restore`);
}
</script>

<template>
    <PetLayout :title="archived ? 'Pets arquivados' : 'Meus pets'">
        <section class="rounded-3xl border border-white/80 bg-white/90 p-6 shadow-xl shadow-emerald-900/5 sm:p-9">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-sm font-semibold uppercase tracking-[0.16em] text-emerald-700">Companheiros</p>
                    <h1 class="mt-2 text-3xl font-bold tracking-tight">{{ archived ? 'Pets arquivados' : 'Meus pets' }}</h1>
                    <p class="mt-2 text-stone-600">{{ archived ? 'Eles podem ser restaurados a qualquer momento.' : 'Conheça e gerencie seus companheiros.' }}</p>
                </div>
                <div class="flex gap-3">
                    <Link :href="archived ? '/pets' : '/pets?archived=1'" class="rounded-xl border border-stone-300 px-4 py-2.5 text-sm font-semibold text-stone-700 hover:bg-stone-50">
                        {{ archived ? 'Pets ativos' : 'Arquivados' }}
                    </Link>
                    <Link v-if="!archived" href="/pets/create" class="rounded-xl bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800">
                        Cadastrar pet
                    </Link>
                </div>
            </div>

            <div v-if="pets.data.length" class="mt-7 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <article v-for="pet in pets.data" :key="pet.id" class="overflow-hidden rounded-2xl border border-stone-200 bg-white">
                    <img v-if="pet.photo_url" :src="pet.photo_url" :alt="`Foto de ${pet.name}`" class="h-44 w-full object-cover">
                    <div v-else class="flex h-44 items-center justify-center bg-emerald-50 text-6xl" aria-hidden="true">🐾</div>
                    <div class="p-5">
                        <p v-if="archived" class="text-xs font-semibold uppercase tracking-wider text-amber-700">Arquivado</p>
                        <h2 class="mt-1 text-xl font-bold">{{ pet.name }}</h2>
                        <p class="mt-1 text-sm text-stone-600">{{ pet.species_label }}<span v-if="pet.breed"> · {{ pet.breed }}</span></p>
                        <div class="mt-4 flex gap-2">
                            <Link v-if="!archived" :href="`/pets/${pet.id}`" class="rounded-lg border border-stone-300 px-3 py-2 text-sm font-semibold hover:bg-stone-50">Ver detalhes</Link>
                            <template v-else>
                                <Link :href="`/pets/${pet.id}/development`" class="rounded-lg border border-stone-300 px-3 py-2 text-sm font-semibold hover:bg-stone-50">Desenvolvimento</Link>
                                <button type="button" class="rounded-lg bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800" @click="restore(pet.id)">Restaurar</button>
                            </template>
                        </div>
                    </div>
                </article>
            </div>
            <div v-else class="mt-8 rounded-2xl bg-emerald-50 px-6 py-10 text-center">
                <p class="text-4xl" aria-hidden="true">🐶</p>
                <h2 class="mt-3 text-xl font-semibold">{{ archived ? 'Nenhum pet arquivado' : 'Sua jornada começa com um companheiro' }}</h2>
                <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-stone-600">
                    {{ archived ? 'Quando você arquivar um pet, poderá restaurá-lo nesta página.' : 'Cadastre seu primeiro pet para guardar aqui as informações dele.' }}
                </p>
                <Link v-if="!archived" href="/pets/create" class="mt-5 inline-flex rounded-xl bg-emerald-700 px-5 py-3 font-semibold text-white hover:bg-emerald-800">Cadastrar primeiro pet</Link>
            </div>

            <nav v-if="pets.last_page > 1" class="mt-7 flex flex-wrap gap-2" aria-label="Paginação">
                <template v-for="link in pets.links" :key="link.label">
                    <Link v-if="link.url" :href="link.url" :class="['rounded-lg px-3 py-2 text-sm', link.active ? 'bg-emerald-700 font-semibold text-white' : 'border border-stone-300 text-stone-700 hover:bg-stone-50']" v-html="link.label" />
                    <span v-else class="rounded-lg px-3 py-2 text-sm text-stone-400" v-html="link.label" />
                </template>
            </nav>
        </section>
    </PetLayout>
</template>
