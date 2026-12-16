import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import PetDevelopmentPage from '../../resources/js/Pages/PetDevelopment/Index.vue';
import PetDevelopmentForm from '../../resources/js/Modules/Progress/PetDevelopmentForm.vue';
import PetShowPage from '../../resources/js/Pages/Pets/Show.vue';

const inertiaFormPost = vi.hoisted(() => vi.fn());
const inertiaFormDelete = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
    useForm: () => ({
        processing: false,
        delete: inertiaFormDelete,
        post: inertiaFormPost,
    }),
}));

const emptyCollection = {
    data: [],
    links: { next: null },
};

function jsonResponse(payload, status = 200) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: vi.fn().mockResolvedValue(payload),
    };
}

function mountPage(pet = { id: 1, name: 'Luna', archived: false }) {
    return mount(PetDevelopmentPage, {
        props: { pet },
        global: {
            stubs: {
                PetLayout: { template: '<main><slot /></main>' },
            },
        },
    });
}

function petShowProps(overrides = {}) {
    return {
        pet: {
            id: 12,
            name: 'Luna',
            species_label: 'Gato',
            birth_date: null,
            sex_label: null,
            weight: null,
            notes: null,
            photo_url: null,
            ...overrides.pet,
        },
        needs: {
            hunger: 80,
            thirst: 70,
            happiness: 75,
            ...overrides.needs,
        },
        inventory: {
            food_count: 0,
            water_count: 0,
            ...overrides.inventory,
        },
        experience: {
            level: 1,
            xp: 0,
            xp_progress: 0,
            ...overrides.experience,
        },
        progress: {
            completed: 0,
            pending: 0,
            overdue: 0,
            canceled: 0,
            completion_rate: null,
            ...overrides.progress,
        },
        milestones: overrides.milestones ?? [],
        streak: overrides.streak ?? 0,
    };
}

function buttonWithText(wrapper, text) {
    return wrapper.findAll('button').find((button) => button.text() === text);
}

function responseForCollection(path, data = [], next = null, meta = null) {
    const payload = {
        data,
        links: { next },
    };

    if (meta) {
        payload.meta = meta;
    }

    return jsonResponse(payload);
}

beforeEach(() => {
    inertiaFormPost.mockClear();
    inertiaFormDelete.mockClear();
    vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
        const path = new URL(url, window.location.origin).pathname;

        return Promise.resolve(responseForCollection(path));
    }));
    document.cookie = 'XSRF-TOKEN=csrf-token; path=/';
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/';
});

describe('Pet Development page', () => {
    it('loads the milestone and development histories', async () => {
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
            const path = new URL(url, window.location.origin).pathname;

            if (path.endsWith('/milestones')) {
                return Promise.resolve(responseForCollection(path, [], null, { total: 27 }));
            }

            return Promise.resolve(responseForCollection(path));
        }));
        const wrapper = mountPage();

        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(2);
        expect(fetch.mock.calls.map(([url]) => new URL(url, window.location.origin).pathname)).toEqual(expect.arrayContaining([
            '/api/pets/1/milestones',
            '/api/pets/1/development-records',
        ]));
        expect(wrapper.text()).toContain('Nenhum marco registrado');
        expect(wrapper.text()).toContain('Marcos (27)');

        await buttonWithText(wrapper, 'Evolução (0)').trigger('click');
        expect(wrapper.text()).toContain('Nenhuma evolução registrada');

        wrapper.unmount();
    });

    it.each([
        [401, 'Sua sessão expirou. Entre novamente para continuar.'],
        [403, 'Este pet está arquivado e permite apenas consultar os registros.'],
        [404, 'Este registro não foi encontrado.'],
        [500, 'O servidor respondeu com erro (HTTP 500). Tente novamente.'],
    ])('shows a specific message for HTTP %s responses', async (status, message) => {
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
            const path = new URL(url, window.location.origin).pathname;

            return Promise.resolve(path.endsWith('/milestones')
                ? jsonResponse({ message: 'HTTP failure' }, status)
                : responseForCollection(path));
        }));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain(message);
        expect(wrapper.text()).not.toContain('Não foi possível conectar ao servidor');

        wrapper.unmount();
    });

    it('shows an HTTP error instead of a connection error for non-JSON server errors', async () => {
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
            const path = new URL(url, window.location.origin).pathname;

            return Promise.resolve(path.endsWith('/milestones')
                ? {
                    ok: false,
                    status: 500,
                    json: vi.fn().mockRejectedValue(new SyntaxError()),
                }
                : responseForCollection(path));
        }));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain('O servidor respondeu com erro (HTTP 500).');
        expect(wrapper.text()).not.toContain('Não foi possível conectar ao servidor');

        wrapper.unmount();
    });

    it('shows an invalid-response error for incompatible JSON envelopes', async () => {
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
            const path = new URL(url, window.location.origin).pathname;

            return Promise.resolve(path.endsWith('/milestones')
                ? jsonResponse({ data: 'not-a-collection' })
                : responseForCollection(path));
        }));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain('O servidor retornou uma resposta inválida.');
        expect(wrapper.text()).not.toContain('Não foi possível conectar ao servidor');

        wrapper.unmount();
    });

    it('shows a connection error when the request cannot reach the server', async () => {
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
            const path = new URL(url, window.location.origin).pathname;

            if (path.endsWith('/milestones')) {
                return Promise.reject(new TypeError('Failed to fetch'));
            }

            return Promise.resolve(responseForCollection(path));
        }));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain('Não foi possível conectar ao servidor.');

        wrapper.unmount();
    });

    it('creates, edits, and deletes milestones and development records through their APIs', async () => {
        const records = {
            milestones: [],
            'development-records': [],
        };
        let nextId = 1;
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url, options = {}) => {
            const path = new URL(url, window.location.origin).pathname;
            const method = options.method ?? 'GET';
            const pathSegments = path.split('/');
            const resource = ['PUT', 'DELETE'].includes(method)
                ? pathSegments.at(-2)
                : pathSegments.at(-1);

            if (method === 'POST') {
                const record = {
                    ...JSON.parse(options.body),
                    id: nextId++,
                    pet_id: 1,
                };
                records[resource] = [record, ...records[resource]];

                return Promise.resolve(jsonResponse({ data: record }, 201));
            }

            if (method === 'PUT') {
                const id = Number(path.split('/').at(-1));
                const updated = {
                    ...records[resource].find((record) => record.id === id),
                    ...JSON.parse(options.body),
                };
                records[resource] = records[resource].map((record) => record.id === id ? updated : record);

                return Promise.resolve(jsonResponse({ data: updated }));
            }

            if (method === 'DELETE') {
                const id = Number(path.split('/').at(-1));
                records[resource] = records[resource].filter((record) => record.id !== id);

                return Promise.resolve({ ok: true, status: 204 });
            }

            return Promise.resolve(responseForCollection(resource, records[resource]));
        }));

        const wrapper = mountPage();
        await flushPromises();

        await buttonWithText(wrapper, 'Adicionar marco').trigger('click');
        await wrapper.get('#development-milestone-title').setValue('Primeiro passeio');
        await wrapper.get('#development-milestone-occurred_at').setValue('2020-03-10');
        await wrapper.get('#development-milestone-description').setValue('Explorou o parque.');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(wrapper.text()).toContain('Primeiro passeio');
        const milestonePost = fetch.mock.calls.find(([, options]) => options?.method === 'POST');
        expect(new URL(milestonePost[0], window.location.origin).pathname).toBe('/api/pets/1/milestones');
        expect(JSON.parse(milestonePost[1].body)).toMatchObject({
            title: 'Primeiro passeio',
            occurred_at: '2020-03-10',
        });
        expect(milestonePost[1].headers['X-XSRF-TOKEN']).toBe('csrf-token');

        await buttonWithText(wrapper, 'Editar').trigger('click');
        await wrapper.get('#development-milestone-title').setValue('Primeira viagem');
        await wrapper.get('form').trigger('submit');
        await flushPromises();
        expect(wrapper.text()).toContain('Primeira viagem');

        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
        await buttonWithText(wrapper, 'Excluir').trigger('click');
        await flushPromises();
        expect(confirm).toHaveBeenCalledOnce();
        expect(fetch.mock.calls.some(([, options]) => options?.method === 'DELETE')).toBe(true);
        expect(wrapper.text()).toContain('Nenhum marco registrado');

        await buttonWithText(wrapper, 'Evolução (0)').trigger('click');
        await buttonWithText(wrapper, 'Adicionar evolução').trigger('click');
        await wrapper.get('#development-development-description').setValue('Começou a brincar com outros cães.');
        await wrapper.get('#development-development-observed_at').setValue('2020-03-11');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(wrapper.text()).toContain('Registro de evolução');
        const developmentPost = fetch.mock.calls
            .filter(([, options]) => options?.method === 'POST')
            .at(-1);
        expect(new URL(developmentPost[0], window.location.origin).pathname).toBe('/api/pets/1/development-records');
        expect(JSON.parse(developmentPost[1].body)).toMatchObject({
            title: '',
            description: 'Começou a brincar com outros cães.',
            observed_at: '2020-03-11',
        });

        await buttonWithText(wrapper, 'Editar').trigger('click');
        await wrapper.get('#development-development-title').setValue('Interação social');
        await wrapper.get('form').trigger('submit');
        await flushPromises();
        expect(wrapper.text()).toContain('Interação social');

        await buttonWithText(wrapper, 'Excluir').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('Nenhuma evolução registrada');

        wrapper.unmount();
    });

    it('shows API validation errors beside the matching form fields', async () => {
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url, options = {}) => {
            if (options.method === 'POST') {
                return Promise.resolve(jsonResponse({
                    message: 'The title field is required.',
                    errors: { title: ['Informe o título do marco.'] },
                }, 422));
            }

            return Promise.resolve(responseForCollection(new URL(url, window.location.origin).pathname));
        }));

        const wrapper = mountPage();
        await flushPromises();
        await buttonWithText(wrapper, 'Adicionar marco').trigger('click');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(wrapper.text()).toContain('Informe o título do marco.');
        expect(wrapper.text()).toContain('Confira os campos destacados');

        wrapper.unmount();
    });

    it('loads the next page only for the active history', async () => {
        const milestonePageOne = Array.from({ length: 15 }, (_, index) => ({
            id: index + 1,
            title: `Marco ${index + 1}`,
            occurred_at: '2020-03-10',
            description: null,
        }));
        const nextUrl = 'http://localhost/api/pets/1/milestones?page=2';
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
            const pathname = new URL(url, window.location.origin).pathname;

            if (String(url).includes('page=2')) {
                return Promise.resolve(responseForCollection(pathname, [{
                    id: 16,
                    title: 'Marco 16',
                    occurred_at: '2020-03-09',
                    description: null,
                }]));
            }

            if (pathname.endsWith('/milestones')) {
                return Promise.resolve(responseForCollection(pathname, milestonePageOne, nextUrl));
            }

            return Promise.resolve(responseForCollection(pathname));
        }));

        const wrapper = mountPage();
        await flushPromises();
        expect(wrapper.text()).toContain('Marco 1');
        expect(buttonWithText(wrapper, 'Carregar mais registros')).toBeDefined();

        await buttonWithText(wrapper, 'Evolução (0)').trigger('click');
        expect(buttonWithText(wrapper, 'Carregar mais registros')).toBeUndefined();
        await buttonWithText(wrapper, 'Marcos (15)').trigger('click');
        await buttonWithText(wrapper, 'Carregar mais registros').trigger('click');
        await flushPromises();

        expect(fetch.mock.calls.some(([url]) => String(url).includes('page=2'))).toBe(true);
        expect(wrapper.text()).toContain('Marco 16');

        wrapper.unmount();
    });

    it('loads the next page of development records and uses the API total in the category count', async () => {
        const firstPage = Array.from({ length: 15 }, (_, index) => ({
            id: index + 1,
            title: `Evolução ${index + 1}`,
            description: 'Registro de acompanhamento.',
            observed_at: '2020-03-10',
        }));
        const nextUrl = 'http://localhost/api/pets/1/development-records?page=2';
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
            const pathname = new URL(url, window.location.origin).pathname;

            if (String(url).includes('page=2')) {
                return Promise.resolve(responseForCollection(pathname, [{
                    id: 16,
                    title: 'Evolução 16',
                    description: 'Novo registro.',
                    observed_at: '2020-03-09',
                }], null, { total: 16 }));
            }

            if (pathname.endsWith('/development-records')) {
                return Promise.resolve(responseForCollection(pathname, firstPage, nextUrl, { total: 16 }));
            }

            return Promise.resolve(responseForCollection(pathname));
        }));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain('Evolução (16)');
        await buttonWithText(wrapper, 'Evolução (16)').trigger('click');
        expect(wrapper.text()).toContain('Evolução 1');
        expect(buttonWithText(wrapper, 'Carregar mais registros')).toBeDefined();

        await buttonWithText(wrapper, 'Carregar mais registros').trigger('click');
        await flushPromises();

        expect(fetch.mock.calls.some(([url]) => String(url).includes('page=2'))).toBe(true);
        expect(wrapper.text()).toContain('Evolução 16');
        expect(wrapper.text()).toContain('Evolução (16)');

        wrapper.unmount();
    });

    it('retries a failed development-record page with its cursor and preserves earlier records', async () => {
        const firstPage = Array.from({ length: 15 }, (_, index) => ({
            id: index + 1,
            title: `Evolução ${index + 1}`,
            description: 'Registro de acompanhamento.',
            observed_at: '2020-03-10',
        }));
        const nextUrl = 'http://localhost/api/pets/1/development-records?page=2';
        let pageTwoAttempts = 0;
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
            const pathname = new URL(url, window.location.origin).pathname;

            if (String(url).includes('page=2')) {
                pageTwoAttempts += 1;

                return Promise.resolve(pageTwoAttempts === 1
                    ? jsonResponse({ message: 'Unavailable' }, 500)
                    : responseForCollection(pathname, [{
                        id: 16,
                        title: 'Evolução 16',
                        description: 'Novo registro.',
                        observed_at: '2020-03-09',
                    }], null, { total: 16 }));
            }

            if (pathname.endsWith('/development-records')) {
                return Promise.resolve(responseForCollection(pathname, firstPage, nextUrl, { total: 16 }));
            }

            return Promise.resolve(responseForCollection(pathname));
        }));

        const wrapper = mountPage();
        await flushPromises();
        await buttonWithText(wrapper, 'Evolução (16)').trigger('click');
        await buttonWithText(wrapper, 'Carregar mais registros').trigger('click');
        await flushPromises();

        expect(wrapper.findAll('article')).toHaveLength(15);
        expect(wrapper.text()).toContain('Evolução 1');
        expect(wrapper.text()).not.toContain('Evolução 16');

        await buttonWithText(wrapper, 'Tentar novamente').trigger('click');
        await flushPromises();

        expect(pageTwoAttempts).toBe(2);
        expect(fetch.mock.calls.filter(([url]) => String(url).includes('page=2'))).toHaveLength(2);
        expect(wrapper.findAll('article')).toHaveLength(16);
        expect(wrapper.text()).toContain('Evolução 1');
        expect(wrapper.text()).toContain('Evolução 16');

        wrapper.unmount();
    });

    it('does not send a delete request when deletion is cancelled', async () => {
        const milestone = {
            id: 1,
            title: 'Primeiro passeio',
            occurred_at: '2020-03-10',
            description: null,
        };
        vi.stubGlobal('fetch', vi.fn().mockImplementation((url) => {
            const path = new URL(url, window.location.origin).pathname;

            return Promise.resolve(path.endsWith('/milestones')
                ? responseForCollection(path, [milestone])
                : responseForCollection(path));
        }));
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);

        const wrapper = mountPage();
        await flushPromises();
        await buttonWithText(wrapper, 'Excluir').trigger('click');
        await flushPromises();

        expect(confirm).toHaveBeenCalledOnce();
        expect(fetch.mock.calls.some(([, options]) => options?.method === 'DELETE')).toBe(false);
        expect(wrapper.text()).toContain('Primeiro passeio');

        confirm.mockRestore();
        wrapper.unmount();
    });

    it('shows read-only histories for archived pets', async () => {
        const wrapper = mountPage({ id: 4, name: 'Rex', archived: true });

        await flushPromises();

        expect(wrapper.text()).toContain('somente para consulta');
        expect(wrapper.get('a[href="/pets/4"]').text()).toContain('Voltar para Rex');
        expect(wrapper.findAll('button').some((button) => button.text().includes('Adicionar'))).toBe(false);
        expect(wrapper.findAll('button').some((button) => button.text() === 'Editar')).toBe(false);
        expect(wrapper.findAll('button').some((button) => button.text() === 'Excluir')).toBe(false);
        expect(fetch).toHaveBeenCalledTimes(2);

        wrapper.unmount();
    });
});

describe('PetDevelopmentForm', () => {
    it('renders resource-specific required fields and emits entered data', async () => {
        const milestoneForm = mount(PetDevelopmentForm, {
            props: { kind: 'milestone' },
        });

        expect(milestoneForm.get('#development-milestone-title').attributes('required')).toBeDefined();
        expect(milestoneForm.get('#development-milestone-occurred_at').attributes('required')).toBeDefined();
        expect(milestoneForm.get('#development-milestone-description').attributes('required')).toBeUndefined();

        await milestoneForm.get('#development-milestone-title').setValue('Primeiro passeio');
        await milestoneForm.get('#development-milestone-occurred_at').setValue('2020-03-10');
        await milestoneForm.get('form').trigger('submit');
        expect(milestoneForm.emitted('submit')[0][0]).toMatchObject({
            title: 'Primeiro passeio',
            occurred_at: '2020-03-10',
            description: '',
        });
        milestoneForm.unmount();

        const developmentForm = mount(PetDevelopmentForm, {
            props: {
                kind: 'development',
                record: {
                    title: null,
                    description: 'Interage com os brinquedos.',
                    observed_at: '2020-03-11',
                },
                errors: { description: ['Informe uma descrição.'] },
            },
        });

        expect(developmentForm.get('#development-development-title').attributes('required')).toBeUndefined();
        expect(developmentForm.get('#development-development-description').attributes('required')).toBeDefined();
        expect(developmentForm.text()).toContain('Informe uma descrição.');

        await developmentForm.get('#development-development-description').setValue('Mais ativo.');
        await developmentForm.get('form').trigger('submit');
        expect(developmentForm.emitted('submit')[0][0]).toMatchObject({
            description: 'Mais ativo.',
            observed_at: '2020-03-11',
        });
    });
});

describe('Pet Show page', () => {
    it('links to the pet development page', () => {
        const wrapper = mount(PetShowPage, {
            props: petShowProps(),
            global: {
                stubs: {
                    PetLayout: { template: '<main><slot /></main>' },
                },
            },
        });

        expect(wrapper.find('a[href="/pets/12/development"]').text()).toContain('Desenvolvimento');
    });

    it('keeps archived pet details readable without showing write actions', () => {
        const wrapper = mount(PetShowPage, {
            props: petShowProps({ pet: { deleted_at: '2026-12-01T10:00:00.000000Z' } }),
            global: {
                stubs: {
                    PetLayout: { template: '<main><slot /></main>' },
                },
            },
        });

        expect(wrapper.text()).toContain('somente para consulta');
        expect(wrapper.find('a[href="/pets/12/development"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/pets/12/edit"]').exists()).toBe(false);
        expect(wrapper.findAll('button').some((button) => button.text().includes('Arquivar'))).toBe(false);
        expect(wrapper.findAll('button').some((button) => button.text().includes('Alimentar'))).toBe(false);
        expect(wrapper.findAll('button').some((button) => button.text().includes('Dar água'))).toBe(false);
    });

    it('offers inventory consumption actions for active pets', async () => {
        const wrapper = mount(PetShowPage, {
            props: petShowProps({ inventory: { food_count: 1, water_count: 2 } }),
            global: {
                stubs: {
                    PetLayout: { template: '<main><slot /></main>' },
                },
            },
        });

        const feedButton = wrapper.findAll('button').find((button) => button.text().includes('Alimentar'));
        const waterButton = wrapper.findAll('button').find((button) => button.text().includes('Dar água'));

        expect(feedButton).toBeDefined();
        expect(waterButton).toBeDefined();
        expect(feedButton.text()).toContain('1/3');
        expect(waterButton.text()).toContain('2/3');

        await feedButton.trigger('click');
        await waterButton.trigger('click');

        expect(inertiaFormPost).toHaveBeenNthCalledWith(1, '/pets/12/feed');
        expect(inertiaFormPost).toHaveBeenNthCalledWith(2, '/pets/12/water');
    });

    it('disables consumption buttons when the corresponding inventory is empty', () => {
        const wrapper = mount(PetShowPage, {
            props: petShowProps(),
            global: {
                stubs: {
                    PetLayout: { template: '<main><slot /></main>' },
                },
            },
        });

        const feedButton = wrapper.findAll('button').find((button) => button.text().includes('Alimentar'));
        const waterButton = wrapper.findAll('button').find((button) => button.text().includes('Dar água'));

        expect(feedButton.element.disabled).toBe(true);
        expect(waterButton.element.disabled).toBe(true);
    });

    it('requires explicit confirmation naming the pet before permanent deletion', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mount(PetShowPage, {
            props: petShowProps(),
            global: {
                stubs: {
                    PetLayout: { template: '<main><slot /></main>' },
                },
            },
        });

        await buttonWithText(wrapper, 'Excluir pet').trigger('click');

        expect(confirm).toHaveBeenCalledWith(expect.stringContaining('Luna'));
        expect(inertiaFormDelete).toHaveBeenCalledWith('/pets/12/permanent');
        confirm.mockRestore();
    });

    it('does not request permanent deletion when confirmation is declined', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const wrapper = mount(PetShowPage, {
            props: petShowProps(),
            global: {
                stubs: {
                    PetLayout: { template: '<main><slot /></main>' },
                },
            },
        });

        await buttonWithText(wrapper, 'Excluir pet').trigger('click');

        expect(inertiaFormDelete).not.toHaveBeenCalled();
        confirm.mockRestore();
    });

    it('shows real need, task, milestone and Focus streak data without inventing progression states', () => {
        const wrapper = mount(PetShowPage, {
            props: petShowProps({
                pet: { photo_url: '/pets/12/photo' },
                experience: { level: 3, xp: 210, xp_progress: 10 },
                streak: 3,
                progress: {
                    completed: 2,
                    pending: 1,
                    completion_rate: 2 / 3,
                },
                milestones: [
                    { id: 5, title: 'Primeiro passeio', occurred_at: '2026-12-09' },
                ],
            }),
            global: {
                stubs: {
                    PetLayout: { template: '<main><slot /></main>' },
                },
            },
        });

        expect(wrapper.find('img').attributes('class')).toContain('object-cover');
        expect(wrapper.find('img').attributes('class')).toContain('object-center');
        expect(wrapper.find('img').element.parentElement.className).toContain('aspect-[4/3]');
        expect(wrapper.text()).toContain('Luna');
        expect(wrapper.text()).toContain('Nível 3');
        expect(wrapper.text()).toContain('210 XP total');
        expect(wrapper.text()).toContain('10/100 XP para o próximo nível');
        expect(wrapper.find('[role="progressbar"][aria-label="Progresso para o nível 4"]').attributes('aria-valuenow')).toBe('10');
        expect(wrapper.text()).toContain('75%');
        expect(wrapper.text()).toContain('🔥 Sequência');
        expect(wrapper.text()).toContain('3 dias');
        expect(wrapper.text()).toContain('Primeiro passeio');
        expect(wrapper.text()).toContain('Marco registrado');
        expect(wrapper.text()).toContain('ainda não há um catálogo de conquistas');
        expect(wrapper.find('a[href="/pets/12/development"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/tasks"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/task-progress"]').exists()).toBe(true);
    });

    it('updates the pet expression with happiness while applying separate enter and exit thresholds', async () => {
        const wrapper = mount(PetShowPage, {
            props: petShowProps({ needs: { happiness: 75 } }),
            global: {
                stubs: {
                    PetLayout: { template: '<main><slot /></main>' },
                },
            },
        });

        const mood = () => wrapper.get('[role="img"][aria-label^="Humor:"]');

        expect(mood().attributes('aria-label')).toBe('Humor: Feliz');

        await wrapper.setProps({
            needs: { ...wrapper.props('needs'), happiness: 60 },
        });
        expect(mood().attributes('aria-label')).toBe('Humor: Feliz');

        await wrapper.setProps({
            needs: { ...wrapper.props('needs'), happiness: 55 },
        });
        expect(mood().attributes('aria-label')).toBe('Humor: Neutro');

        await wrapper.setProps({
            needs: { ...wrapper.props('needs'), happiness: 30 },
        });
        expect(mood().attributes('aria-label')).toBe('Humor: Triste');

        await wrapper.setProps({
            needs: { ...wrapper.props('needs'), happiness: 40 },
        });
        expect(mood().attributes('aria-label')).toBe('Humor: Triste');

        await wrapper.setProps({
            needs: { ...wrapper.props('needs'), happiness: 45 },
        });
        expect(mood().attributes('aria-label')).toBe('Humor: Neutro');

        await wrapper.setProps({
            needs: { ...wrapper.props('needs'), happiness: 70 },
        });
        expect(mood().attributes('aria-label')).toBe('Humor: Feliz');
    });
});
