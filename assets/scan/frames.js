// Reading pixels from the video: small frames for presence and motion checks, a larger JPEG for the match request.

const COMPARE_SIZE = 64;
const CAPTURE_WIDTH = 800;
const JPEG_QUALITY = 0.92;

function createCanvas(width, height) {
    if ('OffscreenCanvas' in window) {
        return new OffscreenCanvas(width, height);
    }
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    return canvas;
}

/** Number of pixels (as a fraction) where any channel differs by more than `threshold`. */
function changedFraction(a, b, threshold) {
    let diff = 0;
    const total = a.length / 4;
    for (let i = 0; i < a.length; i += 4) {
        if (Math.abs(a[i] - b[i]) > threshold ||
            Math.abs(a[i + 1] - b[i + 1]) > threshold ||
            Math.abs(a[i + 2] - b[i + 2]) > threshold) diff++;
    }
    return diff / total;
}

/** Fraction of changed pixels between two frames (motion check, per-channel difference above 30). */
export function compareFrames(a, b) {
    if (!a || !b) return 0;
    return changedFraction(a, b, 30);
}

/** Fraction of pixels that differ from the background model (presence check, per-channel difference above 25). */
export function compareToBackground(frame, backgroundModel) {
    if (!backgroundModel || !frame) return 0;
    return changedFraction(frame, backgroundModel, 25);
}

/** The area of the video inside the scan frame. */
export class FrameSource {
    constructor(video, scanFrame) {
        this.video = video;
        this.scanFrame = scanFrame;
        // One canvas for all comparisons: no createElement('canvas') per call, no GC pressure
        this.compareCanvas = createCanvas(COMPARE_SIZE, COMPARE_SIZE);
        this.compareContext = this.compareCanvas.getContext('2d', { willReadFrequently: true });
        // Separate canvas for captureFrame (higher resolution, only on a real scan)
        this.captureCanvas = createCanvas(CAPTURE_WIDTH, CAPTURE_WIDTH);
        this.captureContext = this.captureCanvas.getContext('2d');
    }

    /** Crop of the scan frame in video pixels. */
    cropRect() {
        const videoRect = this.video.getBoundingClientRect();
        const frameRect = this.scanFrame.getBoundingClientRect();
        const scaleX = this.video.videoWidth / videoRect.width;
        const scaleY = this.video.videoHeight / videoRect.height;
        return {
            x: (frameRect.left - videoRect.left) * scaleX,
            y: (frameRect.top - videoRect.top) * scaleY,
            width: frameRect.width * scaleX,
            height: frameRect.height * scaleY,
        };
    }

    /** RGBA pixels of the scan frame, downscaled to 64x64; null while the video has no frame. */
    getFramePixels() {
        if (this.video.videoWidth === 0 || this.video.readyState < 2) return null;
        const crop = this.cropRect();
        this.compareContext.drawImage(this.video, crop.x, crop.y, crop.width, crop.height, 0, 0, COMPARE_SIZE, COMPARE_SIZE);
        return this.compareContext.getImageData(0, 0, COMPARE_SIZE, COMPARE_SIZE).data;
    }

    /** JPEG of the scan frame at 800 px width. */
    async captureFrame() {
        const crop = this.cropRect();
        const targetHeight = Math.round(CAPTURE_WIDTH * (crop.height / crop.width));

        // Only resize the canvas when needed
        if (this.captureCanvas.width !== CAPTURE_WIDTH || this.captureCanvas.height !== targetHeight) {
            this.captureCanvas.width = CAPTURE_WIDTH;
            this.captureCanvas.height = targetHeight;
        }

        this.captureContext.drawImage(this.video, crop.x, crop.y, crop.width, crop.height, 0, 0, CAPTURE_WIDTH, targetHeight);

        if (this.captureCanvas instanceof OffscreenCanvas) {
            return this.captureCanvas.convertToBlob({ type: 'image/jpeg', quality: JPEG_QUALITY });
        }
        // Fallback for browsers without OffscreenCanvas
        return new Promise((resolve) => this.captureCanvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY));
    }
}
