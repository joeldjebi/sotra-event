/*
 * Lecture des QR à la caméra arrière, par le détecteur de codes intégré au navigateur (BarcodeDetector :
 * Chrome et Edge sur Android). Sans détecteur, l'app propose la saisie du code du Pass.
 */
export function cameraScanSupported() {
    return 'BarcodeDetector' in window && !!navigator.mediaDevices?.getUserMedia;
}

/**
 * @param {HTMLVideoElement} video
 * @param {(value: string) => void} onCode  appelé une fois par QR (le même QR est ignoré pendant 3 s)
 * @returns {Promise<{ stop: () => void, pause: (paused: boolean) => void }>}
 */
export async function startScanner(video, onCode) {
    const detector = new window.BarcodeDetector({ formats: ['qr_code'] });
    const stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
        audio: false,
    });

    video.srcObject = stream;
    video.setAttribute('playsinline', '');
    video.muted = true;
    await video.play();

    let stopped = false;
    let paused = false;
    let last = { value: null, at: 0 };

    const tick = async () => {
        if (stopped) {
            return;
        }

        if (!paused && video.readyState >= 2) {
            try {
                const codes = await detector.detect(video);
                const value = codes[0]?.rawValue;
                const now = Date.now();

                if (value && !(value === last.value && now - last.at < 3000)) {
                    last = { value, at: now };
                    onCode(value);
                }
            } catch (error) {
                // Image illisible : on réessaie à l'image suivante.
            }
        }

        setTimeout(tick, 120);
    };

    tick();

    return {
        stop() {
            stopped = true;
            stream.getTracks().forEach((track) => track.stop());
            video.srcObject = null;
        },
        pause(value) {
            paused = value;
        },
    };
}
