import '../css/app.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import App from '@/installer/App';
import { applyLocale } from '@/installer/i18n';
import type { Payload } from '@/installer/types';

const boot = JSON.parse(document.getElementById('installer-boot')?.textContent ?? '{}') as Payload;
applyLocale(boot.locale === 'ur' ? 'ur' : 'en');

const root = document.getElementById('installer-root');
if (root) createRoot(root).render(<StrictMode><App boot={boot} /></StrictMode>);
