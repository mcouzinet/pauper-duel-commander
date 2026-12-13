/**
 * Contrôle que public/admin/config.yml (Sveltia CMS) déclare tout ce que le
 * contenu contient.
 *
 * Le CMS réécrit un fichier entier à l'enregistrement, à partir des seuls
 * champs qu'il connaît : une clé du JSON absente de config.yml disparaît sans
 * bruit au premier enregistrement depuis /admin. Ce script attrape ce champ
 * oublié. Il ne remplace pas zod (content.config.ts), qui valide les valeurs
 * au build.
 *
 * Deux règles, sur chaque fichier de chaque collection du CMS :
 * 1. toute clé (y compris dans les listes : `top8[].score`) est déclarée ;
 * 2. une clé que le contenu laisse vide ("", null, []) n'est pas obligatoire
 *    dans le CMS, sinon l'entrée ne pourrait plus être réenregistrée telle
 *    quelle.
 * Il vérifie aussi les réglages du circuit de publication (`backend`,
 * `publish_mode`) : enregistrer doit ouvrir une PR, jamais commiter sur main.
 *
 * Usage : node scripts/check-cms-config.mjs [chemin/config.yml]
 * Lancé en CI. Sortie non nulle et liste des écarts en cas d'échec.
 */
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from 'yaml';

const site = join(dirname(fileURLToPath(import.meta.url)), '..');
const repo = join(site, '..');
const configPath = process.argv[2] ?? join(site, 'public', 'admin', 'config.yml');

/** Champs déclarés, à plat : `top8[].score` -> définition du champ. */
function declared(fields, prefix = '', out = new Map()) {
  for (const field of fields ?? []) {
    const path = prefix + field.name;
    out.set(path, field);
    if (field.widget === 'list' && field.fields) declared(field.fields, `${path}[].`, out);
    if (field.widget === 'object' && field.fields) declared(field.fields, `${path}.`, out);
  }
  return out;
}

/** Clés présentes dans un JSON, à plat, avec la valeur rencontrée. */
function* keys(value, prefix = '') {
  if (Array.isArray(value)) {
    for (const item of value) yield* keys(item, prefix.replace(/\.$/, '[].'));
  } else if (value && typeof value === 'object') {
    for (const [key, child] of Object.entries(value)) {
      yield [prefix + key, child];
      yield* keys(child, `${prefix}${key}.`);
    }
  }
}

const isEmpty = (v) => v === '' || v === null || (Array.isArray(v) && v.length === 0);

/**
 * Fichiers JSON d'une collection du CMS (dossier ou fichiers nommés). Un
 * fichier traduit (`rules/{{locale}}.json`) donne un fichier par langue
 * présente : une langue facultative peut manquer.
 */
function entries(collection, locales = []) {
  if (collection.folder) {
    const dir = join(repo, collection.folder);
    return readdirSync(dir)
      .filter((f) => f.endsWith('.json'))
      .map((f) => ({ file: join(collection.folder, f), fields: collection.fields }));
  }
  return (collection.files ?? []).flatMap((f) =>
    f.file.includes('{{locale}}')
      ? locales
          .map((locale) => ({ file: f.file.replace('{{locale}}', locale), fields: f.fields }))
          .filter(({ file }) => existsSync(join(repo, file)))
      : [{ file: f.file, fields: f.fields }]);
}

function check(config) {
  const errors = [];
  for (const collection of config.collections ?? []) {
    for (const { file, fields } of entries(collection, config.i18n?.locales)) {
      const known = declared(fields);
      const data = JSON.parse(readFileSync(join(repo, file), 'utf8'));
      const seen = new Set();
      for (const [path, value] of keys(data)) {
        const field = known.get(path);
        const tag = `${collection.name}:${path}`;
        if (!field) {
          if (!seen.has(tag)) errors.push(`${file} : champ « ${path} » absent de config.yml (collection ${collection.name})`);
          seen.add(tag);
        } else if (isEmpty(value) && field.required !== false && !seen.has(`${tag}:vide`)) {
          errors.push(`${file} : « ${path} » est vide dans le contenu mais obligatoire dans config.yml (ajouter required: false)`);
          seen.add(`${tag}:vide`);
        }
      }
    }
  }
  return errors;
}

const config = parse(readFileSync(configPath, 'utf8'));
const errors = check(config);

// Le contrôle se contrôle : sans le champ `city` des tournois, il doit échouer
// en le nommant. Sinon c'est lui qui est cassé, pas la config.
const crippled = structuredClone(config);
const tournaments = crippled.collections.find((c) => c.name === 'tournaments');
tournaments.fields = tournaments.fields.filter((f) => f.name !== 'city');
if (!check(crippled).some((e) => e.includes('« city »'))) {
  errors.push('check-cms-config.mjs : le contrôle ne détecte plus un champ retiré (city), il est cassé');
}

// Idem pour les fichiers traduits : sans `faq`, les règles de chaque langue
// doivent échouer, preuve que `{{locale}}` est bien déplié.
const crippledRules = structuredClone(config);
const rulesFile = crippledRules.collections.find((c) => c.name === 'rules')?.files?.[0];
if (rulesFile) rulesFile.fields = rulesFile.fields.filter((f) => f.name !== 'faq');
if (!rulesFile || !check(crippledRules).some((e) => e.includes('rules/fr.json') && e.includes('« faq »'))) {
  errors.push('check-cms-config.mjs : le contrôle ne lit plus content/rules/{{locale}}.json, il est cassé');
}

// Circuit de publication (docs/cms-comite.md, 3) : ces réglages font que
// « enregistrer » passe par une PR testée, jamais par un commit sur main.
const { backend = {}, publish_mode: mode = {} } = config;
const expected = [
  [mode.type, 'preview', 'publish_mode.type'],
  [mode.allow_incomplete_drafts, false, 'publish_mode.allow_incomplete_drafts'],
  [mode.direct_publish ?? false, false, 'publish_mode.direct_publish'],
  [backend.branch, 'main', 'backend.branch'],
  [backend.auth_endpoint, 'api/cms-auth.php', 'backend.auth_endpoint'],
  [backend.base_url, 'https://pauperduelcommander.fr', 'backend.base_url'],
  [backend.squash_merges, true, 'backend.squash_merges'],
];
for (const [actual, want, key] of expected) {
  if (actual !== want) errors.push(`config.yml : ${key} vaut ${JSON.stringify(actual)}, attendu ${JSON.stringify(want)}`);
}
for (const kind of ['create', 'update', 'delete']) {
  if (!backend.commit_messages?.[kind]?.startsWith('Contenu : ')) {
    errors.push(`config.yml : backend.commit_messages.${kind} doit être en français et commencer par « Contenu : »`);
  }
}

if (errors.length) {
  console.error(`✗ ${errors.length} écart(s) entre le contenu et ${configPath} :`);
  for (const e of errors) console.error(`  ${e}`);
  process.exit(1);
}
const count = (config.collections ?? []).reduce((n, c) => n + entries(c, config.i18n?.locales).length, 0);
console.log(`✓ config.yml déclare toutes les clés de ${count} fichiers de contenu`);
