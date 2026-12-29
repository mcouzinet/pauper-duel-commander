/**
 * Contrôle du repli du règlement : sans content/rules/it.json, le build passe
 * et la page italienne affiche le règlement anglais en entier (src/lib/rules.ts).
 *
 * Met it.json de côté, construit dans un dossier temporaire, vérifie, remet
 * it.json en place quoi qu'il arrive. Lent (un build complet) : à lancer à la
 * main après un changement de lib/rules.ts ou de la collection `rules`.
 *
 * Usage, depuis site/ : node scripts/check-rules-fallback.mjs
 */
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, renameSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const it = 'content/rules/it.json';
const aside = 'content/rules/it.json.bak';
const out = mkdtempSync(join(tmpdir(), 'pdc-rules-'));
const read = (l) => JSON.parse(readFileSync(`content/rules/${l}.json`, 'utf8'));
const [en, itRules] = [read('en'), read('it')];

renameSync(it, aside);
try {
  execFileSync('npx', ['astro', 'build', '--outDir', out], { stdio: 'inherit' });
} finally {
  renameSync(aside, it);
}

const html = readFileSync(join(out, 'it', 'regole', 'index.html'), 'utf8');
rmSync(out, { recursive: true, force: true });

// Astro échappe les apostrophes : on compare sur des textes qui n'en ont pas.
const plain = (s) => !/['"&<>]/.test(s);
const enTexts = en.sections.flatMap((s) => s.articles.map((a) => a.text)).filter(plain);
const errors = [];
if (!html.includes('lang="it"')) errors.push('la page n\'est plus en italien (lang)');
if (!html.includes(en.title)) errors.push(`titre anglais absent : ${en.title}`);
if (html.includes(itRules.title)) errors.push(`titre italien encore présent : ${itRules.title}`);
const missing = enTexts.filter((s) => !html.includes(s));
if (missing.length) errors.push(`${missing.length} article(s) anglais absents, dont : ${missing[0]}`);

if (errors.length) {
  console.error('✗ repli du règlement italien sur l\'anglais :');
  for (const e of errors) console.error(`  ${e}`);
  process.exit(1);
}
console.log(`✓ sans it.json, /it/regole/ affiche le règlement anglais (${enTexts.length} articles vérifiés)`);
