/**
 * Copie Sveltia CMS (paquet npm `@sveltia/cms`, version figée) dans
 * `public/admin/`, d'où Astro le recopie tel quel dans `dist/admin/`.
 *
 * `sveltia-cms.js` charge ses morceaux depuis `chunks/` à côté de lui avant de
 * se replier sur unpkg : on copie donc les deux. Les `.map` restent dehors
 * (plusieurs dizaines de Mo inutiles dans l'image). Les fichiers copiés sont
 * ignorés par git : monter de version = changer la version dans package.json.
 *
 * Lancé automatiquement avant `dev` et `build`.
 */
import { cpSync, rmSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const dist = join(root, 'node_modules', '@sveltia', 'cms', 'dist');
const target = join(root, 'public', 'admin');
const noMap = (path) => !path.endsWith('.map');

// Repartir de zéro : un morceau d'une ancienne version ne doit pas traîner.
rmSync(join(target, 'chunks'), { recursive: true, force: true });
cpSync(join(dist, 'sveltia-cms.js'), join(target, 'sveltia-cms.js'));
cpSync(join(dist, 'chunks'), join(target, 'chunks'), { recursive: true, filter: noMap });

console.log('[admin] Sveltia CMS copié → public/admin/');
