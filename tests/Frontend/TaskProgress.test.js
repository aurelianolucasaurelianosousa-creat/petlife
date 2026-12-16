import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import TaskProgressPage from '../../resources/js/Pages/TaskProgress/Index.vue';
import PetLayout from '../../resources/js/Layouts/PetLayout.vue';

const { inertiaEventHandlers, mockRouter } = vi.hoisted(() => {
    const handlers = new Map();

    return {
        inertiaEventHandlers: handlers,
        mockRouter: {
            post: vi.fn(),
            on: vi.fn((event, handler) => {
                handlers.set(event, handler);

                return () => handlers.delete(event);
            }),
        },
    };
});

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
    router: mockRouter,
    usePage: () => ({ props: {} }),
}));

function jsonResponse(payload, status = 200) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: vi.fn().mockResolvedValue(payload),
    };
}

function progressResponse(overrides = {}) {
    return {
        filters: {
            from: '2026-12-01',
            to: '2026-12-04',
            pet_id: null,
        },
        timezone: 'America/Sao_Paulo',
        metrics: {
            completed: 1,
            pending: 2,
            overdue: 1,
            canceled: 1,
            completion_rate: 1 / 3,
        },
        history: {
            data: [{
                id: 8,
                title: 'Dar banho',
                pet_name: 'Rex',
                pet_archived: false,
                scheduled_date: '2026-12-03',
                scheduled_time: null,
                status: 'completed',
                is_overdue: false,
                event_at: '2026-12-04T12:00:00.000000Z',
                series_frequency: 'weekly',
                occurrence_number: 2,
            }],
            links: { next: null },
        },
        ...overrides,
    };
}

function mountPage() {
    return mount(TaskProgressPage, {
        props: {
            pets: [
                { id: 1, name: 'Rex', archived: false },
                { id: 2, name: 'Luna', archived: true },
            ],
            filters: {
                from: '2026-12-01',
                to: '2026-12-04',
                pet_id: '',
            },
            timezone: 'America/Sao_Paulo',
        },
        global: {
            stubs: {
                PetLayout: { template: '<main><slot /></main>' },
            },
        },
    });
}

function buttonWithText(wrapper, text) {
    return wrapper.findAll('button').find((button) => button.text() === text);
}

beforeEach(() => {
    inertiaEventHandlers.clear();
    mockRouter.on.mockClear();
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse(progressResponse())));
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('TaskProgress page', () => {
    it('adds a responsive Progresso link to the authenticated navigation', () => {
        const wrapper = mount(PetLayout, {
            props: { title: 'Progresso' },
        });

        expect(wrapper.findAll('a').some((link) => link.text() === 'Progresso')).toBe(true);
        expect(wrapper.find('nav').classes()).toContain('flex-wrap');

        wrapper.unmount();
    });

    it('loads progress, renders the indicators, rate, chronological item and archived pet option', async () => {
        const wrapper = mountPage();

        await flushPromises();

        expect(fetch).toHaveBeenCalledOnce();
        expect(String(fetch.mock.calls[0][0])).toContain('/api/task-progress?from=2026-12-01&to=2026-12-04');
        expect(fetch.mock.calls[0][1]).toMatchObject({
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        expect(wrapper.text()).toContain('Concluídas');
        expect(wrapper.text()).toContain('Pendentes');
        expect(wrapper.text()).toContain('Atrasadas');
        expect(wrapper.text()).toContain('Canceladas');
        expect(wrapper.text()).toContain('33,3%');
        expect(wrapper.text()).toContain('Concluídas ÷ (concluídas + canceladas)');
        expect(wrapper.text()).toContain('Dar banho');
        expect(wrapper.text()).toContain('Concluída em');
        expect(wrapper.text()).toContain('O período usa a data de conclusão ou cancelamento');
        expect(wrapper.get('#progress-pet').text()).toContain('Luna (arquivado)');

        wrapper.unmount();
    });

    it('displays zero percent when there are no resolved tasks', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse(progressResponse({
            metrics: {
                completed: 0,
                pending: 2,
                overdue: 1,
                canceled: 0,
                completion_rate: 0,
            },
        }))));
        const wrapper = mountPage();

        await flushPromises();

        expect(wrapper.text()).toContain('0%');

        wrapper.unmount();
    });

    it('renders future pending tasks separately from overdue pending tasks', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse(progressResponse({
            metrics: {
                completed: 0,
                pending: 2,
                overdue: 1,
                canceled: 0,
                completion_rate: 0,
            },
            history: {
                data: [
                    {
                        ...progressResponse().history.data[0],
                        id: 10,
                        title: 'Consulta futura',
                        status: 'pending',
                        scheduled_date: '2026-12-20',
                        scheduled_time: '10:00',
                        is_overdue: false,
                    },
                    {
                        ...progressResponse().history.data[0],
                        id: 11,
                        title: 'Dose atrasada',
                        status: 'pending',
                        scheduled_date: '2026-11-30',
                        scheduled_time: '09:00',
                        is_overdue: true,
                    },
                ],
                links: { next: null },
            },
        }))));
        const wrapper = mountPage();

        await flushPromises();

        expect(wrapper.text()).toContain('Consulta futura');
        expect(wrapper.text()).toContain('Dose atrasada');
        expect(wrapper.findAll('article').some((article) => (
            article.text().includes('Consulta futura')
            && article.text().includes('Pendente')
            && !article.text().includes('Atrasada')
        ))).toBe(true);
        expect(wrapper.findAll('article').some((article) => (
            article.text().includes('Dose atrasada')
            && article.text().includes('Pendente')
            && article.text().includes('Atrasada')
        ))).toBe(true);

        wrapper.unmount();
    });

    it('refreshes pending and overdue indicators when returning to the page', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(jsonResponse(progressResponse({
                metrics: {
                    completed: 0,
                    pending: 0,
                    overdue: 0,
                    canceled: 0,
                    completion_rate: 0,
                },
            })))
            .mockResolvedValueOnce(jsonResponse(progressResponse({
                metrics: {
                    completed: 0,
                    pending: 2,
                    overdue: 1,
                    canceled: 0,
                    completion_rate: 0,
                },
            })));
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountPage();

        await flushPromises();
        window.dispatchEvent(new Event('focus'));
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(wrapper.findAll('section[aria-label="Indicadores de tarefas"] article')[1].text()).toContain('2');
        expect(wrapper.findAll('section[aria-label="Indicadores de tarefas"] article')[2].text()).toContain('1');

        wrapper.unmount();
    });

    it('refreshes metrics and history after returning through Inertia navigation', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(jsonResponse(progressResponse({
                metrics: {
                    completed: 0,
                    pending: 2,
                    overdue: 1,
                    canceled: 0,
                    completion_rate: 0,
                },
                history: {
                    data: [{
                        ...progressResponse().history.data[0],
                        id: 21,
                        title: 'Tarefa pendente',
                        status: 'pending',
                        is_overdue: true,
                    }],
                    links: { next: null },
                },
            })))
            .mockResolvedValueOnce(jsonResponse(progressResponse({
                metrics: {
                    completed: 1,
                    pending: 1,
                    overdue: 1,
                    canceled: 1,
                    completion_rate: 0.5,
                },
                history: {
                    data: [
                        {
                            ...progressResponse().history.data[0],
                            id: 21,
                            title: 'Tarefa cancelada',
                            status: 'canceled',
                            event_at: '2026-12-04T12:00:00.000000Z',
                        },
                        {
                            ...progressResponse().history.data[0],
                            id: 22,
                            title: 'Tarefa concluída',
                            status: 'completed',
                            event_at: '2026-12-04T11:00:00.000000Z',
                        },
                        {
                            ...progressResponse().history.data[0],
                            id: 23,
                            title: 'Tarefa pendente',
                            status: 'pending',
                            is_overdue: true,
                        },
                    ],
                    links: { next: null },
                },
            })));
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountPage();

        await flushPromises();
        const navigateHandler = inertiaEventHandlers.get('navigate');
        expect(navigateHandler).toBeTypeOf('function');

        navigateHandler({
            detail: {
                type: 'visit',
                page: { url: '/tasks' },
            },
        });
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledOnce();

        navigateHandler({
            detail: {
                type: 'history',
                page: { url: '/task-progress?from=2026-12-01&to=2026-12-04' },
            },
        });
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const indicatorCards = wrapper.findAll('section[aria-label="Indicadores de tarefas"] article');
        expect(indicatorCards[0].text()).toContain('1');
        expect(wrapper.findAll('section[aria-label="Indicadores de tarefas"] article')[1].text()).toContain('1');
        expect(indicatorCards[2].text()).toContain('1');
        expect(wrapper.findAll('section[aria-label="Indicadores de tarefas"] article')[3].text()).toContain('1');
        expect(wrapper.text()).toContain('Tarefa cancelada');
        expect(wrapper.text()).toContain('Tarefa concluída');
        expect(wrapper.text()).toContain('Tarefa pendente');

        wrapper.unmount();
    });

    it('applies date and pet filters to the API request', async () => {
        const wrapper = mountPage();
        await flushPromises();

        await wrapper.get('#progress-from').setValue('2026-11-01');
        await wrapper.get('#progress-to').setValue('2026-11-30');
        await wrapper.get('#progress-pet').setValue('2');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(2);
        expect(String(fetch.mock.calls[1][0])).toContain('from=2026-11-01');
        expect(String(fetch.mock.calls[1][0])).toContain('to=2026-11-30');
        expect(String(fetch.mock.calls[1][0])).toContain('pet_id=2');

        wrapper.unmount();
    });

    it('loads subsequent history pages and appends their entries', async () => {
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(jsonResponse(progressResponse({
                history: {
                    data: [progressResponse().history.data[0]],
                    links: { next: 'http://localhost/api/task-progress?page=2&from=2026-12-01&to=2026-12-04' },
                },
            })))
            .mockResolvedValueOnce(jsonResponse(progressResponse({
                history: {
                    data: [{ ...progressResponse().history.data[0], id: 9, title: 'Passear' }],
                    links: { next: null },
                },
            }))));

        const wrapper = mountPage();
        await flushPromises();
        await buttonWithText(wrapper, 'Carregar mais tarefas').trigger('click');
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(2);
        expect(String(fetch.mock.calls[1][0])).toContain('page=2');
        expect(wrapper.text()).toContain('Dar banho');
        expect(wrapper.text()).toContain('Passear');

        wrapper.unmount();
    });

    it('retries a failed second page without losing the loaded tasks', async () => {
        const firstTask = progressResponse().history.data[0];
        const secondTask = { ...firstTask, id: 9, title: 'Passear' };
        const secondPageUrl = 'http://localhost/api/task-progress?page=2&from=2026-12-01&to=2026-12-04';
        let secondPageAttempts = 0;

        vi.stubGlobal('fetch', vi.fn((url) => {
            if (String(url).includes('page=2')) {
                secondPageAttempts += 1;

                return Promise.resolve(secondPageAttempts === 1
                    ? jsonResponse({ message: 'Unavailable' }, 500)
                    : jsonResponse(progressResponse({
                        history: { data: [secondTask], links: { next: null } },
                    })));
            }

            return Promise.resolve(jsonResponse(progressResponse({
                history: { data: [firstTask], links: { next: secondPageUrl } },
            })));
        }));

        const wrapper = mountPage();
        await flushPromises();
        await buttonWithText(wrapper, 'Carregar mais tarefas').trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('Dar banho');
        expect(wrapper.text()).toContain('O servidor respondeu com erro (HTTP 500).');
        expect(String(fetch.mock.calls[1][0])).toBe(secondPageUrl);

        await buttonWithText(wrapper, 'Tentar novamente').trigger('click');
        await flushPromises();

        expect(String(fetch.mock.calls[2][0])).toBe(secondPageUrl);
        expect(wrapper.text()).toContain('Dar banho');
        expect(wrapper.text()).toContain('Passear');
        expect(secondPageAttempts).toBe(2);

        wrapper.unmount();
    });

    it('shows an empty state and resets filters to the initial period', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse(progressResponse({
            history: { data: [], links: { next: null } },
        }))));

        const wrapper = mountPage();
        await flushPromises();
        expect(wrapper.text()).toContain('Nenhuma tarefa neste período');

        await wrapper.get('#progress-pet').setValue('2');
        await buttonWithText(wrapper, 'Limpar').trigger('click');
        await flushPromises();

        expect(wrapper.get('#progress-from').element.value).toBe('2026-12-01');
        expect(wrapper.get('#progress-to').element.value).toBe('2026-12-04');
        expect(wrapper.get('#progress-pet').element.value).toBe('');

        wrapper.unmount();
    });

    it('shows loading and a retryable error when the API is unavailable', async () => {
        const resolvers = [];
        vi.stubGlobal('fetch', vi.fn()
            .mockImplementationOnce(() => new Promise((resolve) => resolvers.push(resolve)))
            .mockRejectedValueOnce(new TypeError('Network unavailable'))
            .mockResolvedValueOnce(jsonResponse(progressResponse())));

        const wrapper = mountPage();
        await nextTick();
        expect(wrapper.text()).toContain('Carregando progresso...');
        resolvers[0](jsonResponse(progressResponse()));
        await flushPromises();

        await wrapper.get('form').trigger('submit');
        await flushPromises();
        expect(wrapper.text()).toContain('Não foi possível conectar ao servidor');

        await buttonWithText(wrapper, 'Tentar novamente').trigger('click');
        await flushPromises();
        expect(wrapper.text()).not.toContain('Não foi possível conectar ao servidor');
        expect(wrapper.text()).toContain('Dar banho');

        wrapper.unmount();
    });

    it('shows an HTTP error for server failures instead of reporting a connection failure', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse({ message: 'Unavailable' }, 500)));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain('O servidor respondeu com erro (HTTP 500).');
        expect(wrapper.text()).not.toContain('Não foi possível conectar ao servidor');

        wrapper.unmount();
    });

    it('shows an invalid-response error for malformed JSON', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            json: vi.fn().mockRejectedValue(new SyntaxError('Unexpected token')),
        }));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain('O servidor retornou uma resposta inválida.');
        expect(wrapper.text()).not.toContain('Não foi possível conectar ao servidor');

        wrapper.unmount();
    });

    it('shows an invalid-response error for an incompatible JSON envelope', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse({
            metrics: [],
            history: { data: {} },
        })));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain('O servidor retornou dados incompletos.');
        expect(wrapper.text()).not.toContain('Não foi possível conectar ao servidor');

        wrapper.unmount();
    });

    it('preserves the HTTP error classification when a server failure has no JSON body', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
            ok: false,
            status: 500,
            json: vi.fn().mockRejectedValue(new SyntaxError('Unexpected token')),
        }));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain('O servidor respondeu com erro (HTTP 500).');
        expect(wrapper.text()).not.toContain('Não foi possível conectar ao servidor');

        wrapper.unmount();
    });

    it.each([
        [401, 'Sua sessão expirou. Entre novamente para continuar.'],
        [403, 'Você não tem autorização para consultar este progresso.'],
        [404, 'O progresso solicitado não foi encontrado.'],
        [422, 'Confira o período selecionado e tente novamente.'],
    ])('preserves the message for HTTP %i responses', async (status, message) => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse({ message: 'Request failed' }, status)));

        const wrapper = mountPage();
        await flushPromises();

        expect(wrapper.text()).toContain(message);

        wrapper.unmount();
    });
});
