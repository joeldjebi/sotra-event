/*
 * Client de l'API pro (/api/v1), comme l'app mobile : jeton Bearer, en-têtes du terminal
 * (X-Device-Serial, X-App-Version), erreurs { message, code, errors } du serveur.
 */
export class ApiError extends Error {
    constructor(message, { status = 0, code = null, errors = null, network = false } = {}) {
        super(message);
        this.status = status;
        this.code = code;
        this.errors = errors;
        this.network = network;
    }
}

const state = { token: null, deviceSerial: null, version: '1.0.0', onUnauthorized: () => {} };

export function configure(options) {
    Object.assign(state, options);
}

export function setToken(token) {
    state.token = token;
}

/**
 * @param {string} path  chemin après /api/v1
 * @param {{ method?: string, body?: object|FormData, timeout?: number }} options
 */
export async function api(path, { method = 'GET', body = null, timeout = 10000 } = {}) {
    const headers = {
        Accept: 'application/json',
        'X-Device-Serial': state.deviceSerial ?? '',
        'X-App-Version': `web-${state.version}`,
    };

    if (state.token) {
        headers.Authorization = `Bearer ${state.token}`;
    }

    if (body && !(body instanceof FormData)) {
        headers['Content-Type'] = 'application/json';
    }

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeout);
    let response;

    try {
        response = await fetch(`/api/v1${path}`, {
            method,
            headers,
            body: body instanceof FormData ? body : body ? JSON.stringify(body) : null,
            signal: controller.signal,
            credentials: 'omit',
        });
    } catch (error) {
        throw new ApiError('Pas de réseau.', { network: true });
    } finally {
        clearTimeout(timer);
    }

    const payload = await response.json().catch(() => ({}));

    if (response.ok) {
        return payload;
    }

    const error = new ApiError(payload.message || `Erreur ${response.status}. Réessayez.`, {
        status: response.status,
        code: payload.code ?? null,
        errors: payload.errors ?? null,
    });

    if (response.status === 401 || payload.code === 'DEVICE_BLOCKED' || payload.code === 'ACCOUNT_NOT_ALLOWED') {
        state.onUnauthorized(error);
    }

    // 5xx et 429 : traités comme une absence de réseau (on réessaiera), sans perdre de scan.
    if (response.status >= 500 || response.status === 429) {
        error.network = true;
    }

    throw error;
}

/** Premier message d'erreur d'un champ (422). */
export function fieldError(error, field) {
    return error?.errors?.[field]?.[0] ?? null;
}
