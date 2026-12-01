/**
 * QR tournant du Pass (NF-02) : « <jeton>.<horodatage>.<code> », le code étant le TOTP (RFC 6238, HMAC-SHA1)
 * du secret du Pass, recalculé toutes les `period` secondes dans le navigateur, même sans connexion.
 * L'heure du serveur corrige l'horloge du téléphone : écart mesuré en ligne (en-tête Date) et mémorisé.
 */
import QRCode from 'qrcode';

const OFFSET_KEY = 'accestrans.clock-offset';

const readOffset = () => {
    try {
        return Number(localStorage.getItem(OFFSET_KEY)) || 0;
    } catch {
        return 0;
    }
};

const hexToBytes = (hex) => new Uint8Array(hex.match(/.{2}/g).map((byte) => parseInt(byte, 16)));

async function totp(secretHex, counter, digits) {
    const key = await crypto.subtle.importKey('raw', hexToBytes(secretHex), { name: 'HMAC', hash: 'SHA-1' }, false, ['sign']);
    const message = new ArrayBuffer(8);
    new DataView(message).setBigUint64(0, BigInt(counter));
    const hash = new Uint8Array(await crypto.subtle.sign('HMAC', key, message));
    const offset = hash[19] & 0x0f;
    const binary = ((hash[offset] & 0x7f) << 24) | (hash[offset + 1] << 16) | (hash[offset + 2] << 8) | hash[offset + 3];

    return String(binary % 10 ** digits).padStart(digits, '0');
}

const rotatingQr = (config) => ({
    remaining: config.period,
    counter: null,
    offset: readOffset(),
    timer: null,

    init() {
        this.syncClock();
        this.tick();
        this.timer = setInterval(() => this.tick(), 1000);
    },

    destroy() {
        clearInterval(this.timer);
    },

    /**
     * Écart d'horloge mesuré par l'en-tête Date du serveur quand il y a du réseau (une page servie depuis le cache
     * hors ligne porte une heure périmée : on ne s'y fie pas). Sans réseau, le dernier écart mesuré est réutilisé.
     */
    syncClock() {
        if (navigator.onLine) {
            fetch('/up', { method: 'HEAD', cache: 'no-store' })
                .then((response) => {
                    const date = Date.parse(response.headers.get('Date') ?? '');

                    if (! Number.isNaN(date)) {
                        this.storeOffset(date - Date.now());
                    }
                })
                .catch(() => {});
        }
    },

    storeOffset(offset) {
        this.offset = offset;

        try {
            localStorage.setItem(OFFSET_KEY, String(Math.round(offset)));
        } catch {
            // Stockage indisponible (navigation privée) : l'écart reste en mémoire.
        }
    },

    async tick() {
        const now = Math.floor((Date.now() + this.offset) / 1000);
        const counter = Math.floor(now / config.period);
        this.remaining = config.period - (now % config.period);

        if (counter === this.counter) {
            return;
        }

        this.counter = counter;
        const code = await totp(config.secret, counter, config.digits);
        this.$refs.qr.innerHTML = await QRCode.toString(`${config.token}.${now}.${code}`, { type: 'svg', margin: 1, errorCorrectionLevel: 'M' });
    },
});

const register = () => window.Alpine.data('rotatingQr', rotatingQr);

if (window.Alpine) {
    register();
} else {
    document.addEventListener('alpine:init', register);
}
