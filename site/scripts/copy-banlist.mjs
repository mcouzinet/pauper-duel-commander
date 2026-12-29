/**
 * Écrit la ban list du validateur dans le répertoire de l'API.
 *
 * `content/banlist.json` est la source (elle nourrit les pages Astro au build).
 * Le validateur PHP en a besoin à l'exécution, sur un chemin qui survit au
 * déploiement : `public/api/` est déployé tel quel, `content/` ne l'est pas.
 * D'où la copie dans `public/api/data/`, qui résout à l'identique dans le
 * dépôt, dans `dist/` et en production.
 *
 * `cards` (la seule liste que lit le validateur) n'est plus tenue à la main :
 * c'est l'union triée et dédoublonnée de `bannedAsCommander` et `bannedInDeck`,
 * calculée ici. Personne ne peut donc oublier de l'y reporter.
 *
 * Lancé automatiquement avant `dev`, `build` et `test`.
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const source = join(root, 'content', 'banlist.json');
const target = join(root, 'public', 'api', 'data', 'banlist.json');

const parsed = JSON.parse(readFileSync(source, 'utf8'));
// Même calcul que `getBanlist()` dans src/lib/banlist.ts.
const cards = [...new Set([...(parsed.bannedAsCommander ?? []), ...(parsed.bannedInDeck ?? [])])].sort();

// Échouer au build plutôt que livrer une ban list que le validateur refusera.
if (cards.length === 0) {
  throw new Error(`${source}: bannedAsCommander et bannedInDeck sont vides`);
}

mkdirSync(dirname(target), { recursive: true });
writeFileSync(target, JSON.stringify({ ...parsed, cards }, null, 4) + '\n');

console.log(`[banlist] ${cards.length} cartes bannies → public/api/data/banlist.json`);
