/**
 * Règlement et FAQ (collection `rules`, un fichier par langue).
 *
 * Repli par fichier entier, dans l'ordre de `t()` : la langue demandée, puis
 * l'anglais, puis le français. Pas de fusion article par article : les fichiers
 * sont des listes indépendantes, les apparier par indice mélangerait des
 * articles dès qu'une langue en a un de plus.
 */
import { getEntry, type CollectionEntry } from 'astro:content';
import { FALLBACKS, type Locale } from './i18n';

export type Rules = CollectionEntry<'rules'>['data'];

export async function getRules(locale: Locale): Promise<Rules> {
  for (const candidate of FALLBACKS[locale]) {
    const entry = await getEntry('rules', candidate);
    if (entry) return entry.data;
  }
  throw new Error('content/rules : aucun fichier de règlement (fr.json, en.json)');
}
