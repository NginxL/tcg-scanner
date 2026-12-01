import { Controller } from '@hotwired/stimulus';

// Removes its element (a flash message) when the close button is clicked: data-action="dismiss#close".
export default class extends Controller {
    close() {
        this.element.remove();
    }
}
