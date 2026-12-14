import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import DashboardPage from '../../resources/js/Pages/Dashboard.vue';
import PetsPage from '../../resources/js/Pages/Pets/Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
    router: {
        patch: vi.fn(),
        post: vi.fn(),
    },
    usePage: () => ({
        props: {
            auth: {
                user: {
                    name: 'Marina',
                    email_verified_at: '2026-12-01T10:00:00.000000Z',
                },
            },
        },
    }),
}));

describe('Dashboard navigation', () => {
    it('links directly to task progress', () => {
        const wrapper = mount(DashboardPage);

        expect(wrapper.find('a[href="/task-progress"]').text()).toBe('Progresso');
    });
});

describe('archived pets navigation', () => {
    it('links to the development history', () => {
        const wrapper = mount(PetsPage, {
            props: {
                archived: true,
                pets: {
                    data: [{
                        id: 7,
                        name: 'Luna',
                        species_label: 'Gato',
                        breed: null,
                        photo_url: null,
                    }],
                    last_page: 1,
                    links: [],
                },
            },
            global: {
                stubs: {
                    PetLayout: { template: '<main><slot /></main>' },
                },
            },
        });

        expect(wrapper.find('a[href="/pets/7/development"]').text()).toBe('Desenvolvimento');
    });
});
