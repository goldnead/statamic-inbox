/*
 * Laravel reads `X-CSRF-TOKEN` before `X-XSRF-TOKEN`. Without it, the axios
 * bundled here only sends the latter, taken from whatever `XSRF-TOKEN` cookie
 * the browser lists first. A production site on the same parent domain sets a
 * second cookie of that name, and the CP answers 419. The token is read on
 * every request, because a re-login inside the CP renews it.
 */
import axios from 'axios';

axios.interceptors.request.use((config) => {
    const token = window.Statamic?.$config?.get('csrfToken') ?? window.StatamicConfig?.csrfToken;
    if (token) config.headers['X-CSRF-TOKEN'] = token;

    return config;
});
