/**
 * Page « À compléter » (reprise des fiches de l'ancien site) : l'aperçu des
 * fiches puis la progression de leur reprise.
 */

import { initPreview } from './migration-preview.js';
import { initProgress } from './migration-progress.js';

export function initMigration() {
    initPreview();
    initProgress();
}
