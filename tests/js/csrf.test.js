import axios from 'axios';
import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';

// The entry point draws its own icon on load; the shared stubs only cover components.
vi.mock('@statamic/cms/ui', async (original) => ({ ...await original(), registerIconSetFromStrings: () => {} }));

/**
 * A second `XSRF-TOKEN` cookie (production on the same parent domain) can win
 * over the CP's own one. Laravel reads `X-CSRF-TOKEN` first, so every request
 * of this bundle has to carry the session token under that name.
 */
describe('CSRF header of the CP bundle', () => {
    let token = 'session-token';

    beforeAll(async () => {
        document.cookie = 'XSRF-TOKEN=foreign-cookie';
        vi.stubGlobal('Statamic', {
            booting: () => {},
            $config: { get: (key) => (key === 'csrfToken' ? token : undefined) },
        });
        await import('../../resources/js/cp.js');
    });

    afterAll(() => vi.unstubAllGlobals());

    const sent = async () => {
        let headers;
        await axios.post('/cp/anything', {}, {
            adapter: async (config) => {
                headers = config.headers;
                return { data: {}, status: 200, statusText: 'OK', headers: {}, config };
            },
        });
        return headers;
    };

    it('sends the session token as X-CSRF-TOKEN', async () => {
        expect((await sent())['X-CSRF-TOKEN']).toBe('session-token');
    });

    it('follows a token renewed after a re-login', async () => {
        token = 'renewed-token';
        expect((await sent())['X-CSRF-TOKEN']).toBe('renewed-token');
    });
});
