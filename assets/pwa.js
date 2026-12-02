// Installable app (PWA): registers the service worker public/sw.js, which keeps the app shell and static files only
// (see the comment of that file). Imported by both entries (app and scan). Without service worker support (or a
// context that is not secure) the app works as before.
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {
            // Not installable here (for example a self-signed certificate that is not trusted): no harm done
        });
    });
}
