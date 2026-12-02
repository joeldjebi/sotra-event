/*
 * Contrôle d'un Pass sans réseau, avec le manifeste de la mission (GET /missions/{id}/manifest) :
 * mêmes règles que le serveur (ScanValidator), dans le même ordre. Le serveur refait le contrôle à la
 * synchronisation et sa réponse fait foi.
 *
 * - QR « ET1.<données>.<signature>[.<horodatage>.<code>] » : signature Ed25519 (clé publique du manifeste),
 *   version du QR, code tournant TOTP (RFC 6238, HMAC-SHA1) du secret du Pass.
 * - Code « ET-AAMM-NNNN-COM » saisi : accepté en orange (pièce à vérifier).
 */
const CODE_PATTERN = /^ET-\d{4}-\d{4}-[A-Z]{3}$/;
const OUTBOUND_TYPES = ['aller_retour', 'aller_simple'];
const RETURN_TYPES = ['aller_retour', 'retour_simple'];

function base64UrlToBytes(value) {
    const base64 = value.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(value.length / 4) * 4, '=');

    return Uint8Array.from(atob(base64), (char) => char.charCodeAt(0));
}

function hexToBytes(hex) {
    const bytes = new Uint8Array(hex.length / 2);

    for (let index = 0; index < bytes.length; index++) {
        bytes[index] = parseInt(hex.substr(index * 2, 2), 16);
    }

    return bytes;
}

const keys = new Map();

/** Clé publique Ed25519 importée ; null si le navigateur ne sait pas vérifier Ed25519. */
async function publicKey(base64) {
    if (!keys.has(base64)) {
        keys.set(base64, crypto.subtle
            .importKey('raw', Uint8Array.from(atob(base64), (char) => char.charCodeAt(0)), { name: 'Ed25519' }, false, ['verify'])
            .catch(() => null));
    }

    return keys.get(base64);
}

/** true : signature valide ; false : falsifiée ; null : vérification impossible sur ce navigateur. */
async function signatureIsValid(token, publicKeyBase64) {
    const [prefix, payload, signature] = token.split('.');
    const key = await publicKey(publicKeyBase64);

    if (!key) {
        return null;
    }

    try {
        return await crypto.subtle.verify('Ed25519', key, base64UrlToBytes(signature), new TextEncoder().encode(`${prefix}.${payload}`));
    } catch (error) {
        return false;
    }
}

export async function totp(secretHex, counter, digits = 8) {
    const key = await crypto.subtle.importKey('raw', hexToBytes(secretHex), { name: 'HMAC', hash: 'SHA-1' }, false, ['sign']);
    const message = new DataView(new ArrayBuffer(8));
    message.setUint32(0, Math.floor(counter / 2 ** 32));
    message.setUint32(4, counter >>> 0);
    const hash = new Uint8Array(await crypto.subtle.sign('HMAC', key, message.buffer));
    const offset = hash[19] & 0x0f;
    const binary = ((hash[offset] & 0x7f) << 24) | (hash[offset + 1] << 16) | (hash[offset + 2] << 8) | hash[offset + 3];

    return String(binary % 10 ** digits).padStart(digits, '0');
}

async function rotationIsValid(secretHex, timestamp, code, scannedAt, qr) {
    const period = qr.period || 30;
    const tolerance = qr.tolerance_periods ?? 1;
    const counter = Math.floor(timestamp / period);

    if (!secretHex || Math.abs(counter - Math.floor(scannedAt / period)) > tolerance) {
        return false;
    }

    for (const candidate of [counter, counter - 1, counter + 1]) {
        if ((await totp(secretHex, candidate, qr.digits || 8)) === code) {
            return true;
        }
    }

    return false;
}

/** Sépare le QR lu en jeton signé et partie tournante (comme PassTokenService::split). */
export function split(input) {
    const parts = input.split('.');

    if (parts.length === 5 && /^\d+$/.test(parts[3]) && /^\d+$/.test(parts[4])) {
        return { token: parts.slice(0, 3).join('.'), timestamp: Number(parts[3]), code: parts[4] };
    }

    return { token: input, timestamp: null, code: null };
}

function decodePayload(token) {
    const parts = token.split('.');

    if (parts.length !== 3 || parts[0] !== 'ET1') {
        return null;
    }

    try {
        const payload = JSON.parse(new TextDecoder().decode(base64UrlToBytes(parts[1])));

        return ['p', 'e', 'b', 'o', 't', 'v'].every((field) => field in payload) ? payload : null;
    } catch (error) {
        return null;
    }
}

/**
 * Décision hors ligne.
 *
 * @param {string} input  contenu du QR ou code saisi
 * @param {object} manifest  données de GET /missions/{id}/manifest
 * @param {Set<string>} usedCodes  Pass déjà acceptés pour ce trajet sur ce terminal
 * @param {number} scannedAt  heure du scan (secondes unix)
 * @returns {Promise<{ result: 'vert'|'orange'|'rouge', reason: string|null, pass: object|null }>}
 */
export async function decide(input, manifest, usedCodes, scannedAt = Math.floor(Date.now() / 1000)) {
    const mission = manifest.mission;
    const outbound = mission.direction === 'aller';
    const qr = manifest.qr || {};
    const red = (reason, pass = null) => ({ result: 'rouge', reason, pass });
    let pass = null;
    let checkReason = null;
    const value = input.trim();

    if (value.startsWith('ET1.')) {
        const { token, timestamp, code } = split(value);
        const payload = decodePayload(token);

        if (!payload) {
            return red('falsifie');
        }

        const signature = await signatureIsValid(token, manifest.public_key);

        if (signature === false) {
            return red('falsifie');
        }

        pass = manifest.passes.find((candidate) => candidate.id === payload.p) ?? null;

        if (!pass) {
            // Absent du manifeste : autre événement, autre offre, trajet non acheté, ou Pass non payé.
            if (payload.e !== mission.event.id) {
                return red('autre_evenement');
            }

            if (payload.o !== mission.offer) {
                return red('offre_differente');
            }

            if (!(outbound ? OUTBOUND_TYPES : RETURN_TYPES).includes(payload.t)) {
                return red('segment_non_achete');
            }

            return red('code_inconnu');
        }

        if (pass.token_version !== Number(payload.v)) {
            return red('qr_perime', pass);
        }

        if (timestamp !== null && !(await rotationIsValid(pass.qr_secret_hex, timestamp, code, scannedAt, qr))) {
            return red('qr_expire', pass);
        }

        if (timestamp === null && qr.rotation_required) {
            if (!payload.w) {
                return red('qr_expire', pass);
            }

            checkReason = 'qr_fixe';
        }

        // Signature invérifiable sur ce navigateur : un QR fixe passe en « pièce à vérifier ».
        if (signature === null && timestamp === null) {
            checkReason = 'qr_fixe';
        }
    } else if (CODE_PATTERN.test(value.toUpperCase())) {
        pass = manifest.passes.find((candidate) => candidate.code === value.toUpperCase()) ?? null;
        checkReason = 'code_saisi';
    }

    if (!pass) {
        return red('code_inconnu');
    }

    if (pass.revoked) {
        return red('annule', pass);
    }

    if (!(outbound ? OUTBOUND_TYPES : RETURN_TYPES).includes(pass.pass_type)) {
        return red('segment_non_achete', pass);
    }

    if (pass.segment_used || usedCodes.has(pass.code)) {
        return red('deja_utilise', pass);
    }

    let decision = { result: 'vert', reason: null, pass };

    if (pass.boarding_point_id !== mission.boarding_point.id) {
        decision = { result: 'orange', reason: 'autre_point', pass };
    } else if (outbound && pass.outbound_mission_id != null && pass.outbound_mission_id !== mission.id) {
        decision = { result: 'orange', reason: 'autre_bus', pass };
    }

    // QR fixe d'Apple Wallet ou code saisi : montée acceptée, en orange pour vérifier la pièce.
    if (checkReason) {
        decision = { result: 'orange', reason: checkReason, pass };
    }

    return decision;
}
