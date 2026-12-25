import { render } from 'preact';
import '@fontsource/barlow/latin-400.css';
import '@fontsource/barlow/latin-600.css';
import '@fontsource/barlow-condensed/latin-500.css';
import '@fontsource/barlow-condensed/latin-600.css';
import '@fontsource/ibm-plex-mono/latin-400.css';
import '@fontsource/ibm-plex-mono/latin-500.css';
import '@fontsource/courier-prime/latin-400.css';
import '@fontsource/courier-prime/latin-700.css';
import './styles/app.css';
import type { Boot } from './api/client';
import { App } from './ui/App';

declare global {
  interface Window { __CNA_BOOT__?: Boot }
}

// ui/index.php provides the boot values; the Vite dev server has none.
const boot = window.__CNA_BOOT__ ?? { apiBase: '../api.php', csrfToken: '', version: 'dev' };
render(<App boot={boot} />, document.getElementById('app')!);
