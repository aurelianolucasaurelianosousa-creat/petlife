import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    ProgressApiResponseError,
    requestProgressApi,
} from '../../resources/js/Modules/Progress/requestProgressApi.js';

function jsonResponse(payload, status = 200) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: vi.fn().mockResolvedValue(payload),
    };
}

beforeEach(() => {
    vi.stubGlobal('fetch', vi.fn());
});

afterEach(() => {
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/';
    vi.unstubAllGlobals();
});

describe('requestProgressApi response contracts', () => {
    it('rejects an object envelope for a collection GET', async () => {
        fetch.mockResolvedValue(jsonResponse({ data: { id: 1 } }));

        await expect(requestProgressApi('/api/pets/1/milestones'))
            .rejects.toBeInstanceOf(ProgressApiResponseError);
    });

    it('rejects an array envelope for an individual-resource GET', async () => {
        fetch.mockResolvedValue(jsonResponse({ data: [{ id: 1 }] }));

        await expect(requestProgressApi('/api/pets/1/milestones/1'))
            .rejects.toBeInstanceOf(ProgressApiResponseError);
    });

    it.each(['POST', 'PUT'])('rejects an array envelope for %s', async (method) => {
        fetch.mockResolvedValue(jsonResponse({ data: [{ id: 1 }] }));

        await expect(requestProgressApi('/api/pets/1/development-records', method, {
            description: 'Acompanhamento.',
            observed_at: '2026-12-10',
        })).rejects.toBeInstanceOf(ProgressApiResponseError);
    });

    it('accepts a DELETE response with HTTP 204 and no body', async () => {
        document.cookie = 'XSRF-TOKEN=csrf-token; path=/';
        fetch.mockResolvedValue({ ok: true, status: 204 });

        await expect(requestProgressApi('/api/pets/1/milestones/1', 'DELETE')).resolves.toBeNull();

        const [, options] = fetch.mock.calls[0];
        expect(options.headers['X-XSRF-TOKEN']).toBe('csrf-token');
        expect(options.body).toBeUndefined();
    });

    it('preserves the HTTP status when an error response is not JSON', async () => {
        fetch.mockResolvedValue({
            ok: false,
            status: 500,
            json: vi.fn().mockRejectedValue(new SyntaxError('Unexpected token <')),
        });

        await expect(requestProgressApi('/api/pets/1/milestones'))
            .rejects.toMatchObject({ status: 500 });
    });

    it('classifies a successful non-JSON response as invalid instead of a connection failure', async () => {
        fetch.mockResolvedValue({
            ok: true,
            status: 200,
            json: vi.fn().mockRejectedValue(new SyntaxError('Unexpected token <')),
        });

        await expect(requestProgressApi('/api/pets/1/milestones'))
            .rejects.toBeInstanceOf(ProgressApiResponseError);
    });

    it('preserves connection failures separately from HTTP and response errors', async () => {
        fetch.mockRejectedValue(new TypeError('Failed to fetch'));

        await expect(requestProgressApi('/api/pets/1/milestones'))
            .rejects.toBeInstanceOf(TypeError);
    });

    it.each([
        [
            'Development collection',
            '/api/pets/1/development-records',
            'GET',
            {
                data: [{ id: 1, description: 'Acompanhamento.', observed_at: '2026-12-10' }],
                links: { next: null },
                meta: { total: 1 },
            },
        ],
        [
            'individual resource',
            '/api/pets/1/milestones/1',
            'GET',
            { data: { id: 1, title: 'Primeiro passeio', occurred_at: '2026-12-10' } },
        ],
        [
            'created resource',
            '/api/pets/1/milestones',
            'POST',
            { data: { id: 1, title: 'Primeiro passeio', occurred_at: '2026-12-10' } },
        ],
        [
            'updated resource',
            '/api/pets/1/development-records/1',
            'PUT',
            { data: { id: 1, description: 'Acompanhamento atualizado.', observed_at: '2026-12-10' } },
        ],
    ])('accepts the valid %s envelope', async (_label, url, method, payload) => {
        fetch.mockResolvedValue(jsonResponse(payload, method === 'POST' ? 201 : 200));

        await expect(requestProgressApi(url, method, method === 'GET' ? null : {}))
            .resolves.toEqual(payload);
    });
});
