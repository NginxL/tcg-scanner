// Card presence (difference to a learned background) and motion (difference to the previous frame).
import { BG_LEARN_ALPHA, BG_LEARN_DURATION, CARD_PRESENT_THRESHOLD, MOTION_THRESHOLD } from './config.js';
import { compareFrames, compareToBackground } from './frames.js';

export class CardDetector {
    /**
     * @param {import('./frames.js').FrameSource} frames
     * @param {(text: string) => void} setStatus
     */
    constructor(frames, setStatus) {
        this.frames = frames;
        this.setStatus = setStatus;
        this.isLearning = false;
        this.backgroundModel = null;
        this.lastFrameData = null;
        this.stopped = false;
    }

    stop() {
        this.stopped = true;
        this.isLearning = false;
    }

    /** Learns the empty background for BG_LEARN_DURATION as a running average. */
    startLearning() {
        const video = this.frames.video;
        // Without a stream there is nothing to learn from and nothing to wait for
        if (!video.srcObject || this.stopped) return;
        if (video.videoWidth === 0) {
            setTimeout(() => this.startLearning(), 200);
            return;
        }
        this.isLearning = true;
        this.backgroundModel = null;
        this.setStatus('CALIBRATING...');
        const startTime = Date.now();
        const learn = () => {
            if (!this.isLearning) return;
            const pixels = this.frames.getFramePixels();
            if (pixels) {
                if (!this.backgroundModel) {
                    this.backgroundModel = new Float32Array(pixels.length);
                    for (let i = 0; i < pixels.length; i++) this.backgroundModel[i] = pixels[i];
                } else {
                    for (let i = 0; i < pixels.length; i++) {
                        this.backgroundModel[i] = this.backgroundModel[i] * (1 - BG_LEARN_ALPHA) + pixels[i] * BG_LEARN_ALPHA;
                    }
                }
            }
            if (Date.now() - startTime < BG_LEARN_DURATION) {
                setTimeout(learn, 100);
            } else {
                this.isLearning = false;
                this.setStatus('PLACE CARD IN FRAME...');
            }
        };
        learn();
    }

    isCardPresent() {
        if (!this.backgroundModel || this.isLearning) return false;
        return compareToBackground(this.frames.getFramePixels(), this.backgroundModel) > CARD_PRESENT_THRESHOLD;
    }

    /**
     * True when the picture moved since the last call. Only compares while a card is being processed
     * (`active`); otherwise the previous frame is forgotten.
     */
    motionDetected(active) {
        if (!active) {
            this.lastFrameData = null;
            return false;
        }
        const current = this.frames.getFramePixels();
        if (this.lastFrameData && compareFrames(current, this.lastFrameData) > MOTION_THRESHOLD) {
            this.lastFrameData = null;
            return true;
        }
        this.lastFrameData = current;
        return false;
    }

    forgetLastFrame() {
        this.lastFrameData = null;
    }
}
