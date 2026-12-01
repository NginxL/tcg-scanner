// Pinch-to-zoom: hardware zoom when the camera supports it, a CSS scale of the video otherwise. Double tap resets.

const DOUBLE_TAP_MS = 300;
const ZOOM_PULSE_MS = 400;

export class PinchZoom {
    /**
     * @param {HTMLVideoElement} video
     * @param {HTMLElement} indicator shows the current zoom level
     */
    constructor(video, indicator) {
        this.video = video;
        this.indicator = indicator;
        this.currentZoom = 1;
        this.minZoom = 1;
        this.maxZoom = 5;
        this.hardwareZoom = false;
        this.videoTrack = null;
        this.initialPinchDistance = null;
        this.zoomAtPinchStart = 1;
        this.zoomPulseTimeout = null;
        this.lastTap = 0;
        this.listeners = [
            ['touchstart', (e) => this.onTouchStart(e), { passive: false }],
            ['touchmove', (e) => this.onTouchMove(e), { passive: false }],
            ['touchend', (e) => this.onTouchEnd(e), undefined],
        ];
    }

    attach() {
        this.listeners.forEach(([type, handler, options]) => document.addEventListener(type, handler, options));
    }

    detach() {
        this.listeners.forEach(([type, handler, options]) => document.removeEventListener(type, handler, options));
        clearTimeout(this.zoomPulseTimeout);
    }

    /** Uses the camera's own zoom range when the track reports one. */
    useHardwareZoom(videoTrack, zoomCapability) {
        this.videoTrack = videoTrack;
        this.hardwareZoom = true;
        this.minZoom = zoomCapability.min ?? 1;
        this.maxZoom = zoomCapability.max ?? 5;
        this.currentZoom = videoTrack.getSettings().zoom ?? 1;
        this.indicator.innerText = this.label();
    }

    label() {
        return `🔍 ${this.currentZoom.toFixed(1)}×`;
    }

    static pinchDistance(touches) {
        const dx = touches[0].clientX - touches[1].clientX;
        const dy = touches[0].clientY - touches[1].clientY;
        return Math.sqrt(dx * dx + dy * dy);
    }

    async apply(zoom) {
        this.currentZoom = Math.min(Math.max(zoom, this.minZoom), this.maxZoom);
        this.indicator.innerText = this.label();

        // Flash briefly on change
        this.indicator.classList.add('active');
        clearTimeout(this.zoomPulseTimeout);
        this.zoomPulseTimeout = setTimeout(() => this.indicator.classList.remove('active'), ZOOM_PULSE_MS);

        if (this.hardwareZoom && this.videoTrack) {
            try {
                await this.videoTrack.applyConstraints({ advanced: [{ zoom: this.currentZoom }] });
                return;
            } catch (e) {
                console.warn('Hardware zoom failed:', e.message);
            }
        }
        // CSS fallback
        this.video.style.transform = `scale(${this.currentZoom})`;
        this.video.style.transformOrigin = 'center center';
    }

    onTouchStart(e) {
        if (e.touches.length === 2) {
            this.initialPinchDistance = PinchZoom.pinchDistance(e.touches);
            this.zoomAtPinchStart = this.currentZoom;
            e.preventDefault();
        }
    }

    onTouchMove(e) {
        if (e.touches.length === 2 && this.initialPinchDistance !== null) {
            const scale = PinchZoom.pinchDistance(e.touches) / this.initialPinchDistance;
            this.apply(this.zoomAtPinchStart * scale);
            e.preventDefault();
        }
    }

    onTouchEnd(e) {
        if (e.touches.length < 2) this.initialPinchDistance = null;
        // Double tap: reset the zoom
        if (e.touches.length === 0) {
            const now = Date.now();
            if (now - this.lastTap < DOUBLE_TAP_MS) this.apply(1);
            this.lastTap = now;
        }
    }
}
