/*
 * Données de terrain et envoi différé :
 * - scans : file d'attente (client_uuid, heure réelle), envoyée par POST /scans/sync dès que le réseau revient ;
 * - positions GPS : relevées toutes les 15 s pendant la mission (de « je quitte le dépôt » à l'arrivée), mises
 *   en file et envoyées par POST /missions/{id}/positions ; l'écran reste allumé (Wake Lock) pendant le suivi.
 */
import { api } from './api';
import * as store from './store';

const SCAN_QUEUE = 'scan-queue';
const POSITION_QUEUE = 'position-queue';
const TRACKED_STATUSES = ['vers_point', 'embarquement', 'en_route'];

const listeners = new Set();

export function onChange(listener) {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

function emit(detail) {
    listeners.forEach((listener) => listener(detail));
}

export function uuid() {
    if (crypto.randomUUID) {
        return crypto.randomUUID();
    }

    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

// ------------------------------------------------------------------ Scans

export async function queueScan(scan) {
    const queue = await store.get(SCAN_QUEUE, []);
    queue.push(scan);
    await store.set(SCAN_QUEUE, queue);
    emit({ type: 'queue' });
}

export async function pendingScans() {
    return (await store.get(SCAN_QUEUE, [])).length;
}

let flushing = false;

/** Envoie les scans en attente (par lots de 1 000). Renvoie les réponses du serveur, par client_uuid. */
export async function flushScans() {
    if (flushing || !navigator.onLine) {
        return [];
    }

    flushing = true;
    const results = [];

    try {
        let queue = await store.get(SCAN_QUEUE, []);

        while (queue.length) {
            const batch = queue.slice(0, 1000);
            const response = await api('/scans/sync', {
                method: 'POST',
                body: { scans: batch.map(({ mission_id, input, client_uuid, scanned_at }) => ({ mission_id, input, client_uuid, scanned_at })) },
                timeout: 30000,
            });

            results.push(...response.data.results);
            const sent = new Set(batch.map((scan) => scan.client_uuid));
            queue = (await store.get(SCAN_QUEUE, [])).filter((scan) => !sent.has(scan.client_uuid));
            await store.set(SCAN_QUEUE, queue);
        }
    } catch (error) {
        // Mission retirée au convoyeur : ses scans ne passeront jamais, on les retire de la file.
        if (error.code === 'MISSION_NOT_ASSIGNED') {
            await dropUnassignedScans();
        }
    } finally {
        flushing = false;
    }

    if (results.length) {
        emit({ type: 'synced', results });
    }

    emit({ type: 'queue' });

    return results;
}

async function dropUnassignedScans() {
    const missions = await store.get('missions', []);
    const assigned = new Set(missions.map((mission) => mission.id));
    await store.set(SCAN_QUEUE, (await store.get(SCAN_QUEUE, [])).filter((scan) => assigned.has(scan.mission_id)));
}

// ------------------------------------------------------------------ GPS

const tracking = { missionId: null, watchId: null, lastAt: 0, wakeLock: null, error: null, last: null };

export function trackingState() {
    return { missionId: tracking.missionId, error: tracking.error, last: tracking.last };
}

async function keepScreenOn() {
    try {
        tracking.wakeLock = await navigator.wakeLock?.request('screen');
    } catch (error) {
        tracking.wakeLock = null;
    }
}

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && tracking.missionId && !tracking.wakeLock) {
        keepScreenOn();
    }
});

/** Suit la mission en cours (statut entre le départ du dépôt et l'arrivée) ; arrête sinon. */
export function track(missions) {
    const active = missions.find((mission) => TRACKED_STATUSES.includes(mission.status));

    if (active?.id === tracking.missionId) {
        return;
    }

    stopTracking();

    if (!active || !navigator.geolocation) {
        return;
    }

    tracking.missionId = active.id;
    tracking.error = null;
    keepScreenOn();
    tracking.watchId = navigator.geolocation.watchPosition(
        async (position) => {
            const now = Date.now();
            tracking.error = null;
            tracking.last = now;

            if (now - tracking.lastAt < 15000) {
                return;
            }

            tracking.lastAt = now;
            const queue = await store.get(POSITION_QUEUE, []);
            queue.push({
                mission_id: active.id,
                latitude: position.coords.latitude,
                longitude: position.coords.longitude,
                accuracy_m: position.coords.accuracy != null ? Math.min(10000, Math.round(position.coords.accuracy)) : null,
                speed_kmh: position.coords.speed != null ? Math.min(200, Math.max(0, position.coords.speed * 3.6)) : null,
                recorded_at: new Date(position.timestamp).toISOString(),
            });
            await store.set(POSITION_QUEUE, queue.slice(-5000));
            emit({ type: 'gps' });
            flushPositions();
        },
        (error) => {
            tracking.error = error.code === error.PERMISSION_DENIED
                ? 'Position refusée : autorisez la localisation pour ce site.'
                : 'Position GPS indisponible.';
            emit({ type: 'gps' });
        },
        { enableHighAccuracy: true, maximumAge: 5000, timeout: 30000 },
    );
}

export function stopTracking() {
    if (tracking.watchId !== null) {
        navigator.geolocation.clearWatch(tracking.watchId);
    }

    tracking.wakeLock?.release?.().catch(() => {});
    Object.assign(tracking, { missionId: null, watchId: null, wakeLock: null, lastAt: 0 });
}

let sendingPositions = false;

export async function flushPositions() {
    if (sendingPositions || !navigator.onLine) {
        return;
    }

    sendingPositions = true;

    try {
        const queue = await store.get(POSITION_QUEUE, []);
        const byMission = new Map();
        queue.forEach((position) => byMission.set(position.mission_id, [...(byMission.get(position.mission_id) ?? []), position]));

        for (const [missionId, positions] of byMission) {
            for (let index = 0; index < positions.length; index += 500) {
                const batch = positions.slice(index, index + 500);

                try {
                    const response = await api(`/missions/${missionId}/positions`, {
                        method: 'POST',
                        body: { positions: batch.map(({ mission_id, ...position }) => position) },
                    });

                    if (response.data.status === 'arrivee') {
                        emit({ type: 'arrived', missionId });
                    }
                } catch (error) {
                    if (error.network) {
                        return;
                    }
                    // Refus définitif (mission retirée, données invalides) : lot abandonné.
                }

                const key = (position) => `${position.mission_id}|${position.recorded_at}`;
                const sent = new Set(batch.map(key));
                await store.set(POSITION_QUEUE, (await store.get(POSITION_QUEUE, [])).filter((position) => !sent.has(key(position))));
            }
        }
    } finally {
        sendingPositions = false;
    }
}

export async function flushAll() {
    await flushScans();
    await flushPositions();
}
