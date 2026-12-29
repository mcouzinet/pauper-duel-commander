/**
 * Contrôle des blocs JSON-LD de dist/ (CI, après le build).
 *
 * Base.astro injecte le JSON-LD brut ; un champ de contenu contenant `</script>`
 * pourrait fermer la balise et injecter un script. Échoue si un bloc
 * `application/ld+json` contient `</` ou ne se parse pas en JSON.
 *
 * Usage, depuis site/ : node scripts/check-jsonld.mjs [répertoire, défaut dist]
 */
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

const dir = process.argv[2] ?? 'dist';
const pages = readdirSync(dir, { recursive: true }).filter(f => f.endsWith('.html'));
const errors = [];
let blocks = 0;

for (const page of pages) {
  const html = readFileSync(join(dir, page), 'utf-8');
  // Comme un navigateur : le bloc s'arrête au premier `</script`, quel qu'il soit.
  for (const [, body] of html.matchAll(/<script type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script/gi)) {
    blocks++;
    if (body.includes('</')) errors.push(`${page} : "</" dans un bloc JSON-LD`);
    try { JSON.parse(body); } catch (e) { errors.push(`${page} : JSON-LD invalide (${e.message})`); }
  }
}

console.log(`${pages.length} pages, ${blocks} blocs JSON-LD vérifiés`);
if (errors.length) {
  for (const e of errors) console.error('  ' + e);
  process.exit(1);
}
if (blocks === 0) {
  console.error('aucun bloc JSON-LD trouvé : le contrôle ne contrôle rien');
  process.exit(1);
}
