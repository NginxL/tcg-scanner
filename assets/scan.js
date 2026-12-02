// Entry of the scan page (/match). The page is full screen and has its own stylesheet: it does not load the Tailwind
// build, Turbo or the other controllers of the app entry.
import { Application } from '@hotwired/stimulus';
import ScanController from './scan/scan_controller.js';
import './styles/scan.css';
import './pwa.js';

const application = Application.start();
application.register('scan', ScanController);
