import { defineCollection } from 'astro:content';
import { z } from 'astro/zod';
import { glob } from 'astro/loaders';

// Ces schémas ont un miroir : public/admin/config.yml (Sveltia CMS). Toute
// modification ici s'y répercute (champ, facultatif, énumération), sinon un
// enregistrement depuis /admin perd le champ ou casse le build.
// Le CMS omet un champ facultatif laissé vide (omit_empty_optional_fields) :
// d'où les `.default('')` sur les chaînes que le contenu laisse parfois vides,
// et `.default(null)` sur `decklistSlug`. Le type vu par les pages ne change pas.

const tournaments = defineCollection({
  loader: glob({ pattern: '**/*.json', base: './content/tournaments' }),
  schema: z.object({
    title: z.string(),
    date: z.string().regex(/^\d{4}-\d{2}-\d{2}$/),
    location: z.string(),
    city: z.string().default(''),
    // 0 = capacity not announced yet; every display guards on `> 0`.
    playerCount: z.number().min(0).default(0),
    actualPlayerCount: z.number().nullable().optional(),
    signupUrl: z.string().optional(),
    details: z.string().optional(),
    top8: z.array(z.object({
      place: z.number().min(1).max(8),
      playerName: z.string().default(''),
      commanderName: z.string(),
      score: z.string().default(''),
      decklistSlug: z.string().nullable().default(null),
    })).max(8).default([]),
    // The rest of the final standings, after the top 8 (which `top8` holds).
    // Display only: the meta keeps reading `metaList`, which must agree.
    standings: z.array(z.object({
      place: z.number().min(1),
      playerName: z.string().default(''),
      commanderName: z.string(),
      score: z.string().default(''),
      decklistSlug: z.string().nullable().optional(),
    })).default([]),
    metaList: z.array(z.object({
      name: z.string(),
      count: z.number().min(1),
    })).default([]),
  }),
});

const decklists = defineCollection({
  loader: glob({ pattern: '**/*.json', base: './content/decklists' }),
  schema: z.object({
    title: z.string(),
    commander: z.string(),
    partner: z.string().optional(),
    date: z.string().regex(/^\d{4}-\d{2}-\d{2}$/).optional(),
    author: z.string().optional(),
    archetype: z.string().optional(),
    // Editorial labels, used to build the discovery shelves on the index page.
    // Known value: "debutant" — a list the team recommends as a first deck.
    tags: z.array(z.string()).default([]),
    cards: z.string(),
  }),
});

// Ban list announcement history — one file per official announcement.
const banlistHistory = defineCollection({
  loader: glob({ pattern: '**/*.json', base: './content/banlist-history' }),
  schema: z.object({
    date: z.string().regex(/^\d{4}-\d{2}-\d{2}$/),
    source: z.string(),
    kind: z.enum(['initial', 'update']).default('update'),
    changes: z.array(z.object({
      card: z.string(),
      type: z.enum(['banned', 'unbanned', 'restricted']),
      experimental: z.boolean().default(false),
    })).default([]),
    // Reasoning paragraphs, written per language so each locale renders natively.
    // French and English are required — they are what the committee publishes.
    // Later locales are optional and fall back to English (see `noteText`), so a
    // fresh announcement can go live before it has been translated everywhere.
    notes: z.array(z.object({
      fr: z.string(),
      en: z.string(),
      it: z.string().optional(),
    })).default([]),
  }),
});

// Pairings of a tournament, round by round, kept for matchup statistics to come
// (nothing displays them yet). One file per tournament, named like it. A player
// is their final place (`top8`, `standings`), which gives their commander.
const matches = defineCollection({
  loader: glob({ pattern: '**/*.json', base: './content/matches' }),
  schema: z.object({
    source: z.string().optional(),
    rounds: z.array(z.object({
      round: z.number().min(1),
      stage: z.enum(['swiss', 'top8', 'top4', 'final']),
      matches: z.array(z.object({
        a: z.number().min(1),
        b: z.number().min(1),
        // Games won by a, then by b; a match is won on games, 1-1 is a draw.
        games: z.tuple([z.number().min(0), z.number().min(0)]),
        draws: z.number().min(0).default(0),
      })),
      // A bye counts as a match win; so does an opponent who never showed up.
      byes: z.array(z.number().min(1)).default([]),
    })),
  }),
});

// Règlement et FAQ, un fichier par langue (`fr.json`, `en.json`, `it.json`),
// édités dans /admin. Les trois fichiers sont des listes indépendantes : une
// langue absente se replie sur l'anglais en entier (cf. lib/rules.ts), jamais
// article par article. Les libellés d'interface de la page restent dans l'i18n.
const rules = defineCollection({
  loader: glob({ pattern: '*.json', base: './content/rules' }),
  schema: z.object({
    badge: z.string(),
    title: z.string(),
    subtitle: z.string(),
    sections: z.array(z.object({
      n: z.string(),
      title: z.string(),
      articles: z.array(z.object({
        n: z.string(),
        text: z.string(),
        link: z.object({ href: z.string(), label: z.string() }).optional(),
        sub: z.array(z.object({ n: z.string(), text: z.string() })).optional(),
      })),
    })),
    faq: z.array(z.object({ q: z.string(), a: z.string() })).default([]),
  }),
});

export const collections = { tournaments, decklists, banlistHistory, matches, rules };
