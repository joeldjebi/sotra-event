/*
 * Stockage local de l'app convoyeur web (IndexedDB, clé → valeur) : session, missions, manifestes,
 * scans et positions en attente d'envoi. Survit à la fermeture de la page et au mode avion.
 * Repli en mémoire si IndexedDB est indisponible (navigation privée) : l'app marche, sans persistance.
 */
const DB_NAME = 'acces-trans-pro';
const STORE = 'kv';

let database = null;
const memory = new Map();

function open() {
    if (database) {
        return database;
    }

    database = new Promise((resolve) => {
        try {
            const request = indexedDB.open(DB_NAME, 1);
            request.onupgradeneeded = () => request.result.createObjectStore(STORE);
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => resolve(null);
        } catch (error) {
            resolve(null);
        }
    });

    return database;
}

async function run(mode, action) {
    const db = await open();

    if (!db) {
        return null;
    }

    return new Promise((resolve) => {
        try {
            const transaction = db.transaction(STORE, mode);
            const request = action(transaction.objectStore(STORE));
            transaction.oncomplete = () => resolve(request?.result ?? null);
            transaction.onerror = () => resolve(null);
        } catch (error) {
            resolve(null);
        }
    });
}

export async function get(key, fallback = null) {
    if (memory.has(key)) {
        return memory.get(key);
    }

    const value = await run('readonly', (store) => store.get(key));
    const result = value ?? fallback;
    memory.set(key, result);

    return result;
}

export async function set(key, value) {
    memory.set(key, value);
    await run('readwrite', (store) => store.put(value, key));
}

export async function remove(key) {
    memory.delete(key);
    await run('readwrite', (store) => store.delete(key));
}

/** Efface tout (déconnexion), sauf les clés listées. */
export async function clear(keep = []) {
    const kept = await Promise.all(keep.map(async (key) => [key, await get(key)]));
    memory.clear();
    await run('readwrite', (store) => store.clear());

    for (const [key, value] of kept) {
        if (value !== null && value !== undefined) {
            await set(key, value);
        }
    }
}
