/*
 * ACCES TRANS Pro · app convoyeur, version web (PWA sur /pro).
 *
 * Même parcours que l'app mobile, par l'API pro : connexion (8 chiffres), missions du jour, étapes du trajet,
 * scan des Pass (caméra ou code saisi), liste d'embarquement, panne, mot de passe. Sans réseau : contrôle des
 * Pass avec le manifeste téléchargé, scans et positions GPS mis en file puis envoyés au retour du réseau.
 */
import { api, ApiError, configure, fieldError, setToken } from './api';
import * as store from './store';
import { decide } from './verifier';
import { cameraScanSupported, startScanner } from './scanner';
import * as sync from './sync';

const config = JSON.parse(document.getElementById('pro-config')?.textContent || '{}');
const root = document.getElementById('pro-app');

const state = {
    session: null,
    missions: [],
    online: navigator.onLine,
    pending: 0,
    lastSync: null,
    notice: null,
    scanner: null,
};

// ------------------------------------------------------------------ Outils

const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
const time = (iso) => (iso ? new Date(iso).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Abidjan' }) : '');
const number = (value) => new Intl.NumberFormat('fr-FR').format(value ?? 0);
const reasonLabel = (reason) => config.reasons?.[reason] ?? null;

function deviceSerial() {
    try {
        let serial = localStorage.getItem('acces-pro-device');

        if (!serial) {
            serial = `WEB-${sync.uuid().slice(0, 8).toUpperCase()}`;
            localStorage.setItem('acces-pro-device', serial);
        }

        return serial;
    } catch (error) {
        return 'WEB-PRIVE';
    }
}

const icons = {
    back: '<path d="M15 18l-6-6 6-6"/>',
    check: '<path d="M20 6L9 17l-5-5"/>',
    x: '<path d="M18 6L6 18M6 6l12 12"/>',
    alert: '<path d="M12 9v4m0 4h.01M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/>',
    camera: '<path d="M3 7V5a2 2 0 012-2h2M17 3h2a2 2 0 012 2v2M21 17v2a2 2 0 01-2 2h-2M7 21H5a2 2 0 01-2-2v-2M7 12h10"/>',
    user: '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    refresh: '<path d="M21 12a9 9 0 11-3-6.7L21 8M21 3v5h-5"/>',
    phone: '<path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6A19.8 19.8 0 012.1 4.2 2 2 0 014.1 2h3a2 2 0 012 1.7c.1.9.4 1.8.7 2.7a2 2 0 01-.5 2.1L8 9.8a16 16 0 006 6l1.3-1.3a2 2 0 012.1-.4c.9.3 1.8.6 2.7.7a2 2 0 011.7 2z"/>',
};

const icon = (name, classes = 'size-5') => `<svg class="${classes}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${icons[name]}</svg>`;

const button = 'inline-flex w-full items-center justify-center gap-2 rounded-2xl px-5 py-4 text-headline transition active:scale-[0.99] disabled:opacity-50';
const input = 'w-full rounded-xl border border-hairline bg-field px-4 py-3.5 text-body text-ink outline-none focus:border-brand focus:ring-2 focus:ring-brand/30';
const card = 'rounded-2xl bg-surface p-4 shadow-[var(--shadow-card)]';

function networkPill() {
    const pending = state.pending ? ` · ${state.pending} à envoyer` : '';

    return state.online
        ? `<span id="net-pill" class="rounded-full bg-success-soft px-2.5 py-1 text-caption font-semibold text-success">En ligne${pending}</span>`
        : `<span id="net-pill" class="rounded-full bg-warning-soft px-2.5 py-1 text-caption font-semibold text-warning">Hors ligne${pending}</span>`;
}

function layout(title, body, { back = null, subtitle = '' } = {}) {
    return `
        <header class="sticky top-0 z-20 border-b border-hairline bg-canvas/85 pt-[env(safe-area-inset-top)] backdrop-blur-xl">
            <div class="flex h-14 items-center gap-2 px-4">
                ${back ? `<a href="${back}" class="-ml-2 grid size-10 place-items-center rounded-full hover:bg-fill" aria-label="Retour">${icon('back', 'size-6')}</a>` : ''}
                <div class="min-w-0 flex-1">
                    <p class="truncate text-headline">${escape(title)}</p>
                    ${subtitle ? `<p class="truncate text-caption text-ink-secondary">${escape(subtitle)}</p>` : ''}
                </div>
                ${networkPill()}
            </div>
        </header>
        ${state.notice ? `<div class="px-4 pt-4"><p class="rounded-xl ${state.notice.tone === 'danger' ? 'bg-danger-soft text-danger' : 'bg-success-soft text-success'} px-4 py-3 text-subheadline font-medium">${escape(state.notice.text)}</p></div>` : ''}
        <main class="space-y-4 px-4 pt-4 pb-[calc(env(safe-area-inset-bottom)+2rem)]">${body}</main>`;
}

function notify(text, tone = 'success') {
    state.notice = { text, tone };
    clearTimeout(notify.timer);
    notify.timer = setTimeout(() => {
        state.notice = null;
        refreshView();
    }, 5000);
}

function field(name, label, attributes = '', error = null) {
    return `
        <label class="block space-y-1.5">
            <span class="text-subheadline font-medium">${label}</span>
            <input name="${name}" class="${input}" ${attributes}>
            ${error ? `<span class="block text-footnote text-danger">${escape(error)}</span>` : ''}
        </label>`;
}

// ------------------------------------------------------------------ Session

async function saveSession(data) {
    state.session = {
        token: data.token,
        user: data.user,
        mustChange: !!data.must_change_password,
    };
    setToken(data.token);
    await store.set('session', state.session);
}

async function logout(message = null) {
    if (state.session && state.online) {
        await api('/auth/logout', { method: 'POST', timeout: 4000 }).catch(() => null);
    }

    sync.stopTracking();
    state.scanner?.stop();
    state.scanner = null;
    state.session = null;
    state.missions = [];
    setToken(null);
    await store.clear();
    location.hash = '#/connexion';

    if (message) {
        notify(message, 'danger');
    }

    route();
}

configure({
    deviceSerial: deviceSerial(),
    version: config.version || '1.0.0',
    onUnauthorized: (error) => {
        if (state.session) {
            logout(error.code === 'DEVICE_BLOCKED' ? error.message : 'Session expirée : reconnectez-vous.');
        }
    },
});

/** Appel API de l'app : le changement de mot de passe obligatoire renvoie vers son écran. */
async function call(path, options) {
    try {
        return await api(path, options);
    } catch (error) {
        if (error.code === 'PASSWORD_CHANGE_REQUIRED' && state.session) {
            state.session.mustChange = true;
            await store.set('session', state.session);
            location.hash = '#/mot-de-passe';
        }

        throw error;
    }
}

// ------------------------------------------------------------------ Missions et manifestes

const ACTIVE = ['planifiee', 'vers_point', 'embarquement', 'en_route'];

async function loadMissions() {
    try {
        const response = await call('/me/missions');
        state.missions = response.data;
        await store.set('missions', state.missions);
        await store.set('missions-at', new Date().toISOString());
    } catch (error) {
        state.missions = await store.get('missions', []);

        if (!error.network) {
            throw error;
        }
    }

    sync.track(state.missions);

    return state.missions;
}

async function downloadManifest(mission) {
    const response = await call(`/missions/${mission.id}/manifest`, { timeout: 60000 });
    await store.set(`manifest:${mission.id}`, response.data);

    return response.data;
}

/** Télécharge les manifestes des missions à venir ou en cours (contrôle hors ligne). */
async function prepareOffline({ force = false } = {}) {
    if (!state.online) {
        return;
    }

    const soon = Date.now() + 36 * 3600 * 1000;

    for (const mission of state.missions.filter((item) => ACTIVE.includes(item.status) && new Date(item.planned_departure_at).getTime() <= soon)) {
        const existing = await store.get(`manifest:${mission.id}`);
        const age = existing ? Date.now() - new Date(existing.generated_at).getTime() : Infinity;

        if (force || age > 10 * 60 * 1000) {
            await downloadManifest(mission).catch(() => null);
        }
    }

    refreshView();
}

async function usedCodes(missionId) {
    return new Set(await store.get(`used:${missionId}`, []));
}

async function markUsed(missionId, code) {
    const used = await usedCodes(missionId);
    used.add(code);
    await store.set(`used:${missionId}`, [...used]);
}

async function addHistory(missionId, entry) {
    const history = await store.get(`history:${missionId}`, []);
    history.unshift(entry);
    await store.set(`history:${missionId}`, history.slice(0, 300));
}

sync.onChange(async (event) => {
    state.pending = await sync.pendingScans();

    if (event.type === 'synced') {
        state.lastSync = new Date();
        let conflicts = 0;
        const byUuid = new Map(event.results.map((result) => [result.client_uuid, result]));

        for (const mission of state.missions) {
            const history = await store.get(`history:${mission.id}`, []);
            let changed = false;

            history.forEach((entry) => {
                const result = byUuid.get(entry.uuid);

                if (result) {
                    changed = true;
                    entry.pending = false;
                    entry.corrected = result.result !== entry.result || result.conflict;
                    entry.result = result.result;
                    entry.message = result.conflict ? 'Conflit : Pass déjà accepté sur un autre terminal' : result.message;
                    conflicts += result.conflict ? 1 : 0;
                }
            });

            if (changed) {
                await store.set(`history:${mission.id}`, history);
            }
        }

        notify(`${event.results.length} scan(s) envoyé(s)${conflicts ? ` · ${conflicts} conflit(s) à signaler` : ''}.`, conflicts ? 'danger' : 'success');
    }

    if (event.type === 'arrived') {
        await loadMissions().catch(() => null);
    }

    updateLiveBits();

    if (event.type !== 'queue' && event.type !== 'gps') {
        refreshView();
    }
});

// ------------------------------------------------------------------ Écrans

function loginView(error = null, values = {}) {
    return `
        <main class="flex min-h-dvh flex-col justify-center px-6 py-10">
            <div class="mb-8 text-center">
                <div class="mx-auto mb-4 grid size-16 place-items-center rounded-2xl bg-[#0f1b2d] text-white">${icon('camera', 'size-8')}</div>
                <h1 class="text-title-2">ACCES TRANS Pro</h1>
                <p class="mt-1 text-subheadline text-ink-secondary">App convoyeur</p>
            </div>
            ${state.notice ? `<p class="mb-4 rounded-xl bg-danger-soft px-4 py-3 text-subheadline text-danger">${escape(state.notice.text)}</p>` : ''}
            <form data-form="login" class="space-y-4">
                ${field('phone', 'Numéro de téléphone', `type="tel" inputmode="tel" autocomplete="username" required value="${escape(values.phone ?? '')}"`, error?.errors?.phone?.[0])}
                ${field('password', 'Mot de passe (8 chiffres)', 'type="password" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" autocomplete="current-password" required')}
                ${error && !error.errors ? `<p class="text-subheadline text-danger">${escape(error.message)}</p>` : ''}
                <button class="${button} bg-brand text-white">Se connecter</button>
            </form>
            <a href="#/oubli" class="mt-6 block text-center text-subheadline font-medium text-brand-text">Mot de passe oublié</a>
            <p class="mt-10 text-center text-footnote text-ink-tertiary">Identifiant et mot de passe envoyés par SMS par votre compagnie.</p>
        </main>`;
}

function forgotView(step = 'phone', error = null, phone = '') {
    const body = step === 'phone'
        ? `<form data-form="otp" class="space-y-4">
               <p class="text-subheadline text-ink-secondary">Un code vous est envoyé par SMS.</p>
               ${field('phone', 'Numéro de téléphone', `type="tel" inputmode="tel" required value="${escape(phone)}"`, fieldError(error, 'phone'))}
               ${error && !error.errors ? `<p class="text-subheadline text-danger">${escape(error.message)}</p>` : ''}
               <button class="${button} bg-brand text-white">Recevoir le code</button>
           </form>`
        : `<form data-form="reset" class="space-y-4">
               <input type="hidden" name="phone" value="${escape(phone)}">
               <p class="text-subheadline text-ink-secondary">Code envoyé au ${escape(phone)}.</p>
               ${field('code', 'Code reçu par SMS', 'inputmode="numeric" autocomplete="one-time-code" required', fieldError(error, 'code'))}
               ${field('password', 'Nouveau mot de passe (8 chiffres)', 'type="password" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" required', fieldError(error, 'password'))}
               ${field('password_confirmation', 'Confirmer le mot de passe', 'type="password" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" required')}
               ${error && !error.errors ? `<p class="text-subheadline text-danger">${escape(error.message)}</p>` : ''}
               <button class="${button} bg-brand text-white">Valider et me connecter</button>
           </form>`;

    return layout('Mot de passe oublié', body, { back: '#/connexion' });
}

function passwordView(error = null) {
    const forced = state.session?.mustChange;
    const suggested = location.hash.includes('premiere');

    return layout('Mon mot de passe', `
        <div class="${card} space-y-1">
            <p class="text-headline">${forced ? 'Choisissez votre mot de passe' : suggested ? 'Personnalisez votre mot de passe' : 'Changer de mot de passe'}</p>
            <p class="text-subheadline text-ink-secondary">${forced
                ? 'Obligatoire avant d\'utiliser l\'app.'
                : 'Facultatif. 8 chiffres, pas une suite évidente (12345678, 11111111). Vos autres appareils seront déconnectés.'}</p>
        </div>
        <form data-form="password" class="space-y-4">
            ${field('current_password', 'Mot de passe actuel', 'type="password" inputmode="numeric" maxlength="8" required', fieldError(error, 'current_password'))}
            ${field('password', 'Nouveau mot de passe (8 chiffres)', 'type="password" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" required', fieldError(error, 'password'))}
            ${field('password_confirmation', 'Confirmer', 'type="password" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" required')}
            ${error && !error.errors ? `<p class="text-subheadline text-danger">${escape(error.message)}</p>` : ''}
            <button class="${button} bg-brand text-white">Enregistrer</button>
            ${forced ? '' : `<a href="#/" class="${button} bg-fill text-ink">Plus tard</a>`}
        </form>`, { back: forced ? null : '#/compte' });
}

function statusPill(mission) {
    const tones = {
        planifiee: 'bg-fill text-ink-secondary',
        vers_point: 'bg-warning-soft text-warning',
        embarquement: 'bg-warning-soft text-warning',
        en_route: 'bg-success-soft text-success',
        arrivee: 'bg-success-soft text-success',
        incident: 'bg-danger-soft text-danger',
        terminee: 'bg-fill text-ink-secondary',
    };

    return `<span class="rounded-full px-2.5 py-1 text-caption font-semibold ${tones[mission.status] ?? 'bg-fill'}">${escape(mission.status_label)}</span>`;
}

function dayLabel(iso) {
    const options = { timeZone: 'Africa/Abidjan' };
    const key = (date) => date.toLocaleDateString('fr-FR', options);
    const date = new Date(iso);
    const today = new Date();
    const tomorrow = new Date(Date.now() + 86400000);

    if (key(date) === key(today)) {
        return "Aujourd'hui";
    }

    if (key(date) === key(tomorrow)) {
        return 'Demain';
    }

    const label = date.toLocaleDateString('fr-FR', { ...options, weekday: 'long', day: 'numeric', month: 'long' });

    return label.charAt(0).toUpperCase() + label.slice(1);
}

async function homeView() {
    const user = state.session.user;
    const at = await store.get('missions-at');
    const groups = new Map();

    for (const mission of state.missions) {
        const manifest = await store.get(`manifest:${mission.id}`);
        const soon = new Date(mission.planned_departure_at).getTime() <= Date.now() + 36 * 3600 * 1000;
        const ready = manifest
            ? `<span class="text-success">Prêt hors ligne · ${number(manifest.passes.length)} Pass</span>`
            : ACTIVE.includes(mission.status) && soon ? '<span class="text-warning">Manifeste à télécharger (réseau requis)</span>' : '';
        const label = dayLabel(mission.planned_departure_at);

        if (!groups.has(label)) {
            groups.set(label, []);
        }

        groups.get(label).push(`
            <a href="#/mission/${mission.id}" class="${card} block space-y-2 active:scale-[0.995]">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-title-3 font-rounded">${time(mission.planned_departure_at)} · ${mission.direction === 'aller' ? 'Aller' : 'Retour'}</p>
                    ${statusPill(mission)}
                </div>
                <p class="text-headline">${escape(mission.event.name)}</p>
                <p class="text-subheadline text-ink-secondary">${escape(mission.origin)} → ${escape(mission.destination)}</p>
                <p class="text-footnote text-ink-secondary">Bus ${escape(mission.bus?.number ?? '—')} · ${number(mission.on_board)}/${number(mission.capacity)} à bord · ${escape(mission.offer)}</p>
                ${ready ? `<p class="text-footnote">${ready}</p>` : ''}
            </a>`);
    }

    const sections = [...groups.entries()].map(([label, cards]) => `
        <section class="space-y-3">
            <h2 class="px-1 text-headline">${escape(label)}</h2>
            ${cards.join('')}
        </section>`).join('');

    return layout(`Bonjour ${user.first_name ?? ''}`, `
        <div class="flex items-center justify-between">
            <p class="text-subheadline text-ink-secondary">${escape(user.company?.name ?? '')} · mes missions</p>
            <button data-action="refresh" class="flex items-center gap-1.5 rounded-full bg-fill px-3 py-1.5 text-footnote font-medium">${icon('refresh', 'size-4')} Actualiser</button>
        </div>
        ${sections || `<div class="${card} text-center text-subheadline text-ink-secondary">Aucune mission affectée pour le moment.<br>Votre compagnie vous affecte à un bus : la mission apparaît ici.</div>`}
        <p class="text-center text-caption text-ink-tertiary">${at ? `Liste mise à jour à ${time(at)}` : ''}${state.lastSync ? ` · envoi à ${time(state.lastSync.toISOString())}` : ''}</p>
        <a href="#/compte" class="${button} bg-fill text-ink">${icon('user')} Mon compte</a>`);
}

async function missionView(mission) {
    const manifest = await store.get(`manifest:${mission.id}`);
    const history = await store.get(`history:${mission.id}`, []);
    const gps = sync.trackingState();
    const tracked = gps.missionId === mission.id;

    const steps = mission.steps.map((step) => `
        <li class="flex items-center gap-3">
            <span class="grid size-7 shrink-0 place-items-center rounded-full ${step.done ? 'bg-success text-white' : 'bg-fill text-ink-tertiary'}">${step.done ? icon('check', 'size-4') : ''}</span>
            <span class="flex-1 text-subheadline ${step.done ? '' : 'text-ink-secondary'}">${escape(step.label)}</span>
            <span class="text-footnote text-ink-secondary">${time(step.at)}</span>
        </li>`).join('');

    const stops = mission.stops.length ? `
        <div class="${card} space-y-2">
            <p class="text-headline">Arrêts</p>
            ${mission.stops.map((stop) => `<p class="flex justify-between text-subheadline"><span>${escape(stop.name)}</span><span class="text-ink-secondary">${stop.waiting ? `${stop.waiting} attendu(s)` : ''}</span></p>`).join('')}
        </div>` : '';

    const recent = history.slice(0, 8).map((entry) => `
        <li class="flex items-center gap-3 py-1.5">
            <span class="size-2.5 shrink-0 rounded-full ${entry.result === 'vert' ? 'bg-success' : entry.result === 'orange' ? 'bg-warning' : 'bg-danger'}"></span>
            <span class="min-w-0 flex-1 truncate text-subheadline">${entry.passenger || entry.code
                ? `${escape(entry.passenger ?? entry.code)}${entry.message && entry.result !== 'vert' ? ` · <span class="text-ink-secondary">${escape(entry.message)}</span>` : ''}`
                : escape(entry.message ?? 'Code inconnu')}</span>
            <span class="text-caption text-ink-tertiary">${entry.pending ? 'à envoyer' : time(entry.at)}</span>
        </li>`).join('');

    return layout(mission.event.name, `
        <div class="${card} space-y-1">
            <p class="text-title-3 font-rounded">${time(mission.planned_departure_at)} · ${mission.direction === 'aller' ? 'Aller' : 'Retour'} ${statusPill(mission)}</p>
            <p class="text-subheadline">${escape(mission.origin)} → ${escape(mission.destination)}</p>
            <p class="text-footnote text-ink-secondary">Point : ${escape(mission.boarding_point.commune)} · ${escape(mission.boarding_point.place)}</p>
            <p class="text-footnote text-ink-secondary">Bus ${escape(mission.bus?.number ?? '—')} ${mission.bus?.plate ? `(${escape(mission.bus.plate)})` : ''} · offre ${escape(mission.offer)}${mission.driver ? ` · chauffeur ${escape(mission.driver.name)}` : ''}</p>
            <p class="pt-1 text-headline"><span id="on-board">${number(mission.on_board)}</span> / ${number(mission.capacity)} à bord</p>
        </div>

        ${mission.next_action ? `
            <button data-action="step" data-path="${escape(mission.next_action.path)}" class="${button} bg-[#0f1b2d] text-white dark:bg-white dark:text-[#0f1b2d]" ${state.online ? '' : 'disabled'}>${escape(mission.next_action.label)}</button>
            ${state.online ? '' : '<p class="-mt-2 text-center text-footnote text-warning">Étape à signaler dès le retour du réseau (le premier scan vaut « au point »).</p>'}` : ''}

        ${ACTIVE.includes(mission.status) || mission.status === 'arrivee' ? `
            <a href="#/scan/${mission.id}" class="${button} bg-brand text-white">${icon('camera', 'size-6')} Scanner les Pass</a>
            <p class="-mt-2 text-center text-footnote ${manifest ? 'text-ink-secondary' : 'text-warning'}">${manifest
                ? `Contrôle hors ligne prêt · ${number(manifest.passes.length)} Pass · ${time(manifest.generated_at)}`
                : 'Manifeste non téléchargé : sans réseau, les Pass ne pourront pas être contrôlés.'}
                ${state.online ? ' · <button data-action="manifest" class="font-medium text-brand-text">Mettre à jour</button>' : ''}</p>` : ''}

        <div class="${card}">
            <p class="mb-3 text-headline">Étapes du trajet</p>
            <ul class="space-y-3">${steps}</ul>
            ${tracked ? `<p class="mt-3 text-footnote ${gps.error ? 'text-danger' : 'text-success'}">${escape(gps.error ?? 'GPS actif : gardez cette page ouverte, écran allumé.')}</p>` : ''}
        </div>

        ${stops}

        <div class="${card}">
            <div class="flex items-center justify-between">
                <p class="text-headline">Derniers scans</p>
                <button data-action="boarding" class="text-footnote font-medium text-brand-text" ${state.online ? '' : 'disabled'}>Liste d'embarquement</button>
            </div>
            ${recent ? `<ul class="mt-2 divide-y divide-hairline">${recent}</ul>` : '<p class="mt-2 text-subheadline text-ink-secondary">Aucun scan pour l\'instant.</p>'}
            <div id="boarding-list"></div>
        </div>

        <a href="#/panne/${mission.id}" class="${button} border border-danger/40 text-danger">${icon('alert')} Signaler une panne</a>
        ${mission.depot_phone ? `<a href="tel:${escape(mission.depot_phone)}" class="${button} bg-fill text-ink">${icon('phone')} Appeler le dépôt</a>` : ''}`,
    { back: '#/', subtitle: `Bus ${mission.bus?.number ?? '—'} · ${mission.status_label}` });
}

function scanView(mission) {
    const camera = cameraScanSupported();

    return `
        <div class="fixed inset-0 z-30 flex flex-col bg-black text-white">
            <div class="flex items-center gap-2 px-4 pt-[calc(env(safe-area-inset-top)+0.5rem)] pb-2">
                <a href="#/mission/${mission.id}" class="-ml-2 grid size-10 place-items-center rounded-full bg-white/10" aria-label="Retour">${icon('back', 'size-6')}</a>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-headline">Bus ${escape(mission.bus?.number ?? '—')} · ${mission.direction === 'aller' ? 'Aller' : 'Retour'}</p>
                    <p class="text-caption text-white/70"><span id="scan-count">${number(mission.on_board)}</span>/${number(mission.capacity)} à bord · <span id="scan-pending">${state.pending ? `${state.pending} à envoyer` : 'tout est envoyé'}</span></p>
                </div>
                ${networkPill()}
            </div>
            <div class="relative flex-1 overflow-hidden">
                ${camera
                    ? `<video id="scan-video" class="absolute inset-0 size-full object-cover" playsinline muted></video>
                       <div class="pointer-events-none absolute inset-0 grid place-items-center"><div class="size-64 rounded-3xl border-4 border-white/80 shadow-[0_0_0_9999px_rgb(0_0_0/0.35)]"></div></div>
                       <p id="scan-hint" class="absolute inset-x-0 bottom-4 text-center text-subheadline text-white/80">Placez le QR du Pass dans le cadre</p>`
                    : `<div class="grid h-full place-items-center p-8 text-center text-subheadline text-white/80">Ce navigateur ne lit pas les QR à la caméra.<br>Utilisez Chrome sur Android, ou saisissez le code du Pass ci-dessous.</div>`}
                <div id="scan-result" class="absolute inset-0 hidden"></div>
            </div>
            <form data-form="manual" class="flex gap-2 bg-black px-4 pt-3 pb-[calc(env(safe-area-inset-bottom)+0.75rem)]">
                <input name="code" class="min-w-0 flex-1 rounded-xl bg-white/10 px-4 py-3 text-body uppercase text-white placeholder:text-white/50 outline-none" placeholder="ET-2611-0315-COC" autocapitalize="characters" autocomplete="off">
                <button class="rounded-xl bg-white px-4 font-semibold text-black">Valider</button>
            </form>
        </div>`;
}

function showResult(outcome) {
    const panel = document.getElementById('scan-result');

    if (!panel) {
        return;
    }

    const tones = {
        vert: ['bg-[#1f8a3b]', 'check', 'Montée OK'],
        orange: ['bg-[#c26a00]', 'alert', 'Montée · à vérifier'],
        rouge: ['bg-[#c4121f]', 'x', 'Refusé'],
    };
    const [background, symbol, title] = tones[outcome.result] ?? tones.rouge;

    panel.className = `absolute inset-0 flex flex-col items-center justify-center gap-3 p-8 text-center ${background}`;
    panel.innerHTML = `
        ${icon(symbol, 'size-24')}
        <p class="text-large-title">${title}</p>
        ${outcome.pass?.passenger ? `<p class="text-title-2">${escape(outcome.pass.passenger)}</p>` : ''}
        ${outcome.result !== 'vert' || outcome.message !== 'Pass valide' ? `<p class="text-title-3">${escape(outcome.message)}</p>` : ''}
        ${outcome.pass?.code ? `<p class="font-mono text-subheadline text-white/80">${escape(outcome.pass.code)}</p>` : ''}
        <p class="text-footnote text-white/80">${outcome.offline ? 'Contrôle hors ligne · envoyé au retour du réseau' : ''}</p>
        <p class="mt-6 text-footnote text-white/70">Touchez pour scanner le suivant</p>`;

    navigator.vibrate?.(outcome.result === 'vert' ? 80 : outcome.result === 'orange' ? [80, 80, 80] : [300, 100, 300]);
    state.scanner?.pause(true);

    const close = () => {
        panel.className = 'absolute inset-0 hidden';
        state.scanner?.pause(false);
        clearTimeout(showResult.timer);
    };

    panel.onclick = close;
    clearTimeout(showResult.timer);
    showResult.timer = setTimeout(close, outcome.result === 'rouge' ? 4000 : 2500);
}

let scanning = false;

async function processScan(mission, value) {
    if (scanning || !value.trim()) {
        return;
    }

    scanning = true;
    const clientUuid = sync.uuid();
    const scannedAt = new Date();
    let outcome = null;

    try {
        if (navigator.onLine) {
            try {
                const response = await call('/scans', { method: 'POST', body: { mission_id: mission.id, input: value, client_uuid: clientUuid }, timeout: 5000 });
                outcome = { ...response.data, offline: false };
                mission.on_board = response.data.on_board;
            } catch (error) {
                if (!error.network) {
                    outcome = { result: 'rouge', reason: error.code, message: error.message, pass: null, offline: false };
                }
            }
        }

        if (!outcome) {
            const manifest = await store.get(`manifest:${mission.id}`);

            if (!manifest) {
                showResult({ result: 'rouge', message: 'Manifeste non téléchargé : contrôle impossible sans réseau.', pass: null });

                return;
            }

            const decision = await decide(value, manifest, await usedCodes(mission.id), Math.floor(scannedAt.getTime() / 1000));
            outcome = {
                result: decision.result,
                reason: decision.reason,
                message: reasonLabel(decision.reason) ?? 'Pass valide',
                pass: decision.pass ? { code: decision.pass.code, passenger: decision.pass.passenger } : null,
                offline: true,
            };

            await sync.queueScan({ mission_id: mission.id, input: value, client_uuid: clientUuid, scanned_at: scannedAt.toISOString() });

            if (outcome.result !== 'rouge') {
                mission.on_board += 1;
            }
        }

        if (outcome.result !== 'rouge' && outcome.pass?.code) {
            await markUsed(mission.id, outcome.pass.code);
        }

        await addHistory(mission.id, {
            uuid: clientUuid,
            at: scannedAt.toISOString(),
            result: outcome.result,
            message: outcome.message,
            passenger: outcome.pass?.passenger ?? null,
            code: outcome.pass?.code ?? null,
            pending: outcome.offline,
        });

        showResult(outcome);
        updateLiveBits();
    } finally {
        scanning = false;
    }
}

function breakdownView(mission, error = null) {
    const types = (config.breakdownTypes ?? []).map((type, index) => `
        <label class="flex items-center gap-3 rounded-xl border border-hairline bg-surface px-4 py-3.5 has-[:checked]:border-danger has-[:checked]:bg-danger-soft">
            <input type="radio" name="type" value="${escape(type.value)}" ${index === 0 ? 'required' : ''} class="size-5 accent-[var(--color-danger)]">
            <span class="text-body">${escape(type.label)}</span>
        </label>`).join('');

    return layout('Signaler une panne', `
        <p class="text-subheadline text-ink-secondary">Bus ${escape(mission.bus?.number ?? '—')} · l'alerte part au service technique avec votre position.</p>
        <form data-form="breakdown" class="space-y-4">
            <div class="space-y-2">${types}</div>
            ${fieldError(error, 'type') ? `<p class="text-footnote text-danger">${escape(fieldError(error, 'type'))}</p>` : ''}
            <label class="block space-y-1.5">
                <span class="text-subheadline font-medium">Précisions (facultatif)</span>
                <textarea name="details" rows="3" maxlength="1000" class="${input}"></textarea>
            </label>
            <label class="block space-y-1.5">
                <span class="text-subheadline font-medium">Photos (4 au plus)</span>
                <input type="file" name="photos" accept="image/*" capture="environment" multiple class="block w-full text-subheadline">
                ${fieldError(error, 'photos') ? `<span class="block text-footnote text-danger">${escape(fieldError(error, 'photos'))}</span>` : ''}
            </label>
            ${error && !error.errors ? `<p class="text-subheadline text-danger">${escape(error.message)}</p>` : ''}
            <button class="${button} bg-danger text-white">Envoyer l'alerte</button>
        </form>
        <div class="${card} space-y-3">
            <p class="text-headline">Sans réseau data</p>
            ${config.breakdownSmsNumber
                ? `<p class="text-subheadline text-ink-secondary">Envoyez un SMS : <span class="font-mono">PANNE ${escape(mission.bus?.number ?? '')} MOTEUR fumée</span></p>
                   <a data-sms href="sms:${escape(config.breakdownSmsNumber)}?body=${encodeURIComponent(`PANNE ${mission.bus?.number ?? ''} MOTEUR`)}" class="${button} bg-fill text-ink">Préparer le SMS</a>`
                : '<p class="text-subheadline text-ink-secondary">Appelez le dépôt.</p>'}
            ${mission.depot_phone ? `<a href="tel:${escape(mission.depot_phone)}" class="${button} bg-fill text-ink">${icon('phone')} Appeler le dépôt</a>` : ''}
        </div>`, { back: `#/mission/${mission.id}` });
}

function currentPosition() {
    return new Promise((resolve) => {
        if (!navigator.geolocation) {
            resolve(null);

            return;
        }

        navigator.geolocation.getCurrentPosition((position) => resolve(position.coords), () => resolve(null), { enableHighAccuracy: true, timeout: 6000, maximumAge: 30000 });
    });
}

function accountView() {
    const user = state.session.user;

    return layout('Mon compte', `
        <div class="${card} space-y-1">
            <p class="text-headline">${escape(`${user.first_name ?? ''} ${user.last_name ?? ''}`)}</p>
            <p class="text-subheadline text-ink-secondary">${escape(user.phone)} · ${escape(user.company?.name ?? '')}</p>
        </div>
        <a href="#/mot-de-passe" class="${button} bg-fill text-ink">Changer mon mot de passe</a>
        <button data-action="sync" class="${button} bg-fill text-ink" ${state.online ? '' : 'disabled'}>Envoyer maintenant (${state.pending} scan(s) en attente)</button>
        <button data-action="logout" class="${button} border border-danger/40 text-danger">Se déconnecter</button>
        <p class="text-center text-caption text-ink-tertiary">Version web ${escape(config.version)} · terminal ${escape(deviceSerial())}</p>`, { back: '#/' });
}

// ------------------------------------------------------------------ Navigation

function render(html) {
    root.innerHTML = html;
}

function stopScanner() {
    state.scanner?.stop();
    state.scanner = null;
}

function missionFrom(hash) {
    const id = Number(hash.split('/')[2]);

    return state.missions.find((mission) => mission.id === id) ?? null;
}

async function route() {
    const hash = location.hash || '#/';
    stopScanner();

    if (!state.session) {
        if (hash.startsWith('#/oubli')) {
            render(forgotView());
        } else {
            render(loginView());
        }

        return;
    }

    if (state.session.mustChange && !hash.startsWith('#/mot-de-passe')) {
        location.hash = '#/mot-de-passe';

        return;
    }

    if (hash.startsWith('#/mot-de-passe')) {
        render(passwordView());
    } else if (hash.startsWith('#/compte')) {
        render(accountView());
    } else if (hash.startsWith('#/mission/') || hash.startsWith('#/scan/') || hash.startsWith('#/panne/')) {
        const mission = missionFrom(hash);

        if (!mission) {
            location.hash = '#/';

            return;
        }

        if (hash.startsWith('#/scan/')) {
            render(scanView(mission));
            const video = document.getElementById('scan-video');

            if (video) {
                startScanner(video, (value) => processScan(mission, value))
                    .then((scanner) => {
                        if (location.hash.startsWith('#/scan/')) {
                            state.scanner = scanner;
                        } else {
                            scanner.stop();
                        }
                    })
                    .catch(() => {
                        const hint = document.getElementById('scan-hint');

                        if (hint) {
                            hint.textContent = 'Caméra refusée : autorisez la caméra pour ce site, ou saisissez le code.';
                        }
                    });
            }
        } else if (hash.startsWith('#/panne/')) {
            render(breakdownView(mission));
        } else {
            render(await missionView(mission));
        }
    } else {
        render(await homeView());
    }
}

/** Redessine l'écran courant, sauf ceux où l'on saisit ou scanne. */
async function refreshView() {
    const hash = location.hash || '#/';

    if (!state.session || hash.startsWith('#/scan/') || hash.startsWith('#/panne/') || hash.startsWith('#/mot-de-passe') || hash.startsWith('#/oubli')) {
        updateLiveBits();

        return;
    }

    const scroll = window.scrollY;
    await route();
    window.scrollTo(0, scroll);
}

function updateLiveBits() {
    const pill = document.getElementById('net-pill');

    if (pill) {
        pill.outerHTML = networkPill();
    }

    const pending = document.getElementById('scan-pending');

    if (pending) {
        pending.textContent = state.pending ? `${state.pending} à envoyer` : 'tout est envoyé';
    }

    const mission = missionFrom(location.hash);
    const count = document.getElementById('scan-count');

    if (count && mission) {
        count.textContent = number(mission.on_board);
    }
}

// ------------------------------------------------------------------ Actions

root.addEventListener('submit', async (event) => {
    const form = event.target.closest('form[data-form]');

    if (!form) {
        return;
    }

    event.preventDefault();
    const data = Object.fromEntries(new FormData(form));
    const submit = form.querySelector('button:not([type=button])');

    if (submit) {
        submit.disabled = true;
    }

    try {
        switch (form.dataset.form) {
            case 'login': {
                try {
                    const response = await api('/auth/login', {
                        method: 'POST',
                        body: { phone: data.phone, password: data.password, audience: 'staff', device_name: `Navigateur web · ${deviceSerial()}` },
                    });

                    if (!response.data.abilities.includes('conveyor')) {
                        setToken(response.data.token);
                        await api('/auth/logout', { method: 'POST' }).catch(() => null);
                        setToken(null);
                        render(loginView(new ApiError('La version web est réservée aux convoyeurs. Techniciens : utilisez l\'app mobile.'), data));

                        return;
                    }

                    await saveSession(response.data);
                    state.notice = null;
                    await afterLogin(response.data.password_change_suggested ? '#/mot-de-passe/premiere' : '#/');
                } catch (error) {
                    render(loginView(error.network ? new ApiError('Pas de réseau : la connexion demande du réseau.') : error, data));
                }

                break;
            }
            case 'otp': {
                try {
                    await api('/auth/otp', { method: 'POST', body: { phone: data.phone, audience: 'staff' } });
                    render(forgotView('code', null, data.phone));
                } catch (error) {
                    render(forgotView('phone', error, data.phone));
                }

                break;
            }
            case 'reset': {
                try {
                    const response = await api('/auth/password/reset', {
                        method: 'POST',
                        body: { ...data, audience: 'staff', device_name: `Navigateur web · ${deviceSerial()}` },
                    });

                    if (!response.data.abilities.includes('conveyor')) {
                        render(forgotView('code', new ApiError('La version web est réservée aux convoyeurs.'), data.phone));

                        return;
                    }

                    await saveSession(response.data);
                    notify('Mot de passe enregistré.');
                    await afterLogin('#/');
                } catch (error) {
                    render(forgotView('code', error, data.phone));
                }

                break;
            }
            case 'password': {
                try {
                    await call('/auth/password', { method: 'POST', body: data });
                    state.session.mustChange = false;
                    await store.set('session', state.session);
                    notify('Mot de passe modifié.');
                    location.hash = '#/';
                    await loadMissions().catch(() => null);
                    prepareOffline();
                    route();
                } catch (error) {
                    render(passwordView(error.network ? new ApiError('Pas de réseau : réessayez avec du réseau.') : error));
                }

                break;
            }
            case 'manual': {
                const mission = missionFrom(location.hash);
                form.reset();

                if (mission) {
                    await processScan(mission, String(data.code ?? '').toUpperCase());
                }

                break;
            }
            case 'breakdown': {
                const mission = missionFrom(location.hash);
                const body = new FormData();
                body.append('mission_id', mission.id);
                body.append('type', data.type);

                if (data.details) {
                    body.append('details', data.details);
                }

                [...(form.querySelector('[name=photos]')?.files ?? [])].slice(0, 4).forEach((photo) => body.append('photos[]', photo));
                const coords = await currentPosition();

                if (coords) {
                    body.append('latitude', coords.latitude);
                    body.append('longitude', coords.longitude);
                    body.append('accuracy_m', Math.min(10000, Math.round(coords.accuracy ?? 0)));
                }

                try {
                    const response = await call('/breakdowns', { method: 'POST', body, timeout: 60000 });
                    notify(`Alerte envoyée (${response.data.urgency_label}) : le service technique est prévenu.`, 'danger');
                    await loadMissions().catch(() => null);
                    location.hash = `#/mission/${mission.id}`;
                } catch (error) {
                    render(breakdownView(mission, error.network
                        ? new ApiError('Pas de réseau : envoyez le SMS ou appelez le dépôt (ci-dessous).')
                        : error));
                    const sms = document.querySelector('[data-sms]');

                    if (sms && data.type) {
                        sms.href = `sms:${config.breakdownSmsNumber}?body=${encodeURIComponent(`PANNE ${mission.bus?.number ?? ''} ${data.type.toUpperCase()} ${data.details ?? ''}`.trim())}`;
                    }
                }

                break;
            }
        }
    } finally {
        if (submit?.isConnected) {
            submit.disabled = false;
        }
    }
});

root.addEventListener('click', async (event) => {
    const target = event.target.closest('[data-action]');

    if (!target) {
        return;
    }

    const action = target.dataset.action;
    target.disabled = true;

    try {
        if (action === 'refresh') {
            await loadMissions();
            await sync.flushAll();
            await prepareOffline();
            refreshView();
        }

        if (action === 'manifest') {
            const mission = missionFrom(location.hash);
            await downloadManifest(mission);
            notify('Manifeste à jour.');
            refreshView();
        }

        if (action === 'step') {
            const mission = missionFrom(location.hash);
            const response = await call(target.dataset.path, { method: 'POST' });
            Object.assign(mission, response.data);
            await store.set('missions', state.missions);
            sync.track(state.missions);
            notify(`${mission.steps.filter((step) => step.done).at(-1)?.label ?? 'Étape'} : passagers prévenus.`);
            refreshView();
        }

        if (action === 'boarding') {
            const mission = missionFrom(location.hash);
            const response = await call(`/missions/${mission.id}/boarding`);
            const list = document.getElementById('boarding-list');

            if (list) {
                const rows = (items, empty) => (items.length
                    ? items.map((item) => `<li class="flex justify-between py-1.5 text-subheadline"><span>${escape(item.passenger)}</span><span class="text-ink-secondary">${item.scanned_at ? time(item.scanned_at) : escape(item.code)}</span></li>`).join('')
                    : `<li class="py-1.5 text-subheadline text-ink-secondary">${empty}</li>`);
                list.innerHTML = `
                    <p class="mt-4 text-subheadline font-semibold">À bord (${response.data.on_board}/${response.data.capacity})</p>
                    <ul class="divide-y divide-hairline">${rows(response.data.boarded, 'Personne pour l\'instant.')}</ul>
                    ${mission.direction === 'aller' ? `<p class="mt-4 text-subheadline font-semibold">Attendus (${response.data.expected.length})</p>
                    <ul class="divide-y divide-hairline">${rows(response.data.expected, 'Tous les passagers prévus sont montés.')}</ul>` : ''}`;
            }
        }

        if (action === 'sync') {
            await sync.flushAll();
            refreshView();
        }

        if (action === 'logout') {
            const pending = await sync.pendingScans();

            if (pending && !confirm(`${pending} scan(s) ne sont pas encore envoyés et seront perdus. Se déconnecter quand même ?`)) {
                return;
            }

            await logout();
        }
    } catch (error) {
        notify(error.network ? 'Pas de réseau : réessayez plus tard.' : error.message, 'danger');

        if (error.code === 'MISSION_STATUS_INVALID' || error.code === 'MISSION_NOT_ASSIGNED') {
            await loadMissions().catch(() => null);
        }

        refreshView();
    } finally {
        if (target.isConnected) {
            target.disabled = false;
        }
    }
});

async function afterLogin(destination) {
    location.hash = destination;
    await loadMissions().catch(() => null);
    await route();
    prepareOffline();
}

window.addEventListener('hashchange', route);

window.addEventListener('online', async () => {
    state.online = true;
    updateLiveBits();
    await sync.flushAll();
    await loadMissions().catch(() => null);
    prepareOffline();
    refreshView();
});

window.addEventListener('offline', () => {
    state.online = false;
    refreshView();
});

document.addEventListener('visibilitychange', async () => {
    if (document.visibilityState === 'visible' && state.session && state.online) {
        await loadMissions().catch(() => null);
        refreshView();
    }
});

// Envoi des files toutes les 15 s ; missions rafraîchies chaque minute ; manifestes toutes les 10 min.
setInterval(() => state.session && sync.flushAll(), 15000);
setInterval(async () => {
    if (state.session && state.online) {
        await loadMissions().catch(() => null);
        refreshView();
    }
}, 60000);
setInterval(() => state.session && prepareOffline(), 10 * 60 * 1000);

// ------------------------------------------------------------------ Démarrage

(async () => {
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    }

    state.session = await store.get('session');
    state.pending = await sync.pendingScans();

    if (state.session) {
        setToken(state.session.token);
        state.missions = await store.get('missions', []);
        sync.track(state.missions);
        await route();
        await loadMissions().catch(() => null);
        await sync.flushAll();
        refreshView();
        prepareOffline();
    } else {
        if (!location.hash.startsWith('#/oubli')) {
            location.hash = '#/connexion';
        }

        route();
    }
})();
