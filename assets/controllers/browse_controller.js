// assets/controllers/browse_controller.js
import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['panel', 'breadcrumb'];

    static values = {
        gameLabel: String,
        setLabel: String,
        // Text of the first breadcrumb item (translated by the template)
        allGamesLabel: { type: String, default: 'All Games' },
    };

    connect() {
        // fade-in after turbo-frame loads
        const frame = this.panelTarget;
        frame.addEventListener('turbo:frame-load', () => {
            frame.classList.remove('opacity-0', 'translate-y-3');
            frame.classList.add('opacity-100', 'translate-y-0');
        });
    }

    // Back button of the set list (turbo-frame content): one step back in the browser history
    back() {
        window.history.back();
    }

    // Opens the detail dialog of a card (the dialog is rendered next to the card in the card grid). The tile is a
    // button, so this works by keyboard; when the dialog closes, the focus goes back to the tile.
    openCard({ currentTarget, params: { modalId } }) {
        const dialog = document.getElementById(modalId);
        if (!dialog) return;
        dialog.addEventListener('close', () => currentTarget.focus(), { once: true });
        dialog.showModal();
    }

    loadSets({ params: { url, label } }) {
        this.gameLabelValue = label;
        this._loadFrame(url);
        this._updateBreadcrumb([
            { label: this.allGamesLabelValue, action: () => this._reset() },
            { label },
        ]);
    }

    loadCards({ params: { url, label } }) {
        this.setLabelValue = label;
        this._loadFrame(url);
        this._updateBreadcrumb([
            { label: this.allGamesLabelValue, action: () => this._reset() },
            { label: this.gameLabelValue },
            { label },
        ]);
    }

    _loadFrame(url) {
        const frame = this.panelTarget;
        // fade out
        frame.classList.remove('opacity-100', 'translate-y-0');
        frame.classList.add('opacity-0', 'translate-y-3');
        // set new src — Turbo fetches automatically
        frame.src = url;
    }

    _reset() {
        const frame = this.panelTarget;
        frame.classList.remove('opacity-100', 'translate-y-0');
        frame.classList.add('opacity-0', 'translate-y-3');
        frame.innerHTML = '';
        frame.removeAttribute('src');
        this._updateBreadcrumb([]);
    }

    _updateBreadcrumb(items) {
        if (!this.hasBreadcrumbTarget) return;
        const ul = this.breadcrumbTarget.querySelector('ul');
        // remove all but first item (All Games)
        while (ul.children.length > 1) ul.removeChild(ul.lastChild);

        items.forEach((item, i) => {
            const li = document.createElement('li');
            if (item.action && i < items.length - 1) {
                const a = document.createElement('a');
                a.href = '#';
                a.textContent = item.label;
                a.addEventListener('click', (e) => { e.preventDefault(); item.action(); });
                li.appendChild(a);
            } else if (i > 0) {
                li.textContent = item.label;
            }
            if (i > 0) ul.appendChild(li);
        });
    }
}
